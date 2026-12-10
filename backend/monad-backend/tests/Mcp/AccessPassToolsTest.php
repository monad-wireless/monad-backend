<?php

declare(strict_types=1);

namespace App\Tests\Mcp;

use App\Entity\AccessPass;
use App\Entity\Quest;
use App\Entity\User;
use App\Mcp\AccessPassTools;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The event-pass MCP tools (2026-12-09), against a real PostgreSQL.
 *
 * Three properties carry them: a time without an offset is Bratislava wall time (as on the CLI and
 * in the admin form), a refused change leaves the stored row alone, and a revocation can be lifted.
 */
final class AccessPassToolsTest extends KernelTestCase
{
    private const PREFIX = 'test-mcp-pass';
    private const QUEST_PREFIX = 'Pass tool test ';

    private EntityManagerInterface $em;
    private AccessPassTools $tools;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->tools = static::getContainer()->get(AccessPassTools::class);
        $this->scrub();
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
        $c->executeStatement('DELETE FROM access_passes WHERE code LIKE :c', ['c' => self::PREFIX . '%']);
        $c->executeStatement('DELETE FROM quests WHERE name LIKE :n', ['n' => self::QUEST_PREFIX . '%']);
        $c->executeStatement('DELETE FROM users WHERE email LIKE :e', ['e' => self::PREFIX . '-%']);
    }

    /** @return array<string, mixed> */
    private function create(): array
    {
        $result = $this->tools->passCreate(
            label: 'MCP Test Day',
            cohort: 'test-mcp',
            valid_from: '2026-12-11 07:00',
            valid_to: '2026-12-11 18:00',
            max_accounts: 300,
            prefix: self::PREFIX,
        );
        self::assertArrayHasKey('created', $result, json_encode($result));

        return $result['created'];
    }

    private function stored(string $code): AccessPass
    {
        $this->em->clear();
        $pass = $this->em->getRepository(AccessPass::class)->findOneBy(['code' => $code]);
        self::assertInstanceOf(AccessPass::class, $pass);

        return $pass;
    }

    public function testCreateReadsATimeWithoutOffsetAsBratislavaWallTime(): void
    {
        $created = $this->create();

        self::assertStringStartsWith(self::PREFIX . '-', $created['code']);
        self::assertSame('https://monad.dubec.dev/p/' . $created['code'], $created['qr_url']);
        self::assertSame('2026-12-11T07:00:00+01:00', $created['valid_from']);
        self::assertSame(0, $created['guests']);
        $utc = new \DateTimeZone('UTC');
        self::assertSame('2026-12-11T06:00:00+00:00', $this->stored($created['code'])->getValidFrom()->setTimezone($utc)->format(\DATE_ATOM));
    }

    public function testAnInvalidCohortIsRefusedAndNothingIsSaved(): void
    {
        $result = $this->tools->passCreate('Bad', 'Not Lowercase', '2026-12-11 07:00', '2026-12-11 18:00', prefix: self::PREFIX);

        self::assertArrayHasKey('error', $result);
        self::assertNotEmpty($result['violations']);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM access_passes WHERE code LIKE :c', ['c' => self::PREFIX . '%']));
    }

    public function testTheListCarriesTheNewPass(): void
    {
        $created = $this->create();

        $codes = array_column($this->tools->passList()['passes'], 'code');

        self::assertContains($created['code'], $codes);
    }

    public function testUpdateFindsThePassByItsQrUrlAndMovesTheWindow(): void
    {
        $created = $this->create();

        $result = $this->tools->passUpdate($created['qr_url'], valid_to: '2026-12-11 20:00', max_accounts: 0);

        self::assertArrayNotHasKey('error', $result, json_encode($result));
        self::assertSame(['valid_to', 'max_accounts'], $result['changed']);
        $pass = $this->stored($created['code']);
        self::assertSame('2026-12-11T19:00:00+00:00', $pass->getValidTo()->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
        self::assertNull($pass->getMaxAccounts(), '0 removes the cap');
    }

    public function testAWindowThatEndsBeforeItStartsIsRefusedAndTheRowIsUnchanged(): void
    {
        $created = $this->create();

        $result = $this->tools->passUpdate($created['code'], valid_to: '2026-12-10 18:00', label: 'Changed');

        self::assertArrayHasKey('error', $result);
        $pass = $this->stored($created['code']);
        self::assertSame('MCP Test Day', $pass->getLabel());
        self::assertSame('2026-12-11T17:00:00+00:00', $pass->getValidTo()->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
    }

    public function testRevokeAndLiftARevocation(): void
    {
        $created = $this->create();

        $revoked = $this->tools->passUpdate($created['code'], revoke: true);
        self::assertSame('revoked', $revoked['updated']['state']);
        self::assertNotNull($this->stored($created['code'])->getRevokedAt());

        $lifted = $this->tools->passUpdate($created['code'], revoke: false);
        self::assertNotSame('revoked', $lifted['updated']['state']);
        self::assertNull($this->stored($created['code'])->getRevokedAt());
    }

    private function quest(string $name, string $audience = 'public'): void
    {
        $author = (new User())->setEmail(self::PREFIX . '-' . bin2hex(random_bytes(4)) . '@example.test')->setPassword('x');
        $quest = (new Quest())->setName($name)->setDescription('A quest this test owns.')
            ->setAvailableFrom(new \DateTime('-1 day'))->setPoints(1.0)->setCreatedBy($author)->setAudience($audience);
        $this->em->persist($author);
        $this->em->persist($quest);
        $this->em->flush();
    }

    public function testQuestsAreSetByNameAndClearedWithAnEmptyList(): void
    {
        $created = $this->create();
        $names = [self::QUEST_PREFIX . 'a', self::QUEST_PREFIX . 'b'];
        $this->quest($names[0]);
        $this->quest($names[1]);

        $set = $this->tools->passUpdate($created['code'], quests: $names);
        self::assertArrayNotHasKey('error', $set, json_encode($set));
        self::assertSame($names, $set['updated']['quests']);

        $cleared = $this->tools->passUpdate($created['code'], quests: []);
        self::assertSame([], $cleared['updated']['quests']);
        self::assertTrue($this->stored($created['code'])->getQuests()->isEmpty());
    }

    public function testAnOperatorQuestIsRefused(): void
    {
        $created = $this->create();
        $this->quest(self::QUEST_PREFIX . 'operator', 'operator');

        $result = $this->tools->passUpdate($created['code'], quests: [self::QUEST_PREFIX . 'operator']);

        self::assertStringContainsString('operator-only', $result['error'] ?? '');
    }

    public function testAnUnknownQuestNameIsRefusedAndChangesNothing(): void
    {
        $created = $this->create();

        $result = $this->tools->passUpdate($created['code'], quests: ['No such quest anywhere'], label: 'Changed');

        self::assertArrayHasKey('error', $result);
        self::assertSame('MCP Test Day', $this->stored($created['code'])->getLabel());
    }

    public function testAnUnknownCodeIsAnError(): void
    {
        self::assertArrayHasKey('error', $this->tools->passUpdate('no-such-pass-code', label: 'x'));
    }
}
