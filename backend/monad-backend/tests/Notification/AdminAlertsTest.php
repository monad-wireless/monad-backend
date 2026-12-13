<?php

declare(strict_types=1);

namespace App\Tests\Notification;

use App\Entity\Notification;
use App\Enum\NotificationAudience;
use App\Enum\NotificationType;
use App\Enum\PushStatus;
use App\Notification\AdminAlerts;
use App\Notification\DispatchResult;
use App\Notification\NotificationAudienceResolver;
use App\Notification\NotificationDispatcher;
use App\Notification\PushMessage;
use App\Notification\PushSender;
use App\Repository\NotificationDeliveryRepository;
use App\Repository\NotificationRepository;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The admin alert (2026-12-13) against the real database: who receives it, who gets a push,
 * the throttle, and that it carries no author and no personal data.
 */
final class AdminAlertsTest extends NotificationDbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $transport->reset();
    }

    private function alerts(): AdminAlerts
    {
        $sender = new class implements PushSender {
            public function send(PushMessage $message): array
            {
                return [];
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function describe(): string
            {
                return 'test sender';
            }
        };
        $dispatcher = new NotificationDispatcher(
            static::getContainer()->get(NotificationAudienceResolver::class),
            $sender,
            $this->em,
            static::getContainer()->get(MessageBusInterface::class),
        );

        return new AdminAlerts($dispatcher, $this->em, new NullLogger());
    }

    public function testPendingAccountReachesOperatorsOnlyAndPushesOnTheirOwnOptIn(): void
    {
        $operator = $this->makeUser('op', admin: true, notifyGeneral: false);
        $this->makeToken($operator, 'tok-op');
        $mutedOperator = $this->makeUser('op-muted', admin: true);
        $mutedOperator->setNotifyAdminAlerts(false);
        $this->em->flush();
        $this->makeToken($mutedOperator, 'tok-muted');
        $participant = $this->makeUser('participant');
        $this->makeToken($participant, 'tok-p');

        $now = new \DateTimeImmutable('2026-12-13 10:00:00+00:00');
        $result = $this->alerts()->accountPending($now);

        self::assertNotNull($result);
        self::assertSame(DispatchResult::SENT, $result->outcome);

        $this->em->clear();
        $sent = static::getContainer()->get(NotificationRepository::class)->findBy(['type' => NotificationType::ADMIN_ALERT]);
        self::assertCount(1, $sent);
        $n = $sent[0];
        self::assertInstanceOf(Notification::class, $n);
        self::assertNull($n->getCreatedBy(), 'the server is the author');
        self::assertSame(NotificationAudience::OPERATORS, $n->getAudience());
        self::assertSame(AdminAlerts::PENDING_TITLE, $n->getTitle());
        self::assertStringNotContainsString('@', $n->getTitle() . $n->getBody(), 'no address on a lock screen');
        self::assertSame('2026-12-20T10:00:00+00:00', $n->getExpiresAt()?->format(\DATE_ATOM));

        $byUser = [];
        foreach (static::getContainer()->get(NotificationDeliveryRepository::class)->findForNotification($n) as $d) {
            $byUser[$d->getUser()->getId()->toRfc4122()] = $d->getPushStatus();
        }
        self::assertSame(PushStatus::QUEUED, $byUser[$operator->getId()->toRfc4122()], 'general off does not mute admin alerts');
        self::assertSame(PushStatus::SKIPPED, $byUser[$mutedOperator->getId()->toRfc4122()], 'own opt-in off: inbox only');
        self::assertArrayNotHasKey($participant->getId()->toRfc4122(), $byUser, 'participants never see it');
    }

    public function testEachKindIsThrottledSeparately(): void
    {
        $this->makeUser('op', admin: true);
        $alerts = $this->alerts();
        $t0 = new \DateTimeImmutable('2026-12-13 10:00:00+00:00');

        self::assertNotNull($alerts->accountPending($t0));
        self::assertNull($alerts->accountPending($t0->modify('+5 minutes')), 'inside the window');
        self::assertNotNull($alerts->signupReceived($t0->modify('+5 minutes')), 'another kind has its own window');
        self::assertNotNull($alerts->accountPending($t0->modify(sprintf('+%d minutes', AdminAlerts::THROTTLE_MINUTES + 1))));

        $this->em->clear();
        self::assertCount(3, static::getContainer()->get(NotificationRepository::class)->findBy(['type' => NotificationType::ADMIN_ALERT]));
    }
}
