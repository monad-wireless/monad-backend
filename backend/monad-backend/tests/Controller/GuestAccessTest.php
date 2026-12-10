<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AccessPass;
use App\Entity\User;
use App\Repository\AccessPassRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guest login by event QR (2026-12-09), over the real kernel, the JWT firewall and PostgreSQL.
 *
 * Every pass carries the `test-guest-` code prefix and is deleted by it, its guests first because
 * `users.access_pass_id` is RESTRICT. Nothing else is truncated (the test database is shared).
 */
final class GuestAccessTest extends KernelTestCase
{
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
        $connection = $this->em->getConnection();
        $connection->executeStatement("DELETE FROM users WHERE access_pass_id IN (SELECT id FROM access_passes WHERE code LIKE 'test-guest-%')");
        $connection->executeStatement("DELETE FROM access_passes WHERE code LIKE 'test-guest-%'");
    }

    private function pass(string $from = '-1 hour', string $to = '+1 hour', ?int $max = null): AccessPass
    {
        $pass = new AccessPass(
            'test-guest-' . bin2hex(random_bytes(6)),
            'Test Open Day',
            'test-dod',
            new \DateTimeImmutable($from),
            new \DateTimeImmutable($to),
            $max,
        );
        $this->em->persist($pass);
        $this->em->flush();

        return $pass;
    }

    /** @param array<string, mixed>|null $json */
    private function call(string $method, string $uri, ?array $json = null, ?string $jwt = null): Response
    {
        $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
        if ($jwt !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $jwt;
        }
        $body = $json === null ? null : json_encode($json, JSON_THROW_ON_ERROR);
        $request = Request::create($uri, $method, [], [], [], $server, $body);

        $response = static::$kernel->handle($request);
        static::$kernel->terminate($request, $response);
        $this->em->clear();

        return $response;
    }

    /** @return array<string, mixed> */
    private static function body(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** "<adjective> <character>" back into its two parts, by the known adjectives (some have spaces). */
    private static function splitName(string $name): array
    {
        foreach (\App\Access\GuestNameGenerator::ADJECTIVES as $adjective) {
            if (str_starts_with($name, $adjective . ' ')) {
                return [$adjective, substr($name, strlen($adjective) + 1)];
            }
        }

        return [$name, ''];
    }

    /** @return array<string, mixed> */
    private function join(string $code, bool $age = true, string $consent = '2026-12-09'): array
    {
        $response = $this->call('POST', '/api/auth/guest', ['code' => $code, 'age_confirmed' => $age, 'consent_version' => $consent]);

        return ['status' => $response->getStatusCode()] + self::body($response);
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────

    public function testPreviewShowsAnOpenPassWithoutAToken(): void
    {
        $pass = $this->pass();

        $response = $this->call('GET', '/api/auth/guest/' . $pass->getCode());

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $body = self::body($response);
        self::assertSame('Test Open Day', $body['label']);
        self::assertSame('open', $body['state']);
        self::assertArrayNotHasKey('code', $body);
    }

    public function testPreviewSaysWhenAPassHasNotStarted(): void
    {
        $pass = $this->pass('+1 day', '+2 days');

        self::assertSame('not_started', self::body($this->call('GET', '/api/auth/guest/' . $pass->getCode()))['state']);
    }

    public function testPreviewOfAnUnknownCodeIs404(): void
    {
        $response = $this->call('GET', '/api/auth/guest/test-guest-nosuchpass');

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame('AUTH_011', self::body($response)['code']);
    }

    // ── join ─────────────────────────────────────────────────────────────────────────────────

    public function testJoinMintsAnAnonymousGuestWithAWorkingToken(): void
    {
        $pass = $this->pass();

        $body = $this->join($pass->getCode());

        self::assertSame(Response::HTTP_CREATED, $body['status']);
        self::assertTrue($body['guest']);
        self::assertIsString($body['token']);
        self::assertStringEndsWith('@guest.monad.invalid', $body['email']);
        self::assertIsString($body['name'], 'a guest gets a generated display name');
        [$adjective, $character] = self::splitName($body['name']);
        self::assertContains($adjective, \App\Access\GuestNameGenerator::ADJECTIVES);
        self::assertContains($character, \App\Access\GuestNameGenerator::CHARACTERS);
        self::assertNotNull($body['access_ends_at']);

        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => $body['email']]);
        self::assertInstanceOf(User::class, $user);
        self::assertSame('test-dod', $user->getCohort());
        self::assertSame('2026-12-09', $user->getConsentVersion());
        self::assertNotNull($user->getConsentedAt());
        self::assertSame((string) $pass->getId(), (string) $user->getAccessPass()?->getId());

        $me = $this->call('GET', '/api/auth/me', null, $body['token']);
        self::assertSame(Response::HTTP_OK, $me->getStatusCode());
        self::assertTrue(self::body($me)['guest']);
        self::assertMatchesRegularExpression('/^p-[0-9a-f]{16}$/', self::body($me)['participant_code']);
    }

    public function testJoinAcceptsTheWholeScannedUrl(): void
    {
        $pass = $this->pass();

        $body = $this->join('https://monad.dubec.dev/p/' . $pass->getCode());

        self::assertSame(Response::HTTP_CREATED, $body['status']);
    }

    public function testJoinRequiresTheAgeConfirmation(): void
    {
        $pass = $this->pass();

        $body = $this->join($pass->getCode(), age: false);

        self::assertSame(Response::HTTP_BAD_REQUEST, $body['status']);
        self::assertSame('VALIDATION_115', $body['code']);
        self::assertSame(0, static::getContainer()->get(AccessPassRepository::class)->countAccounts($this->reload($pass)));
    }

    public function testJoinRequiresAConsentVersion(): void
    {
        $body = $this->join($this->pass()->getCode(), consent: '');

        self::assertSame(Response::HTTP_BAD_REQUEST, $body['status']);
        self::assertSame('VALIDATION_116', $body['code']);
    }

    public function testJoinRefusesAnEndedPass(): void
    {
        $body = $this->join($this->pass('-2 hours', '-1 hour')->getCode());

        self::assertSame(Response::HTTP_FORBIDDEN, $body['status']);
        self::assertSame('AUTH_012', $body['code']);
    }

    public function testJoinRefusesARevokedPass(): void
    {
        $pass = $this->pass();
        $pass->revoke();
        $this->em->flush();

        $body = $this->join($pass->getCode());

        self::assertSame(Response::HTTP_FORBIDDEN, $body['status']);
        self::assertSame('AUTH_012', $body['code']);
    }

    public function testJoinStopsAtTheCap(): void
    {
        $pass = $this->pass(max: 1);

        self::assertSame(Response::HTTP_CREATED, $this->join($pass->getCode())['status']);
        $second = $this->join($pass->getCode());

        self::assertSame(Response::HTTP_CONFLICT, $second['status']);
        self::assertSame('AUTH_013', $second['code']);
    }

    // ── after the event ──────────────────────────────────────────────────────────────────────

    public function testAGuestTokenIsRefusedOnceThePassIsRevoked(): void
    {
        $pass = $this->pass();
        $token = $this->join($pass->getCode())['token'];

        $reloaded = $this->reload($pass);
        $reloaded->revoke();
        $this->em->flush();

        $me = $this->call('GET', '/api/auth/me', null, $token);
        self::assertSame(Response::HTTP_FORBIDDEN, $me->getStatusCode());
        self::assertSame('AUTH_014', self::body($me)['code']);
    }

    public function testAGuestKeepsWorkingInTheGraceAfterThePassEnds(): void
    {
        $pass = $this->pass();
        $token = $this->join($pass->getCode())['token'];
        $reloaded = $this->reload($pass);
        $reloaded->setValidFrom(new \DateTimeImmutable('-10 hours'))->setValidTo(new \DateTimeImmutable('-1 hour'));
        $this->em->flush();

        // Minting has stopped ...
        self::assertSame(Response::HTTP_FORBIDDEN, $this->join($pass->getCode())['status']);
        // ... but the visitor's upload, seal and completion an hour later still land.
        self::assertSame(Response::HTTP_OK, $this->call('GET', '/api/auth/me', null, $token)->getStatusCode());
    }

    public function testAGuestIsRefusedAfterTheGrace(): void
    {
        $pass = $this->pass();
        $token = $this->join($pass->getCode())['token'];
        $reloaded = $this->reload($pass);
        $reloaded->setValidFrom(new \DateTimeImmutable('-20 hours'))->setValidTo(new \DateTimeImmutable('-7 hours'));
        $this->em->flush();

        $me = $this->call('GET', '/api/auth/me', null, $token);
        self::assertSame(Response::HTTP_FORBIDDEN, $me->getStatusCode());
        self::assertSame('AUTH_014', self::body($me)['code']);
    }

    public function testThePreviewSpeaksTheEventsZone(): void
    {
        $pass = $this->pass();

        $validTo = self::body($this->call('GET', '/api/auth/guest/' . $pass->getCode()))['valid_to'];

        $tz = (new \DateTimeImmutable($validTo))->getTimezone()->getName();
        self::assertContains($tz, ['+01:00', '+02:00'], 'Europe/Bratislava is UTC+1 in winter and UTC+2 in summer');
        self::assertSame($pass->getValidTo()->getTimestamp(), (new \DateTimeImmutable($validTo))->getTimestamp());
    }

    public function testAnOrdinaryAccountIsNotAGuest(): void
    {
        $user = (new User())->setEmail('test-guest-ordinary-' . bin2hex(random_bytes(4)) . '@example.test');
        self::assertFalse($user->isGuest());
    }

    private function reload(AccessPass $pass): AccessPass
    {
        $found = static::getContainer()->get(AccessPassRepository::class)->find($pass->getId());
        self::assertInstanceOf(AccessPass::class, $found);

        return $found;
    }
}
