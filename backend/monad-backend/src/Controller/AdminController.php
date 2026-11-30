<?php

namespace App\Controller;

use App\Dto\Quest\QuestCreateRequestDto;
use App\Dto\Quest\QuestCreateStepDto;
use App\Dto\Quest\QuestDetailResponseDto;
use App\Entity\Quest;
use App\Entity\QuestRevision;
use App\Entity\QuestStep;
use App\Entity\User;
use App\Enum\QuestStepType;
use App\Quest\QuestRevisionWriter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use OpenApi\Attributes as OA;

#[Route('/api/admin')]
class AdminController extends AbstractController
{
    #[Route('/quests', name: 'api_admin_quests_create', methods: ['POST'])]
    #[OA\Post(
        path: '/api/admin/quests',
        summary: 'Create a new quest',
        description: 'Creates a new quest with steps, published as revision 1. Requires ROLE_SUPERADMIN. '
            . 'Quest names are unique: to change an existing quest, replace it in place with the '
            . 'lab_quest_write MCP tool, which publishes a new revision.',
        security: [['Bearer' => []]],
        tags: ['Admin - Quests']
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['name', 'description', 'available_from', 'steps'],
            properties: [
                new OA\Property(
                    property: 'name',
                    type: 'string',
                    maxLength: 255,
                    example: 'Treasure hunt',
                    description: 'Quest name, unique across all quests'
                ),
                new OA\Property(
                    property: 'description',
                    type: 'string',
                    example: 'Find 10 marked spots in the library.',
                    description: 'Quest description'
                ),
                new OA\Property(
                    property: 'available_from',
                    type: 'string',
                    format: 'date-time',
                    example: '2026-01-01T00:00:00Z',
                    description: 'Quest becomes available from this instant'
                ),
                new OA\Property(
                    property: 'available_to',
                    type: 'string',
                    format: 'date-time',
                    nullable: true,
                    example: '2026-12-31T23:59:59Z',
                    description: 'Quest expires at this instant (optional)'
                ),
                new OA\Property(
                    property: 'points',
                    type: 'number',
                    format: 'float',
                    minimum: 0,
                    example: 120.0,
                    description: 'Points awarded for completing this quest. Defaults to 0 when omitted.'
                ),
                new OA\Property(
                    property: 'estimated_duration',
                    type: 'integer',
                    minimum: 1,
                    nullable: true,
                    example: 15,
                    description: 'Estimated duration in minutes'
                ),
                new OA\Property(
                    property: 'featured_image',
                    type: 'string',
                    maxLength: 512,
                    nullable: true,
                    description: 'Featured image URL (optional)'
                ),
                new OA\Property(
                    property: 'steps',
                    type: 'array',
                    minItems: 1,
                    items: new OA\Items(
                        required: ['name', 'type', 'order', 'config'],
                        properties: [
                            new OA\Property(property: 'name', type: 'string', maxLength: 255, example: 'Scan it, then hold still'),
                            new OA\Property(
                                property: 'type',
                                type: 'string',
                                enum: QuestCreateStepDto::VALID_STEP_TYPES
                            ),
                            new OA\Property(property: 'order', type: 'integer', minimum: 0, example: 0),
                            new OA\Property(
                                property: 'config',
                                type: 'object',
                                description: 'Step-specific configuration, validated against App\Quest\Schema'
                            )
                        ],
                        type: 'object'
                    ),
                    description: 'Quest steps'
                )
            ]
        )
    )]
    #[OA\Response(
        response: 201,
        description: 'Quest created successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'message', type: 'string', example: 'Quest created successfully'),
                new OA\Property(
                    property: 'quest',
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                        new OA\Property(property: 'name', type: 'string'),
                        new OA\Property(property: 'description', type: 'string'),
                        new OA\Property(property: 'points', type: 'number'),
                        new OA\Property(property: 'estimatedDuration', type: 'integer', nullable: true),
                        new OA\Property(property: 'featuredImage', type: 'string', nullable: true),
                        new OA\Property(property: 'createdAt', type: 'string'),
                        new OA\Property(property: 'steps', type: 'array', items: new OA\Items(type: 'object'))
                    ]
                )
            ]
        )
    )]
    #[OA\Response(
        response: 400,
        description: 'Invalid JSON or validation error',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'Validation failed'),
                new OA\Property(property: 'details', type: 'object', nullable: true)
            ]
        )
    )]
    #[OA\Response(
        response: 401,
        description: 'Unauthorized',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'error', type: 'string', example: 'Authentication required')
            ]
        )
    )]
    #[OA\Response(
        response: 403,
        description: 'Forbidden - requires ROLE_SUPERADMIN'
    )]
    #[OA\Response(
        response: 409,
        description: 'A quest with this name exists',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'error', type: 'string')
            ]
        )
    )]
    public function createQuest(
        Request $request,
        EntityManagerInterface $entityManager,
        ValidatorInterface $validator,
        QuestRevisionWriter $revisions,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json([
                'error' => 'Authentication required'
            ], Response::HTTP_UNAUTHORIZED);
        }

        // Parse request body
        $data = json_decode($request->getContent(), true);
        if (!$data) {
            return $this->json([
                'error' => 'Invalid JSON data'
            ], Response::HTTP_BAD_REQUEST);
        }

        // Map JSON data to DTO
        $requestDto = new QuestCreateRequestDto();
        $requestDto->name = $data['name'] ?? null;
        $requestDto->description = $data['description'] ?? null;
        $requestDto->available_from = $data['available_from'] ?? null;
        $requestDto->available_to = $data['available_to'] ?? null;
        $requestDto->points = isset($data['points']) ? (float)$data['points'] : 0.0;
        $requestDto->estimated_duration = $data['estimated_duration'] ?? null;
        $requestDto->featured_image = $data['featured_image'] ?? null;
        $requestDto->steps = [];

        // Map steps
        if (isset($data['steps']) && is_array($data['steps'])) {
            foreach ($data['steps'] as $stepData) {
                $stepDto = new QuestCreateStepDto();
                $stepDto->name = $stepData['name'] ?? null;
                $stepDto->type = $stepData['type'] ?? null;
                $stepDto->order = $stepData['order'] ?? null;
                $stepDto->config = $stepData['config'] ?? [];
                $requestDto->steps[] = $stepDto;
            }
        }

        // Validate DTO
        $errors = $validator->validate($requestDto);
        if (count($errors) > 0) {
            $errorMessages = [];
            foreach ($errors as $error) {
                $errorMessages[$error->getPropertyPath()] = $error->getMessage();
            }
            return $this->json([
                'error' => 'Validation failed',
                'details' => $errorMessages
            ], Response::HTTP_BAD_REQUEST);
        }

        // A quest name is unique and a quest is edited in place (2026-10-15). This route only
        // creates, so a taken name is a conflict, never a second row the app would list.
        if ($entityManager->getRepository(Quest::class)->findOneBy(['name' => $requestDto->name]) !== null) {
            return $this->json([
                'error' => sprintf('A quest named "%s" exists. Replace it in place with lab_quest_write; that publishes a new revision.', $requestDto->name),
            ], Response::HTTP_CONFLICT);
        }

        // Begin transaction
        $entityManager->beginTransaction();
        try {
            // Create quest entity
            $quest = new Quest();
            $quest->setName($requestDto->name);
            $quest->setDescription($requestDto->description);
            $quest->setAvailableFrom(new \DateTime($requestDto->available_from));

            if ($requestDto->available_to) {
                $quest->setAvailableTo(new \DateTime($requestDto->available_to));
            }

            $quest->setPoints($requestDto->points);
            $quest->setEstimatedDuration($requestDto->estimated_duration);
            $quest->setFeaturedImage($requestDto->featured_image);
            $quest->setCreatedBy($user);

            $entityManager->persist($quest);

            // Create quest steps, published as revision 1.
            $steps = [];
            foreach ($requestDto->steps as $stepDto) {
                $step = new QuestStep();
                $step->setName($stepDto->name);
                $step->setType(QuestStepType::from($stepDto->type));
                $step->setOrder($stepDto->order);
                $step->setConfig($stepDto->config);
                $steps[] = $step;
            }
            $revisions->publish($quest, $steps, $user, QuestRevision::SOURCE_ADMIN);

            // Flush and commit
            $entityManager->flush();
            $entityManager->commit();

            // Build response. Step config is echoed back here on purpose: this is
            // ^/api/admin (ROLE_SUPERADMIN, tailnet-only) and the author needs to
            // see the config they just posted. The default is off because the
            // public detail route shares this DTO.
            $responseDto = QuestDetailResponseDto::fromEntity($quest, includeStepConfig: true);

            return $this->json([
                'message' => 'Quest created successfully',
                'quest' => $responseDto->toArray()
            ], Response::HTTP_CREATED);

        } catch (\Exception $e) {
            $entityManager->rollback();
            return $this->json([
                'error' => 'Failed to create quest',
                'message' => $e->getMessage()
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
