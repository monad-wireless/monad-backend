<?php

namespace App\EventListener;

use App\Constants\ErrorCode;
use App\Entity\User;
use App\Exception\AuthException;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A guest account works only while its event pass is usable (2026-12-09): from `validFrom` to
 * `validTo` plus `AccessPass::USE_GRACE` (6 h, so uploads and completions after the stand closes
 * still land), and never after a revocation.
 *
 * Checked on every authenticated request, against the pass row as it is NOW, so an operator who
 * extends or revokes a pass changes every guest of it at once, with no job to run. The JWT alone
 * would outlive the event by up to `token_ttl` (100 h).
 *
 * 403 AUTH_014, not 401: the app's splash treats a failed `/api/auth/me` as "sign in again", and a
 * guest whose event ended lands on the login screen. Nothing is deleted.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: -10)]
final class GuestAccessWindowListener
{
    public function __construct(
        private readonly Security $security,
        private readonly ClockInterface $clock,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return;
        }
        $pass = $user->getAccessPass();
        if ($pass !== null && !$pass->isUsableAt($this->clock->now())) {
            throw new AuthException(ErrorCode::AUTH_GUEST_ACCESS_ENDED, Response::HTTP_FORBIDDEN);
        }
    }
}
