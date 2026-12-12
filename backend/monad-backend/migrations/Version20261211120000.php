<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Operator notes on runs and recordings (2026-12-11).
 *
 * `run_notes` is append-only: a quarantine, a release and a run-state change each write one, and
 * an operator adds free notes from the console or MCP. A release clears `quarantine_reason`, so
 * before this table the reason a run left the study was lost the moment it came back.
 *
 * Exactly one subject per row (CHECK). Deleting an account keeps its notes (author SET NULL,
 * `author_label` keeps the address). Additive (`docker/entrypoint.sh` migrates on boot).
 */
final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Operator notes on runs and recordings (run_notes)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE run_notes (
              id                   UUID NOT NULL,
              enrollment_id        UUID DEFAULT NULL,
              recording_session_id VARCHAR(128) DEFAULT NULL,
              kind                 VARCHAR(16) NOT NULL,
              text                 TEXT NOT NULL,
              author_id            UUID DEFAULT NULL,
              author_label         VARCHAR(180) NOT NULL,
              source               VARCHAR(8) NOT NULL,
              created_at           TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              PRIMARY KEY (id),
              CONSTRAINT run_notes_one_subject CHECK ((enrollment_id IS NULL) <> (recording_session_id IS NULL)),
              CONSTRAINT run_notes_kind CHECK (kind IN ('note', 'quarantine', 'release', 'state'))
            )
            SQL);
        $this->addSql('CREATE INDEX run_note_enrollment_idx ON run_notes (enrollment_id, created_at)');
        $this->addSql('CREATE INDEX run_note_recording_idx ON run_notes (recording_session_id, created_at)');
        $this->addSql('CREATE INDEX IDX_3D84BC02F675F31B ON run_notes (author_id)');
        $this->addSql('COMMENT ON COLUMN run_notes.id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN run_notes.enrollment_id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN run_notes.author_id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN run_notes.created_at IS \'(DC2Type:datetime_immutable)\'');
        $this->addSql('ALTER TABLE run_notes ADD CONSTRAINT FK_RUN_NOTES_ENROLLMENT FOREIGN KEY (enrollment_id) REFERENCES quest_enrollments (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE run_notes ADD CONSTRAINT FK_RUN_NOTES_RECORDING FOREIGN KEY (recording_session_id) REFERENCES lab_sessions (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE run_notes ADD CONSTRAINT FK_RUN_NOTES_AUTHOR FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE run_notes');
    }
}
