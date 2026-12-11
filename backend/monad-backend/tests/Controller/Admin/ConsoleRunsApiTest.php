<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\Quest;
use App\Entity\QuestEnrollment;
use App\Entity\User;
use App\Enum\QuestEnrollmentStatus;
use App\Enum\UserRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The console's run, recording and handset pages (phase 2, 2026-12-11): reads, run state,
 * quarantine and release through App\Admin\RunControl, the handset label, and the classic pages
 * still rendering through the shared App\Admin\RunPages. Against a real Postgres: the recording
 * quarantine is SQL on a read-only entity guarded in its WHERE clause.
 *
 * Rows are removed by prefix, never truncated.
 */
final class ConsoleRunsApiTest extends KernelTestCase
{
    private const PREFIX = 'console-runs-test-';
    private const QUEST = 'Console runs test quest';

    private EntityManagerInterface $em;
    private Connection $db;
    private User $admin;
    private QuestEnrollment $run;
    private string $handsetId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->db = static::getContainer()->get(Connection::class);
        $this->scrub();

        $this->admin = (new User())->setEmail(self::PREFIX . 'admin@example.test')->setName('Operator')->setPassword('x');
        $this->admin->grantRole(UserRole::SUPERADMIN);
        $walker = (new User())->setEmail(self::PREFIX . 'walker@example.test')->setName('Walker')->setPassword('x');
        $quest = (new Quest())->setName(self::QUEST)->setDescription('A quest this test owns.')
            ->setAvailableFrom(new \DateTime('2031-03-01T00:00:00+00:00'))->setPoints(1.0)->setCreatedBy($this->admin);
        $this->run = (new QuestEnrollment())->setUser($walker)->setQuest($quest)->setStatus(QuestEnrollmentStatus::IN_PROGRESS);
        foreach ([$this->admin, $walker, $quest, $this->run] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $this->handsetId = '00000000-0000-4000-8000-0000000c0501';
        $this->db->executeStatement(
            "INSERT INTO handsets (id, installation_id, platform, machine, last_descriptor, first_seen_at, last_seen_at, enrollment_count)"
            . " VALUES (:id, :inst, 'ios', 'iPhone17,1', '{\"build\":\"28\"}'::jsonb, '2031-03-01 10:00:00', '2031-03-01 10:00:00', 0)",
            ['id' => $this->handsetId, 'inst' => self::PREFIX . 'install'],
        );
        $this->db->executeStatement(
            "INSERT INTO lab_sessions (id, participant_id, roles, artefacts, first_artefact_at, updated_at, enrollment_id)"
            . " VALUES (:id, 'p1', '[]'::jsonb, '{}'::jsonb, '2031-03-02 10:00:00', '2031-03-02 10:00:00', :e)",
            ['id' => self::PREFIX . 'rec', 'e' => $this->run->getId()->toRfc4122()],
        );
    }

    protected function tearDown(): void
    {
        $this->scrub();
        parent::tearDown();
        $this->em->close();
    }

    public function testRunReadsWithItsRecordingAndAnonymousGets401(): void
    {
        self::assertSame(401, $this->call('/admin/api/runs/' . $this->runId(), null)->getStatusCode());

        $run = $this->json($this->call('/admin/api/runs/' . $this->runId(), $this->admin));
        self::assertSame('in_progress', $run['status']);
        self::assertFalse($run['can_complete']);
        self::assertSame(self::PREFIX . 'rec', $run['sessions'][0]['id']);
        self::assertNull($run['quarantine']);
    }

    public function testRunStateFollowsTheEntityRules(): void
    {
        // No completion was received, so "completed" is refused and nothing moves.
        $refused = $this->call('/admin/api/runs/' . $this->runId() . '/status', $this->admin, 'POST', ['status' => 'completed'], 'tok');
        self::assertSame(409, $refused->getStatusCode());
        self::assertSame('in_progress', $this->runStatus());

        $ok = $this->call('/admin/api/runs/' . $this->runId() . '/status', $this->admin, 'POST', ['status' => 'failed'], 'tok');
        self::assertSame(200, $ok->getStatusCode());
        self::assertSame('failed', $this->runStatus());
        self::assertStringContainsString('Points did not change', $this->json($ok)['message']);

        // Completing by hand gives a run without an award the quest's points, and the answer says so.
        $this->db->executeStatement('UPDATE quest_enrollments SET completion_received_at = now() WHERE id = :id', ['id' => $this->runId()]);
        $done = $this->json($this->call('/admin/api/runs/' . $this->runId() . '/status', $this->admin, 'POST', ['status' => 'completed'], 'tok'));
        self::assertSame('success', $done['level']);
        self::assertStringContainsString("awarded the quest's points (1)", $done['message']);
    }

