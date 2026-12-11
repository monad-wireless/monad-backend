<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Where an anonymous request on the admin firewall is sent (2026-12-11).
 *
 * Pages go to the login form, as form_login always did. The console's JSON API under
 * /admin/api answers 401 instead: a 302 to an HTML login page would arrive in the SPA as a
 * response it cannot parse, and an expired session would look like a broken page rather than
 * the sign-in prompt it is.
 */
final class AdminEntryPoint implements AuthenticationEntryPointInterface
{
    public function __construct(private readonly UrlGeneratorInterface $urls)
    {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        if (str_starts_with($request->getPathInfo(), '/admin/api/')) {
            return new JsonResponse([
                'error' => 'unauthenticated',
                'message' => 'Your session ended. Sign in again.',
                'login' => $this->urls->generate('admin_login'),
            ], Response::HTTP_UNAUTHORIZED);
        }

        return new RedirectResponse($this->urls->generate('admin_login'));
    }
}
