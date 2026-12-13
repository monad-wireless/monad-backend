<?php

declare(strict_types=1);

namespace App\Notification;

use App\Entity\Notification;
use App\Enum\NotificationAudience;
use App\Enum\NotificationType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tells the operators that something waits for them (2026-12-13).
 *
 * Two events, both after the row that causes them is stored:
 *
 * - `accountPending()`: `POST /api/auth/register` made a `pending` account (the email was not
 *   invited). The operator approves it in the app (Approvals) or on the console.
 * - `signupReceived()`: `POST /join` stored a beta signup. The operator creates the account and
 *   sends the invitation from the console, as before.
 *
 * Each alert is an ordinary `Notification` of type `admin_alert`, audience `operators`, no author,
 * so it goes through the one dispatcher and shows in the console's notification log and in the
 * operators' inbox. The text names no person: FCM is a third party and the text shows on a lock
 * screen. The app reads the names from `/api/admin/people/pending` after the tap.
 *
 * Throttle: at most one alert of each kind per THROTTLE_MINUTES. Registration has no rate limiter,
 * so a script could otherwise ring the operator's phone without end. The list in the app is the
 * complete answer, the push only says "look".
 *
 * Nothing here throws to the caller. The account or signup is already stored, so a failed alert
 * must not turn a successful request into a 500. A failure is logged.
 */
final class AdminAlerts
{
    public const THROTTLE_MINUTES = 10;

    /** Alerts leave the inbox after a week; the list in the app is the lasting view. */
    public const EXPIRES_AFTER = 'P7D';

    public const PENDING_TITLE = 'An account waits for approval';
    public const PENDING_BODY = 'Someone registered in the app. Open Approvals to approve or switch off the account.';
    public const SIGNUP_TITLE = 'New beta signup';
    public const SIGNUP_BODY = 'Someone signed up on the join page. Create the account on the console.';

    public function __construct(
        private readonly NotificationDispatcher $dispatcher,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function accountPending(?\DateTimeImmutable $now = null): ?DispatchResult
    {
        return $this->raise(self::PENDING_TITLE, self::PENDING_BODY, $now);
    }

    public function signupReceived(?\DateTimeImmutable $now = null): ?DispatchResult
    {
        return $this->raise(self::SIGNUP_TITLE, self::SIGNUP_BODY, $now);
    }

    /** Null when the throttle held it back or the send failed. */
    private function raise(string $title, string $body, ?\DateTimeImmutable $now): ?DispatchResult
    {
        $now ??= new \DateTimeImmutable();
        try {
            if ($this->recentlyRaised($title, $now)) {
                return null;
            }
            $notification = (new Notification(NotificationType::ADMIN_ALERT, $title, $body, NotificationAudience::OPERATORS, null, $now))
                ->setExpiresAt($now->add(new \DateInterval(self::EXPIRES_AFTER)));
            $this->em->persist($notification);

            return $this->dispatcher->send($notification, $now);
        } catch (\Throwable $e) {
            $this->logger->error('admin alert not sent: {message}', ['message' => $e->getMessage(), 'title' => $title]);

            return null;
        }
    }

    private function recentlyRaised(string $title, \DateTimeImmutable $now): bool
    {
        $since = $now->modify(sprintf('-%d minutes', self::THROTTLE_MINUTES));
        $count = (int) $this->em->createQueryBuilder()
            ->select('COUNT(n.id)')->from(Notification::class, 'n')
            ->andWhere('n.type = :type')->setParameter('type', NotificationType::ADMIN_ALERT)
            ->andWhere('n.title = :title')->setParameter('title', $title)
            ->andWhere('n.createdAt > :since')->setParameter('since', $since)
            ->getQuery()->getSingleScalarResult();

        return $count > 0;
    }
}