    public function testMalformedIdsAnswer404NotA500(): void
    {
        // Matches the route's 36-character pattern, but is no UUID: the controller must say 404.
        $bad = str_repeat('a', 36);
        self::assertSame(404, $this->call('/admin/api/runs/' . $bad, $this->admin)->getStatusCode());
        self::assertSame(404, $this->call('/admin/api/handsets/' . $bad, $this->admin)->getStatusCode());
        self::assertSame(404, $this->call('/admin/api/recordings/no-such-recording', $this->admin)->getStatusCode());
    }

    /** The classic forms (RunQuarantineController) now call RunControl too; same routes, same redirects. */
    public function testClassicFormsStillQuarantineReleaseAndChangeState(): void
    {
        $base = '/admin/runs/enrollments/' . $this->runId();
        $q = $this->form($base . '/quarantine', ['reason' => 'classic form']);
        self::assertSame(302, $q->getStatusCode());
        self::assertStringEndsWith($base, (string) $q->headers->get('Location'));
        self::assertSame('classic form', $this->db->fetchOne('SELECT quarantine_reason FROM quest_enrollments WHERE id = :id', ['id' => $this->runId()]));

        self::assertSame(302, $this->form($base . '/release', [])->getStatusCode());
        self::assertNull($this->db->fetchOne('SELECT quarantine_reason FROM quest_enrollments WHERE id = :id', ['id' => $this->runId()]));

        $s = $this->form($base . '/status', ['status' => 'abandoned', 'return' => 'person']);
        self::assertStringContainsString('/admin/people/', (string) $s->headers->get('Location'));
        self::assertSame('abandoned', $this->runStatus());

        $rec = '/admin/runs/sessions/' . self::PREFIX . 'rec';
        self::assertStringEndsWith($rec, (string) $this->form($rec . '/quarantine', ['reason' => 'classic recording'])->headers->get('Location'));
        self::assertSame('classic recording', $this->db->fetchOne('SELECT quarantine_reason FROM lab_sessions WHERE id = :id', ['id' => self::PREFIX . 'rec']));

        // A stale form token is refused and changes nothing.
        self::assertSame(403, $this->form($base . '/quarantine', ['reason' => 'x'], 'wrong')->getStatusCode());
        self::assertNull($this->db->fetchOne('SELECT quarantine_reason FROM quest_enrollments WHERE id = :id', ['id' => $this->runId()]));
    }

    /** @param array<string, string> $post */
    private function form(string $uri, array $post, string $token = 'tok'): Response
    {
        $request = Request::create($uri, 'POST', $post + ['_token' => $token]);
        $session = static::getContainer()->get('session.factory')->createSession();
        $session->set('_security_admin', serialize(new UsernamePasswordToken($this->admin, 'admin', $this->admin->getRoles())));
        $session->set('_csrf/run-quarantine', 'tok');
        $session->save();
        $request->cookies->set($session->getName(), $session->getId());
        $response = static::$kernel->handle($request);
        static::$kernel->terminate($request, $response);
        $this->em->clear();

        return $response;
    }

    public function testRunQuarantineNeedsTheTokenAndAReasonAndTakesTheRecordingOut(): void
    {
        $url = '/admin/api/runs/' . $this->runId() . '/quarantine';
        self::assertSame(403, $this->call($url, $this->admin, 'POST', ['reason' => 'x'], 'wrong')->getStatusCode());
        self::assertSame(409, $this->call($url, $this->admin, 'POST', ['reason' => '   '], 'tok')->getStatusCode());
        self::assertSame(200, $this->call($url, $this->admin, 'POST', ['reason' => 'review account'], 'tok')->getStatusCode());

        $rec = $this->json($this->call('/admin/api/recordings/' . self::PREFIX . 'rec', $this->admin));
        self::assertTrue($rec['out_of_study']);
        self::assertNull($rec['quarantine']);
        self::assertSame('review account', $rec['enrollment']['quarantine']['reason']);

        self::assertSame(200, $this->call('/admin/api/runs/' . $this->runId() . '/release', $this->admin, 'POST', [], 'tok')->getStatusCode());
        self::assertSame(409, $this->call('/admin/api/runs/' . $this->runId() . '/release', $this->admin, 'POST', [], 'tok')->getStatusCode());
    }

