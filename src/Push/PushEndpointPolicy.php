<?php declare(strict_types=1);

namespace App\Push;

/**
 * Browsers hand out endpoints of a handful of push services. Anyone can post a
 * subscription, and the server later sends requests to its endpoint, so nothing
 * else is accepted.
 */
final class PushEndpointPolicy
{
    private const array SERVICES = [
        'fcm.googleapis.com',
        'push.services.mozilla.com',
        'push.apple.com',
        'notify.windows.com',
    ];

    public static function isAllowed(string $endpoint): bool
    {
        $parts = parse_url($endpoint);

        if ($parts === false
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user'])
            || isset($parts['pass'])
            || ($parts['port'] ?? 443) !== 443
        ) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');

        foreach (self::SERVICES as $service) {
            if ($host === $service || str_ends_with($host, '.' . $service)) {
                return true;
            }
        }

        return false;
    }
}
