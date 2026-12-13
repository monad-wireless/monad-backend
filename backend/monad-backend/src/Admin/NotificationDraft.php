<?php

declare(strict_types=1);

namespace App\Admin;

use App\Entity\Quest;
use App\Enum\NotificationAudience;
use App\Enum\NotificationType;
use App\Repository\QuestRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

/**
 * The console's notification composer, checked (2026-12-11). It replaced NotificationComposeType
 * when EasyAdmin, and with it the Form component, left the project. The rules are the form's,
 * unchanged:
 *
 * - type general|quest_callout, audience all|beta|operators;
 * - title 1..120 characters, body 1..4000;
 * - quest optional, and only one whose window is open now;
 * - deep link optional, at most 512 characters, and only the public site's `/d/<slug>` or
 *   `/m/<CODE>` (the two the app's tap handler resolves); a quest is linked through `quest`;
 * - a scheduled send needs a future instant; an expiry must be after the send instant.
 *
 * Times arrive as `datetime-local` text in the admin zone and leave as UTC instants.
 */
final class NotificationDraft
{
    public function __construct(
        private readonly QuestRepository $quests,
        #[Autowire(env: 'MONAD_PUBLIC_SITE_URL')]
        private readonly string $publicSiteUrl,
        #[Autowire(env: 'MONAD_ADMIN_TIMEZONE')]
        private readonly string $timezone,
    ) {
    }

    /**
     * @param array<string, mixed> $in
     *
     * @return array{errors: list<string>, type?: NotificationType, audience?: NotificationAudience, title?: string, body?: string, quest?: ?Quest, deep_link?: ?string, push?: bool, scheduled_for?: ?\DateTimeImmutable, expires_at?: ?\DateTimeImmutable}
     */
    public function parse(array $in, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $errors = [];

        $type = NotificationType::tryFrom((string) ($in['type'] ?? ''));
        if ($type === null || !$type->isComposable()) {
            $type = null;
            $errors[] = 'type: choose a general message or a quest callout.';
        }
        $audience = NotificationAudience::tryFrom((string) ($in['audience'] ?? ''));
        if ($audience === null) {
            $errors[] = 'audience: choose everyone, the beta cohort or operators.';
        }

        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '') {
            $errors[] = 'title: This value should not be blank.';
        } elseif (mb_strlen($title) > 120) {
            $errors[] = 'title: at most 120 characters.';
        }
        $body = trim((string) ($in['body'] ?? ''));
        if ($body === '') {
            $errors[] = 'body: This value should not be blank.';
        } elseif (mb_strlen($body) > 4000) {
            $errors[] = 'body: at most 4000 characters.';
        }

        $quest = null;
        $questId = trim((string) ($in['quest'] ?? ''));
        if ($questId !== '') {
            $quest = Uuid::isValid($questId) ? $this->quests->find($questId) : null;
            $open = $quest !== null && $quest->getAvailableFrom() <= $now
                && ($quest->getAvailableTo() === null || $quest->getAvailableTo() >= $now);
            if (!$open) {
                $errors[] = 'quest: pick a quest whose window is open now.';
                $quest = null;
            }
        }

        $site = rtrim($this->publicSiteUrl, '/');
        $deepLink = trim((string) ($in['deep_link'] ?? ''));
        if ($deepLink !== '' && (mb_strlen($deepLink) > 512 || preg_match('#^' . preg_quote($site, '#') . '/(d|m)/[A-Za-z0-9._~-]+$#', $deepLink) !== 1)) {
            $errors[] = sprintf('deep_link: A deep link is %s/d/<slug> or %s/m/<CODE>. To open a quest, pick it above instead.', $site, $site);
        }

        $schedule = ($in['send_mode'] ?? 'now') === 'schedule';
        $scheduled = $this->instant($in['scheduled_for'] ?? null, 'scheduled_for', $errors);
        $expires = $this->instant($in['expires_at'] ?? null, 'expires_at', $errors);
        if ($schedule) {
            if ($scheduled === null) {
                $errors[] = 'scheduled_for: Pick the instant to send at, or choose "Send now".';
            } elseif ($scheduled <= $now) {
                $errors[] = 'scheduled_for: The scheduled instant is in the past. Choose "Send now" or a later time.';
            }
        }
        if ($expires !== null && $expires <= ($schedule && $scheduled !== null ? $scheduled : $now)) {
            $errors[] = 'expires_at: The expiry must be after the send instant, or nobody would ever see it.';
        }

        if ($errors !== [] || $type === null || $audience === null) {
            return ['errors' => $errors];
        }

        return [
            'errors' => [],
            'type' => $type,
            'audience' => $audience,
            'title' => $title,
            'body' => $body,
            'quest' => $quest,
            'deep_link' => $deepLink === '' ? null : $deepLink,
            'push' => filter_var($in['push'] ?? false, FILTER_VALIDATE_BOOL),
            'scheduled_for' => $schedule ? $scheduled : null,
            'expires_at' => $expires,
        ];
    }

    /** @param list<string> $errors */
    private function instant(mixed $value, string $field, array &$errors): ?\DateTimeImmutable
    {
        $text = trim((string) ($value ?? ''));
        if ($text === '') {
            return null;
        }
        try {
            $zone = new \DateTimeZone($this->timezone !== '' ? $this->timezone : 'UTC');
            $at = new \DateTimeImmutable($text, $zone);
        } catch (\Exception) {
            $errors[] = sprintf('%s: not a date and time.', $field);

            return null;
        }

        return $at->setTimezone(new \DateTimeZone('UTC'));
    }
}