    public function testRecordingQuarantineAndRelease(): void
    {
        $base = '/admin/api/recordings/' . self::PREFIX . 'rec';
        self::assertSame(200, $this->call($base . '/quarantine', $this->admin, 'POST', ['reason' => 'broken upload'], 'tok')->getStatusCode());
        self::assertSame('broken upload', $this->db->fetchOne('SELECT quarantine_reason FROM lab_sessions WHERE id = :id', ['id' => self::PREFIX . 'rec']));
        self::assertSame(409, $this->call($base . '/quarantine', $this->admin, 'POST', ['reason' => 'again'], 'tok')->getStatusCode());
        self::assertSame(200, $this->call($base . '/release', $this->admin, 'POST', [], 'tok')->getStatusCode());
        self::assertNull($this->db->fetchOne('SELECT quarantine_reason FROM lab_sessions WHERE id = :id', ['id' => self::PREFIX . 'rec']));

        $list = $this->json($this->call('/admin/api/recordings', $this->admin));
        self::assertContains(self::PREFIX . 'rec', array_column($list['rows'], 'id'));
    }

    public function testHandsetReadAndLabel(): void
    {
        $handset = $this->json($this->call('/admin/api/handsets/' . $this->handsetId, $this->admin));
        self::assertSame('iPhone17,1', $handset['machine']);

        $url = '/admin/api/handsets/' . $this->handsetId . '/label';
        self::assertSame(200, $this->call($url, $this->admin, 'POST', ['label' => 'Lab iPhone 3'], 'tok')->getStatusCode());
        self::assertSame('Lab iPhone 3', $this->db->fetchOne('SELECT label FROM handsets WHERE id = :id', ['id' => $this->handsetId]));
        self::assertSame(409, $this->call($url, $this->admin, 'POST', ['label' => str_repeat('x', 256)], 'tok')->getStatusCode());
        self::assertSame(200, $this->call($url, $this->admin, 'POST', ['label' => ''], 'tok')->getStatusCode());
        self::assertNull($this->db->fetchOne('SELECT label FROM handsets WHERE id = :id', ['id' => $this->handsetId]));
    }

    public function testClassicPagesStillRenderThroughTheSharedReadModel(): void
    {
        self::assertSame(200, $this->call('/admin/runs/enrollments/' . $this->runId(), $this->admin)->getStatusCode());
        self::assertSame(200, $this->call('/admin/runs/sessions/' . self::PREFIX . 'rec', $this->admin)->getStatusCode());
        self::assertSame(200, $this->call('/admin/runs/handsets/' . $this->handsetId, $this->admin)->getStatusCode());
    }

    private function runId(): string
    {
        return $this->run->getId()->toRfc4122();
    }

    private function runStatus(): string
    {
        return (string) $this->db->fetchOne('SELECT status FROM quest_enrollments WHERE id = :id', ['id' => $this->runId()]);
    }

    /** @return array<string, mixed> */
    private function json(Response $r): array
    {
        return json_decode((string) $r->getContent(), true);
    }

    /** @param array<string, mixed> $body */
    private function call(string $uri, ?User $as, string $method = 'GET', array $body = [], ?string $token = null): Response
    {
        $request = Request::create($uri, $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], $method === 'GET' ? null : json_encode($body));
        if ($as !== null) {
            $session = static::getContainer()->get('session.factory')->createSession();
            $session->set('_security_admin', serialize(new UsernamePasswordToken($as, 'admin', $as->getRoles())));
            $session->set('_csrf/console', 'tok');
            $session->save();
            $request->cookies->set($session->getName(), $session->getId());
        }
        if ($token !== null) {
            $request->headers->set('X-Console-Csrf', $token);
        }
        $response = static::$kernel->handle($request);
        static::$kernel->terminate($request, $response);
        $this->em->clear();

        return $response;
    }

    private function scrub(): void
    {
        $this->db->executeStatement('DELETE FROM lab_sessions WHERE id LIKE :p', ['p' => self::PREFIX . '%']);
        $this->db->executeStatement('DELETE FROM quest_enrollments WHERE quest_id IN (SELECT id FROM quests WHERE name = :n)', ['n' => self::QUEST]);
        $this->db->executeStatement('DELETE FROM quests WHERE name = :n', ['n' => self::QUEST]);
        $this->db->executeStatement('DELETE FROM handsets WHERE installation_id LIKE :p', ['p' => self::PREFIX . '%']);
        $this->db->executeStatement('DELETE FROM users WHERE email LIKE :e', ['e' => self::PREFIX . '%']);
    }
}
