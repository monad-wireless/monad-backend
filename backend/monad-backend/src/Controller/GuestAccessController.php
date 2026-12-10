<?php

namespace App\Controller;

use App\Access\GuestAccountIssuer;
use App\Constants\ErrorCode;
use App\Exception\AuthException;
use App\Exception\ValidationException;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use OpenApi\Attributes as OA;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Guest login by event QR (2026-12-09).
 *
 * Two public calls. The app scans the event QR, asks for a PREVIEW (what event is this, is it open)
 * and shows it with a "16 or older" checkbox and the consent text. Only then does it POST, which
 * mints one anonymous account and answers with a JWT, the same shape `/api/auth/register` answers.
 *
 * Both calls are rate-limited per client IP (`guest_access`). The limit is generous because a
 * whole open day sits behind one or two NAT addresses; the pass's own cap and window are the
 * real bound. The code is long and random, so the preview reveals nothing to a guesser.
 */
final class GuestAccessController extends AbstractController
{
    public function __construct(
        private readonly GuestAccountIssuer $issuer,
        private readonly RateLimiterFactoryInterface $guestAccessLimiter,
        private readonly ClockInterface $clock,
        #[Autowire(env: 'MONAD_ADMIN_TIMEZONE')]
        private readonly string $timezone,
    ) {
    }

    /**
     * ISO 8601 in the event's own zone (MONAD_ADMIN_TIMEZONE, Europe/Bratislava). The container runs
     * in UTC, and the app prints the wall-clock part of this string, so a UTC string would tell a
     * visitor the event ends an hour early.
     */
    private function local(\DateTimeImmutable $at): string
    {
        $tz = new \DateTimeZone($this->timezone !== '' ? $this->timezone : 'UTC');

        return $at->setTimezone($tz)->format(\DATE_ATOM);
    }

    #[Route('/api/auth/guest/{code}', name: 'api_guest_preview', methods: ['GET'], requirements: ['code' => '[A-Za-z0-9-]{1,64}'])]
    #[OA\Get(path: '/api/auth/guest/{code}', summary: 'Preview an event pass before joining as a guest', tags: ['Authentication'])]
    #[OA\Response(response: 200, description: 'The pass: label, window and state (`open`, `not_started`, `ended`, `revoked`)')]
    #[OA\Response(response: 404, description: 'AUTH_011, no pass has this code')]
    public function preview(string $code, Request $request): JsonResponse
    {
        $this->throttle($request);
        $pass = $this->issuer->preview($code);

        return $this->json([
            'label' => $pass->getLabel(),
            'state' => $pass->stateAt($this->clock->now()),
            'valid_from' => $this->local($pass->getValidFrom()),
            'valid_to' => $this->local($pass->getValidTo()),
        ]);
    }

    #[Route('/api/auth/guest', name: 'api_guest_join', methods: ['POST'])]
    #[OA\Post(path: '/api/auth/guest', summary: 'Join an event as an anonymous guest', tags: ['Authentication'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(
        required: ['code', 'age_confirmed', 'consent_version'],
        properties: [
            new OA\Property(property: 'code', type: 'string', description: 'The pass code, or the whole scanned QR text'),
            new OA\Property(property: 'age_confirmed', type: 'boolean', description: 'The visitor ticked "I am 16 or older"'),
            new OA\Property(property: 'consent_version', type: 'string', description: 'Version of the consent text the app showed'),
        ]
    ))]
    #[OA\Response(response: 201, description: 'Guest account created: email (synthetic), token, status, guest = true, access_ends_at')]
    #[OA\Response(response: 400, description: 'VALIDATION_115 age not confirmed, VALIDATION_116 consent version invalid')]
    #[OA\Response(response: 403, description: 'AUTH_012, the pass is not open now')]
    #[OA\Response(response: 404, description: 'AUTH_011, no pass has this code')]
    #[OA\Response(response: 409, description: 'AUTH_013, the pass has no free places')]
    #[OA\Response(response: 429, description: 'AUTH_015, too many attempts from this address')]
    public function join(Request $request, JWTTokenManagerInterface $jwt): JsonResponse
    {
        $this->throttle($request);
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            throw new ValidationException(ErrorCode::VALIDATION_BODY_NOT_OBJECT);
        }

        $user = $this->issuer->issue(
            is_string($data['code'] ?? null) ? $data['code'] : '',
            ($data['age_confirmed'] ?? false) === true,
            is_string($data['consent_version'] ?? null) ? $data['consent_version'] : '',
        );

        return $this->json([
            'email' => $user->getEmail(),
            'name' => $user->getName(),
            'token' => $jwt->create($user),
            'status' => $user->getStatus()->value,
            'guest' => true,
            'access_ends_at' => ($pass = $user->getAccessPass()) === null ? null : $this->local($pass->usableUntil()),
        ], Response::HTTP_CREATED);
    }

    private function throttle(Request $request): void
    {
        $limit = $this->guestAccessLimiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$limit->isAccepted()) {
            $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());
            throw new AuthException(ErrorCode::AUTH_TOO_MANY_ATTEMPTS, Response::HTTP_TOO_MANY_REQUESTS, null, ['Retry-After' => (string) $retryAfter]);
        }
    }
}
