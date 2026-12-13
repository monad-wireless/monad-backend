<?php

declare(strict_types=1);

namespace App\Controller;

use App\Admin\PeopleDirectory;
use App\Admin\PersonAccess;
use App\Entity\BetaSignup;
use App\Entity\User;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Approvals in the app (2026-12-13): the operator's phone lists the accounts that wait for
 * approval and approves or switches them off.
 *
 * JWT, under `^/api/admin` (ROLE_SUPERADMIN in security.yaml, repeated here). No second rule:
 * the list is `PeopleDirectory`'s `pending` stage, the tab "Waiting for approval" on the console,
 * and the change goes through `PersonAccess`, the console's own rule. The two surfaces therefore
 * cannot disagree on who waits or on what a change may do.
 *
 * Only two target states: `active` (approve) and `inactive` (switch off). Holding an account back
 * to `pending` stays on the console, because the phone screen lists only pending accounts.
 */
#[Route('/api/admin/people')]
#[IsGranted('ROLE_SUPERADMIN')]
final class AdminPeopleController extends AbstractController
{
    private const APP_TARGETS = [UserStatus::ACTIVE, UserStatus::INACTIVE];

    public function __construct(
        private readonly PeopleDirectory $people,
        private readonly UserRepository $users,
    ) {
    }

    #[Route('/pending', name: 'api_admin_people_pending', methods: ['GET'])]
    #[OA\Get(
        path: '/api/admin/people/pending',
        summary: 'Accounts waiting for approval',
        description: 'The console tab "Waiting for approval", newest first. Requires ROLE_SUPERADMIN.',
        security: [['Bearer' => []]],
        tags: ['Admin - People']
    )]
    #[OA\Response(
        response: 200,
        description: 'Pending accounts',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'items', type: 'array', items: new OA\Items(properties: [
                    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'email', type: 'string', nullable: true),
                    new OA\Property(property: 'name', type: 'string', nullable: true),
                    new OA\Property(property: 'registered_at', type: 'string', format: 'date-time'),
                    new OA\Property(property: 'signup', type: 'object', nullable: true, properties: [
                        new OA\Property(property: 'platform', type: 'string'),
                        new OA\Property(property: 'status', type: 'string'),
                        new OA\Property(property: 'source', type: 'string', nullable: true),
                        new OA\Property(property: 'signed_up_at', type: 'string', format: 'date-time'),
                    ]),
                ])),
            ]
        )
    )]
    public function pending(): JsonResponse
    {
        $items = [];
        foreach ($this->people->rows() as $row) {
            if ($row['stage'] !== 'pending' || !$row['user'] instanceof User) {
                continue;
            }
            $items[] = self::item($row['user'], $row['signup'], $row['since']);
        }

        return $this->json(['items' => $items]);
    }

    #[Route('/{id}/access', name: 'api_admin_people_access', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[OA\Post(
        path: '/api/admin/people/{id}/access',
        summary: 'Approve or switch off an account',
        description: 'Body {"status": "active"|"inactive"}. The console\'s PersonAccess rule: never on yourself, never on an anonymised account. 200 when it changed, 409 with the reason otherwise, 404 for an unknown id, 400 for another status.',
        security: [['Bearer' => []]],
        tags: ['Admin - People']
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(required: ['status'], properties: [
        new OA\Property(property: 'status', type: 'string', enum: ['active', 'inactive']),
    ]))]
    #[OA\Response(response: 200, description: '{level: "success", message, status}')]
    #[OA\Response(response: 409, description: '{level: "warning"|"danger", message, status}')]
    public function access(string $id, Request $request, PersonAccess $access): JsonResponse
    {
        $user = $this->users->find(Uuid::fromString($id));
        if (!$user instanceof User) {
            return $this->json(['level' => 'danger', 'message' => 'No account with that id.'], 404);
        }
        $body = json_decode($request->getContent(), true);
        $to = is_array($body) ? UserStatus::tryFrom((string) ($body['status'] ?? '')) : null;
        if (!in_array($to, self::APP_TARGETS, true)) {
            return $this->json(['level' => 'warning', 'message' => 'status must be active or inactive.'], 400);
        }
        $operator = $this->getUser();
        $result = $access->change($user, $to, $operator instanceof User ? $operator : null);

        return $this->json($result + ['status' => $user->getStatus()->value], $result['level'] === 'success' ? 200 : 409);
    }

    /** @return array<string, mixed> */
    private static function item(User $user, ?BetaSignup $signup, \DateTimeImmutable $since): array
    {
        return [
            'id' => (string) $user->getId()?->toRfc4122(),
            'email' => $user->getEmail(),
            'name' => $user->getName(),
            'registered_at' => $since->format(\DATE_ATOM),
            'signup' => $signup === null ? null : [
                'platform' => $signup->getPlatform()->value,
                'status' => $signup->getStatus()->value,
                'source' => $signup->getSource(),
                'signed_up_at' => $signup->getCreatedAt()->format(\DATE_ATOM),
            ],
        ];
    }
}
