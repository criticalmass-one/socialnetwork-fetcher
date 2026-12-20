<?php declare(strict_types=1);

namespace App\Security;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Webauthn\Bundle\Security\Handler\FailureHandler;

/**
 * The technical reason goes to the log, the page gets one sentence.
 */
final class PasskeyRegistrationFailureHandler implements FailureHandler
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onFailure(Request $request, ?\Throwable $exception = null): Response
    {
        $this->logger->warning('Passkey registration failed', [
            'reason' => $exception?->getPrevious()?->getMessage() ?? $exception?->getMessage(),
        ]);

        return new JsonResponse(
            ['error' => 'Der Passkey konnte nicht hinzugefügt werden. Bitte versuche es erneut.'],
            Response::HTTP_BAD_REQUEST,
        );
    }
}
