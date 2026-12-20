<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Quest;
use App\Entity\QuestEnrollment;
use App\Entity\QuestStep;
use App\Entity\User;
use App\Enum\QuestEnrollmentStatus;
use App\Enum\QuestStepType;
use App\Repository\QuestEnrollmentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * IP-187: which runs of an account count toward the route draw, against PostgreSQL.
 *
 * A counted run is completed and not quarantined. Rows carry the `Draw test ` and
 * `draw-test-` prefixes and are removed by them (the test database is shared).
 */
final class CountedRoutesTest extends KernelTestCase
{
    private const QUEST_PREFIX = 'Draw test ';

    private EntityManagerInterface $em;
    private QuestEnrollmentRepository $enrollments;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->enrollments = static::getContainer()->get(QuestEnrollmentRepository::class);
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
        $this->em->close();
    }

    private function purge(): void
    {
        $c = $this->em->getConnection();
        $c->executeStatement('DELETE FROM quest_enrollments WHERE quest_id IN (SELECT id FROM quests WHERE name LIKE :n)', ['n' => self::QUEST_PREFIX . '%']);
        $c->executeStatement('DELETE FROM quest_revisions WHERE quest_id IN (SELECT id FROM quests WHERE name LIKE :n)', ['n' => self::QUEST_PREFIX . '%']);
        $c->executeStatement('DELETE FROM quest_steps WHERE quest_id IN (SELECT id FROM quests WHERE name LIKE :n)', ['n' => self::QUEST_PREFIX . '%']);
        $c->executeStatement('DELETE FROM quests WHERE name LIKE :n', ['n' => self::QUEST_PREFIX . '%']);
        $c->executeStatement("DELETE FROM users WHERE email LIKE 'draw-test-%'");
    }

    private function user(): User
    {
        $user = (new User())->setEmail('draw-test-' . bin2hex(random_bytes(4)) . '@example.test')->setPassword('x');
        $this->em->persist($user);

        return $user;
    }

    private function quest(string $suffix, User $author): Quest
    {
        $quest = (new Quest())
            ->setName(self::QUEST_PREFIX . $suffix)
            ->setDescription('A quest this test owns.')
            ->setAvailableFrom(new \DateTime('-1 day'))
            ->setPoints(5.0)
            ->setCreatedBy($author)
            ->setRoutePolicy(['mode' => 'pool', 'routes' => [['a', 'b'], ['c', 'd'], ['e', 'f']]]);
        $step = (new QuestStep())->setName('Start')->setType(QuestStepType::START)->setOrder(0)->setConfig([]);
        $quest->addStep($step);
        $this->em->persist($step);
        $this->em->persist($quest);

        return $quest;
    }

    /** @param list<string>|null $route */
    private function enrol(User $user, Quest $quest, QuestEnrollmentStatus $status, ?array $route): QuestEnrollment
    {
        $enrollment = (new QuestEnrollment())->setUser($user)->setQuest($quest)->setRealisedSteps($route);
        $enrollment->setStatus($status);
        $this->em->persist($enrollment);

        return $enrollment;
    }

    public function testQuarantinedAndUnfinishedRunsAreNotCounted(): void
    {
        $walker = $this->user();
        $other = $this->user();
        $quest = $this->quest('pool', $walker);
        $elsewhere = $this->quest('other pool', $walker);

        $this->enrol($walker, $quest, QuestEnrollmentStatus::COMPLETED, ['a', 'b']);
        $this->enrol($walker, $quest, QuestEnrollmentStatus::COMPLETED, ['a', 'b']);
        $this->enrol($walker, $quest, QuestEnrollmentStatus::COMPLETED, ['c', 'd'])->quarantine('a companion walked along');
        $this->enrol($walker, $quest, QuestEnrollmentStatus::IN_PROGRESS, ['e', 'f']);
        $this->enrol($walker, $quest, QuestEnrollmentStatus::ABANDONED, ['e', 'f']);
        $this->enrol($walker, $quest, QuestEnrollmentStatus::FAILED, ['e', 'f']);
        $this->enrol($walker, $quest, QuestEnrollmentStatus::COMPLETED, null);
        $this->enrol($other, $quest, QuestEnrollmentStatus::COMPLETED, ['c', 'd']);
        $this->enrol($walker, $elsewhere, QuestEnrollmentStatus::COMPLETED, ['e', 'f']);
        $this->em->flush();
        $this->em->clear();

        self::assertSame([['a', 'b'], ['a', 'b']], $this->enrollments->findCountedRoutes($walker, $quest));
        self::assertSame([['c', 'd']], $this->enrollments->findCountedRoutes($other, $quest));
    }

    public function testAReleasedRunCountsAgain(): void
    {
        $walker = $this->user();
        $quest = $this->quest('pool', $walker);
        $run = $this->enrol($walker, $quest, QuestEnrollmentStatus::COMPLETED, ['c', 'd']);
        $run->quarantine('checked later');
        $this->em->flush();

        self::assertSame([], $this->enrollments->findCountedRoutes($walker, $quest));

        $run->release();
        $this->em->flush();

        self::assertSame([['c', 'd']], $this->enrollments->findCountedRoutes($walker, $quest));
    }

    public function testTheNextDrawAvoidsTheCountedRoutes(): void
    {
        $walker = $this->user();
        $quest = $this->quest('pool', $walker);
        $this->enrol($walker, $quest, QuestEnrollmentStatus::COMPLETED, ['a', 'b']);
        $this->enrol($walker, $quest, QuestEnrollmentStatus::COMPLETED, ['c', 'd']);
        $this->em->flush();

        self::assertSame(['e', 'f'], $quest->drawRoute($this->enrollments->findCountedRoutes($walker, $quest)));
    }
}
