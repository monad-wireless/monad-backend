<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Quest;
use App\Entity\QuestEnrollment;
use App\Entity\QuestStep;
use App\Entity\User;
use App\Enum\QuestEnrollmentStatus;
use App\Enum\QuestStepType;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * IP-187: the start of a pooled quest draws a route this account has completed the fewest
 * times. Over the real kernel, the JWT firewall and PostgreSQL.
 *
 * The pools here leave one least-walked route, so the stored route is determined and the
 * test needs no seed. Rows carry the `Start route test ` / `startroute-test-` prefixes and
 * are removed by them (the test database is shared).
 */
final class QuestStartRouteTest extends KernelTestCase
{
    private const EMAIL_PREFIX = 'startroute-test-';
    private const QUEST_PREFIX = 'Start route test ';

    private EntityManagerInterface $em;
    private User $walker;
    private string $jwt;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->scrub();
        $this->walker = (new User())
            ->setEmail(self::EMAIL_PREFIX . bin2hex(random_bytes(4)) . '@example.test')
            ->setName('startroute')
            ->setPassword('x');
        $this->em->persist($this->walker);
        $this->em->flush();
        $this->jwt = $container->get(JWTTokenManagerInterface::class)->create($this->walker);
    }

    protected function tearDown(): void
    {
        $this->scrub();
        parent::tearDown();
        $this->em->close();
    }

    private function scrub(): void
    {
        $c = $this->em->getConnection();
        $c->executeStatement(
            'DELETE FROM quest_step_completions WHERE enrollment_id IN '
            . '(SELECT e.id FROM quest_enrollments e JOIN quests q ON q.id = e.quest_id WHERE q.name LIKE :n)',
            ['n' => self::QUEST_PREFIX . '%'],
        );
        $c->executeStatement('DELETE FROM quest_enrollments WHERE quest_id IN (SELECT id FROM quests WHERE name LIKE :n)', ['n' => self::QUEST_PREFIX . '%']);
        $c->executeStatement('DELETE FROM quest_revisions WHERE quest_id IN (SELECT id FROM quests WHERE name LIKE :n)', ['n' => self::QUEST_PREFIX . '%']);
        $c->executeStatement('DELETE FROM quest_steps WHERE quest_id IN (SELECT id FROM quests WHERE name LIKE :n)', ['n' => self::QUEST_PREFIX . '%']);
        $c->executeStatement('DELETE FROM quests WHERE name LIKE :n', ['n' => self::QUEST_PREFIX . '%']);
        $c->executeStatement('DELETE FROM users WHERE email LIKE :e', ['e' => self::EMAIL_PREFIX . '%']);
    }

    /** @param array<string, mixed>|null $policy */
    private function quest(string $suffix, ?array $policy): Quest
    {
        $quest = (new Quest())
            ->setName(self::QUEST_PREFIX . $suffix)
            ->setDescription('A quest this test owns.')
            ->setAvailableFrom(new \DateTime('-1 day'))
            ->setPoints(5.0)
            ->setCreatedBy($this->walker)
            ->setRoutePolicy($policy);
        $step = (new QuestStep())->setName('Start')->setType(QuestStepType::START)->setOrder(0)->setConfig([]);
        $quest->addStep($step);
        $this->em->persist($step);
        $this->em->persist($quest);

        return $quest;
    }

    /** @param list<string> $route */
    private function earlier(Quest $quest, QuestEnrollmentStatus $status, array $route): QuestEnrollment
    {
        $enrollment = (new QuestEnrollment())->setUser($this->walker)->setQuest($quest)->setRealisedSteps($route);
        $enrollment->setStatus($status);
        $this->em->persist($enrollment);

        return $enrollment;
    }

    /** @return list<string>|null the route stored on the newest run of the quest */
    private function startAndReadRoute(Quest $quest): ?array
    {
        $id = (string) $quest->getId();
        $request = Request::create('/api/quest/' . $id . '/start', 'POST', [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->jwt,
        ]);
        $response = static::$kernel->handle($request);
        static::$kernel->terminate($request, $response);
        $this->em->clear();
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $stored = $this->em->getConnection()->fetchOne(
            "SELECT realised_steps FROM quest_enrollments WHERE quest_id = :q AND status = 'in_progress'",
            ['q' => $id],
        );

        return $stored === null || $stored === false ? null : json_decode((string) $stored, true);
    }

    public function testTheStartDrawsTheRouteTheAccountHasNotCompleted(): void
    {
        $quest = $this->quest('pool', ['mode' => 'pool', 'routes' => [['a', 'b'], ['c', 'd'], ['e', 'f']]]);
        $this->earlier($quest, QuestEnrollmentStatus::COMPLETED, ['a', 'b']);
        $this->earlier($quest, QuestEnrollmentStatus::COMPLETED, ['c', 'd']);
        $this->em->flush();

        self::assertSame(['e', 'f'], $this->startAndReadRoute($quest));
    }

    public function testQuarantinedAndUnfinishedRunsAreNotCounted(): void
    {
        $quest = $this->quest('pool', ['mode' => 'pool', 'routes' => [['a', 'b'], ['c', 'd']]]);
        // Route a-b has one counted run. Route c-d has three runs and none of them counts.
        $this->earlier($quest, QuestEnrollmentStatus::COMPLETED, ['a', 'b']);
        $this->earlier($quest, QuestEnrollmentStatus::COMPLETED, ['c', 'd'])->quarantine('a companion walked along');
        $this->earlier($quest, QuestEnrollmentStatus::ABANDONED, ['c', 'd']);
        $this->earlier($quest, QuestEnrollmentStatus::FAILED, ['c', 'd']);
        $this->em->flush();

        self::assertSame(['c', 'd'], $this->startAndReadRoute($quest));
    }

    public function testAQuestWithoutAPoolStoresNoRoute(): void
    {
        $quest = $this->quest('fixed', null);
        $this->em->flush();

        self::assertNull($this->startAndReadRoute($quest));
    }
}
