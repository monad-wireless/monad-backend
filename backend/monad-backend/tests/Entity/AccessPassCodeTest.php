<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Access\AccessPassCode;
use App\Entity\AccessPass;
use PHPUnit\Framework\TestCase;

final class AccessPassCodeTest extends TestCase
{
    public function testAGeneratedCodeParsesBackToItself(): void
    {
        $code = AccessPassCode::generate('FIIT Open Day');

        self::assertMatchesRegularExpression('/^fiit-open-day-[a-z2-9]{20}$/', $code);
        self::assertSame($code, AccessPassCode::parse($code));
        self::assertSame($code, AccessPassCode::parse(AccessPassCode::url($code)));
    }

    public function testParseNormalisesCaseWhitespaceAndTrailingSlash(): void
    {
        self::assertSame('event-abcdefgh', AccessPassCode::parse("  HTTPS://monad.dubec.dev/p/Event-ABCDEFGH/ \n"));
    }

    public function testParseRefusesWhatCannotBeACode(): void
    {
        self::assertNull(AccessPassCode::parse(''));
        self::assertNull(AccessPassCode::parse('short'));
        self::assertNull(AccessPassCode::parse('https://monad.dubec.dev/'));
        self::assertNull(AccessPassCode::parse('MONAD-FP-01 with spaces'));
        self::assertNull(AccessPassCode::parse("drop'table"));
    }

    public function testAPassIsOpenOnlyInsideItsWindowAndUntilRevoked(): void
    {
        $from = new \DateTimeImmutable('2026-12-11T07:00:00+01:00');
        $pass = new AccessPass('event-abcdefgh', 'Open Day', 'dod-2026', $from, $from->modify('+11 hours'));

        self::assertSame('not_started', $pass->stateAt($from->modify('-1 second')));
        self::assertTrue($pass->isOpenAt($from));
        self::assertFalse($pass->isOpenAt($from->modify('+11 hours')));
        self::assertSame('ended', $pass->stateAt($from->modify('+11 hours')));

        $pass->revoke();
        self::assertFalse($pass->isOpenAt($from->modify('+1 hour')));
        self::assertSame('revoked', $pass->stateAt($from->modify('+1 hour')));
    }

    public function testInstantsAreStoredInTheDefaultZoneWithoutMovingThem(): void
    {
        $from = new \DateTimeImmutable('2026-12-11T07:00:00+01:00');
        $pass = new AccessPass('event-abcdefgh', 'Open Day', 'dod-2026', $from, $from->modify('+1 hour'));

        self::assertSame($from->getTimestamp(), $pass->getValidFrom()->getTimestamp());
        self::assertSame(date_default_timezone_get(), $pass->getValidFrom()->getTimezone()->getName());
    }
}
