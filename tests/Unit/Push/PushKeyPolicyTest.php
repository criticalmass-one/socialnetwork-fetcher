<?php declare(strict_types=1);

namespace App\Tests\Unit\Push;

use App\Push\PushKeyPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PushKeyPolicyTest extends TestCase
{
    #[DataProvider('keys')]
    public function testIsValid(bool $expected, string $publicKey, string $auth): void
    {
        self::assertSame($expected, PushKeyPolicy::isValid($publicKey, $auth));
    }

    /** @return iterable<string, array{bool, string, string}> */
    public static function keys(): iterable
    {
        $encode = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $publicKey = "\x04" . str_repeat("\xfb", 64);
        $auth = str_repeat("\xff", 16);

        yield 'base64url without padding' => [true, $encode($publicKey), $encode($auth)];
        yield 'base64 with padding' => [true, base64_encode($publicKey), base64_encode($auth)];
        yield 'compressed point' => [false, $encode("\x02" . str_repeat("\xfb", 32)), $encode($auth)];
        yield 'public key too short' => [false, 'AAAA', $encode($auth)];
        yield 'auth too short' => [false, $encode($publicKey), 'AAAA'];
        yield 'not base64' => [false, '!!!', '!!!'];
        yield 'public key with whitespace' => [false, $encode($publicKey) . str_repeat(' ', 300), $encode($auth)];
        yield 'auth with line break' => [false, $encode($publicKey), $encode($auth) . "\n"];
        yield 'empty' => [false, '', ''];
    }
}
