<?php declare(strict_types=1);

namespace App\Security;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;

/**
 * The technical reason goes to the log, the page gets one sentence.
 */
final class PasskeyLoginFailureHandler implements AuthenticationFailureHandlerInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $this->logger->info('Passkey login failed', [
            'reason' => $exception->getPrevious()?->getMessage() ?? $exception->getMessage(),
        ]);

        return new JsonResponse(
            ['error' => 'Die Anmeldung mit diesem Passkey hat nicht geklappt. Versuche es noch einmal oder nimm das Kennwort.'],
            Response::HTTP_UNAUTHORIZED,
        );
    }
}
