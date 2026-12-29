<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * The public admin login refuses after 5 failures per account and client IP (2026-12-29).
 *
 * The counts live in the cache pool, which outlives one test run, so every test takes a random
 * account name and a random client address.
 */
final class AdminLoginThrottlingTest extends KernelTestCase
{
    private const MAX_ATTEMPTS = 5;

    public function testTheSixthFailureIsRefusedByTheLimiter(): void
    {
        self::bootKernel();
        $email = self::email();
        $ip = self::ip();

        for ($i = 1; $i <= self::MAX_ATTEMPTS; ++$i) {
            self::assertNotInstanceOf(TooManyLoginAttemptsAuthenticationException::class, $this->attempt($email, $ip), "attempt $i");
        }

        self::assertInstanceOf(TooManyLoginAttemptsAuthenticationException::class, $this->attempt($email, $ip));
    }

    public function testAnotherClientAddressIsNotLockedOut(): void
    {
        self::bootKernel();
        $email = self::email();
        $ip = self::ip();
        for ($i = 0; $i <= self::MAX_ATTEMPTS; ++$i) {
            $this->attempt($email, $ip);
        }

        self::assertNotInstanceOf(TooManyLoginAttemptsAuthenticationException::class, $this->attempt($email, self::ip()));
    }

    /** One wrong sign-in; returns the error the login page would show. */
    private function attempt(string $email, string $ip): AuthenticationException
    {
        $request = Request::create('/admin/login', 'POST', [
            '_username' => $email,
            '_password' => 'wrong',
            '_csrf_token' => 'csrf-token',
        ], [], [], ['REMOTE_ADDR' => $ip, 'HTTP_ORIGIN' => 'http://localhost']);
        $session = static::getContainer()->get('session.factory')->createSession();
        $request->setSession($session);

        $response = static::$kernel->handle($request);
        static::$kernel->terminate($request, $response);

        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode(), (string) $response->getContent());
        $error = $request->getSession()->get(SecurityRequestAttributes::AUTHENTICATION_ERROR);
        self::assertInstanceOf(AuthenticationException::class, $error);

        return $error;
    }

    private static function email(): string
    {
        return 'throttle-' . bin2hex(random_bytes(6)) . '@example.test';
    }

    private static function ip(): string
    {
        return sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254));
    }
}
