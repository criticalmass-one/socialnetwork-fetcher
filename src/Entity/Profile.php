<?php declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use App\Doctrine\Filter\IriOrIdFilter;
use App\State\ClientScopedProfileProcessor;
use App\State\ProfileChangeIdentifierProcessor;
use App\State\ProfileMediaDownloadProcessor;
use App\State\ProfileTranscriptionProcessor;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\TypeIdentifier;

#[ORM\Table(name: 'profile')]
#[ORM\UniqueConstraint(name: 'uniq_profile_network_identifier', columns: ['network_id', 'identifier'])]
#[ORM\Index(name: 'IDX_PROFILE_RSS_APP_FEED_ID', columns: ['rss_app_feed_id'])]
#[ORM\Entity(repositoryClass: \App\Repository\ProfileRepository::class)]
#[ApiResource(
    operations: [
        new GetCollection(
            description: 'Returns all profiles linked to the authenticated client. Soft-deleted profiles are excluded. See available filters below.',
            parameters: [
                'network' => new QueryParameter(filter: new IriOrIdFilter()),
                'network.identifier' => new QueryParameter(filter: new ExactFilter(), property: 'network.identifier'),
                'identifier' => new QueryParameter(filter: new PartialSearchFilter(caseSensitive: true)),
                'title' => new QueryParameter(filter: new PartialSearchFilter(caseSensitive: true)),
                'autoFetch' => new QueryParameter(filter: new ExactFilter(), nativeType: new BuiltinType(TypeIdentifier::BOOL), castToNativeType: true, schema: ['type' => 'boolean']),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['identifier', 'title', 'createdAt', 'lastFetchSuccessDateTime']),
            ],
        ),
        new Get(
            description: 'Returns a single profile by ID, including the additionalData payload (profile:detail group). Returns 404 if the profile is not linked to the authenticated client.',
            normalizationContext: ['groups' => ['profile:read', 'profile:detail']],
        ),
        new Post(
            processor: ClientScopedProfileProcessor::class,
            description: 'Creates a new profile or links an existing one to the authenticated client. If a profile with the same network and identifier already exists, it is linked (idempotent). If the existing profile was soft-deleted, it is reactivated and re-registered at RSS.app if applicable.',
        ),
        new Delete(
            processor: ClientScopedProfileProcessor::class,
            description: 'Unlinks a profile from the authenticated client. If no other client references the profile, it is soft-deleted (deleted=true, deletedAt set) and its RSS.app feed is removed. Profiles and items are never physically deleted.',
        ),
        new Put(
            security: "is_granted('PROFILE_EXCLUSIVE_EDIT', object)",
            securityMessage: 'Other clients use this profile as well, so it cannot be changed through the API.',
            description: 'Updates an existing profile.',
        ),
        new Patch(
            security: "is_granted('PROFILE_EXCLUSIVE_EDIT', object)",
            securityMessage: 'Other clients use this profile as well, so it cannot be changed through the API.',
            description: 'Partially updates a profile linked to the authenticated client — e.g. to toggle media storage with `{"savePhotos": true}` (Content-Type: application/merge-patch+json). Returns 404 if the profile is not linked to the client.',
        ),
        new Post(
            uriTemplate: '/profiles/{id}/download-media',
            status: 202,
            read: true,
            deserialize: false,
            validate: false,
            processor: ProfileMediaDownloadProcessor::class,
            description: <<<'TEXT'
            Queues a (re)download of media for this profile's items onto the server. By default it queues items that have no media yet and items whose last attempt failed; pass `?force=true` to re-queue every item (e.g. to renew expired media). Items are marked `mediaStatus=pending` and fetched out-of-band by the `app:download-media --pending` cron, so the request returns immediately (202). Requires `savePhotos` and/or `saveVideos` enabled (422 otherwise). Returns 404 if the profile is not linked to the authenticated client.
            TEXT,
        ),
        new Post(
            uriTemplate: '/profiles/{id}/transcribe',
            status: 202,
            read: true,
            deserialize: false,
            validate: false,
            processor: ProfileTranscriptionProcessor::class,
            description: <<<'TEXT'
            Queues a (re)transcription of this profile's downloaded videos onto the server. By default it queues items with a video that have not been transcribed yet and items whose last attempt failed; pass `?force=true` to re-transcribe every video. Items are marked `transcriptStatus=pending` and processed out-of-band by the `app:transcribe --pending` cron, so the request returns immediately (202). Requires `transcribeVideos` enabled (422 otherwise). Returns 404 if the profile is not linked to the authenticated client.
            TEXT,
        ),
        new Post(
            uriTemplate: '/profiles/{id}/change-identifier',
            status: 200,
            read: true,
            deserialize: false,
            validate: false,
            processor: ProfileChangeIdentifierProcessor::class,
            // Not read, not linked: the processor answers 404 for those.
            security: "object === null or is_granted('PROFILE_EXCLUSIVE_EDIT', object)",
            securityMessage: 'Other clients use this profile as well, so it cannot be changed through the API.',
            normalizationContext: ['groups' => ['profile:read', 'profile:detail']],
            description: <<<'TEXT'
            Changes this profile's network identifier — e.g. after a user renames their account — and, for RSS.app-based networks, re-links the RSS.app feed. Because RSS.app cannot re-point an existing feed, the old feed is deleted and a new one is created (or an existing feed for the new URL is adopted), then its current items are imported. The profile row and all previously imported items are preserved, so no history is lost. Send the new value as `{"identifier": "https://…"}`. Returns 422 if the identifier is empty, invalid for the network, or already used by another profile in the same network; 404 if the profile is not linked to the authenticated client.
            TEXT,
        ),
    ],
    description: 'A social network profile (e.g. a Mastodon account, Instagram page). Profiles are scoped to the authenticated API client.',
    normalizationContext: ['groups' => ['profile:read']],
    denormalizationContext: ['groups' => ['profile:write']],
    order: ['identifier' => 'ASC'],
)]
class Profile
{
    public const FETCH_PROVIDER_SCRAPECREATORS = 'scrapecreators';
    public const FETCH_PROVIDER_BRIGHTDATA = 'brightdata';

