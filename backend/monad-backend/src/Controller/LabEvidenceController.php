<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\LabSession;
use App\Entity\User;
use App\Lab\Evidence\EvidenceSealService;
use App\Lab\Evidence\UploadedManifestSealer;
use App\Repository\LabEvidenceManifestRepository;
use App\Repository\LabReferenceReceiptRepository;
use App\Repository\LabSessionRepository;
use App\Service\LabSessionRegister;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

/**
 * The evidence seal and the reference receipts of one recording (IP-162 §3).
 *
 * Both routes are owner-or-operator: the participant who uploaded the recording may seal it and
 * read its status; a superadmin may do either on their behalf. Neither route returns a radio
 * estimate or a model output — a participant collecting a reference must stay blind to them.
 */
final class LabEvidenceController extends AbstractController
{
    private const MAX_MANIFEST_BYTES = UploadedManifestSealer::MAX_MANIFEST_BYTES;

    public function __construct(
        private readonly LabSessionRepository $sessions,
        private readonly EvidenceSealService $seal,
        private readonly LabEvidenceManifestRepository $manifests,
        private readonly LabReferenceReceiptRepository $receipts,
    ) {
    }

    #[Route('/api/lab/sessions/{recordingSessionId}/evidence/seal', name: 'api_lab_evidence_seal', methods: ['POST'])]
    #[OA\Post(
        path: '/api/lab/sessions/{recordingSessionId}/evidence/seal',
        summary: 'Seal a recording\'s uploaded evidence under a monad-lab/evidence-manifest/v1 (IP-162)',
        description: 'Body: the manifest. The server hashes every listed artefact it holds and compares. '
            . 'Returns status pending (an artefact is not up yet), verified (sealed), invalid (structure, ownership or a hash disagreed) '
            . 'or conflict (409: a different manifest is already sealed for this recording). Identical retries return the same receipt. '
            . 'Owner or superadmin. The app does not call this route: the upload path seals a recording when its manifest and metadata.json are up.',
        security: [['Bearer' => []]],
        tags: ['Lab'],
    )]
    #[OA\Parameter(name: 'recordingSessionId', in: 'path', required: true, description: 'Recording session id, as in the object key', schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(
        required: true,
        description: 'A monad-lab/evidence-manifest/v1 document, at most ' . self::MAX_MANIFEST_BYTES . ' bytes',
        content: new OA\JsonContent(type: 'object', additionalProperties: true)
    )]
    #[OA\Response(response: 200, description: 'pending or verified', content: new OA\JsonContent(ref: '#/components/schemas/SealOutcome'))]
    #[OA\Response(response: 400, description: 'Body too large or not a JSON object, or a manifest invalid before any row was written', content: new OA\JsonContent(oneOf: [
        new OA\Schema(ref: '#/components/schemas/SimpleError'),
        new OA\Schema(ref: '#/components/schemas/SealOutcome'),
    ]))]
    #[OA\Response(response: 401, description: 'Missing or invalid token')]
    #[OA\Response(response: 403, description: 'Not the owner of this recording', content: new OA\JsonContent(ref: '#/components/schemas/SimpleError'))]
    #[OA\Response(response: 404, description: 'Unknown recording', content: new OA\JsonContent(ref: '#/components/schemas/SimpleError'))]
    #[OA\Response(response: 409, description: 'A different manifest is already sealed', content: new OA\JsonContent(ref: '#/components/schemas/SealOutcome'))]
    #[OA\Response(response: 422, description: 'Invalid manifest, with reasons', content: new OA\JsonContent(ref: '#/components/schemas/SealOutcome'))]
    public function sealEvidence(string $recordingSessionId, Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }
        if (strlen($request->getContent()) > self::MAX_MANIFEST_BYTES) {
            return $this->json(['error' => 'Manifest too large'], Response::HTTP_BAD_REQUEST);
        }
        $manifest = json_decode($request->getContent(), true);
        if (!is_array($manifest) || array_is_list($manifest)) {
            return $this->json(['error' => 'The body must be a JSON object'], Response::HTTP_BAD_REQUEST);
        }

        $session = $this->sessions->find(LabSessionRegister::sanitize($recordingSessionId));
        if (!$session instanceof LabSession) {
            return $this->json(['error' => 'Unknown recording'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->mayRead($session, $user)) {
            return $this->json(['error' => 'This recording does not belong to you'], Response::HTTP_FORBIDDEN);
        }

        $outcome = $this->seal->seal($session, $manifest, $user, $request->getContent());

        return $this->json($outcome->toArray(), $outcome->httpStatus());
    }

    #[Route('/api/lab/sessions/{recordingSessionId}/references', name: 'api_lab_evidence_references', methods: ['GET'])]
    #[OA\Get(
        path: '/api/lab/sessions/{recordingSessionId}/references',
        summary: 'Seal and reference-receipt status of one recording (IP-162)',
        description: 'Every seal attempt with its disposition and every sweep receipt with its reconciliation status. '
            . 'Owner or superadmin. Carries no radio estimate and no model output.',
        security: [['Bearer' => []]],
        tags: ['Lab'],
    )]
    #[OA\Parameter(name: 'recordingSessionId', in: 'path', required: true, description: 'Recording session id, as in the object key', schema: new OA\Schema(type: 'string'))]
    #[OA\Response(
        response: 200,
        description: 'Seal attempts and receipts',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'recording_session_id', type: 'string'),
                new OA\Property(property: 'complete', type: 'boolean', description: 'metadata.json has arrived'),
                new OA\Property(property: 'sealed', type: 'boolean'),
                new OA\Property(property: 'accepted_manifest_sha256', type: 'string', nullable: true),
                new OA\Property(property: 'seal_attempts', type: 'array', items: new OA\Items(ref: '#/components/schemas/SealReceipt')),
                new OA\Property(property: 'references', type: 'array', items: new OA\Items(properties: [
                    new OA\Property(property: 'recording_session_id', type: 'string'),
                    new OA\Property(property: 'sweep_id', type: 'string', format: 'uuid'),
                    new OA\Property(property: 'enrollment_id', type: 'string', format: 'uuid', nullable: true),
                    new OA\Property(property: 'step_completion_id', type: 'string', format: 'uuid', nullable: true),
                    new OA\Property(property: 'final_event_id', type: 'string', format: 'uuid', nullable: true),
                    new OA\Property(property: 'status', type: 'string', enum: ['pending', 'verified', 'invalid', 'conflict']),
                    new OA\Property(property: 'reasons', type: 'array', items: new OA\Items(type: 'string')),
                    new OA\Property(property: 'count', nullable: true, description: 'The reference count from the sweep summary'),
                    new OA\Property(property: 'coverage', nullable: true),
                    new OA\Property(property: 'phase', nullable: true),
                    new OA\Property(property: 'received_at', type: 'string', format: 'date-time'),
                    new OA\Property(property: 'reconciled_at', type: 'string', format: 'date-time', nullable: true),
                ], type: 'object')),
            ]
        )
    )]
    #[OA\Response(response: 401, description: 'Missing or invalid token')]
    #[OA\Response(response: 403, description: 'Not the owner of this recording', content: new OA\JsonContent(ref: '#/components/schemas/SimpleError'))]
    #[OA\Response(response: 404, description: 'Unknown recording', content: new OA\JsonContent(ref: '#/components/schemas/SimpleError'))]
    public function references(string $recordingSessionId): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->json(['error' => 'Authentication required'], Response::HTTP_UNAUTHORIZED);
        }
        $id = LabSessionRegister::sanitize($recordingSessionId);
        $session = $this->sessions->find($id);
        if (!$session instanceof LabSession) {
            return $this->json(['error' => 'Unknown recording'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->mayRead($session, $user)) {
            return $this->json(['error' => 'This recording does not belong to you'], Response::HTTP_FORBIDDEN);
        }

        $accepted = $this->manifests->findAccepted($id);

        return $this->json([
            'recording_session_id' => $id,
            'complete' => $session->isComplete(),
            'sealed' => $accepted !== null,
            'accepted_manifest_sha256' => $accepted?->getManifestSha256(),
            'seal_attempts' => array_map(static fn ($m) => $m->toReceipt(), $this->manifests->findForRecording($id)),
            'references' => array_map(static fn ($r) => $r->toReceipt(), $this->receipts->findForRecording($id)),
        ]);
    }

    private function mayRead(LabSession $session, User $user): bool
    {
        if ($this->isGranted('ROLE_SUPERADMIN')) {
            return true;
        }
        $owner = $session->getUser()?->getId()?->toRfc4122();

        return $owner !== null && $owner === $user->getId()?->toRfc4122();
    }
}
