<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Quests per event pass (2026-12-10).
 *
 * `access_pass_quests` lists the quests a pass's guests may see and start. No row for a pass
 * means every public quest, which is how every pass behaved before this table. Rows reference
 * the quest, not its name, so a rename keeps the scope. Deleting a quest or a pass drops its rows.
 *
 * Additive, on the rule Version20260901150000 set (`docker/entrypoint.sh` migrates on boot).
 */
final class Version20261210120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Quests per event pass (access_pass_quests)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE access_pass_quests (
              access_pass_id UUID NOT NULL,
              quest_id       UUID NOT NULL,
              PRIMARY KEY (access_pass_id, quest_id)
            )
            SQL);
        $this->addSql('CREATE INDEX IDX_ACCESS_PASS_QUESTS_PASS ON access_pass_quests (access_pass_id)');
        $this->addSql('CREATE INDEX IDX_ACCESS_PASS_QUESTS_QUEST ON access_pass_quests (quest_id)');
        $this->addSql('COMMENT ON COLUMN access_pass_quests.access_pass_id IS \'(DC2Type:uuid)\'');
        $this->addSql('COMMENT ON COLUMN access_pass_quests.quest_id IS \'(DC2Type:uuid)\'');
        $this->addSql('ALTER TABLE access_pass_quests ADD CONSTRAINT FK_ACCESS_PASS_QUESTS_PASS FOREIGN KEY (access_pass_id) REFERENCES access_passes (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE access_pass_quests ADD CONSTRAINT FK_ACCESS_PASS_QUESTS_QUEST FOREIGN KEY (quest_id) REFERENCES quests (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE access_pass_quests');
    }
}
