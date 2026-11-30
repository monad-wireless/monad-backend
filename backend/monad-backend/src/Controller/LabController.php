<?php

namespace App\Controller;

use App\Service\LabConfigService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

/**
 * The lab surface: what a phone needs in order to play its roles in an experiment.
 *
 * Deliberately not backed by Doctrine. A lab bundle is operator-authored configuration that
 * changes when a rig moves, not user data — putting it behind a schema would mean a migration
 * every time an anchor is added, and the file is the thing an operator actually edits.
 */
class LabController extends AbstractController
{
    public function __construct(
        private LabConfigService $labConfig,
    ) {
    }

    #[Route('/api/lab/config', name: 'api_lab_config', methods: ['GET'])]
    #[OA\Get(
        path: '/api/lab/config',
        summary: 'Lab bundle: site, beacon plan, advertise namespace, clock policy, telemetry sink',
        description: 'Operator-authored configuration the mobile instrument reads before a run. In production Ansible renders it. Authenticated because the telemetry block carries the handset telemetry credential. access_points, collector.host and traffic_profiles are empty since the fleet stopped running an access point. The app caches the last good bundle.',
        security: [['Bearer' => []]],
        tags: ['Lab']
    )]
    #[OA\Response(
        response: 200,
        description: 'The lab bundle (config/lab/lab.example.json shows every field)',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'version', type: 'integer'),
                new OA\Property(property: 'site', type: 'string'),
                new OA\Property(property: 'floor', type: 'string'),
                new OA\Property(property: 'collector', type: 'object'),
                new OA\Property(property: 'access_points', type: 'array', items: new OA\Items(type: 'object')),
                new OA\Property(property: 'beacons', type: 'object'),
                new OA\Property(property: 'advertise', type: 'object', description: 'Namespace of the identity frame a ble_advertise step broadcasts'),
                new OA\Property(property: 'traffic_profiles', type: 'array', items: new OA\Items(type: 'object')),
                new OA\Property(property: 'clock_sync', type: 'object'),
                new OA\Property(property: 'telemetry', type: 'object', description: 'OTLP endpoint and basic-auth credential for handset instrument health'),
            ]
        )
    )]
    #[OA\Response(response: 401, description: 'Missing or invalid token')]
    public function config(): JsonResponse
    {
        return $this->json($this->labConfig->bundle(), Response::HTTP_OK);
    }

    #[Route('/api/lab/time', name: 'api_lab_time', methods: ['GET'])]
    #[OA\Get(
        path: '/api/lab/time',
        summary: 'Coarse server time for clock discipline',
        description: 'Returns the server receive and send instants in nanoseconds since the Unix epoch, so a client can run the four-timestamp offset estimate over HTTP. This is a FALLBACK only: the real estimate runs over the same UDP socket as the data stream, because that is the path whose delay actually matters. HTTP adds TLS and keep-alive jitter that the minimum-delay filter cannot remove.',
        security: [['Bearer' => []]],
        tags: ['Lab']
    )]
    #[OA\Response(
        response: 200,
        description: 'Server timestamps',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 't2_ns', type: 'integer', format: 'int64', description: 'Server receive instant, ns since the Unix epoch'),
                new OA\Property(property: 't3_ns', type: 'integer', format: 'int64', description: 'Server send instant, ns since the Unix epoch'),
                new OA\Property(property: 'source', type: 'string', example: 'php/microtime'),
                new OA\Property(property: 'note', type: 'string'),
            ]
        )
    )]
    #[OA\Response(response: 401, description: 'Missing or invalid token')]
    public function time(): JsonResponse
    {
        $receive = (int) (microtime(true) * 1_000_000_000);

        return $this->json([
            't2_ns' => $receive,
            't3_ns' => (int) (microtime(true) * 1_000_000_000),
            'source' => 'php/microtime',
            'note' => 'coarse; prefer the UDP exchange on the collector',
        ], Response::HTTP_OK);
    }
}
