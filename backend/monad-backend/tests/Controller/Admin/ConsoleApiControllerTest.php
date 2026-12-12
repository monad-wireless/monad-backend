<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\BetaSignup;
use App\Entity\User;
use App\Enum\BetaAvailability;
use App\Enum\BetaPlatform;
use App\Enum\BetaSignupStatus;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The console's JSON API (2026-12-11): the session firewall answers JSON 401, the role gate
 * holds, Today's signup count equals the People tab's, and writes need the session CSRF token.
 * Against a real Postgres, as the rest of the admin suite.
 */
final class ConsoleApiControllerTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private User $admin;
    /** @var list<string> */
    private array $emails = ['console-admin@example.test', 'console-person@example.test', 'console-held@example.test'];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->cleanUp();
        $this->admin = (new User())->setEmail('console-admin@example.test')->setName('Operator')->setPassword('test');
        $this->admin->grantRole(UserRole::SUPERADMIN);
        $this->em->persist($this->admin);
        $this->em->persist(new BetaSignup('console-person@example.test', BetaPlatform::ANDROID, BetaAvailability::YES, 'test'));
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
        $this->em->close();
    }

    public function testAnonymousGetsJson401NotARedirect(): void
    {
        $response = $this->call('/admin/api/today', null);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('unauthenticated', json_decode((string) $response->getContent(), true)['error']);
        // Pages keep their redirect to the sign-in.
        self::assertSame(302, $this->call('/admin/console/people', null)->getStatusCode());
    }

    public function testParticipantIsRefused(): void
    {
        $this->admin->setAssignedRoles([]);
        $this->em->flush();
        self::assertSame(403, $this->call('/admin/api/today', $this->admin)->getStatusCode());
    }

    public function testTodaySignupCountEqualsThePeopleTab(): void
    {
        $today = $this->json($this->call('/admin/api/today', $this->admin));
        $people = $this->json($this->call('/admin/api/people', $this->admin));
        $signups = array_values(array_filter($today['attention'], static fn (array $a) => $a['key'] === 'signups'));
        self::assertCount(1, $signups);
        self::assertSame($people['counts']['awaiting'], $signups[0]['count']);
        // The item opens the console tab it counts (a console path since the cut-over).
        self::assertSame('/people?stage=awaiting', $signups[0]['href']);
        self::assertContains('console-person@example.test', array_map(
            static fn (array $r) => $r['signup']['email'] ?? null,
            array_filter($people['rows'], static fn (array $r) => $r['stage'] === 'awaiting'),
        ));
    }

    public function testAccessChangeNeedsTheSessionToken(): void
    {
        $held = (new User())->setEmail('console-held@example.test')->setPassword('x')->setStatus(UserStatus::PENDING);
        $this->em->persist($held);
        $this->em->flush();
        $url = '/admin/api/people/' . $held->getId() . '/access';

        self::assertSame(403, $this->call($url, $this->admin, 'POST', ['status' => 'active'], 'wrong')->getStatusCode());
        self::assertSame(UserStatus::PENDING, $this->em->find(User::class, $held->getId())->getStatus());

        $ok = $this->call($url, $this->admin, 'POST', ['status' => 'active'], 'tok');
        self::assertSame(200, $ok->getStatusCode());
        self::assertSame('success', $this->json($ok)['level']);
        self::assertSame(UserStatus::ACTIVE, $this->em->find(User::class, $held->getId())->getStatus());

        // A refused change answers 409 and changes nothing.
        self::assertSame(409, $this->call($url, $this->admin, 'POST', ['status' => 'banned'], 'tok')->getStatusCode());
    }

    public function testCreateAccountAnswersThePasswordOnceAndNoStore(): void
    {
        $signup = $this->em->getRepository(BetaSignup::class)->findByEmail('console-person@example.test');
        $response = $this->call('/admin/api/people/signups/' . $signup->getId() . '/account', $this->admin, 'POST', [], 'tok');
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertMatchesRegularExpression('/^[a-z2-9]{4}-[a-z2-9]{4}-[a-z2-9]{4}$/', $this->json($response)['password']);
    }

    /** Ported from the classic desk's test (2026-11-23): what the created account looks like. */
    public function testCreateAccountMakesAnActiveBetaAccountAndRegistersTheSignup(): void
    {
        $signup = $this->em->getRepository(BetaSignup::class)->findByEmail('console-person@example.test');
        $password = $this->json($this->call('/admin/api/people/signups/' . $signup->getId() . '/account', $this->admin, 'POST', [], 'tok'))['password'];

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => 'console-person@example.test']);
        self::assertInstanceOf(User::class, $user);
        self::assertSame(UserStatus::ACTIVE, $user->getStatus());
        self::assertSame('beta', $user->getCohort());
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, $password));
        self::assertStringNotContainsString($password, (string) $user->getPassword());
        $signup = $this->em->find(BetaSignup::class, $signup->getId());
        self::assertSame(BetaSignupStatus::REGISTERED, $signup->getStatus());
        self::assertSame((string) $user->getId(), (string) $signup->getUser()?->getId());
    }

    public function testASecondClickCreatesNoSecondAccount(): void
    {
        $signup = $this->em->getRepository(BetaSignup::class)->findByEmail('console-person@example.test');
        $url = '/admin/api/people/signups/' . $signup->getId() . '/account';
        self::assertSame(200, $this->call($url, $this->admin, 'POST', [], 'tok')->getStatusCode());
        self::assertSame(409, $this->call($url, $this->admin, 'POST', [], 'tok')->getStatusCode());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM users WHERE LOWER(email) = 'console-person@example.test'"));
    }

    public function testAPendingAppRegistrationIsReusedAndActivated(): void
    {
        $pending = (new User())->setEmail('console-person@example.test')->setPassword('x')->setStatus(UserStatus::PENDING);
        $this->em->persist($pending);
        $this->em->flush();
        $signup = $this->em->getRepository(BetaSignup::class)->findByEmail('console-person@example.test');

        self::assertSame(200, $this->call('/admin/api/people/signups/' . $signup->getId() . '/account', $this->admin, 'POST', [], 'tok')->getStatusCode());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM users WHERE LOWER(email) = 'console-person@example.test'"));
        self::assertSame(UserStatus::ACTIVE, $this->em->find(User::class, $pending->getId())->getStatus());
    }

    public function testShellIsBehindTheLogin(): void
    {
        self::assertSame(302, $this->call('/admin/console/people', null)->getStatusCode());
        $shell = $this->call('/admin/console/people', $this->admin);
        // 200 with a built bundle, 503 with a sentence without one (CI builds no bundle here).
        self::assertContains($shell->getStatusCode(), [200, 503]);
        self::assertStringContainsString('id="console"', (string) $shell->getContent());
    }

    public function testEventAndSearchAnswer(): void
    {
        self::assertArrayHasKey('passes', $this->json($this->call('/admin/api/event', $this->admin)));
        $hits = $this->json($this->call('/admin/api/search?q=console-person', $this->admin))['results'];
        self::assertSame('signup', $hits[0]['kind'] ?? null);
    }

    /** @return array<string, mixed> */
    private function json(Response $r): array
    {
        return json_decode((string) $r->getContent(), true);
    }

    /** @param array<string, mixed> $body */
    private function call(string $uri, ?User $as, string $method = 'GET', array $body = [], ?string $token = null): Response
    {
        $request = Request::create($uri, $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], $method === 'GET' ? null : json_encode($body));
        if ($as !== null) {
            $session = static::getContainer()->get('session.factory')->createSession();
            $session->set('_security_admin', serialize(new UsernamePasswordToken($as, 'admin', $as->getRoles())));
            $session->set('_csrf/console', 'tok');
            $session->save();
            $request->cookies->set($session->getName(), $session->getId());
        }
        if ($token !== null) {
            $request->headers->set('X-Console-Csrf', $token);
        }
        $response = static::$kernel->handle($request);
        static::$kernel->terminate($request, $response);
        $this->em->clear();

        return $response;
    }

    private function cleanUp(): void
    {
        $c = $this->em->getConnection();
        $c->executeStatement("DELETE FROM beta_signups WHERE LOWER(email) IN ('console-person@example.test')");
        $c->executeStatement('DELETE FROM users WHERE LOWER(email) IN (:e)', ['e' => $this->emails], ['e' => \Doctrine\DBAL\ArrayParameterType::STRING]);
    }
}
