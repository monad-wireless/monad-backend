<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Enum\NotificationType;
use App\Enum\UserStatus;
use App\Notification\AdminAlerts;
use App\Repository\NotificationRepository;
use App\Tests\Notification\NotificationDbTestCase;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Approvals in the app (2026-12-13) over the real kernel, the JWT firewall and PostgreSQL, plus
 * the alert that `POST /api/auth/register` raises for a pending account.
 */
final class AdminPeopleControllerTest extends NotificationDbTestCase
{
    private User $operator;
    private string $operatorJwt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operator = $this->makeUser('operator', admin: true);
        $this->operatorJwt = $this->jwt($this->operator);
    }

    private function jwt(User $user): string
    {
        return static::getContainer()->get(JWTTokenManagerInterface::class)->create($user);
    }

    /** @param array<string, mixed>|null $json */
    private function call(string $method, string $uri, ?array $json = null, ?string $jwt = null): Response
    {
        $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
        $bearer = $jwt ?? $this->operatorJwt;
        if ($bearer !== '') {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $bearer;
        }
        $request = Request::create($uri, $method, [], [], [], $server, $json === null ? null : json_encode($json, JSON_THROW_ON_ERROR));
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

    /** @return list<string> */
    private function pendingIds(): array
    {
        $r = $this->call('GET', '/api/admin/people/pending');
        self::assertSame(Response::HTTP_OK, $r->getStatusCode());

        return array_column(self::body($r)['items'], 'id');
    }

    public function testOnlyOperatorsReachTheList(): void
    {
        $participant = $this->makeUser('participant');
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->call('GET', '/api/admin/people/pending', jwt: '')->getStatusCode());
        self::assertSame(Response::HTTP_FORBIDDEN, $this->call('GET', '/api/admin/people/pending', jwt: $this->jwt($participant))->getStatusCode());
    }

    public function testListHoldsPendingAccountsOnly(): void
    {
        $pending = $this->makeUser('pending', UserStatus::PENDING);
        $active = $this->makeUser('active');

        $r = $this->call('GET', '/api/admin/people/pending');
        $items = self::body($r)['items'];
        $mine = array_values(array_filter($items, static fn (array $i) => $i['id'] === $pending->getId()->toRfc4122()));

        self::assertCount(1, $mine);
        self::assertSame($pending->getEmail(), $mine[0]['email']);
        self::assertSame('pending', $mine[0]['name']);
        self::assertNull($mine[0]['signup']);
        self::assertNotContains($active->getId()->toRfc4122(), array_column($items, 'id'));
    }

    public function testApproveThenSwitchOffThroughPersonAccess(): void
    {
        $pending = $this->makeUser('pending', UserStatus::PENDING);
        $uri = sprintf('/api/admin/people/%s/access', $pending->getId()->toRfc4122());

        $ok = $this->call('POST', $uri, ['status' => 'active']);
        self::assertSame(Response::HTTP_OK, $ok->getStatusCode());
        self::assertSame(['success', 'active'], [self::body($ok)['level'], self::body($ok)['status']]);
        self::assertNotContains($pending->getId()->toRfc4122(), $this->pendingIds());

        $again = $this->call('POST', $uri, ['status' => 'active']);
        self::assertSame(Response::HTTP_CONFLICT, $again->getStatusCode(), 'already active');

        $off = $this->call('POST', $uri, ['status' => 'inactive']);
        self::assertSame(Response::HTTP_OK, $off->getStatusCode());
        self::assertSame('inactive', self::body($off)['status']);
    }

    public function testRefusesOtherStatusesUnknownIdsAndYourself(): void
    {
        $pending = $this->makeUser('pending', UserStatus::PENDING);
        $uri = sprintf('/api/admin/people/%s/access', $pending->getId()->toRfc4122());

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->call('POST', $uri, ['status' => 'pending'])->getStatusCode());
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->call('POST', $uri, ['status' => 'banned'])->getStatusCode());
        self::assertSame(Response::HTTP_NOT_FOUND, $this->call('POST', '/api/admin/people/00000000-0000-4000-8000-000000000000/access', ['status' => 'active'])->getStatusCode());

        $self = $this->call('POST', sprintf('/api/admin/people/%s/access', $this->operator->getId()->toRfc4122()), ['status' => 'inactive']);
        self::assertSame(Response::HTTP_CONFLICT, $self->getStatusCode());
        self::assertSame('danger', self::body($self)['level']);
    }

    public function testPendingRegistrationRaisesOneAdminAlert(): void
    {
        $email = sprintf('%sregister-%s@example.test', self::EMAIL_PREFIX, bin2hex(random_bytes(4)));
        $r = $this->call('POST', '/api/auth/register', ['email' => $email, 'password' => 'long-enough-1'], jwt: '');

        self::assertSame(Response::HTTP_ACCEPTED, $r->getStatusCode());
        self::assertSame('pending', self::body($r)['status']);

        $alerts = static::getContainer()->get(NotificationRepository::class)->findBy(['type' => NotificationType::ADMIN_ALERT]);
        self::assertCount(1, $alerts);
        self::assertSame(AdminAlerts::PENDING_TITLE, $alerts[0]->getTitle());
        self::assertNotNull($alerts[0]->getSentAt());
    }
}
