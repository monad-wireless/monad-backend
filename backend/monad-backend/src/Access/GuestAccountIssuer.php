<?php

namespace App\Access;

use App\Constants\ErrorCode;
use App\Entity\AccessPass;
use App\Entity\User;
use App\Enum\UserStatus;
use App\Exception\AuthException;
use App\Exception\ValidationException;
use App\Repository\AccessPassRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Mints one anonymous guest account against an event pass (2026-12-09).
 *
 * A guest account is an ordinary `users` row with three differences:
 *
 * - its email is synthetic (`guest-<random>@guest.monad.invalid`, RFC 2606 `.invalid`), so it
 *   carries no personal data and can never receive mail, and its name is a generated joke
 *   (`GuestNameGenerator`, 2026-12-10), never a person's;
 * - its password is 32 random bytes that are hashed and then forgotten, so the password login
 *   cannot reach it; the JWT this call returns is the only credential, valid for `token_ttl`;
 * - `access_pass_id` names the pass, and the account works only while that pass is open.
 *
 * Everything else (quests, uploads, the participant code) is the same path every participant
 * uses, which is the point: a guest's recording is joinable and auditable like any other.
 */
final class GuestAccountIssuer
{
    public const GUEST_EMAIL_DOMAIN = 'guest.monad.invalid';

    public function __construct(
        private readonly AccessPassRepository $passes,
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * The pass behind a scanned code, for the preview screen. Never mints anything.
     *
     * @throws AuthException AUTH_011 when no pass has this code
     */
    public function preview(string $scanned): AccessPass
    {
        $code = AccessPassCode::parse($scanned);
        $pass = $code === null ? null : $this->passes->findByCode($code);
        if ($pass === null) {
            throw new AuthException(ErrorCode::AUTH_PASS_UNKNOWN, Response::HTTP_NOT_FOUND);
        }

        return $pass;
    }

    /**
     * @throws ValidationException VALIDATION_115 / _116 before anything is read
     * @throws AuthException       AUTH_011 unknown code (404), AUTH_012 closed (403), AUTH_013 full (409)
     */
    public function issue(string $scanned, bool $ageConfirmed, string $consentVersion): User
    {
        if (!$ageConfirmed) {
            throw new ValidationException(ErrorCode::VALIDATION_AGE_NOT_CONFIRMED);
        }
        if (preg_match('/^[A-Za-z0-9._-]{1,32}$/', $consentVersion) !== 1) {
            throw new ValidationException(ErrorCode::VALIDATION_CONSENT_VERSION_INVALID);
        }
        $code = AccessPassCode::parse($scanned);
        if ($code === null) {
            throw new AuthException(ErrorCode::AUTH_PASS_UNKNOWN, Response::HTTP_NOT_FOUND);
        }

        return $this->em->wrapInTransaction(function () use ($code, $consentVersion): User {
            $pass = $this->passes->lockByCode($code);
            if ($pass === null) {
                throw new AuthException(ErrorCode::AUTH_PASS_UNKNOWN, Response::HTTP_NOT_FOUND);
            }
            $now = $this->clock->now();
            if (!$pass->isOpenAt($now)) {
                throw new AuthException(ErrorCode::AUTH_PASS_CLOSED, Response::HTTP_FORBIDDEN);
            }
            $cap = $pass->getMaxAccounts();
            if ($cap !== null && $this->passes->countAccounts($pass) >= $cap) {
                throw new AuthException(ErrorCode::AUTH_PASS_FULL, Response::HTTP_CONFLICT);
            }

            $user = (new User())
                ->setEmail(sprintf('guest-%s@%s', bin2hex(random_bytes(8)), self::GUEST_EMAIL_DOMAIN))
                ->setName(GuestNameGenerator::generate())
                ->setStatus(UserStatus::ACTIVE)
                ->setCohort($pass->getCohort())
                ->setAccessPass($pass)
                ->recordConsent($consentVersion, $now);
            $user->setPassword($this->hasher->hashPassword($user, bin2hex(random_bytes(32))));
            $this->em->persist($user);
            $this->em->flush();

            return $user;
        });
    }
}
