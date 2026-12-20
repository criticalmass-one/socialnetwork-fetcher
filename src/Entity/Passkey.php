<?php declare(strict_types=1);

namespace App\Entity;

use App\Repository\PasskeyRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Webauthn\CredentialRecord;

/**
 * A passkey the Web UI admin can log in with. Key, counter and user handle live
 * in the base class of the WebAuthn bundle. API clients have no passkeys.
 */
#[ORM\Entity(repositoryClass: PasskeyRepository::class)]
#[ORM\Table(name: 'passkey')]
#[ORM\UniqueConstraint(name: 'uniq_passkey_credential_id_hash', columns: ['credential_id_hash'])]
class Passkey extends CredentialRecord
{
    public const NAME_MAX_LENGTH = 100;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: self::NAME_MAX_LENGTH)]
    private string $name;

    /**
     * SHA-256 of the credential id. The id itself is a text column, which
     * MariaDB cannot index uniquely.
     */
    #[ORM\Column(name: 'credential_id_hash', length: 64)]
    private string $credentialIdHash;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    public function __construct(CredentialRecord $record, string $name)
    {
        parent::__construct(
            $record->publicKeyCredentialId,
            $record->type,
            $record->transports,
            $record->attestationType,
            $record->trustPath,
            $record->aaguid,
            $record->credentialPublicKey,
            $record->userHandle,
            $record->counter,
            $record->otherUI,
            $record->backupEligible,
            $record->backupStatus,
            $record->uvInitialized,
        );

        $this->name = $name;
        $this->credentialIdHash = self::hashCredentialId($record->publicKeyCredentialId);
        $this->createdAt = new \DateTimeImmutable();
    }

    public static function hashCredentialId(string $credentialId): string
    {
        return hash('sha256', $credentialId);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function rename(string $name): void
    {
        $this->name = $name;
    }

    public function getCredentialIdHash(): string
    {
        return $this->credentialIdHash;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function markUsed(): void
    {
        $this->lastUsedAt = new \DateTimeImmutable();
    }
}
