<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AccessPass;
use App\Entity\Quest;
use App\Entity\QuestStep;
use App\Entity\User;
use App\Enum\QuestStepType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Quests per event pass (2026-12-10), over the real kernel, the JWT firewall and PostgreSQL.
 *
 * A guest of a pass with a quest list sees and starts only those quests; a guest of a pass with
 * no list sees every public quest, as before. Rows carry the `test-scope-` / `Scope test ` prefixes
 * and are removed by them (the test database is shared).
 */
final class GuestQuestScopeTest extends KernelTestCase
{
    private const QUEST_PREFIX = 'Scope test ';

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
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
        $c->executeStatement('DELETE FROM quest_step_completions WHERE enrollment_id IN (SELECT e.id FROM quest_enrollments e JOIN quests q ON q.id = e.quest_id WHERE q.name LIKE :n)', ['n' => self::QUEST_PREFIX . '%']);
        $c->executeStatement('DELETE FROM quest_enrollments WHERE quest_id IN (SELECT id FROM quests WHERE name LIKE :n)', ['n' => self::QUEST_PREFIX . '%']);
        $c->executeStatement("DELETE FROM users WHERE access_pass_id IN (SELECT id FROM access_passes WHERE code LIKE 'test-scope-%')");
        $c->executeStatement("DELETE FROM access_passes WHERE code LIKE 'test-scope-%'");
        $c->executeStatement('DELETE FROM quest_revisions WHERE quest_id IN (SELECT id FROM quests WHERE name LIKE :n)', ['n' => self::QUEST_PREFIX . '%']);
        $c->executeStatement('DELETE FROM quest_steps WHERE quest_id IN (SELECT id FROM quests WHERE name LIKE :n)', ['n' => self::QUEST_PREFIX . '%']);
        $c->executeStatement('DELETE FROM quests WHERE name LIKE :n', ['n' => self::QUEST_PREFIX . '%']);
        $c->executeStatement("DELETE FROM users WHERE email LIKE 'scope-test-%'");
    }

    private ?User $author = null;

    private function quest(string $suffix): Quest
    {
        if ($this->author === null) {
            $this->author = (new User())->setEmail('scope-test-' . bin2hex(random_bytes(4)) . '@example.test')->setPassword('x');
            $this->em->persist($this->author);
        }
        $quest = (new Quest())
            ->setName(self::QUEST_PREFIX . $suffix)
            ->setDescription('A quest this test owns.')
            ->setAvailableFrom(new \DateTime('-1 day'))
            ->setPoints(5.0)
            ->setCreatedBy($this->author);
        $step = (new QuestStep())->setName('Start')->setType(QuestStepType::START)->setOrder(0)->setConfig([]);
        $quest->addStep($step);
        $this->em->persist($step);
        $this->em->persist($quest);
        $this->em->flush();

        return $quest;
    }

    /** @param list<Quest> $quests */
    private function guestToken(array $quests): string
    {
        $pass = new AccessPass('test-scope-' . bin2hex(random_bytes(6)), 'Scope Day', 'test-dod',
            new \DateTimeImmutable('-1 hour'), new \DateTimeImmutable('+1 hour'));
        foreach ($quests as $quest) {
            $pass->addQuest($quest);
        }
        $this->em->persist($pass);
        $this->em->flush();

        $response = $this->call('POST', '/api/auth/guest', ['code' => $pass->getCode(), 'age_confirmed' => true, 'consent_version' => '2026-12-09']);
        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true)['token'];
    }

    /** @param array<string, mixed>|null $json */
    private function call(string $method, string $uri, ?array $json = null, ?string $jwt = null): Response
    {
        $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
        if ($jwt !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $jwt;
        }
        $request = Request::create($uri, $method, [], [], [], $server, $json === null ? null : json_encode($json));
        $response = static::$kernel->handle($request);
        static::$kernel->terminate($request, $response);
        $this->em->clear();

        return $response;
    }

    /** @return list<string> the test-owned quest names a token is offered */
    private function listed(string $jwt): array
    {
        $response = $this->call('GET', '/api/quests', null, $jwt);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $names = array_column(json_decode((string) $response->getContent(), true)['quests'], 'name');

        return array_values(array_filter($names, static fn (string $n) => str_starts_with($n, self::QUEST_PREFIX)));
    }

    public function testAScopedGuestSeesOnlyThePassQuests(): void
    {
        $hunt = $this->quest('hunt');
        $this->quest('other');

        self::assertSame([self::QUEST_PREFIX . 'hunt'], $this->listed($this->guestToken([$hunt])));
    }

    public function testAScopedGuestCannotStartAQuestOutsideThePass(): void
    {
        $hunt = $this->quest('hunt');
        $other = $this->quest('other');
        $jwt = $this->guestToken([$hunt]);

        $refused = $this->call('POST', '/api/quest/' . $other->getId() . '/start', null, $jwt);
        self::assertSame(Response::HTTP_NOT_FOUND, $refused->getStatusCode(), 'a quest outside the pass is not there for the guest');

        $allowed = $this->call('POST', '/api/quest/' . $hunt->getId() . '/start', null, $jwt);
        self::assertNotSame(Response::HTTP_NOT_FOUND, $allowed->getStatusCode(), (string) $allowed->getContent());
    }

    public function testAGuestOfAPassWithoutAListSeesEveryPublicQuest(): void
    {
        $this->quest('hunt');
        $this->quest('other');

        $listed = $this->listed($this->guestToken([]));
        sort($listed);

        self::assertSame([self::QUEST_PREFIX . 'hunt', self::QUEST_PREFIX . 'other'], $listed);
    }
}
