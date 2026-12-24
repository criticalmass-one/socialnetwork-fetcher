<?php declare(strict_types=1);

namespace App\Push;

/**
 * Checks the keys of a push subscription (RFC 8291): p256dh is an uncompressed
 * P-256 point (0x04 plus 64 bytes), auth a 16-byte secret, both base64url.
 */
final class PushKeyPolicy
{
    public static function isValid(string $p256dh, string $auth): bool
    {
        $publicKey = self::decode($p256dh);

        return $publicKey !== null
            && strlen($publicKey) === 65
            && $publicKey[0] === "\x04"
            && strlen(self::decode($auth) ?? '') === 16;
    }

    private static function decode(string $value): ?string
    {
        // base64_decode() skips whitespace even in strict mode.
        if (preg_match('~\A[A-Za-z0-9+/_-]+={0,2}\z~', $value) !== 1) {
            return null;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
