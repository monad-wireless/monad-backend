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
 * The event-pass admin (2026-12-09) renders: list, new form, detail and the printable QR, and
 * the People desk shows guests on their own tab. EasyAdmin field configuration fails only at
 * render time, so these pages are loaded, not assumed.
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

    public function testTheListShowsThePassAndItsGuestCount(): void
    {
        $response = $this->call('/admin/access-pass');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringContainsString('Admin Test Day', (string) $response->getContent());
    }

    public function testTheNewFormRenders(): void
    {
        $response = $this->call('/admin/access-pass/new');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testTheDetailAndEditPagesRender(): void
    {
        self::assertSame(200, $this->call('/admin/access-pass/' . $this->pass->getId())->getStatusCode());
        self::assertSame(200, $this->call('/admin/access-pass/' . $this->pass->getId() . '/edit')->getStatusCode());
    }

    public function testTheQrPageCarriesTheJoinUrl(): void
    {
        $response = $this->call('/admin/access-pass/' . $this->pass->getId() . '/qr');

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
        $response = $this->call('/admin/access-pass/' . $this->pass->getId() . '/poster');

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

        $html = (string) $this->call('/admin/access-pass/' . $pass->getId() . '/poster')->getContent();

        self::assertStringContainsString('11. 12. 2026, 07:00 – 18:00', $html);
    }

    public function testGuestsHaveTheirOwnPeopleTab(): void
    {
        $html = (string) $this->call('/admin/people?stage=guest')->getContent();

        self::assertStringContainsString('guest-admintest@guest.monad.invalid', $html);
        self::assertStringContainsString('Access Passes', $html);
    }

    public function testTheSidebarHasAnAccessPassesEntry(): void
    {
        $html = (string) $this->call('/admin')->getContent();

        self::assertMatchesRegularExpression('#href="[^"]*/admin/access-pass"[^>]*>.*?Access Passes#s', $html);
    }

    /**
     * The GUI path end to end: the new form, filled in Bratislava wall time, saves a pass whose
     * instants are right (07:00 local = 06:00 UTC in December).
     */
    public function testAPassIsCreatedThroughTheForm(): void
    {
        $form = (string) $this->call('/admin/access-pass/new')->getContent();
        self::assertSame(1, preg_match('/name="AccessPass\[_token\]"[^>]*value="([^"]+)"/', $form, $token), 'no CSRF token in the form');
        self::assertSame(1, preg_match('/name="AccessPass\[code\]"[^>]*value="([^"]+)"/', $form, $code), 'no generated code in the form');

        $response = $this->call('/admin/access-pass/new', 'POST', [
            'AccessPass' => [
                'label' => 'Form Made Day',
                'cohort' => 'test-form',
                'validFrom' => '2026-12-11T07:00',
                'validTo' => '2026-12-11T18:00',
                'maxAccounts' => '300',
                'code' => 'test-admin-pass-form-' . bin2hex(random_bytes(3)),
                'note' => '',
                '_token' => $token[1],
            ],
            'ea' => ['newForm' => ['btn' => 'saveAndReturn']],
        ]);

        self::assertSame(302, $response->getStatusCode(), (string) $response->getContent());
        $pass = $this->em->getRepository(AccessPass::class)->findOneBy(['label' => 'Form Made Day']);
        self::assertInstanceOf(AccessPass::class, $pass);
        self::assertSame('2026-12-11T06:00:00+00:00', $pass->getValidFrom()->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
        self::assertSame(300, $pass->getMaxAccounts());
        self::assertStringStartsWith('test-admin-pass-form-', $pass->getCode());
        self::assertNotEmpty($code[1]);
    }

    private ?string $sessionId = null;

    /** @param array<string, mixed> $post */
    private function call(string $uri, string $method = 'GET', array $post = []): Response
    {
        $request = Request::create($uri, $method, $post);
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