    /** Values of fetchProvider besides null (= the network's default, RSS.app). */
    public const FETCH_PROVIDERS = [self::FETCH_PROVIDER_SCRAPECREATORS, self::FETCH_PROVIDER_BRIGHTDATA];

    /** Fetch as often as the profile posts (see FetchScheduler). */
    public const FETCH_MODE_SMART = 'smart';

    /** Fetch at a fixed interval, fetchIntervalHours. */
    public const FETCH_MODE_INTERVAL = 'interval';

    /** Values of fetchMode besides null (= every run of the network's cron). */
    public const FETCH_MODES = [self::FETCH_MODE_SMART, self::FETCH_MODE_INTERVAL];

    public const FETCH_INTERVAL_MAX_HOURS = 720;

    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[Groups(['profile:read', 'item:read'])]
    #[ApiProperty(description: 'Unique identifier of the profile.', readable: true, writable: false)]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 255)]
    #[Groups(['profile:read', 'profile:write', 'item:read'])]
    #[ApiProperty(
        description: <<<'DESC'
        Network-specific identifier, typically a URL. The exact format depends on the
        network this profile belongs to. Examples:

        - **mastodon**: `https://mastodon.social/@username`
        - **bluesky_profile**: `username.bsky.social`
        - **instagram_profile**: `https://www.instagram.com/username/`
        - **facebook_page**: `https://www.facebook.com/PageName`
        - **thread**: `https://www.threads.net/@username`
        - **homepage**: any `https://…` URL

