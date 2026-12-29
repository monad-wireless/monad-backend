<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Enum\UserStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * `POST /api/auth/login` refuses password guessing (2026-12-29): 5 failures per account and client
 * IP, 100 per client IP. The counts are in memory in the test env (rate_limiter.yaml, when@test),
 * so every test starts at zero.
 */
final class ApiLoginThrottlingTest extends KernelTestCase
{
    private const EMAIL = 'login-throttle-test@example.test';
    private const PASSWORD = 'the-right-password';
    private const IP = '10.1.1.1';
    private const PER_ACCOUNT = 5;
    private const PER_ADDRESS = 100;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->purge();
        $user = (new User())->setEmail(self::EMAIL)->setStatus(UserStatus::ACTIVE);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
        $this->em->persist($user);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
        $this->em->close();
    }

    public function testTheSixthTryIsRefusedEvenWithTheRightPassword(): void
    {
        for ($i = 1; $i <= self::PER_ACCOUNT; ++$i) {
            $response = $this->login(self::EMAIL, 'wrong');
            self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode(), "attempt $i");
            self::assertSame('AUTH_001', self::body($response)['code']);
        }

        // The account name is not case sensitive to the limiter, so a changed case buys no tries.
        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $this->login(strtoupper(self::EMAIL), 'wrong')->getStatusCode());

        $response = $this->login(self::EMAIL, self::PASSWORD);
        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
        self::assertSame('AUTH_015', self::body($response)['code']);
        self::assertStringContainsString('15 minutes', self::body($response)['message']);
        self::assertSame('900', $response->headers->get('Retry-After'));

        self::assertSame(Response::HTTP_OK, $this->login(self::EMAIL, self::PASSWORD, '10.1.1.2')->getStatusCode(), 'another address');
    }

    public function testARoomBehindOneAddressIsNotLockedOutByCorrectSignInsOrAFewMistakes(): void
    {
        for ($i = 0; $i < self::PER_ACCOUNT * 6; ++$i) {
            self::assertSame(Response::HTTP_UNAUTHORIZED, $this->login("nobody-$i@example.test", 'wrong')->getStatusCode());
        }
        for ($i = 0; $i < self::PER_ACCOUNT * 2; ++$i) {
            self::assertSame(Response::HTTP_OK, $this->login(self::EMAIL, self::PASSWORD)->getStatusCode(), "sign-in $i");
        }
    }

    public function testOneAddressCannotTryAccountAfterAccount(): void
    {
        for ($i = 0; $i < self::PER_ADDRESS; ++$i) {
            self::assertSame(Response::HTTP_UNAUTHORIZED, $this->login("nobody-$i@example.test", 'wrong')->getStatusCode(), "attempt $i");
        }

        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $this->login('somebody-new@example.test', 'wrong')->getStatusCode());
    }

    private function login(string $email, string $password, string $ip = self::IP): Response
    {
        $request = Request::create('/api/auth/login', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'REMOTE_ADDR' => $ip,
        ], json_encode(['email' => $email, 'password' => $password], JSON_THROW_ON_ERROR));

        $response = static::$kernel->handle($request);
        static::$kernel->terminate($request, $response);

        return $response;
    }

    /** @return array<string, mixed> */
    private static function body(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function purge(): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM users WHERE email = ?', [self::EMAIL]);
    }
}
