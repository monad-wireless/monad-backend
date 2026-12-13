<?php

namespace App\Enum;

/**
 * Two composed types by the researcher's call (IP-157), plus one the server sends by itself.
 *
 * `general` is on once the OS permission is granted. `quest_callout` is promotional content
 * under App Store Review Guideline 4.5.4 and Google Play's notification policy, so it is off by
 * default and needs the explicit in-app opt-in stored in `users.notify_callouts`.
 *
 * `admin_alert` (2026-12-13) is written only by `App\Notification\AdminAlerts`, to the operators,
 * when something waits for an operator (a pending registration, a `/join` signup). It is not
 * composable on the console: an operator who could send one could impersonate the system. Its
 * opt-in is `users.notify_admin_alerts`, on by default.
 */
enum NotificationType: string
{
    case GENERAL = 'general';
    case QUEST_CALLOUT = 'quest_callout';
    case ADMIN_ALERT = 'admin_alert';

    /** May an operator compose this type on the console? */
    public function isComposable(): bool
    {
        return $this !== self::ADMIN_ALERT;
    }
}
