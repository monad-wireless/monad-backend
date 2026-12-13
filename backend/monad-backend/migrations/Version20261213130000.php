<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Radio fingerprints (2026-12-13).
 *
 * `radio_fingerprints`: one row per stop at a surveyed card, the median RSSI per node over the hold
 * (`medians`, node => dBm). `seed` rows come from a study import, `live` rows from a completed
 * radio-hunt hold. The radio hunt's position guide matches what the nodes hear now against these
 * rows and blends the match into its fix (`Guidance\Fingerprints`).
 *
 * Additive, on the rule Version20260901150000 set (`docker/entrypoint.sh` migrates on boot).
 */
final class Version20261213130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Radio fingerprints: radio_fingerprints';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE radio_fingerprints (
              id           BIGSERIAL PRIMARY KEY,
              floor        VARCHAR(96) NOT NULL,
              target       VARCHAR(96) NOT NULL,
              medians      JSONB NOT NULL,
              nodes        INT NOT NULL,
              source       VARCHAR(8) NOT NULL CHECK (source IN ('seed', 'live')),
              run_id       UUID DEFAULT NULL REFERENCES quest_live_runs (id) ON DELETE SET NULL,
              recorded_at  TIMESTAMPTZ(3) NOT NULL
            )
            SQL);
        $this->addSql('CREATE INDEX radio_fingerprints_floor ON radio_fingerprints (floor, target, recorded_at DESC)');
        $this->addSql(
            "COMMENT ON TABLE radio_fingerprints IS "
            ."'Median RSSI per node over one hold at a surveyed card; read by the radio hunt position guide.'"
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE radio_fingerprints');
    }
}
