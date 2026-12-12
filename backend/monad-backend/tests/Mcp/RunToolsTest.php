<?php

declare(strict_types=1);

namespace App\Tests\Mcp;

use App\Entity\Quest;
use App\Entity\QuestEnrollment;
use App\Entity\User;
use App\Enum\QuestEnrollmentStatus;
use App\Enum\UserRole;
use App\Mcp\LabTools;
use App\Mcp\RunTools;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Run state, quarantine and notes over MCP (2026-12-11), against a real Postgres: the notes are
 * append-only rows written in the same transaction as the change they record, and a refused
 * change must leave no note behind.
 *
 * Rows live in March 2031 and are removed by prefix, never truncated.
 */
final class RunToolsTest extends KernelTestCase
{
    private const PREFIX = 'run-tools-test-';
    private const QUEST = 'Run tools test quest';

    private EntityManagerInterface $em;
    private Connection $db;
    private RunTools $tools;
    private User $operator;
    private string $runId;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->db = $c->get(Connection::class);
        $this->tools = $c->get(RunTools::class);
        $this->scrub();

        $this->operator = (new User())->setEmail(self::PREFIX . 'op@example.test')->setName('Operator')->setPassword('x');
        $this->operator->grantRole(UserRole::SUPERADMIN);
        $walker = (new User())->setEmail(self::PREFIX . 'walker@example.test')->setPassword('x');
        $quest = (new Quest())->setName(self::QUEST)->setDescription('A quest this test owns.')
            ->setAvailableFrom(new \DateTime('2031-03-01T00:00:00+00:00'))->setPoints(5.0)->setCreatedBy($this->operator);
        $run = (new QuestEnrollment())->setUser($walker)->setQuest($quest)->setStatus(QuestEnrollmentStatus::IN_PROGRESS);
        foreach ([$this->operator, $walker, $quest, $run] as $e) {
            $this->em->persist($e);
        }
        $this->em->flush();
        $this->runId = $run->getId()->toRfc4122();
        $this->db->executeStatement(
            "INSERT INTO lab_sessions (id, participant_id, roles, artefacts, first_artefact_at, updated_at, enrollment_id)"
            . " VALUES (:id, 'p', '[]'::jsonb, '{}'::jsonb, '2031-03-02 10:00:00', '2031-03-02 10:00:00', :e)",
            ['id' => self::PREFIX . 'rec', 'e' => $this->runId],
        );
        // The MCP firewall's HTTP Basic user.
        $c->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($this->operator, 'mcp', $this->operator->getRoles()));
    }

    protected function tearDown(): void
    {
        $this->scrub();
        parent::tearDown();
        $this->em->close();
    }

    public function testStatusFollowsTheEntityRulesAndWritesANote(): void
    {
        $refused = $this->tools->status($this->runId, 'completed');
        self::assertArrayHasKey('error', $refused);
        self::assertSame(0, $this->noteCount());

        $ok = $this->tools->status($this->runId, 'failed', 'phone died at step 3');
        self::assertSame('failed', $ok['status'] ?? null, (string) json_encode($ok));
        self::assertSame('state', $ok['notes'][0]['kind']);
        self::assertSame('State in progress → failed. phone died at step 3', $ok['notes'][0]['text']);
        self::assertSame(self::PREFIX . 'op@example.test', $ok['notes'][0]['author']);
        self::assertSame('mcp', $ok['notes'][0]['source']);

        self::assertArrayHasKey('error', $this->tools->status($this->runId, 'finished'));
    }

    public function testQuarantineReleaseKeepTheReasonInTheHistory(): void
    {
        self::assertArrayHasKey('error', $this->tools->quarantine('both', $this->runId, self::PREFIX . 'rec'));
        self::assertArrayHasKey('error', $this->tools->quarantine('   ', $this->runId));
        self::assertSame(0, $this->noteCount());

        $q = $this->tools->quarantine('App Store review account', $this->runId);
        self::assertSame('App Store review account', $q['quarantine']['reason']);
        self::assertArrayHasKey('error', $this->tools->quarantine('again', $this->runId));

        $r = $this->tools->release($this->runId, null, 'reviewer was a real tester');
        self::assertNull($r['quarantine']);
        self::assertEqualsCanonicalizing(['release', 'quarantine'], array_column($r['notes'], 'kind'));
        $release = array_values(array_filter($r['notes'], static fn (array $n) => $n['kind'] === 'release'))[0];
        self::assertSame('Released (was quarantined: App Store review account). reviewer was a real tester', $release['text']);
    }

    public function testRecordingQuarantineAndNotesShowInLabRuns(): void
    {
        $rec = self::PREFIX . 'rec';
        self::assertSame('broken upload', $this->tools->quarantine('broken upload', null, $rec)['quarantine']['reason']);
        self::assertSame('Note added.', $this->tools->note('phone on the desk for 3 min', $this->runId)['ok']);

        $runs = static::getContainer()->get(LabTools::class)->runs(since: '2031-03-01', include_quarantined: true);
        $row = array_values(array_filter($runs['runs'], static fn (array $r) => $r['recording_session_id'] === $rec))[0];
        // Both notes, the run's and the recording's. Within one second their order is a tie:
        // created_at has second precision, as every timestamp Doctrine maps here.
        self::assertEqualsCanonicalizing(['note', 'quarantine'], array_column($row['notes'], 'kind'));

        self::assertCount(1, $this->tools->notes(null, $rec)['notes']);
        self::assertArrayHasKey('error', $this->tools->note('', $this->runId));
        self::assertArrayHasKey('error', $this->tools->note(str_repeat('x', 2001), $this->runId));
        self::assertArrayHasKey('error', $this->tools->read('not-a-uuid'));
    }

    public function testTheDatabaseRefusesANoteWithTwoSubjects(): void
    {
        $this->expectException(\Doctrine\DBAL\Exception\DriverException::class);
        $this->db->executeStatement(
            "INSERT INTO run_notes (id, enrollment_id, recording_session_id, kind, text, author_label, source, created_at)"
            . " VALUES (gen_random_uuid(), :e, :r, 'note', 'x', 'test', 'mcp', now())",
            ['e' => $this->runId, 'r' => self::PREFIX . 'rec'],
        );
    }

    private function noteCount(): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM run_notes WHERE enrollment_id = :e OR recording_session_id = :r', ['e' => $this->runId, 'r' => self::PREFIX . 'rec']);
    }

    private function scrub(): void
    {
        $this->db->executeStatement("DELETE FROM run_notes WHERE recording_session_id LIKE :p OR enrollment_id IN (SELECT e.id FROM quest_enrollments e JOIN quests q ON q.id = e.quest_id WHERE q.name = :n)", ['p' => self::PREFIX . '%', 'n' => self::QUEST]);
        $this->db->executeStatement('DELETE FROM lab_sessions WHERE id LIKE :p', ['p' => self::PREFIX . '%']);
        $this->db->executeStatement('DELETE FROM quest_enrollments WHERE quest_id IN (SELECT id FROM quests WHERE name = :n)', ['n' => self::QUEST]);
        $this->db->executeStatement('DELETE FROM quests WHERE name = :n', ['n' => self::QUEST]);
        $this->db->executeStatement('DELETE FROM users WHERE email LIKE :e', ['e' => self::PREFIX . '%']);
    }
}
