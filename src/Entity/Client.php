<?php declare(strict_types=1);

namespace App\Entity;

use App\Repository\ClientRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Table(name: 'client')]
#[ORM\Entity(repositoryClass: ClientRepository::class)]
class Client implements UserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 255, unique: true)]
    private ?string $name = null;

    /** Only the SHA-256 of the token is stored; the token itself is shown once, when it is generated. */
    #[ORM\Column(type: 'string', length: 64, unique: true, nullable: true)]
    private ?string $tokenHash = null;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $enabled = true;

    /** Only reads: does not count as a user of its profiles and cannot change anything. */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $readOnly = false;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, Profile> */
    #[ORM\ManyToMany(targetEntity: Profile::class, inversedBy: 'clients')]
    #[ORM\JoinTable(name: 'client_profile')]
    private Collection $profiles;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->profiles = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getTokenHash(): ?string
    {
        return $this->tokenHash;
    }

    /** Tokens are 256 random bits, so a plain fast hash is enough. */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function setToken(string $token): self
    {
        $this->tokenHash = self::hashToken($token);

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): self
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    public function setReadOnly(bool $readOnly): self
    {
        $this->readOnly = $readOnly;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    /** @return Collection<int, Profile> */
    public function getProfiles(): Collection
    {
        return $this->profiles;
    }

    public function addProfile(Profile $profile): self
    {
        if (!$this->profiles->contains($profile)) {
            $this->profiles->add($profile);
        }

        return $this;
    }

    public function removeProfile(Profile $profile): self
    {
        $this->profiles->removeElement($profile);

        return $this;
    }

    public function getUserIdentifier(): string
    {
        // Never anything that could be used to log in: it ends up in sessions and logs.
        return 'client:' . $this->id;
    }

    public function getRoles(): array
    {
        return [$this->readOnly ? 'ROLE_API_READER' : 'ROLE_API_CLIENT'];
    }

    public function eraseCredentials(): void
    {
    }

    public static function generateToken(): string
    {
        return bin2hex(random_bytes(32));
    }
}
