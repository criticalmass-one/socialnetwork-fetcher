<?php declare(strict_types=1);

namespace App\Repository;

use App\Entity\Passkey;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Webauthn\Bundle\Repository\CanSaveCredentialRecord;
use Webauthn\Bundle\Repository\CredentialRecordRepositoryInterface;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * @extends ServiceEntityRepository<Passkey>
 */
class PasskeyRepository extends ServiceEntityRepository implements CredentialRecordRepositoryInterface, CanSaveCredentialRecord
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Passkey::class);
    }

    /**
     * @return list<Passkey>
     */
    public function findAllForUserEntity(PublicKeyCredentialUserEntity $publicKeyCredentialUserEntity): array
    {
        return $this->findBy(['userHandle' => $publicKeyCredentialUserEntity->id]);
    }

    public function findOneByCredentialId(string $publicKeyCredentialId): ?Passkey
    {
        return $this->findOneBy(['credentialIdHash' => Passkey::hashCredentialId($publicKeyCredentialId)]);
    }

    /**
     * Called by the bundle with a new record after a registration, and with the
     * stored passkey after each login (its counter may have moved).
     */
    public function saveCredentialRecord(CredentialRecord $credentialRecord): void
    {
        if ($credentialRecord instanceof Passkey) {
            $credentialRecord->markUsed();
        } else {
            $this->getEntityManager()->persist(
                new Passkey($credentialRecord, 'Passkey vom ' . date('d.m.Y')),
            );
        }

        $this->getEntityManager()->flush();
    }
}
