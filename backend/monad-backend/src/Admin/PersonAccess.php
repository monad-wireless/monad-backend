<?php

namespace App\Admin;

use App\Entity\User;
use App\Enum\UserStatus;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Approve (active), hold (pending) or switch off (inactive) sign-in — the one rule behind the
 * People desk form and the console API (2026-12-11).
 *
 * Refusals are not exceptions to a caller: each answers with a level the page shows as a flash
 * or a toast. Only a `success` changed anything.
 */
final class PersonAccess
{
    public const ALLOWED = [UserStatus::ACTIVE, UserStatus::PENDING, UserStatus::INACTIVE];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @return array{level: 'success'|'warning'|'danger', message: string} */
    public function change(User $user, ?UserStatus $to, ?User $operator): array
    {
        if (!in_array($to, self::ALLOWED, true) || $user->isDeleted()) {
            return ['level' => 'warning', 'message' => 'That access change is not available for this account.'];
        }
        if ($operator !== null && $user === $operator) {
            return ['level' => 'danger', 'message' => 'You cannot change the access of the account you are signed in as.'];
        }
        if ($user->getStatus() === $to) {
            return ['level' => 'warning', 'message' => sprintf('%s is already %s.', $user->getEmail(), $to->value)];
        }
        $user->setStatus($to);
        $this->em->flush();

        return ['level' => 'success', 'message' => sprintf('%s is now %s.', $user->getEmail(), $to->value)];
    }
}
