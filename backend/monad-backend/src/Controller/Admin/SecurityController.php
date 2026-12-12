<?php

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Util\TargetPathTrait;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Login and logout for the management interface.
 *
 * Separate from AuthController because the two answer different questions: that one issues a JWT
 * to a phone over JSON, this one starts a browser session for a human. Sharing a controller would
 * mean sharing a failure mode — a form post that returns a token, or an API client that follows a
 * redirect to a login page.
 */
class SecurityController extends AbstractController
{
    use TargetPathTrait;

    #[Route('/admin/login', name: 'admin_login')]
    public function login(AuthenticationUtils $authenticationUtils, Request $request): Response
    {
        // Own template since EasyAdmin was removed (2026-12-11). No "forgot password" link: there is
        // no reset flow, and an operator locked out is recovered with app:user:create --promote
        // from the container. No remember-me: a long-lived cookie on a management surface is an
        // unattended-laptop foothold.
        return $this->render('security/login.html.twig', [
            'error' => $authenticationUtils->getLastAuthenticationError(),
            'last_username' => $authenticationUtils->getLastUsername(),
            // The page the firewall saved when it sent the browser here (2026-12-11), so a console
            // page whose session expired is where sign-in returns. A fixed '/admin' here used to
            // override that and every sign-in landed on Today. Only an admin page qualifies: never
            // the JSON API, never another host.
            'target_path' => $this->returnPath($request),
        ]);
    }

    private function returnPath(Request $request): string
    {
        $saved = $request->hasSession() ? $this->getTargetPath($request->getSession(), 'admin') : null;
        $path = is_string($saved) ? (string) parse_url($saved, PHP_URL_PATH) : '';
        $query = is_string($saved) ? parse_url($saved, PHP_URL_QUERY) : null;
        if (str_starts_with($path, '/admin/') && !str_starts_with($path, '/admin/api/') && !str_starts_with($path, '/admin/login')) {
            return $path . (is_string($query) && $query !== '' ? '?' . $query : '');
        }

        return $this->generateUrl('admin');
    }

    /**
     * Intercepted by the firewall's logout listener — the body never runs, and Symfony requires
     * the route to exist anyway.
     */
    #[Route('/admin/logout', name: 'admin_logout')]
    public function logout(): never
    {
        throw new \LogicException('Intercepted by the logout key on the admin firewall.');
    }
}
