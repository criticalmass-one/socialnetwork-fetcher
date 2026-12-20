<?php declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpFoundation\RateLimiter\PeekableRequestRateLimiterInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimit;

/**
 * Keeps the passkey usable after too many wrong passwords or client tokens. A
 * passkey cannot be guessed, so it needs no throttling.
 */
#[AsDecorator('security.login_throttling.main.limiter')]
final class LoginThrottlingExceptPasskeys implements PeekableRequestRateLimiterInterface
{
    private const PASSKEY_LOGIN_ROUTE = 'webauthn.controller.security.main.request.result';

    public function __construct(
        private readonly PeekableRequestRateLimiterInterface $inner,
    ) {
    }

    public function peek(Request $request): RateLimit
    {
        return $this->isPasskeyLogin($request) ? $this->unlimited() : $this->inner->peek($request);
    }

    public function consume(Request $request): RateLimit
    {
        return $this->isPasskeyLogin($request) ? $this->unlimited() : $this->inner->consume($request);
    }

    public function reset(Request $request): void
    {
        if (!$this->isPasskeyLogin($request)) {
            $this->inner->reset($request);
        }
    }

    private function isPasskeyLogin(Request $request): bool
    {
        return $request->attributes->get('_route') === self::PASSKEY_LOGIN_ROUTE;
    }

    private function unlimited(): RateLimit
    {
        return new RateLimit(\PHP_INT_MAX, new \DateTimeImmutable(), true, \PHP_INT_MAX);
    }
}
