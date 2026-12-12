<?php

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * `/admin` and the classic admin's addresses (retired 2026-12-11) send the browser to the console
 * page that replaced them, so bookmarks, old notes and links in MCP answers keep working. A path
 * with no counterpart lands on Today. Permanent redirects would be cached by browsers for good;
 * these are 302, so the map can change.
 *
 * `/admin/api`, `/admin/print`, `/admin/console` and `/admin/login|logout` are their own routes
 * and are matched before the catch-all (it is declared with a low priority).
 */
#[IsGranted('ROLE_SUPERADMIN')]
final class LegacyAdminRedirectController extends AbstractController
{
    private const UUID = '[0-9a-fA-F-]{36}';

    /** The address everyone types. Also the firewall's default target after sign-in. */
    #[Route('/admin', name: 'admin', methods: ['GET'])]
    public function index(): RedirectResponse
    {
        return $this->console('');
    }

    #[Route('/admin/{rest}', name: 'admin_legacy', requirements: ['rest' => '(?!api/|print/|console|login|logout).+'], methods: ['GET'], priority: -10)]
    public function legacy(string $rest): RedirectResponse
    {
        $uuid = '(' . self::UUID . ')';
        $map = [
            "#^people/notifications/$uuid#" => 'notifications/$1',
            '#^people/notifications#' => 'notifications',
            '#^people/onboarding#' => 'people?stage=awaiting',
            "#^people/$uuid#" => 'people/$1',
            '#^people#' => 'people',
            "#^runs/enrollments/$uuid#" => 'runs/$1',
            '#^runs/sessions/([A-Za-z0-9._-]+)#' => 'recordings/$1',
            "#^runs/handsets/$uuid#" => 'handsets/$1',
            '#^runs#' => 'runs',
            '#^access-pass#' => 'passes',
            '#^lab/quests/new#' => 'quests/new',
            '#^lab/quests#' => 'quests',
            '#^quests#' => 'quests',
            '#^lab/placements#' => 'lab?tab=placements',
            '#^lab/arming#' => 'lab?tab=arming',
            '#^lab/bundle#' => 'lab?tab=bundle',
            '#^lab/sessions/(.+)#' => 'lab/ground-truth/$1',
            '#^lab/sessions#' => 'lab?tab=ground-truth',
            '#^lab#' => 'lab',
            '#^settings#' => 'settings',
            '#^(handset|device)#' => 'devices',
            '#^user#' => 'people?stage=all',
        ];
        foreach ($map as $pattern => $target) {
            if (preg_match($pattern, $rest, $m) === 1) {
                return $this->console(str_replace('$1', rawurlencode($m[1] ?? ''), $target));
            }
        }

        return $this->console('');
    }

    private function console(string $path): RedirectResponse
    {
        // The route's {path} is optional, so the base comes back without a trailing slash.
        return $this->redirect(rtrim($this->generateUrl('admin_console'), '/') . '/' . ltrim($path, '/'));
    }
}
