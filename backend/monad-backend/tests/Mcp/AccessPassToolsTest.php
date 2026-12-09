<?php

declare(strict_types=1);

namespace App\Tests\Mcp;

use App\Entity\AccessPass;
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
        $this->em->getConnection()->executeStatement('DELETE FROM access_passes WHERE code LIKE :c', ['c' => self::PREFIX . '%']);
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

    public function testAnUnknownCodeIsAnError(): void
    {
        self::assertArrayHasKey('error', $this->tools->passUpdate('no-such-pass-code', label: 'x'));
    }
}
