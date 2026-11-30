<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

class LegalController extends AbstractController
{
    /**
     * The project's public site is monad.dubec.dev (rendered by monad-knowledge `web/`). This host
     * used to serve its own static landing page, which drifted out of date and duplicated the site.
     * /terms and /privacy-policy stay here: App Store Connect and the app's onboarding link them.
     */
    public const SITE_URL = 'https://monad.dubec.dev/';

    #[Route('/', name: 'index', methods: ['GET', 'HEAD'])]
    public function index(): RedirectResponse
    {
        return new RedirectResponse(self::SITE_URL, Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/terms', name: 'terms', methods: ['GET'])]
    public function terms(): Response
    {
        $html = file_get_contents(__DIR__ . '/../../public/terms.html');

        return new Response($html, 200, ['Content-Type' => 'text/html']);
    }

    #[Route('/privacy-policy', name: 'privacy_policy', methods: ['GET'])]
    public function privacyPolicy(): Response
    {
        $html = file_get_contents(__DIR__ . '/../../public/privacy-policy.html');

        return new Response($html, 200, ['Content-Type' => 'text/html']);
    }
}
