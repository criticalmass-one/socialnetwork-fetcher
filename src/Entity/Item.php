<?php declare(strict_types=1);

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\DateFilter;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter;
use App\Doctrine\Filter\IriOrIdFilter;
use App\Http\WebAddress;
use App\State\GroupItemsProvider;
use App\State\ItemMediaDownloadProcessor;
use App\State\ItemTranscriptionProcessor;
use App\State\TimelineProvider;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\TypeIdentifier;

#[ORM\Table(name: 'item')]
#[ORM\Index(columns: ['date_time'], name: 'item_date_time_index')]
#[ORM\Index(columns: ['created_at'], name: 'item_created_at_index')]
#[ORM\Index(columns: ['permalink'], name: 'item_permalink_index', options: ['lengths' => [191]])]
#[ORM\Entity(repositoryClass: \App\Repository\ItemRepository::class)]
#[ApiResource(
    operations: [
        new GetCollection(
            description: <<<'TEXT'
            Returns feed items for profiles linked to the authenticated client. Hidden and soft-deleted items are excluded by default; pass ?hidden=true or ?deleted=true to include them. Ordered by dateTime descending. Paginated 50 items per page.

            **Incremental sync pattern**: store the latest `createdAt` you've seen, then on the next poll request `?createdAt[strictly_after]={lastCreatedAt}&order[createdAt]=asc`. `createdAt` is the import-into-DB timestamp; using it (instead of `dateTime`, which is the social-network publication time) guarantees stable ordering even when an old item is re-discovered.

            See available filters below for full query options.
            TEXT,
            parameters: [
                'profile' => new QueryParameter(filter: new IriOrIdFilter()),
                'profile.network' => new QueryParameter(filter: new IriOrIdFilter(), property: 'profile.network'),
                'profile.network.identifier' => new QueryParameter(filter: new ExactFilter(), property: 'profile.network.identifier'),
                'text' => new QueryParameter(filter: new PartialSearchFilter(caseSensitive: true)),
                'title' => new QueryParameter(filter: new PartialSearchFilter(caseSensitive: true)),
                'dateTime' => new QueryParameter(filter: new DateFilter()),
                'createdAt' => new QueryParameter(filter: new DateFilter()),
                'hidden' => new QueryParameter(filter: new ExactFilter(), nativeType: new BuiltinType(TypeIdentifier::BOOL), castToNativeType: true, schema: ['type' => 'boolean']),
                'deleted' => new QueryParameter(filter: new ExactFilter(), nativeType: new BuiltinType(TypeIdentifier::BOOL), castToNativeType: true, schema: ['type' => 'boolean']),
                'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['dateTime', 'createdAt']),
            ],
        ),
        new GetCollection(
            uriTemplate: '/groups/{groupId}/items',
            uriVariables: ['groupId'],
            provider: GroupItemsProvider::class,
            description: 'Chronological items across every (non-soft-deleted) member profile of the group. Hidden / deleted items excluded, dateTime DESC, paginated 50 per page (max 200). Supports `?since=`, `?until=` and `?network=` (network identifier). 404 if the group does not belong to the authenticated client.',
            openapi: new OpenApiOperation(
                summary: 'Get all items for a group',
                parameters: [
                    new Parameter(name: 'groupId', in: 'path', required: true, schema: ['type' => 'integer']),
                    new Parameter(name: 'page', in: 'query', description: 'Page number (default: 1).', schema: ['type' => 'integer', 'default' => 1, 'minimum' => 1]),
                    new Parameter(name: 'itemsPerPage', in: 'query', description: 'Items per page (default: 50, max: 200).', schema: ['type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 200]),
                    new Parameter(name: 'since', in: 'query', description: 'Return items published after this timestamp (ISO 8601).', schema: ['type' => 'string', 'format' => 'date-time']),
                    new Parameter(name: 'until', in: 'query', description: 'Return items published before this timestamp (ISO 8601).', schema: ['type' => 'string', 'format' => 'date-time']),
                    new Parameter(name: 'network', in: 'query', description: 'Filter by network identifier (e.g. mastodon).', schema: ['type' => 'string']),
                ],
            ),
            paginationEnabled: true,
            paginationItemsPerPage: 50,
            paginationMaximumItemsPerPage: 200,
        ),
        new GetCollection(
            uriTemplate: '/timeline',
            provider: TimelineProvider::class,
            description: 'Chronological timeline of all feed items across the authenticated client\'s profiles. Defaults to the last 24 hours, paginated 50 items per page (max 200). Hidden and soft-deleted items are excluded. For incremental sync against a WordPress site etc., prefer /api/items with ?createdAt[strictly_after]=… and ?order[createdAt]=asc.',
            openapi: new OpenApiOperation(
                summary: 'Get client timeline',
                parameters: [
                    new Parameter(name: 'page', in: 'query', description: 'Page number (default: 1).', schema: ['type' => 'integer', 'default' => 1, 'minimum' => 1]),
                    new Parameter(name: 'itemsPerPage', in: 'query', description: 'Items per page (default: 50, max: 200). The legacy ?limit= parameter is accepted as a synonym for backwards compatibility.', schema: ['type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 200]),
                    new Parameter(name: 'since', in: 'query', description: 'Return items published after this timestamp (default: 24 hours ago). ISO 8601 format.', schema: ['type' => 'string', 'format' => 'date-time']),
                    new Parameter(name: 'until', in: 'query', description: 'Return items published before this timestamp. ISO 8601 format.', schema: ['type' => 'string', 'format' => 'date-time']),
                    new Parameter(name: 'network', in: 'query', description: 'Filter by network identifier (e.g. "mastodon", "bluesky", "instagram_profile").', schema: ['type' => 'string']),
                ],
            ),
            paginationEnabled: true,
            paginationItemsPerPage: 50,
            paginationMaximumItemsPerPage: 200,
        ),
        new Get(
            description: 'Returns a single feed item by ID, including the heavy raw/rawSource/parsedSource payloads (item:detail group). Returns 404 if the item belongs to a profile not linked to the authenticated client.',
            normalizationContext: ['groups' => ['item:read', 'item:detail']],
        ),
        new Post(
            securityPostDenormalize: "is_granted('PROFILE_EXCLUSIVE_EDIT', object)",
            securityPostDenormalizeMessage: 'Other clients use this profile as well, so it cannot be changed through the API.',
            description: 'Creates a new feed item.',
        ),
        new Post(
            uriTemplate: '/items/{id}/download-media',
            status: 202,
            read: true,
            deserialize: false,
            validate: false,
            processor: ItemMediaDownloadProcessor::class,
            normalizationContext: ['groups' => ['item:read']],
            description: <<<'TEXT'
            Queues a (re)download of this item's media (photos/videos) onto the server. The item is marked `mediaStatus=pending` and the files are fetched out-of-band by the `app:download-media --pending` cron, so the request returns immediately (202). Once downloaded, `photoUrls`/`videoUrl` point to the locally stored copies. Requires the item's profile to have `savePhotos` and/or `saveVideos` enabled (422 otherwise). Returns 404 if the item is not linked to the authenticated client.
            TEXT,
        ),
        new Post(
            uriTemplate: '/items/{id}/transcribe',
            status: 202,
            read: true,
            deserialize: false,
            validate: false,
            processor: ItemTranscriptionProcessor::class,
            normalizationContext: ['groups' => ['item:read']],
            description: <<<'TEXT'
            Queues a (re)transcription of this item's downloaded video onto the server. The item is marked `transcriptStatus=pending` and the transcript is generated out-of-band by the `app:transcribe --pending` cron, so the request returns immediately (202). Once done, the `transcript` field (item:detail) holds the text. Requires the item's profile to have `transcribeVideos` enabled and the item to have a downloaded video (422 otherwise). Returns 404 if the item is not linked to the authenticated client.
            TEXT,
        ),
        new Put(
            security: "is_granted('PROFILE_EXCLUSIVE_EDIT', object)",
            securityMessage: 'Other clients use this profile as well, so it cannot be changed through the API.',
            securityPostDenormalize: "is_granted('PROFILE_EXCLUSIVE_EDIT', object)",
            securityPostDenormalizeMessage: 'Other clients use this profile as well, so it cannot be changed through the API.',
            description: 'Updates an existing feed item.',
        ),
    ],
    description: 'A feed item (post, tweet, etc.) fetched from a social network profile. Items are scoped to profiles linked to the authenticated API client. The collection responses use the slim item:read group (no raw payloads). The single-item GET adds item:detail which includes raw, rawSource and parsedSource.',
    normalizationContext: ['groups' => ['item:read']],
    denormalizationContext: ['groups' => ['item:write']],
    order: ['dateTime' => 'DESC'],
    paginationItemsPerPage: 50,
)]
class Item
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    #[Groups(['item:read'])]
    #[ApiProperty(description: 'Unique identifier of the feed item.', readable: true, writable: false)]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Profile::class)]
    #[ORM\JoinColumn(name: 'profile_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    #[Groups(['item:read', 'item:write'])]
    #[ApiProperty(description: 'The profile this item belongs to. Pass as IRI, e.g. "/api/profiles/42". Items are only visible if the profile is linked to the authenticated client.')]
    private ?Profile $profile = null;

    #[ORM\Column(type: 'string', length: 255, nullable: false)]
    #[Groups(['item:read', 'item:write'])]
    #[ApiProperty(description: 'Network-specific unique identifier for this item (e.g. tweet ID, Mastodon status ID). Used for deduplication during feed fetching.')]
    private ?string $uniqueIdentifier = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['item:read', 'item:write'])]
    #[ApiProperty(
        description: 'Direct URL to the original post on the social network. Used as `<link>` in the RSS feeds and is what a WordPress consumer would link to.',
        example: 'https://mastodon.social/@example/110928301234567890',
    )]
    private ?string $permalink = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['item:read', 'item:write'])]
    #[ApiProperty(description: 'Title of the feed item, if available (e.g. for RSS/blog posts). May be null for social media posts.')]
    private ?string $title = null;

    #[ORM\Column(type: 'text', nullable: false)]
    #[Groups(['item:read', 'item:write'])]
    #[ApiProperty(description: 'The main text content of the feed item.')]
    private ?string $text = null;

    #[ORM\Column(name: 'date_time', type: 'datetime_immutable', nullable: false)]
    #[Groups(['item:read', 'item:write'])]
    #[ApiProperty(
        description: 'Publication date and time of the post on the social network itself (ISO 8601 with timezone). Stable per post — does not change after import. Use this for ordering "what was published when". For incremental polling against a moving cursor, prefer createdAt because re-discovered old posts can land at any dateTime.',
        example: '2026-05-18T08:30:00+00:00',
    )]
    private ?\DateTimeImmutable $dateTime = null;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Groups(['item:read', 'item:write'])]
    #[ApiProperty(description: 'Whether this item is hidden from public display.')]
    private bool $hidden = false;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    #[Groups(['item:read', 'item:write'])]
    #[ApiProperty(description: 'Whether this item has been marked as deleted.')]
    private bool $deleted = false;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable', nullable: false)]
    #[Groups(['item:read'])]
    #[ApiProperty(
        description: 'Timestamp when this item was first imported into the local DB (ISO 8601 with timezone). Monotonically increasing per insert, never modified. **This is the recommended cursor for incremental sync**: store the largest createdAt you have seen, then poll with `?createdAt[strictly_after]={cursor}&order[createdAt]=asc`.',
        readable: true,
        writable: false,
        example: '2026-05-18T10:00:00+00:00',
    )]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['item:detail', 'item:write'])]
    #[ApiProperty(description: 'Raw JSON response from the social network API for this item. Only included on the single-item endpoint, not in collections.')]
    private ?string $raw = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['item:detail', 'item:write'])]
    #[ApiProperty(description: 'Raw HTML source of the original page, if fetchSource was enabled on the profile. Only included on the single-item endpoint.')]
    private ?string $rawSource = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['item:detail', 'item:write'])]
    #[ApiProperty(description: 'Parsed/processed version of the source content. Only included on the single-item endpoint.')]
    private ?string $parsedSource = null;

    #[ORM\Column(type: 'json', nullable: true)]
    #[Groups(['item:read'])]
    #[ApiProperty(description: 'Relative paths to downloaded photo files. Use photoUrls for absolute URLs.', readable: true, writable: false)]
    private ?array $photoPaths = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    #[Groups(['item:read'])]
    #[ApiProperty(description: 'Relative path to the downloaded video file. Use videoUrl for the absolute URL.', readable: true, writable: false)]
    private ?string $videoPath = null;

    /**
     * Populated at serialization time by ItemMediaUrlNormalizer based on photoPaths.
     * @var list<string>
     */
    #[Groups(['item:read'])]
    #[ApiProperty(description: 'Absolute URLs of downloaded photo files. Signed and permanent, served as long as the item is neither hidden nor deleted. Use them exactly as delivered. Empty array when no photos have been downloaded.', readable: true, writable: false)]
    public array $photoUrls = [];

    /**
     * Populated at serialization time by ItemMediaUrlNormalizer based on videoPath.
     */
    #[Groups(['item:read'])]
    #[ApiProperty(description: 'Absolute URL of the downloaded video file. Signed and permanent, served as long as the item is neither hidden nor deleted. Use it exactly as delivered. Null when no video has been downloaded.', readable: true, writable: false)]
    public ?string $videoUrl = null;

    #[ORM\Column(type: 'string', length: 20, nullable: true)]
    #[Groups(['item:read'])]
    #[ApiProperty(description: 'Media download status: null, pending, downloading, completed, failed.', readable: true, writable: false)]
    private ?string $mediaStatus = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['item:read'])]
    #[ApiProperty(description: 'Error message from a failed media download attempt.', readable: true, writable: false)]
    private ?string $mediaError = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['item:detail'])]
    #[ApiProperty(description: 'Transcribed text of the downloaded video, if transcription is enabled for the profile. Only included on the single-item endpoint, not in collections.', readable: true, writable: false)]
    private ?string $transcript = null;

    #[ORM\Column(type: 'string', length: 20, nullable: true)]
    #[Groups(['item:read'])]
    #[ApiProperty(description: 'Video transcription status: null, pending, running, completed, failed.', readable: true, writable: false)]
    private ?string $transcriptStatus = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['item:read'])]
    #[ApiProperty(description: 'Error message from a failed transcription attempt.', readable: true, writable: false)]
    private ?string $transcriptError = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getProfile(): ?Profile
    {
        return $this->profile;
    }

    public function setProfile(Profile $profile): self
    {
        $this->profile = $profile;

        return $this;
    }

    public function getUniqueIdentifier(): ?string
    {
        return $this->uniqueIdentifier;
    }

    public function setUniqueIdentifier(string $uniqueIdentifier): self
    {
        $this->uniqueIdentifier = $uniqueIdentifier;

        return $this;
    }

    /** Null for stored values that are not http(s) addresses. */
    public function getPermalink(): ?string
    {
        return WebAddress::normalize($this->permalink);
    }

    public function setPermalink(?string $permalink): self
    {
        $this->permalink = WebAddress::normalize($permalink);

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

    public function getText(): ?string
    {
        return $this->text;
    }

    public function setText(string $text): self
    {
        $this->text = $text;

        return $this;
    }

    public function getDateTime(): ?\DateTimeImmutable
    {
        return $this->dateTime;
    }

    public function setDateTime(\DateTimeImmutable $dateTime): self
    {
        $this->dateTime = $dateTime;

        return $this;
    }

    public function isHidden(): bool
    {
        return $this->hidden;
    }

    public function setHidden(bool $hidden): self
    {
        $this->hidden = $hidden;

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

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getRaw(): ?string
    {
        return $this->raw;
    }

    public function setRaw(?string $raw): self
    {
        $this->raw = $raw;

        return $this;
    }

    public function getRawSource(): ?string
    {
        return $this->rawSource;
    }

    public function setRawSource(?string $rawSource): self
    {
        $this->rawSource = $rawSource;

        return $this;
    }

    public function getParsedSource(): ?string
    {
        return $this->parsedSource;
    }

    public function setParsedSource(?string $parsedSource): self
    {
        $this->parsedSource = $parsedSource;

        return $this;
    }

    public function getPhotoPaths(): array
    {
        return $this->photoPaths ?? [];
    }

    public function setPhotoPaths(?array $photoPaths): self
    {
        $this->photoPaths = $photoPaths;

        return $this;
    }

    public function addPhotoPath(string $path): self
    {
        $paths = $this->getPhotoPaths();
        $paths[] = $path;
        $this->photoPaths = $paths;

        return $this;
    }

    public function getVideoPath(): ?string
    {
        return $this->videoPath;
    }

    public function setVideoPath(?string $videoPath): self
    {
        $this->videoPath = $videoPath;

        return $this;
    }

    public function getMediaStatus(): ?string
    {
        return $this->mediaStatus;
    }

    public function setMediaStatus(?string $mediaStatus): self
    {
        $this->mediaStatus = $mediaStatus;

        return $this;
    }

    public function getMediaError(): ?string
    {
        return $this->mediaError;
    }

    public function setMediaError(?string $mediaError): self
    {
        $this->mediaError = $mediaError;

        return $this;
    }

    public function getTranscript(): ?string
    {
        return $this->transcript;
    }

    public function setTranscript(?string $transcript): self
    {
        $this->transcript = $transcript;

        return $this;
    }

    public function getTranscriptStatus(): ?string
    {
        return $this->transcriptStatus;
    }

    public function setTranscriptStatus(?string $transcriptStatus): self
    {
        $this->transcriptStatus = $transcriptStatus;

        return $this;
    }

    public function getTranscriptError(): ?string
    {
        return $this->transcriptError;
    }

    public function setTranscriptError(?string $transcriptError): self
    {
        $this->transcriptError = $transcriptError;

        return $this;
    }

    public function hasPhoto(): bool
    {
        return !empty($this->photoPaths);
    }

    public function getPhotoCount(): int
    {
        return count($this->getPhotoPaths());
    }

    public function hasVideo(): bool
    {
        return $this->videoPath !== null;
    }

    public function hasMedia(): bool
    {
        return $this->hasPhoto() || $this->hasVideo();
    }
}
