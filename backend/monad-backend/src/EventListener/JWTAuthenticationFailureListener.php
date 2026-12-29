<?php

namespace App\EventListener;

use App\Constants\ErrorCode;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;

#[AsEventListener(event: 'lexik_jwt_authentication.on_authentication_failure', method: 'onAuthenticationFailure')]
class JWTAuthenticationFailureListener
{
    public function onAuthenticationFailure(AuthenticationFailureEvent $event): void
    {
        // Note: We can't throw ApiException here because this is a JWT event, not a kernel event
        // The ApiExceptionListener wouldn't catch it, so we format the response manually
        $exception = $event->getException();
        if ($exception instanceof TooManyLoginAttemptsAuthenticationException) {
            // The guest endpoints' code, with the real wait: this window is 15 minutes, not one.
            $minutes = max(1, (int) ($exception->getMessageData()['%minutes%'] ?? 1));
            $event->setResponse(new JsonResponse([
                'code' => ErrorCode::AUTH_TOO_MANY_ATTEMPTS,
                'message' => sprintf('Too many failed sign-ins. Try again in %d %s', $minutes, $minutes === 1 ? 'minute' : 'minutes'),
            ], JsonResponse::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => (string) ($minutes * 60)]));

            return;
        }

        $response = new JsonResponse([
            'code' => ErrorCode::AUTH_INVALID_CREDENTIALS,
            'message' => ErrorCode::getDescription(ErrorCode::AUTH_INVALID_CREDENTIALS)
        ], JsonResponse::HTTP_UNAUTHORIZED);

        $event->setResponse($response);
    }
}
