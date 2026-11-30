<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Quest\Live\LiveEvent;
use App\Quest\Live\LiveRunException;
use App\Quest\Live\LiveRunService;
use App\Quest\Live\Signal\SightingStore;
use OpenApi\Attributes as OA;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/** The two ends of a live quest: the phone that plays it and the nodes that hear the phone. */
final class LiveQuestController extends AbstractController
{
    private const MAX_BODY = 256 * 1024;
    private const MAX_ROWS = 5_000;

    /**
     * One sync of a live step. Body: `{events: [{id, kind, data, wall_ms?, mono_ns?}], subject?, broadcasting?}`.
     * `subject` is the service UUID the phone advertises, which is how the nodes know it.
     */
    #[Route('/api/quest/live/{completion}', name: 'api_quest_live_sync', requirements: ['completion' => '[0-9a-fA-F-]{36}'], methods: ['POST'])]
    #[OA\Post(
        path: '/api/quest/live/{completion}',
        summary: 'One sync of a live quest step (monad-live/v1)',
        description: 'The phone posts the events since its last sync and receives the screen to draw. The server holds the state. A resent event id is handled once and acknowledged again. Body limit 256 KiB.',
        security: [['Bearer' => []]],
        tags: ['Quests']
    )]
    #[OA\Parameter(name: 'completion', in: 'path', required: true, description: 'The step completion id of the live step', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'events', type: 'array', maxItems: LiveRunService::MAX_EVENTS, items: new OA\Items(
                    required: ['id', 'kind'],
                    properties: [
                        new OA\Property(property: 'id', type: 'string', pattern: '^[A-Za-z0-9-]{1,64}$', description: 'Client event id, the idempotency key'),
                        new OA\Property(property: 'kind', type: 'string', pattern: '^[a-z_]{1,48}$', example: 'scan'),
                        new OA\Property(property: 'data', type: 'object', description: 'Engine-specific payload'),
                        new OA\Property(property: 'wall_ms', type: 'integer', description: 'Unix milliseconds on the phone'),
                        new OA\Property(property: 'mono_ns', type: 'integer', description: 'Monotonic clock of the phone'),
                    ],
                    type: 'object'
                )),
                new OA\Property(property: 'subject', type: 'string', format: 'uuid', description: 'The BLE service UUID the phone advertises, which is how the fleet nodes recognise it'),
                new OA\Property(property: 'broadcasting', type: 'boolean', description: 'Whether the phone is advertising now'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'The screen to draw',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'protocol', type: 'string', example: 'monad-live/v1'),
                new OA\Property(property: 'run_id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'engine', type: 'string', example: 'radio_hunt'),
                new OA\Property(property: 'phase', type: 'string'),
                new OA\Property(property: 'view', type: 'object', properties: [
                    new OA\Property(property: 'title', type: 'string'),
                    new OA\Property(property: 'widgets', type: 'array', description: 'Each widget has a type: text, meter, stats, scan, number, choice, hold, button or progress', items: new OA\Items(
                        properties: [new OA\Property(property: 'type', type: 'string', enum: ['text', 'meter', 'stats', 'scan', 'number', 'choice', 'hold', 'button', 'progress'])],
                        type: 'object'
                    )),
                ]),
                new OA\Property(property: 'poll_ms', type: 'integer', description: 'When to sync next if nothing happens'),
                new OA\Property(property: 'done', type: 'boolean'),
                new OA\Property(property: 'result', type: 'object', nullable: true, description: 'The engine result, present when done'),
                new OA\Property(property: 'acked', type: 'array', items: new OA\Items(type: 'string'), description: 'Event ids handled by this sync'),
                new OA\Property(property: 'server_time_ms', type: 'integer'),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Malformed body, event or subject, or more than 100 events', content: new OA\JsonContent(ref: '#/components/schemas/SimpleError'))]
    #[OA\Response(response: 401, description: 'Missing or invalid token')]
    #[OA\Response(response: 404, description: 'No such step for this user, or the step is not a live step', content: new OA\JsonContent(ref: '#/components/schemas/SimpleError'))]
    #[OA\Response(response: 409, description: 'The run is no longer in progress', content: new OA\JsonContent(ref: '#/components/schemas/SimpleError'))]
    #[OA\Response(response: 422, description: 'The server has no engine for this step', content: new OA\JsonContent(ref: '#/components/schemas/SimpleError'))]
    public function sync(string $completion, Request $request, LiveRunService $live): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentication required'], 401);
        }
        $body = self::body($request);
        if ($body === null || !Uuid::isValid($completion)) {
            return $this->json(['error' => 'Invalid request'], 400);
        }
        $events = [];
        foreach (array_values((array) ($body['events'] ?? [])) as $raw) {
            $event = self::event($raw);
            if ($event === null) {
                return $this->json(['error' => 'Invalid event'], 400);
            }
            $events[] = $event;
        }
        if (count($events) > LiveRunService::MAX_EVENTS) {
            return $this->json(['error' => 'Too many events'], 400);
        }
        $subject = $body['subject'] ?? null;
        if ($subject !== null && (!is_string($subject) || !Uuid::isValid($subject))) {
            return $this->json(['error' => 'Invalid subject'], 400);
        }
        $broadcasting = $body['broadcasting'] ?? null;

        try {
            return $this->json($live->sync(
                $user,
                Uuid::fromString($completion),
                $events,
                $subject === null ? null : strtolower($subject),
                is_bool($broadcasting) ? $broadcasting : null,
            ));
        } catch (LiveRunException $e) {
            return $this->json(['error' => $e->getMessage()], $e->status);
        }
    }

    /**
     * What one node heard. Body: `{node, rows: [[subject, unix_ms, dBm], …]}`.
     *
     * Its own bearer token and no user: a node has no account. An empty token on the server turns
     * the endpoint off rather than open.
     */
    #[Route('/api/lab/live/sightings', name: 'api_lab_live_sightings', methods: ['POST'])]
    #[OA\Post(
        path: '/api/lab/live/sightings',
        summary: 'BLE sightings from one fleet node, for live quests',
        description: 'Posted by the ble-live reader on a node. Only a service UUID that an active live run named as its own is stored. An empty MONAD_LIVE_INGEST_TOKEN on the server turns the route off (503), never open. Body limit 256 KiB.',
        security: [['LiveIngestToken' => []]],
        tags: ['Lab']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['node', 'rows'],
            properties: [
                new OA\Property(property: 'node', type: 'string', pattern: '^[a-z0-9-]{1,32}$', example: 'monad03'),
                new OA\Property(
                    property: 'rows',
                    type: 'array',
                    maxItems: self::MAX_ROWS,
                    description: 'Each row is [service UUID, unix milliseconds, RSSI in dBm from -127 to 20]',
                    items: new OA\Items(type: 'array', minItems: 3, maxItems: 3, items: new OA\Items(oneOf: [
                        new OA\Schema(type: 'string', format: 'uuid'),
                        new OA\Schema(type: 'integer'),
                    ])),
                    example: [['6f2c0a5e-1b7d-4e43-9f1a-2d4c8b9e0a11', 1764500000000, -71]]
                ),
            ]
        )
    )]
    #[OA\Response(response: 200, description: 'Rows kept', content: new OA\JsonContent(properties: [new OA\Property(property: 'kept', type: 'integer')]))]
    #[OA\Response(response: 400, description: 'Malformed body or row', content: new OA\JsonContent(ref: '#/components/schemas/SimpleError'))]
    #[OA\Response(response: 403, description: 'Wrong or missing X-Monad-Live-Token', content: new OA\JsonContent(ref: '#/components/schemas/SimpleError'))]
    #[OA\Response(response: 503, description: 'Live ingest is off on this server', content: new OA\JsonContent(ref: '#/components/schemas/SimpleError'))]
    public function sightings(
        Request $request,
        SightingStore $sightings,
        ClockInterface $clock,
        #[Autowire('%env(MONAD_LIVE_INGEST_TOKEN)%')]
        string $token,
    ): JsonResponse {
        if ($token === '') {
            return $this->json(['error' => 'Live ingest is off'], 503);
        }
        $given = (string) $request->headers->get('X-Monad-Live-Token', '');
        if (!hash_equals($token, $given)) {
            return $this->json(['error' => 'Forbidden'], 403);
        }
        $body = self::body($request);
        $node = $body['node'] ?? null;
        $raw = $body['rows'] ?? null;
        if (!is_string($node) || preg_match('/^[a-z0-9-]{1,32}$/', $node) !== 1 || !is_array($raw) || count($raw) > self::MAX_ROWS) {
            return $this->json(['error' => 'Invalid request'], 400);
        }
        $rows = [];
        foreach ($raw as $row) {
            if (!is_array($row) || count($row) !== 3 || !is_string($row[0]) || !Uuid::isValid($row[0])
                || !is_int($row[1]) || !is_int($row[2]) || $row[2] < -127 || $row[2] > 20) {
                return $this->json(['error' => 'Invalid row'], 400);
            }
            $rows[] = [strtolower($row[0]), $row[1] / 1000, $row[2]];
        }

        return $this->json(['kept' => $sightings->record($node, $rows, (float) $clock->now()->format('U.u'))]);
    }

    /** @return array<string, mixed>|null */
    private static function body(Request $request): ?array
    {
        $content = $request->getContent();
        if (strlen($content) > self::MAX_BODY) {
            return null;
        }
        $data = json_decode($content, true, 16);

        return is_array($data) ? $data : null;
    }

    private static function event(mixed $raw): ?LiveEvent
    {
        if (!is_array($raw)) {
            return null;
        }
        $id = $raw['id'] ?? null;
        $kind = $raw['kind'] ?? null;
        $data = $raw['data'] ?? [];
        if (!is_string($id) || preg_match('/^[A-Za-z0-9-]{1,64}$/', $id) !== 1
            || !is_string($kind) || preg_match('/^[a-z_]{1,48}$/', $kind) !== 1 || !is_array($data)) {
            return null;
        }

        return new LiveEvent(
            $id,
            $kind,
            $data,
            is_int($raw['wall_ms'] ?? null) ? $raw['wall_ms'] : null,
            is_int($raw['mono_ns'] ?? null) ? $raw['mono_ns'] : null,
        );
    }
}
