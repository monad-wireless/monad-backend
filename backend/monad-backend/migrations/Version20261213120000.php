<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Admin alerts (2026-12-13).
 *
 * 1. `users.notify_admin_alerts` (default TRUE): the push opt-in for `admin_alert`, the type the
 *    server sends to operators when an account or a signup waits for them.
 * 2. `notifications.created_by_id` becomes nullable: an admin alert has no author. Every existing
 *    row keeps its author.
 *
 * Additive, on the rule Version20260901150000 set (`docker/entrypoint.sh` migrates on boot).
 */
final class Version20261213120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Admin alerts: users.notify_admin_alerts, nullable notifications.created_by_id';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users ADD notify_admin_alerts BOOLEAN NOT NULL DEFAULT TRUE');
        $this->addSql(
            "COMMENT ON COLUMN users.notify_admin_alerts IS "
            ."'Push opt-in for admin_alert (operators only): an account or signup waits for an operator.'"
        );
        $this->addSql('ALTER TABLE notifications ALTER created_by_id DROP NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM notifications WHERE type = 'admin_alert'");
        $this->addSql('ALTER TABLE notifications ALTER created_by_id SET NOT NULL');
        $this->addSql('ALTER TABLE users DROP notify_admin_alerts');
    }
}
