<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\BetaSignup;
use App\Entity\User;
use App\Enum\BetaAvailability;
use App\Enum\BetaPlatform;
use App\Enum\UserRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The console API that replaced the classic EasyAdmin pages (2026-12-11): every route answers
 * through the services the classic pages called, so the rules they pinned still hold here —
 * quest revisions and the taken-name refusal, pass validation, signup transitions, the
 * never-after-send rule of notifications, no self-lockout on accounts, and the print routes.
 *
 * Rows use a prefix and are removed by it, never truncated.
 */
final class ConsoleAdminApiTest extends KernelTestCase
{
    private const PREFIX = 'console-admin-test-';

    private EntityManagerInterface $em;
    private Connection $db;
    private User $admin;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->db = static::getContainer()->get(Connection::class);
        $this->scrub();
        $this->admin = (new User())->setEmail(self::PREFIX . 'admin@example.test')->setName('Operator')->setPassword('x');
        $this->admin->grantRole(UserRole::SUPERADMIN);
        $this->em->persist($this->admin);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->scrub();
        parent::tearDown();
        $this->em->close();
    }

    public function testReadsAnswerForEveryRange(): void
    {
        foreach (['/admin/api/stats?range=24h', '/admin/api/stats?range=all', '/admin/api/stats?from=2026-12-01&to=2026-12-08',
            '/admin/api/devices/phones?range=7d', '/admin/api/devices/nodes', '/admin/api/passes', '/admin/api/notifications',
            '/admin/api/settings', '/admin/api/lab/fleet', '/admin/api/lab/arming', '/admin/api/lab/bundle', '/admin/api/lab/placements',
            '/admin/api/lab/ground-truth?range=30d', '/admin/api/quests', '/admin/api/quests/schemas',
            '/admin/api/runs?range=today', '/admin/api/recordings?range=90d', '/admin/api/today?range=30d'] as $url) {
            self::assertSame(200, $this->call($url)->getStatusCode(), $url);
        }
        // Three whole days: day buckets, every day present even when empty. Up to two days is hourly.
        $custom = $this->json($this->call('/admin/api/stats?from=2026-12-01&to=2026-12-04'));
        self::assertSame('custom', $custom['range']['key']);
        self::assertSame('day', $custom['timeline']['bucket']);
        self::assertGreaterThanOrEqual(3, count($custom['timeline']['series']));
        self::assertSame('hour', $this->json($this->call('/admin/api/stats?range=24h'))['timeline']['bucket']);
    }

    public function testQuestWriteRevisesInPlaceAndUpdateHides(): void
    {
        $steps = [['name' => 'Start', 'type' => 'start', 'config' => []], ['name' => 'Finish', 'type' => 'finish', 'config' => []]];
        $first = $this->json($this->call('/admin/api/quests', 'POST', ['name' => self::PREFIX . 'quest', 'description' => 'd', 'steps' => $steps, 'available_from' => '2031-01-01 00:00']));
        self::assertSame('success', $first['level'], json_encode($first));
        // The step schema refuses a config it does not accept, per step, and writes nothing.
        $refused = $this->call('/admin/api/quests', 'POST', ['name' => self::PREFIX . 'quest', 'description' => 'd', 'steps' => [...$steps, ['name' => 'Wait', 'type' => 'wait', 'config' => []]]]);
        self::assertSame(422, $refused->getStatusCode());
        self::assertNotEmpty($this->json($refused)['violations']);

        $steps[] = ['name' => 'Wait', 'type' => 'wait', 'config' => ['timeout_seconds' => 5]];
        $second = $this->json($this->call('/admin/api/quests', 'POST', ['name' => self::PREFIX . 'quest', 'description' => 'd', 'steps' => $steps]));
        self::assertSame('success', $second['level'], json_encode($second));
        self::assertGreaterThan($first['revision'] ?? 0, $second['revision'] ?? 0);

        $read = $this->json($this->call('/admin/api/quests/read?name=' . rawurlencode(self::PREFIX . 'quest')));
        self::assertCount(3, $read['steps']);

        // "New quest" over a taken name is refused and changes nothing; an import (no flag) replaces.
        $taken = $this->call('/admin/api/quests', 'POST', ['name' => self::PREFIX . 'quest', 'description' => 'd', 'steps' => [$steps[0], $steps[1]], 'create' => true]);
        self::assertSame(409, $taken->getStatusCode());
        self::assertCount(3, $this->json($this->call('/admin/api/quests/read?name=' . rawurlencode(self::PREFIX . 'quest')))['steps']);

        $bad = $this->call('/admin/api/quests', 'POST', ['name' => self::PREFIX . 'quest', 'description' => 'd', 'steps' => 'nope']);
        self::assertSame(422, $bad->getStatusCode());

        self::assertSame(200, $this->call('/admin/api/quests/update', 'POST', ['name' => self::PREFIX . 'quest', 'available_to' => 'now'])->getStatusCode());
    }

    public function testPassCreateValidatesAndUpdateRevokes(): void
    {
        $refused = $this->call('/admin/api/passes', 'POST', ['label' => 'x', 'cohort' => 'BAD COHORT', 'valid_from' => '2031-01-01 08:00', 'valid_to' => '2031-01-01 18:00']);
        self::assertSame(409, $refused->getStatusCode());

        $made = $this->json($this->call('/admin/api/passes', 'POST', ['label' => self::PREFIX . 'pass', 'cohort' => 'ctest', 'valid_from' => '2031-01-01 08:00', 'valid_to' => '2031-01-01 18:00', 'prefix' => 'ctest']));
        self::assertSame('success', $made['level'], json_encode($made));
        $code = $made['created']['code'];
        self::assertSame(200, $this->call('/admin/api/passes/' . $code, 'POST', ['revoke' => true])->getStatusCode());
        self::assertSame(200, $this->call('/admin/print/passes/' . $code . '/qr')->getStatusCode());
        self::assertSame(200, $this->call('/admin/print/passes/' . $code . '/poster')->getStatusCode());
    }

    public function testNotificationComposeValidatesScheduleAndCancel(): void
    {
        $invalid = $this->call('/admin/api/notifications', 'POST', ['type' => 'general', 'title' => '', 'body' => 'b', 'audience' => 'operators', 'send_mode' => 'now']);
        self::assertSame(422, $invalid->getStatusCode());

        $scheduled = $this->json($this->call('/admin/api/notifications', 'POST', [
            'type' => 'general', 'title' => self::PREFIX . 'title', 'body' => 'b', 'audience' => 'operators',
            'send_mode' => 'schedule', 'scheduled_for' => '2031-01-01T10:00',
        ]));
        self::assertSame('success', $scheduled['level'], json_encode($scheduled));
        self::assertSame(200, $this->call('/admin/api/notifications/' . $scheduled['id'])->getStatusCode());
        self::assertSame(200, $this->call('/admin/api/notifications/' . $scheduled['id'] . '/cancel', 'POST')->getStatusCode());
        self::assertSame(404, $this->call('/admin/api/notifications/' . $scheduled['id'] . '/cancel', 'POST')->getStatusCode());
    }

    public function testSignupTransitionsAndAccountEdits(): void
    {
        $signup = new BetaSignup(self::PREFIX . 'signup@example.test', BetaPlatform::IOS, BetaAvailability::YES, 'test');
        $this->em->persist($signup);
        $other = (new User())->setEmail(self::PREFIX . 'other@example.test')->setPassword('x');
        $this->em->persist($other);
        $this->em->flush();
        $sid = (string) $signup->getId();
        $oid = (string) $other->getId();

        self::assertSame(200, $this->call("/admin/api/signups/$sid/notes", 'POST', ['notes' => 'called back'])->getStatusCode());
        self::assertSame(200, $this->call("/admin/api/signups/$sid/decline", 'POST')->getStatusCode());
        self::assertSame(409, $this->call("/admin/api/signups/$sid/decline", 'POST')->getStatusCode());

        self::assertSame(200, $this->call("/admin/api/people/$oid/edit", 'POST', ['name' => 'Renamed', 'status' => 'inactive'])->getStatusCode());
        self::assertSame('inactive', $this->db->fetchOne('SELECT status FROM users WHERE id = :id', ['id' => $oid]));
        self::assertSame(409, $this->call("/admin/api/people/$oid/edit", 'POST', ['email' => 'not-an-email'])->getStatusCode());
        $me = (string) $this->admin->getId();
        self::assertSame(409, $this->call("/admin/api/people/$me/edit", 'POST', ['roles' => []])->getStatusCode());
        self::assertSame(409, $this->call("/admin/api/people/$me/anonymise", 'POST')->getStatusCode());
        self::assertSame(200, $this->call("/admin/api/people/$oid/anonymise", 'POST')->getStatusCode());
        self::assertSame(200, $this->call('/admin/print/signups.csv')->getStatusCode());
    }

    public function testNodeCreateAndEdit(): void
    {
        $made = $this->json($this->call('/admin/api/devices/nodes', 'POST', ['slug' => 'ctest-node', 'label' => 'Test node', 'active' => true]));
        self::assertSame('success', $made['level'], json_encode($made));
        self::assertSame(409, $this->call('/admin/api/devices/nodes', 'POST', ['slug' => 'ctest-node', 'label' => 'Again'])->getStatusCode());
        self::assertSame(409, $this->call('/admin/api/devices/nodes', 'POST', ['slug' => 'Bad Slug', 'label' => 'x'])->getStatusCode());
        self::assertSame(200, $this->call('/admin/api/devices/nodes/' . $made['node']['id'], 'POST', ['location' => 'library', 'active' => false])->getStatusCode());
    }

    public function testWritesNeedTheToken(): void
    {
        self::assertSame(403, $this->call('/admin/api/devices/nodes', 'POST', ['slug' => 'ctest-x', 'label' => 'x'], 'wrong')->getStatusCode());
    }

    /** @return array<string, mixed> */
    private function json(Response $r): array
    {
        return (array) json_decode((string) $r->getContent(), true);
    }

    /** @param array<string, mixed> $body */
    private function call(string $uri, string $method = 'GET', array $body = [], string $token = 'tok'): Response
    {
        $request = Request::create($uri, $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], $method === 'GET' ? null : json_encode($body));
        $session = static::getContainer()->get('session.factory')->createSession();
        $session->set('_security_admin', serialize(new UsernamePasswordToken($this->admin, 'admin', $this->admin->getRoles())));
        $session->set('_csrf/console', 'tok');
        $session->save();
        $request->cookies->set($session->getName(), $session->getId());
        $request->headers->set('X-Console-Csrf', $token);
        $response = static::$kernel->handle($request);
        static::$kernel->terminate($request, $response);
        $this->em->clear();

        return $response;
    }

    private function scrub(): void
    {
        $this->db->executeStatement("DELETE FROM notifications WHERE title LIKE :p", ['p' => self::PREFIX . '%']);
        $this->db->executeStatement("DELETE FROM quest_revisions WHERE quest_id IN (SELECT id FROM quests WHERE name LIKE :p)", ['p' => self::PREFIX . '%']);
        $this->db->executeStatement("DELETE FROM quest_steps WHERE quest_id IN (SELECT id FROM quests WHERE name LIKE :p)", ['p' => self::PREFIX . '%']);
        $this->db->executeStatement("DELETE FROM quests WHERE name LIKE :p", ['p' => self::PREFIX . '%']);
        $this->db->executeStatement("DELETE FROM access_passes WHERE label LIKE :p", ['p' => self::PREFIX . '%']);
        $this->db->executeStatement("DELETE FROM beta_signups WHERE email LIKE :p", ['p' => self::PREFIX . '%']);
        $this->db->executeStatement("DELETE FROM devices WHERE slug LIKE 'ctest-%'");
        $this->db->executeStatement("DELETE FROM users WHERE email LIKE :p OR (deleted_at IS NOT NULL AND email LIKE '%deleted%' AND created_at > now() - interval '1 hour')", ['p' => self::PREFIX . '%']);
    }
}
