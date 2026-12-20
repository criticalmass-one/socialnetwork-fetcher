<?php declare(strict_types=1);

namespace App\Security;

use Webauthn\Bundle\Repository\PublicKeyCredentialUserEntityRepositoryInterface;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Passkeys belong to exactly one account, the configured Web UI admin. API
 * clients are unknown here, so they can neither add a passkey nor log in with
 * one.
 *
 * The user handle is fixed and independent of WEB_ADMIN_USERNAME: devices store
 * it, so changing it would invalidate every existing passkey.
 */
final class PasskeyUserEntityRepository implements PublicKeyCredentialUserEntityRepositoryInterface
{
    public const USER_HANDLE = 'web-admin';

    public function __construct(
        private readonly string $webAdminUsername,
    ) {
    }

    public function findOneByUsername(string $username): ?PublicKeyCredentialUserEntity
    {
        return $username === $this->webAdminUsername ? $this->admin() : null;
    }

    public function findOneByUserHandle(string $userHandle): ?PublicKeyCredentialUserEntity
    {
        return $userHandle === self::USER_HANDLE ? $this->admin() : null;
    }

    private function admin(): PublicKeyCredentialUserEntity
    {
        return PublicKeyCredentialUserEntity::create($this->webAdminUsername, self::USER_HANDLE, 'Social Network Fetcher');
    }
}
