<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\AccessPass;
use App\Entity\User;
use App\Enum\UserRole;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The event-pass print output (2026-12-09; under /admin/print since the console replaced the
 * classic admin on 2026-12-11), the guests' People tab, and the cut-over itself: the sign-in
 * page, `/admin` landing on the console, and old classic addresses redirecting to their page.
 */
final class AccessPassAdminTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private User $admin;
    private AccessPass $pass;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->cleanUp();
        $this->admin = (new User())->setEmail('pass-admin@example.test')->setPassword('test');
        $this->admin->grantRole(UserRole::SUPERADMIN);
        $now = new \DateTimeImmutable();
        $this->pass = new AccessPass('test-admin-pass-' . bin2hex(random_bytes(4)), 'Admin Test Day', 'test-dod', $now->modify('-1 hour'), $now->modify('+1 hour'), 50);
        $guest = (new User())->setEmail('guest-admintest@guest.monad.invalid')->setPassword('x')->setAccessPass($this->pass);
        $this->em->persist($this->admin);
        $this->em->persist($this->pass);
        $this->em->persist($guest);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
        $this->em->close();
    }

    public function testTheQrPageCarriesTheJoinUrl(): void
    {
        $response = $this->call('/admin/print/passes/' . $this->pass->getCode() . '/qr');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $html = (string) $response->getContent();
        self::assertStringContainsString('https://monad.dubec.dev/p/' . $this->pass->getCode(), $html);
        self::assertStringContainsString('<svg', $html);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    /**
     * The A4 poster: one sheet, both marks, the event name, the code to type, the window in admin
     * wall time, and a QR whose quiet zone is 4 modules on every side whatever the payload length.
     */
    public function testThePosterIsOneA4SheetWithTheEventAndAQuietZone(): void
    {
        $response = $this->call('/admin/print/passes/' . $this->pass->getCode() . '/poster');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $html = (string) $response->getContent();
        self::assertStringContainsString('size: A4 portrait', $html);
        self::assertSame(1, substr_count($html, 'class="sheet"'));
        self::assertStringContainsString('Admin Test Day', $html);
        self::assertStringContainsString($this->pass->getCode(), $html);
        self::assertStringContainsString('aria-label="monad"', $html);
        self::assertStringContainsString('aria-label="STU FIIT"', $html);
        self::assertStringContainsString('aria-label="QR https://monad.dubec.dev/p/' . $this->pass->getCode() . '"', $html);
        self::assertSame(1, preg_match('/viewBox="-4 -4 (\d+) \1"/', $html, $box), 'the QR viewBox carries a 4-module margin');
        self::assertSame(0, ((int) $box[1] - 8 - 21) % 4, 'a QR side is 21 + 4k modules');
        self::assertStringContainsString('Zapoj sa do merania', $html);
        self::assertStringContainsString('Take part in the measurement', $html);
    }

    public function testThePosterWindowIsAdminWallTime(): void
    {
        $pass = new AccessPass('test-admin-pass-window-' . bin2hex(random_bytes(3)), 'Window Day', 'test-dod',
            new \DateTimeImmutable('2026-12-11T07:00:00+01:00'), new \DateTimeImmutable('2026-12-11T18:00:00+01:00'));
        $this->em->persist($pass);
        $this->em->flush();

        $html = (string) $this->call('/admin/print/passes/' . $pass->getCode() . '/poster')->getContent();

        self::assertStringContainsString('11. 12. 2026, 07:00 – 18:00', $html);
    }

    public function testAnUnknownPassIsFourOhFour(): void
    {
        self::assertSame(404, $this->call('/admin/print/passes/test-admin-pass-nope/poster')->getStatusCode());
    }

    public function testGuestsHaveTheirOwnPeopleTab(): void
    {
        $people = json_decode((string) $this->call('/admin/api/people')->getContent(), true);
        $emails = array_map(static fn (array $r) => $r['user']['email'] ?? null,
            array_filter($people['rows'], static fn (array $r) => $r['stage'] === 'guest'));

        self::assertContains('guest-admintest@guest.monad.invalid', $emails);
        self::assertArrayHasKey('guest', $people['stages']);
    }

    /** The console's own sign-in page: the four fields the firewall reads, and no EasyAdmin. */
    public function testTheSignInPageCarriesTheFirewallFields(): void
    {
        $response = $this->call('/admin/login', 'GET', [], false);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $html = (string) $response->getContent();
        foreach (['name="_username"', 'name="_password"', 'name="_csrf_token"', 'name="_target_path"'] as $field) {
            self::assertStringContainsString($field, $html);
        }
        self::assertStringNotContainsString('ea-', $html);
    }

    public function testAdminLandsOnTheConsoleAndAnonymousIsSentToSignIn(): void
    {
        $landing = $this->call('/admin');
        self::assertSame(302, $landing->getStatusCode());
        self::assertSame('/admin/console/', $landing->headers->get('Location'));

        $anonymous = $this->call('/admin/runs', 'GET', [], false);
        self::assertSame(302, $anonymous->getStatusCode());
        self::assertStringEndsWith('/admin/login', (string) $anonymous->headers->get('Location'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function legacyAddresses(): iterable
    {
        $id = '0193f3a2-1111-7222-8333-944445555666';
        yield 'run' => ["/admin/runs/enrollments/$id", "/admin/console/runs/$id"];
        yield 'recording' => ['/admin/runs/sessions/abc-123', '/admin/console/recordings/abc-123'];
        yield 'handset' => ["/admin/runs/handsets/$id", "/admin/console/handsets/$id"];
        yield 'person' => ["/admin/people/$id", "/admin/console/people/$id"];
        yield 'onboarding' => ['/admin/people/onboarding', '/admin/console/people?stage=awaiting'];
        yield 'notification' => ["/admin/people/notifications/$id", "/admin/console/notifications/$id"];
        yield 'passes' => ['/admin/access-pass', '/admin/console/passes'];
        yield 'quests' => ['/admin/lab/quests', '/admin/console/quests'];
        yield 'placements' => ['/admin/lab/placements', '/admin/console/lab?tab=placements'];
        yield 'settings' => ['/admin/settings', '/admin/console/settings'];
        yield 'unknown' => ['/admin/no-such-page', '/admin/console/'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('legacyAddresses')]
    public function testAClassicAddressRedirectsToItsConsolePage(string $old, string $new): void
    {
        $response = $this->call($old);

        self::assertSame(302, $response->getStatusCode(), $old);
        self::assertSame($new, $response->headers->get('Location'), $old);
    }

    private ?string $sessionId = null;

    /** @param array<string, mixed> $post */
    private function call(string $uri, string $method = 'GET', array $post = [], bool $signedIn = true): Response
    {
        $request = Request::create($uri, $method, $post);
        if ($signedIn) {
            $factory = static::getContainer()->get('session.factory');
            $session = $factory->createSession();
            if ($this->sessionId !== null) {
                $session->setId($this->sessionId);
                $session->start();
            } else {
                $session->set('_security_admin', serialize(new UsernamePasswordToken($this->admin, 'admin', $this->admin->getRoles())));
                $session->save();
                $this->sessionId = $session->getId();
            }
            $request->cookies->set($session->getName(), $this->sessionId);
        }
        $response = static::$kernel->handle($request);
        static::$kernel->terminate($request, $response);
        $this->em->clear();

        return $response;
    }

    private function cleanUp(): void
    {
        $c = $this->em->getConnection();
        $c->executeStatement("DELETE FROM users WHERE email IN ('pass-admin@example.test', 'guest-admintest@guest.monad.invalid')");
        $c->executeStatement("DELETE FROM access_passes WHERE code LIKE 'test-admin-pass-%'");
    }
}
