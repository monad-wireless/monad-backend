<?php

namespace App\Controller;

use Doctrine\DBAL\Connection;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Annotation\Route;

class HealthController extends AbstractController
{
    /** The release version, one line in X.Y.Z (CHANGELOG.md at the repository root says what each one changed). */
    private const VERSION_FILE = '/VERSION';

    public function __construct(
        private Connection $connection,
    ) {
    }

    #[Route('/api/health', name: 'api_health', methods: ['GET'])]
    #[OA\Get(
        path: '/api/health',
        summary: 'Liveness and database reachability',
        description: 'Unauthenticated: the container healthcheck, the host nginx and uptime monitors call it without a token. Runs SELECT 1 against the database. `version` is the release in the image (the VERSION file), null when the image has none.',
        tags: ['System']
    )]
    #[OA\Response(response: 200, description: 'Database reachable', content: new OA\JsonContent(ref: '#/components/schemas/Health'))]
    #[OA\Response(response: 503, description: 'Database unreachable', content: new OA\JsonContent(ref: '#/components/schemas/Health'))]
    public function health(): JsonResponse
    {
        $dbHealthy = false;
        try {
            $this->connection->executeQuery('SELECT 1');
            $dbHealthy = true;
        } catch (\Exception $e) {
            // Database not available
        }

        return new JsonResponse([
            'status' => $dbHealthy ? 'healthy' : 'degraded',
            'database' => $dbHealthy,
            'version' => $this->version(),
            'timestamp' => (new \DateTime())->format('c'),
        ], $dbHealthy ? 200 : 503);
    }

    private function version(): ?string
    {
        $raw = @file_get_contents($this->getParameter('kernel.project_dir') . self::VERSION_FILE);

        return $raw === false ? null : trim($raw);
    }
}