        Each network validates the format via a regex on `Network.profileUrlPattern`;
        a mismatching URL is rejected at POST time.
        DESC,
        example: 'https://mastodon.social/@example',
    )]
    private ?string $identifier = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['profile:read', 'profile:write'])]
    #[ApiProperty(description: 'Human-readable display name for the profile. Falls back to identifier if not set.')]
    private ?string $title = null;

    #[ORM\ManyToOne(targetEntity: Network::class)]
    #[ORM\JoinColumn(name: 'network_id', referencedColumnName: 'id', nullable: false)]
    #[Groups(['profile:read', 'profile:write'])]
    #[ApiProperty(description: 'The social network this profile belongs to. Pass as IRI, e.g. "/api/networks/1".')]
    private ?Network $network = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Groups(['profile:read'])]
    #[ApiProperty(description: 'Timestamp when the profile was first created.', readable: true, writable: false)]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Groups(['profile:read'])]
    #[ApiProperty(description: 'Timestamp of the last successful feed fetch for this profile (ISO 8601). Useful to detect stale profiles or for sorting (`?order[lastFetchSuccessDateTime]=desc`).', readable: true, writable: false)]
    private ?\DateTimeImmutable $lastFetchSuccessDateTime = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Groups(['profile:read'])]
    #[ApiProperty(description: 'Timestamp of the last failed feed fetch attempt. Paired with lastFetchFailureError to surface profiles that need attention.', readable: true, writable: false)]
    private ?\DateTimeImmutable $lastFetchFailureDateTime = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['profile:read'])]
    #[ApiProperty(description: 'Free-text reason for the last failed fetch attempt. May contain HTTP status codes, network errors, or upstream API messages.', readable: true, writable: false)]
    private ?string $lastFetchFailureError = null;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    #[Groups(['profile:read', 'profile:write'])]
    #[ApiProperty(description: 'Whether this profile is automatically included in scheduled feed fetches. Defaults to true.')]
    private bool $autoFetch = true;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Groups(['profile:read', 'profile:write'])]
    #[ApiProperty(description: 'Whether to fetch and store the raw source HTML/data alongside the parsed content.')]
    private bool $fetchSource = false;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['profile:detail', 'profile:write'])]
    #[ApiProperty(description: 'Arbitrary JSON data for network-specific configuration. Only included on the single-profile endpoint, not in collections.')]
    private ?string $additionalData = null;

    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    #[Groups(['profile:detail'])]
    #[ApiProperty(description: 'RSS.app feed ID linked to this profile (only set for RSS.app-based networks). Only included on the single-profile endpoint, not in collections.', readable: true, writable: false)]
    private ?string $rssAppFeedId = null;

    #[ORM\Column(type: 'string', length: 32, nullable: true)]
    #[Groups(['profile:read', 'profile:write'])]
    #[ApiProperty(description: 'Which service fetches this profile. `null` is the network default (RSS.app for Instagram, Threads, Facebook and Twitter); `scrapecreators` reads Instagram and Threads profiles through the ScrapeCreators API instead.', example: 'scrapecreators')]
    #[Assert\Choice(choices: self::FETCH_PROVIDERS, message: 'Unbekannter Abrufdienst.')]
    private ?string $fetchProvider = null;

    #[ORM\Column(type: 'string', length: 16, nullable: true)]
    #[Groups(['profile:read', 'profile:write'])]
    #[ApiProperty(description: 'How often scheduled runs fetch this profile. `null` fetches on every run of the network\'s cron expression; `smart` derives the interval from how often the profile posted in the last 60 days (frequent posters more often, quiet ones rarely); `interval` fetches every `fetchIntervalHours` hours. Manual fetches ignore this.', example: 'smart')]
    #[Assert\Choice(choices: self::FETCH_MODES, message: 'Unbekannter Abrufrhythmus.')]
    private ?string $fetchMode = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    #[Groups(['profile:read', 'profile:write'])]
    #[ApiProperty(description: 'Hours between two scheduled fetches when `fetchMode` is `interval` (1–720). Ignored for the other modes.', example: 24)]
    #[Assert\Range(min: 1, max: self::FETCH_INTERVAL_MAX_HOURS, notInRangeMessage: 'Das Intervall muss zwischen {{ min }} und {{ max }} Stunden liegen.')]
    private ?int $fetchIntervalHours = null;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Groups(['profile:read', 'profile:write'])]
    #[ApiProperty(description: 'Whether to automatically download photos for new feed items.')]
    private bool $savePhotos = false;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Groups(['profile:read', 'profile:write'])]
    #[ApiProperty(description: 'Whether to automatically download videos for new feed items.')]
    private bool $saveVideos = false;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Groups(['profile:read', 'profile:write'])]
    #[ApiProperty(description: 'Whether to automatically transcribe downloaded videos for new feed items. Only takes effect together with saveVideos (a video must be downloaded first).')]
    private bool $transcribeVideos = false;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Groups(['profile:read'])]
    #[ApiProperty(description: 'Whether this profile has been soft-deleted. Soft-deleted profiles are excluded from collection responses.', readable: true, writable: false)]
    private bool $deleted = false;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Groups(['profile:read'])]
    #[ApiProperty(description: 'Timestamp when the profile was soft-deleted, if applicable.', readable: true, writable: false)]
    private ?\DateTimeImmutable $deletedAt = null;

    /** @var Collection<int, Client> */
    #[ORM\ManyToMany(targetEntity: Client::class, mappedBy: 'profiles')]
    private Collection $clients;

    public function __construct()
    {
        $this->clients = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getIdentifier(): ?string
    {
        return $this->identifier;
    }

    public function setIdentifier(?string $identifier): self
    {
        $this->identifier = $identifier;

        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function getDisplayName(): string
    {
        return $this->title ?? $this->identifier ?? '';
    }

    public function getNetwork(): ?Network
    {
        return $this->network;
    }

    public function setNetwork(Network $network): self
    {
        $this->network = $network;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(?\DateTimeImmutable $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getLastFetchSuccessDateTime(): ?\DateTimeImmutable
    {
        return $this->lastFetchSuccessDateTime;
    }

    public function setLastFetchSuccessDateTime(?\DateTimeImmutable $dt): self
    {
        $this->lastFetchSuccessDateTime = $dt;

        return $this;
    }

    public function getLastFetchFailureDateTime(): ?\DateTimeImmutable
    {
        return $this->lastFetchFailureDateTime;
    }

    public function setLastFetchFailureDateTime(?\DateTimeImmutable $dt): self
    {
        $this->lastFetchFailureDateTime = $dt;

        return $this;
    }

    public function getLastFetchFailureError(): ?string
    {
        return $this->lastFetchFailureError;
    }

    public function setLastFetchFailureError(?string $error): self
    {
        $this->lastFetchFailureError = $error;

        return $this;
    }

    public function isAutoFetch(): bool
    {
        return $this->autoFetch;
    }

    public function setAutoFetch(bool $autoFetch): self
    {
        $this->autoFetch = $autoFetch;

        return $this;
    }

    public function isFetchSource(): bool
    {
        return $this->fetchSource;
    }

    public function setFetchSource(bool $fetchSource): self
    {
        $this->fetchSource = $fetchSource;

        return $this;
    }

    public function getAdditionalData(): ?array
    {
        return $this->additionalData ? (array) json_decode($this->additionalData, true) : null;
    }

    public function setAdditionalData(?array $additionalData): self
    {
        $this->additionalData = $additionalData !== null ? json_encode($additionalData) : null;

        return $this;
    }

    public function getFetchProvider(): ?string
    {
        return $this->fetchProvider;
    }

    public function setFetchProvider(?string $fetchProvider): self
    {
        $this->fetchProvider = $fetchProvider ?: null;

        return $this;
    }

    public function getFetchMode(): ?string
    {
        return $this->fetchMode;
    }

    public function setFetchMode(?string $fetchMode): self
    {
        $this->fetchMode = $fetchMode ?: null;

        return $this;
    }

    public function getFetchIntervalHours(): ?int
    {
        return $this->fetchIntervalHours;
    }

    public function setFetchIntervalHours(?int $fetchIntervalHours): self
    {
        $this->fetchIntervalHours = $fetchIntervalHours;

        return $this;
    }

    #[Assert\Callback]
    public function validateFetchInterval(\Symfony\Component\Validator\Context\ExecutionContextInterface $context): void
    {
        if ($this->fetchMode === self::FETCH_MODE_INTERVAL && $this->fetchIntervalHours === null) {
            $context->buildViolation('Für den festen Rhythmus bitte ein Intervall in Stunden angeben.')
                ->atPath('fetchIntervalHours')
                ->addViolation();
        }
    }

    public function getRssAppFeedId(): ?string
    {
        return $this->rssAppFeedId;
    }

    public function setRssAppFeedId(?string $rssAppFeedId): self
    {
        $this->rssAppFeedId = $rssAppFeedId;

        return $this;
    }

    public function isSavePhotos(): bool
    {
        return $this->savePhotos;
    }

    public function setSavePhotos(bool $savePhotos): self
    {
        $this->savePhotos = $savePhotos;

        return $this;
    }

    public function isSaveVideos(): bool
    {
        return $this->saveVideos;
    }

    public function setSaveVideos(bool $saveVideos): self
    {
        $this->saveVideos = $saveVideos;

        return $this;
    }

    public function isTranscribeVideos(): bool
    {
        return $this->transcribeVideos;
    }

    public function setTranscribeVideos(bool $transcribeVideos): self
    {
        $this->transcribeVideos = $transcribeVideos;

        return $this;
    }

    public function isDeleted(): bool
    {
        return $this->deleted;
    }

    public function setDeleted(bool $deleted): self
    {
        $this->deleted = $deleted;

        return $this;
    }

    public function getDeletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function setDeletedAt(?\DateTimeImmutable $deletedAt): self
    {
        $this->deletedAt = $deletedAt;

        return $this;
    }

    /** @return Collection<int, Client> */
    public function getClients(): Collection
    {
        return $this->clients;
    }

    public function getClientCount(): int
    {
        return $this->clients->count();
    }
}
