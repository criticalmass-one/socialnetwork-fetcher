<?php declare(strict_types=1);

namespace App\Tests\Support;

use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * A software passkey for functional tests: does what a browser plus platform
 * authenticator do in a WebAuthn ceremony (ES256 key, attestation "none"), so
 * the tests exercise the real server-side verification instead of mocking it.
 *
 * One instance is one passkey. register() answers creation options,
 * authenticate() answers request options; both return the JSON the browser
 * would post back (PublicKeyCredential.toJSON()).
 */
final class VirtualAuthenticator
{
    private const FLAG_USER_PRESENT = 0x01;
    private const FLAG_USER_VERIFIED = 0x04;
    private const FLAG_ATTESTED_CREDENTIAL = 0x40;

    private OpenSSLAsymmetricKey $key;
    private string $credentialId;
    private string $userHandle = '';

    /** What the "browser" reports as its origin; change it to play a phishing site. */
    public string $origin = 'http://localhost';

    public string $rpId = 'localhost';

    /** Signature counter sent with the next login (0 = authenticator without counter, like synced passkeys). */
    public int $counter = 0;

    public bool $userVerified = true;

    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new RuntimeException('Could not generate an EC key.');
        }

        $this->key = $key;
        $this->credentialId = random_bytes(32);
    }

    /**
     * @param array<string, mixed> $options the server's PublicKeyCredentialCreationOptions (JSON)
     *
     * @return array<string, mixed>
     */
    public function register(array $options): array
    {
        $this->userHandle = self::base64UrlDecode((string) $options['user']['id']);

        $authenticatorData = hash('sha256', $this->rpId, true)
            . chr($this->flags() | self::FLAG_ATTESTED_CREDENTIAL)
            . pack('N', $this->counter)
            . str_repeat("\0", 16) // AAGUID
            . pack('n', strlen($this->credentialId))
            . $this->credentialId
            . $this->coseKey();

        $attestationObject = "\xA3" // map(3)
            . "\x63fmt" . "\x64none"
            . "\x67attStmt" . "\xA0"
            . "\x68authData" . self::cborByteString($authenticatorData);

        return [
            'id' => self::base64UrlEncode($this->credentialId),
            'rawId' => self::base64UrlEncode($this->credentialId),
            'type' => 'public-key',
            'authenticatorAttachment' => 'platform',
            'clientExtensionResults' => new \stdClass(),
            'response' => [
                'clientDataJSON' => self::base64UrlEncode($this->clientData('webauthn.create', (string) $options['challenge'])),
                'attestationObject' => self::base64UrlEncode($attestationObject),
                'transports' => ['internal'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $options the server's PublicKeyCredentialRequestOptions (JSON)
     *
     * @return array<string, mixed>
     */
    public function authenticate(array $options): array
    {
        $authenticatorData = hash('sha256', $this->rpId, true)
            . chr($this->flags())
            . pack('N', $this->counter);
        $clientData = $this->clientData('webauthn.get', (string) $options['challenge']);

        if (!openssl_sign($authenticatorData . hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the assertion.');
        }

        return [
            'id' => self::base64UrlEncode($this->credentialId),
            'rawId' => self::base64UrlEncode($this->credentialId),
            'type' => 'public-key',
            'authenticatorAttachment' => 'platform',
            'clientExtensionResults' => new \stdClass(),
            'response' => [
                'clientDataJSON' => self::base64UrlEncode($clientData),
                'authenticatorData' => self::base64UrlEncode($authenticatorData),
                'signature' => self::base64UrlEncode($signature),
                'userHandle' => self::base64UrlEncode($this->userHandle),
            ],
        ];
    }

    private function flags(): int
    {
        return self::FLAG_USER_PRESENT | ($this->userVerified ? self::FLAG_USER_VERIFIED : 0);
    }

    private function clientData(string $type, string $challenge): string
    {
        return (string) json_encode([
            'type' => $type,
            'challenge' => $challenge,
            'origin' => $this->origin,
            'crossOrigin' => false,
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * The public key as a COSE_Key: {1: 2 (EC2), 3: -7 (ES256), -1: 1 (P-256), -2: x, -3: y}.
     */
    private function coseKey(): string
    {
        $details = openssl_pkey_get_details($this->key);
        if ($details === false) {
            throw new RuntimeException('Could not read the EC key.');
        }

        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

        return "\xA5" . "\x01\x02" . "\x03\x26" . "\x20\x01" . "\x21\x58\x20" . $x . "\x22\x58\x20" . $y;
    }

    private static function cborByteString(string $bytes): string
    {
        $length = strlen($bytes);

        return match (true) {
            $length < 24 => chr(0x40 + $length),
            $length < 256 => "\x58" . chr($length),
            default => "\x59" . pack('n', $length),
        } . $bytes;
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}
