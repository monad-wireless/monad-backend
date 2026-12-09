<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Event passes and guest accounts (2026-12-09).
 *
 * 1. `access_passes`: one row per event whose printed QR mints anonymous guest accounts.
 * 2. `users.access_pass_id`: set only on a guest account; RESTRICT, because the pass is the
 *    provenance of every guest it minted and must not disappear under them.
 * 3. `users.consent_version` / `users.consented_at`: which consent text the person accepted in
 *    the app, and when.
 *
 * Additive, on the rule Version20260901150000 set (`docker/entrypoint.sh` migrates on boot).
 */
final class Version20261209120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Event passes (access_passes) and guest accounts (users.access_pass_id, consent)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE access_passes (
              id            UUID NOT NULL,
              code          VARCHAR(64) NOT NULL,
              label         VARCHAR(120) NOT NULL,
              cohort        VARCHAR(16) NOT NULL,
              valid_from    TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              valid_to      TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              max_accounts  INT DEFAULT NULL,
              revoked_at    TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
              note          TEXT DEFAULT NULL,
              created_at    TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              PRIMARY KEY (id),
              CONSTRAINT access_passes_window CHECK (valid_to > valid_from),
              CONSTRAINT access_passes_cap CHECK (max_accounts IS NULL OR max_accounts > 0)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX UNIQ_ACCESS_PASSES_CODE ON access_passes (code)');
        $this->addSql('COMMENT ON COLUMN access_passes.id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN access_passes.valid_from IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN access_passes.valid_to IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN access_passes.revoked_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('COMMENT ON COLUMN access_passes.created_at IS \'(DC2Type:datetime_immutable)\'');

        $this->addSql('ALTER TABLE "users" ADD access_pass_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE "users" ADD consent_version VARCHAR(32) DEFAULT NULL');
        $this->addSql('ALTER TABLE "users" ADD consented_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('COMMENT ON COLUMN "users".access_pass_id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN "users".consented_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('ALTER TABLE "users" ADD CONSTRAINT FK_USERS_ACCESS_PASS FOREIGN KEY (access_pass_id) REFERENCES access_passes (id) ON DELETE RESTRICT NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX IDX_USERS_ACCESS_PASS ON "users" (access_pass_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "users" DROP CONSTRAINT FK_USERS_ACCESS_PASS');
        $this->addSql('DROP INDEX IDX_USERS_ACCESS_PASS');
        $this->addSql('ALTER TABLE "users" DROP access_pass_id');
        $this->addSql('ALTER TABLE "users" DROP consent_version');
        $this->addSql('ALTER TABLE "users" DROP consented_at');
        $this->addSql('DROP TABLE access_passes');
    }
}
