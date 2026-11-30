<?php

namespace App\Controller;

use App\Dto\Device\DevicePublicResponseDto;
use App\Entity\Quest;
use App\Quest\QuestArmingService;
use App\Repository\DeviceRepository;
use App\Repository\QuestEnrollmentRepository;
use App\Repository\QuestRepository;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

/**
 * "What is this box, and what can I do here?" — the one canonical answer (IP-128).
 *
 * Consumed by two callers that must never disagree: the public `/d/<slug>` page
 * on the portal (over loopback) and the app after a scanned label. One endpoint
 * means a quest cannot look available on the page and 409 on tap.
 *
 * UNAUTHENTICATED, and deliberately narrow because of it. Guests are read-only
 * by decision: they see what the node is and what its quests ARE, never
 * per-participant state. The `security.yaml` entry is anchored
 * (`^/api/device/[^/]+$`) so any future `/api/device/{slug}/…` write route stays
 * behind `IS_AUTHENTICATED_FULLY` by default rather than inheriting this hole.
 */
class DeviceController extends AbstractController
{
    public function __construct(
        private readonly DeviceRepository $devices,
        private readonly QuestRepository $quests,
        private readonly QuestArmingService $arming,
        private readonly QuestEnrollmentRepository $enrollments,
    ) {
    }

    #[Route('/api/device/{slug}', name: 'api_device_detail', methods: ['GET'])]
    #[OA\Get(
        path: '/api/device/{slug}',
        summary: 'Public description of one fleet node and the quests it offers (IP-128)',
        description: 'Unauthenticated, read by the /d/<slug> page and by the app after a label scan. Availability is computed without a user, so it never reflects one participant. Quests outside their window, not armed here, or at an inactive node are left out. Cached for 30 s.',
        tags: ['Lab']
    )]
    #[OA\Parameter(name: 'slug', in: 'path', required: true, description: 'Node slug from the label', schema: new OA\Schema(type: 'string', pattern: '^[a-z0-9-]{1,32}$'))]
    #[OA\Response(
        response: 200,
        description: 'The node, its quests, the fleet size and a floored participant count',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'device', type: 'object', properties: [
                    new OA\Property(property: 'slug', type: 'string'),
                    new OA\Property(property: 'label', type: 'string', nullable: true),
                    new OA\Property(property: 'location', type: 'string', nullable: true),
                    new OA\Property(property: 'site_ref', type: 'string', nullable: true),
                    new OA\Property(property: 'public_blurb', type: 'string', nullable: true),
                    new OA\Property(property: 'is_active', type: 'boolean'),
                    new OA\Property(property: 'commissioned_at', type: 'string', format: 'date-time', nullable: true),
                ]),
                new OA\Property(property: 'quests', type: 'array', items: new OA\Items(properties: [
                    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'name', type: 'string'),
                    new OA\Property(property: 'description', type: 'string', nullable: true),
                    new OA\Property(property: 'points', type: 'number'),
                    new OA\Property(property: 'estimated_duration', type: 'integer', nullable: true, description: 'Minutes'),
                    new OA\Property(property: 'required_capabilities', type: 'array', items: new OA\Items(type: 'string')),
                    new OA\Property(property: 'recurrence', ref: '#/components/schemas/Recurrence'),
                    new OA\Property(property: 'availability', ref: '#/components/schemas/Availability'),
                ], type: 'object')),
                new OA\Property(property: 'fleet', type: 'object', properties: [
                    new OA\Property(property: 'active_devices', type: 'integer'),
                ]),
                new OA\Property(property: 'community', type: 'object', properties: [
                    new OA\Property(property: 'participants_here', type: 'integer', nullable: true, description: 'Distinct participants who completed a quest here. null below the floor: suppressed, not rounded.'),
                    new OA\Property(property: 'floor', type: 'integer', example: 5),
                ]),
            ]
        )
    )]
    #[OA\Response(response: 404, description: 'Unknown device or malformed slug', content: new OA\JsonContent(ref: '#/components/schemas/SimpleError'))]
    public function detail(string $slug): JsonResponse
    {
        // Validate the shape before touching the database: a scan of a damaged or
        // forged code should cost a regex, not a query.
        if (1 !== preg_match('/^[a-z0-9-]{1,32}$/', $slug)) {
            return $this->json(['error' => 'Unknown device'], Response::HTTP_NOT_FOUND);
        }

        $device = $this->devices->findBySlug($slug);
        if (null === $device) {
            return $this->json(['error' => 'Unknown device'], Response::HTTP_NOT_FOUND);
        }

        $quests = [];
        foreach ($this->quests->findAll() as $quest) {
            if (!$quest instanceof Quest) {
                continue;
            }

            // No user: this is the public view, so availability reflects the
            // world (window, arming, node state), never a participant's history.
            $availability = $this->arming->assess(
                quest: $quest,
                user: null,
                device: $device,
                requiresCapture: QuestArmingService::producesMeasurement($quest),
            );

            if (QuestAvailabilityFilter::isHidden($availability->reason)) {
                continue;
            }

            $quests[] = [
                'id' => (string) $quest->getId(),
                'name' => $quest->getName(),
                'description' => $quest->getDescription(),
                'points' => $quest->getPoints(),
                'estimated_duration' => $quest->getEstimatedDuration(),
                'required_capabilities' => $quest->getRequiredCapabilities(),
                'recurrence' => $quest->getRecurrence(),
                'availability' => $availability->jsonSerialize(),
            ];
        }

        $dto = new DevicePublicResponseDto(
            $device,
            $quests,
            $this->devices->countActive(),
            $this->enrollments->countDistinctParticipantsAtDevice($device),
        );

        $response = $this->json($dto->toArray());
        // Short, uniform cache: the page behind this is the load-shedding layer,
        // and forty simultaneous scans in one lecture must collapse to one read.
        $response->headers->set('Cache-Control', 'public, max-age=30');

        return $response;
    }
}

/**
 * Which unavailable quests are hidden from the public list rather than shown
 * greyed out.
 *
 * A quest outside its window or not offered here is noise to a stranger; one on
 * cooldown or blocked by an idle node is *interesting* — it tells them to come
 * back, which is the behaviour the fleet wants.
 */
final class QuestAvailabilityFilter
{
    public static function isHidden(?string $reason): bool
    {
        return \in_array($reason, ['window_closed', 'not_armed', 'device_inactive'], true);
    }
}
