<?php

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The console shell (2026-12-11): one HTML page for every client-side route under
 * /admin/console, served by Symfony so the admin firewall and ROLE_SUPERADMIN gate it.
 *
 * Only the hashed JS and CSS live in public/console/ (nginx serves public/ without auth; they
 * carry no data). The HTML must not be a static file there, or it would skip the login.
 *
 * The bundle is built by Vite from assets/console/ (Dockerfile stage `console`, or
 * `npm run build` in that folder for the dev compose). A missing build renders a page that
 * says so, never a blank screen.
 */
#[IsGranted('ROLE_SUPERADMIN')]
final class ConsoleController extends AbstractController
{
    private const MANIFEST = '/public/console/.vite/manifest.json';
    private const ENTRY = 'index.html';

    public function __construct(private readonly string $adminTimezone)
    {
    }

    #[Route('/admin/console/{path}', name: 'admin_console', requirements: ['path' => '.*'], defaults: ['path' => ''], methods: ['GET'])]
    public function shell(): Response
    {
        $entry = $this->entry();
        $response = $this->render('admin/console.html.twig', [
            'entry' => $entry,
            'timezone' => $this->adminTimezone,
        ], new Response(status: $entry === null ? 503 : 200));
        $response->headers->set('Cache-Control', 'private, no-cache');

        return $response;
    }

    /** @return array{js: string, css: list<string>}|null */
    private function entry(): ?array
    {
        $path = $this->getParameter('kernel.project_dir') . self::MANIFEST;
        if (!is_file($path)) {
            return null;
        }
        $manifest = json_decode((string) file_get_contents($path), true);
        $chunk = is_array($manifest) ? ($manifest[self::ENTRY] ?? null) : null;
        if (!is_array($chunk) || !isset($chunk['file'])) {
            return null;
        }

        return [
            'js' => '/console/' . $chunk['file'],
            'css' => array_map(static fn (string $f) => '/console/' . $f, $chunk['css'] ?? []),
        ];
    }
}
