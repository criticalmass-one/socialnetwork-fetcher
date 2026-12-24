# SocialNetwork Fetcher

Symfony 8 application that fetches social media feeds from various networks and aggregates them. Originally designed to push data to the [criticalmass.in](https://criticalmass.in) API, it also supports standalone mode with a local PostgreSQL database, a web-based admin UI, and a multi-tenant REST API for external clients.

## Requirements

- PHP 8.5+
- Composer
- Docker & Docker Compose (for PostgreSQL)
- yt-dlp (optional, for video downloads and Instagram/Threads/Facebook photo extraction)
- ffmpeg + whisper.cpp CLI and a ggml model (optional, for automatic video transcription)

## Installation

```bash
git clone git@github.com:criticalmass-one/socialnetwork-fetcher.git
cd socialnetwork-fetcher
composer install
```

### Database setup

Start PostgreSQL via Docker Compose:

```bash
docker compose up -d
```

This starts a PostgreSQL 16 container with a persistent volume. The default credentials are configured in `compose.yaml` (`app` / `!ChangeMe!`).

Create and migrate the database:

```bash
php bin/console doctrine:database:create
php bin/console doctrine:migrations:migrate
```

### Configuration

Copy the environment file and adjust it:

```bash
cp .env .env.local
```

Key environment variables:

| Variable | Purpose | Default |
|---|---|---|
| `DATABASE_URL` | PostgreSQL connection string | see `compose.yaml` |
| `CRITICALMASS_HOSTNAME` | criticalmass.in API hostname | `criticalmass.in` |
| `SCRAPECREATORS_API_KEY` | ScrapeCreators API key (Instagram and Threads for profiles switched to `fetchProvider=scrapecreators`) | — |
| `SCRAPECREATORS_MIN_INTERVAL_HOURS` | Minimum hours between two ScrapeCreators fetches of one profile (`0` = none) | `24` |
| `BRIGHTDATA_API_KEY` | Bright Data API key (Instagram, Facebook pages, Threads and TikTok for profiles switched to `fetchProvider=brightdata`) | — |
| `BRIGHTDATA_MIN_INTERVAL_HOURS` | Hours between two Bright Data fetches of a profile without its own rhythm | `6` |
| `SMART_FETCH_MIN_HOURS` / `SMART_FETCH_MAX_HOURS` | Bounds of the smart fetch rhythm (`fetchMode=smart`) in hours | `3` / `72` |
| `WEB_ADMIN_USERNAME` | Web UI admin username | `admin` |
| `WEB_ADMIN_PASSWORD_HASH` | Bcrypt hash for web login | `$2y$13$changeme` |

Generate a password hash for the web admin:

```bash
php bin/console security:hash-password 'your-password'
```

Then set `WEB_ADMIN_PASSWORD_HASH` in `.env.local` to the generated hash.

### Start the dev server

```bash
symfony serve -d
```

The application is accessible at `https://127.0.0.1:8000`.

## Supported Networks

| Network | Identifier | API | Auth required |
|---|---|---|---|
| Mastodon | `mastodon` | Mastodon API v1 | No |
| Bluesky | `bluesky_profile` | AT Protocol (public) | No |
| Homepage/RSS | `homepage` | Direct RSS/Atom feed | No |
| Instagram | `instagram_profile` | via Bright Data or ScrapeCreators | Yes |
| Facebook | `facebook_page` | via Bright Data | Yes |
| Threads | `threads_profile` | via Bright Data or ScrapeCreators | Yes |
| TikTok | `tiktok` | via Bright Data | Yes |
| Twitter / X | `twitter` | not fetched (RSS.app removed) | — |

## Console Commands

### Feed fetching

```bash
# Fetch all networks
php bin/console fetch-feed

# Fetch specific networks
php bin/console fetch-feed mastodon bluesky_profile

# Fetch with options
php bin/console fetch-feed instagram_profile --count=50

# Run scheduled fetches (based on cron expressions per network)
php bin/console app:fetch-scheduled
```

`app:fetch-scheduled` is meant to run from cron every minute. It holds a lock per network
(`LOCK_DSN`, default: files in `var/lock`): a network whose previous run is still in progress is skipped
for that minute, so two runs never fetch the same profiles at once. Other due networks run
as usual. Do not wrap the cron job in a global `flock` — skipped minutes are not caught up.

A profile that cannot be fetched is recorded on the profile and does not stop the run or change
its exit code. The command only fails when the run itself is broken, e.g. when not even that state
could be stored.

#### Being told about failed cron jobs

Cron mails output, not exit codes. `bin/cron-run` runs a command silently and prints the end of its
output only when it fails; with `MAILTO` set, that is what arrives by mail:

```
MAILTO=admin@example.com
* * * * * cd /path/to/app && bin/cron-run php bin/console app:fetch-scheduled
```

Jobs that must not overlap and have no lock of their own (media download, transcription) are wrapped
in `flock` with a lock file inside the app. `-E 0` makes a skipped run count as a success. `var/lock`
has to exist. With `--pending` both commands fail if every item of the run failed or a needed
program is missing; single failures are only recorded on the item.

#### Per-profile fetch rhythm

The network's cron expression decides when a run happens; each profile's **Abrufrhythmus**
(`fetchMode`, form field or API) decides whether it takes part:

| `fetchMode` | Behaviour |
|---|---|
| `null` (default) | fetched on every run of the network |
| `smart` | interval = window ÷ number of posts in the window, clamped to a minimum and maximum (default 60 days, 3–72 h). One post a day → daily, a quiet profile → every 3 days. Window, minimum and maximum are set by admins under **Einstellungen** (`/settings`); `SMART_FETCH_MIN_HOURS`/`_MAX_HOURS` are only the defaults |
| `interval` | every `fetchIntervalHours` hours (1–720) |

The interval is counted from the last attempt, successful or not, with 15 minutes of slack so a
profile keeps its cron slot. The profile page shows the effective interval and the next due time.
For ScrapeCreators profiles with their own rhythm, `SCRAPECREATORS_MIN_INTERVAL_HOURS` no longer
applies — the rhythm replaces it. `fetch-feed --ignore-schedule` and the "fetch now" button ignore
the rhythm.

Options for `fetch-feed`:

| Option | Short | Description |
|---|---|---|
| `--count` | `-c` | Number of items per profile |
| `--fromDateTime` | `-f` | Start date filter |
| `--untilDateTime` | `-u` | End date filter |
| `--includeOldItems` | `-i` | Include already fetched items |
| `--ignore-schedule` | | Also fetch profiles with their own rhythm that are not due yet |

### Profile & network management

```bash
php bin/console network:list                          # list registered network fetchers
php bin/console feed:list                             # list all profiles
php bin/console feed:list mastodon bluesky            # list profiles by network
```

### Standalone mode (data import)

Import data from the criticalmass.in API into the local database:

```bash
php bin/console app:import-profiles                   # import profile metadata
php bin/console app:import-items -v                   # import feed items per profile
php bin/console app:import-items --network=twitter    # import only one network
php bin/console app:import-items --dry-run            # preview without writing
```

Import limits: max 5000 items per profile, batch size 200 for database writes.

### API client management

```bash
php bin/console app:client:create <name>              # create client, outputs Bearer token
php bin/console app:client:list                       # list all clients
php bin/console app:client:regenerate-token <name>    # regenerate token
php bin/console app:client:enable <name>              # enable client
php bin/console app:client:disable <name>             # disable client
```

A client marked as read-only ("Nur lesen" on its page in the Web UI) can only send `GET` requests. It does not count as a user of the profiles linked to it: the owning client can still change them, and unlinking the last owning client deactivates the profile.

### ScrapeCreators

Instagram and Threads profiles can be fetched through the [ScrapeCreators](https://scrapecreators.com) API. The switch is per profile: set **Abrufdienst** to *ScrapeCreators* in the profile form, or `"fetchProvider": "scrapecreators"` via `PATCH /api/profiles/{id}`. Needs `SCRAPECREATORS_API_KEY`.

- One request costs one credit and returns a page of posts — twelve for Instagram, pinned posts first. Usually a fetch is one request. For Instagram the fetcher turns further pages (at most four in total) while a page holds nothing older than the last successful fetch, so a profile posting more than twelve times between two fetches loses nothing; Threads has no paging. Requests for deleted or private profiles fail without being charged and are recorded as a fetch failure on the profile.
- Permalinks have the same form RSS.app delivered (`https://www.instagram.com/p/<code>`, `https://threads.net/@<name>/post/<code>`), so a switched profile updates its existing items instead of duplicating them.
- The stored `raw` payload is a compact summary (`provider`, `code`, `caption`, `owner`, `media[]` with direct picture/video URLs), not Instagram's full JSON. Photos and videos are downloaded straight from those URLs, without `yt-dlp` probing the permalink — this also works from the server, where Instagram itself is blocked. The URLs expire after a while and are refreshed with every fetch.
- **Usage & cost:** every request is recorded; the admin page **ScrapeCreators** (`/scrapecreators`) shows the live credit balance, credits and cost per day/period, the busiest accounts, and a projection from the current fetch rhythms. The price per 1,000 credits is set under **Einstellungen**.
- A switched profile is fetched at most once per `SCRAPECREATORS_MIN_INTERVAL_HOURS` (default 24), counted from its last attempt, although the network cron runs every few minutes — otherwise 50 profiles would use about 5,000 credits a day. The "fetch now" button ignores the interval. A profile with its own fetch rhythm (`fetchMode`, see above) follows that rhythm instead.

### Bright Data

Instagram profiles, Facebook pages, Threads and TikTok profiles can be fetched through [Bright Data](https://brightdata.com). Set **Abrufdienst** to *Bright Data* in the profile form, or `"fetchProvider": "brightdata"` via `PATCH /api/profiles/{id}`. Needs `BRIGHTDATA_API_KEY` and its own cron entry:

```
*/10 * * * * cd /path/to/app && bin/cron-run php bin/console app:brightdata:sync
```

```bash
php bin/console app:brightdata:sync            # import finished collections, request the profiles that are due
php bin/console app:brightdata:sync --dry-run  # list the profiles that are due
```

- A collection takes minutes, so the command never waits: one run requests all due profiles of a network at once, a later run imports the result. The "fetch now" button also only places a request.
- Billing is per returned post; rows without posts (quiet, private or deleted accounts) are not charged. Each request asks for posts since the day before the last success (at most 90 days back, 30 for a new profile), at most 100 per profile, and passes the ids of the posts we already have from that period as `posts_to_not_include`. Excluded posts are neither returned nor billed, so each post is paid once and the fetch interval does not change the cost. A profile waiting for a result is not requested again; a failed request counts as an attempt.
- Without its own rhythm (`fetchMode`) a profile is fetched every `BRIGHTDATA_MIN_INTERVAL_HOURS` hours. `app:fetch-scheduled` and `fetch-feed` skip these profiles.
- Existing items are updated, not duplicated: Instagram by permalink, Facebook by publishing time, because Facebook's `pfbid` addresses are not stable.
- Collections are kept in `bright_data_snapshot` with their record count.
- If the posts of a profile cannot be stored, the rest of the collection is imported anyway and the collection stays open for that profile only: later runs load it again without ordering it again. After 24 hours it is given up, the error is recorded on the profile and the command exits with an error once. The profile is not ordered again, because its posts are already paid for; once the cause is fixed, `app:brightdata:sync --retry-not-stored` imports them and releases the profile. If Bright Data does not answer during that run, nothing is ordered either and the command can be repeated.


### Media download

Download photos and videos for feed items. For Instagram, Threads, and Facebook, photos (including carousel/album images) are extracted in original quality via `yt-dlp`, with a fallback to the thumbnail stored with older items. Bluesky and Mastodon photos are downloaded directly from their API response (supports multiple photos per post natively). Videos are downloaded via `yt-dlp` from the item's permalink URL. For Mastodon and Bluesky, yt-dlp is only invoked when the post's raw data actually contains a video — posts without a video are skipped instead of being recorded as failed downloads.

```bash
php bin/console app:download-media                    # all profiles with savePhotos/saveVideos enabled
php bin/console app:download-media --profile=42       # specific profile
php bin/console app:download-media --pending          # process items queued via the API (mediaStatus=pending)
php bin/console app:download-media --retry-failed     # retry previously failed downloads
php bin/console app:download-media --photos-only      # only photos
php bin/console app:download-media --videos-only      # only videos (requires yt-dlp)
```

Media files are stored in `var/media/{profileId}/{itemId}/`, outside the web root; this is data, not a cache. They are delivered under signed addresses (see [Media addresses](#media-addresses)). Profiles must have `savePhotos` and/or `saveVideos` enabled (toggle in Web UI or API). When enabled, media is also downloaded automatically after each feed fetch.

Downloads can also be triggered through the REST API (see below): the trigger endpoints mark items `mediaStatus=pending` and return immediately, and the actual (slow) download is performed out-of-band by `app:download-media --pending`. Schedule that command on a cron, e.g.:

```
*/5 * * * * cd /path/to/app && bin/cron-run flock -n -E 0 var/lock/download-media.lock php bin/console app:download-media --pending
```

#### Media addresses

`MediaController` delivers a file only under a signed address and only while neither the item nor its profile is hidden or deleted; admins see everything. The API and the RSS feeds hand out permanent addresses, because page caches and feed readers keep them. The public group pages hand out addresses that end after one to two days. Changing `APP_SECRET` invalidates all of them.

Addresses without a signature, as handed out by earlier versions, keep working for items imported before `MEDIA_UNSIGNED_BEFORE` (`now` = all, empty = none).

Moving existing files out of `public/media` (no downtime, can be repeated; `public` and `var` must be on the same file system):

```bash
# 1. deploy this version; until step 3 the web server keeps delivering public/media
# 2. in .env.local: MEDIA_UNSIGNED_BEFORE="<time of the deployment in UTC, YYYY-MM-DD HH:MM:SS UTC>"
php bin/console app:media:relocate --dry-run
php bin/console app:media:relocate           # 3.
php bin/console app:media:relocate --back    # only before returning to an earlier version
```

### Video transcription

Profiles with the `transcribeVideos` flag enabled (in addition to `saveVideos`) get their downloaded videos transcribed locally via [whisper.cpp](https://github.com/ggml-org/whisper.cpp). The transcript is shown on the item detail page in the Web UI and exposed on the single-item REST endpoint. Transcription runs decoupled from the fetch/download via a `transcriptStatus` queue (`pending` → `running` → `completed`/`failed`).

```bash
php bin/console app:transcribe                        # all profiles with transcribeVideos enabled
php bin/console app:transcribe --profile-id=42        # specific profile (backfills existing videos)
php bin/console app:transcribe --item-id=99           # single item
php bin/console app:transcribe --pending              # process items queued via the API / after fetch
php bin/console app:transcribe --retry-failed         # retry previously failed transcriptions
```

Requires `ffmpeg` and the whisper.cpp CLI + a ggml model installed on the server; configure `WHISPER_CLI_PATH`, `WHISPER_MODEL_PATH` and `WHISPER_LANGUAGE` (an empty model path disables transcription). After a feed fetch, videos are queued automatically; drain the queue on a cron alongside the media download:

```
*/5 * * * * cd /path/to/app && bin/cron-run flock -n -E 0 var/lock/transcribe.lock php bin/console app:transcribe --pending
```

## Web UI

The admin interface is accessible after login at `/login`. It provides:

- **Dashboard** — Overview with network statistics (item counts per 24h/7d/31d/365d by publication date), profile/item counts, and a table of recent items
- **Networks** — CRUD for social networks (name, icon, color, cron schedule)
- **Profiles** — Searchable/filterable list with auto-fetch toggle, save photos/videos toggles, fetch status, manual fetch trigger
- **Items** — Searchable/filterable list with hide/delete toggles, media status indicators, network and profile filters, manual media download
- **Groups** — Bundle a client's profiles, read their combined timeline, and configure a public feed page (`/p/{slug}`) with content toggles and an optional password
- **Clients** — API client management (token shown once on creation), enable/disable

The frontend uses Bootstrap 5, Stimulus controllers for interactive features (toggles, AJAX pagination, search), Handlebars for client-side template rendering, and DataTables for client-side sortable tables. Assets are managed via Symfony Asset Mapper (no build step needed).

## REST API

All API endpoints under `/api/` require Bearer token authentication:

```
Authorization: Bearer <token>
```

Tokens are generated via `app:client:create`.

### Endpoints

**Profiles** (client-scoped):
- `GET /api/profiles` — List profiles linked to the authenticated client
- `GET /api/profiles/{id}` — Get single profile
- `POST /api/profiles` — Create or link an existing profile (idempotent)
- `PUT /api/profiles/{id}` — Update profile
- `PATCH /api/profiles/{id}` — Partially update a profile, e.g. toggle media storage with `{"savePhotos": true}` (Content-Type: `application/merge-patch+json`)
- `POST /api/profiles/{id}/change-identifier` — Change the profile's identifier, e.g. after an account is renamed, with `{"identifier": "https://…"}`. For RSS.app-based networks the RSS.app feed is re-linked (old feed deleted, new one created and its items imported); the profile and all previously imported items are preserved. Returns 422 if the identifier is invalid for the network or already used by another profile in the same network
- `DELETE /api/profiles/{id}` — Unlink from client; soft-deletes if no other clients remain
- `POST /api/profiles/{id}/download-media` — Queue a media (re)download for the profile's items (new + previously failed; `?force=true` re-queues all). Returns 202; requires `savePhotos`/`saveVideos` enabled (422 otherwise)
- `POST /api/profiles/{id}/transcribe` — Queue a (re)transcription of the profile's videos (`?force=true` re-transcribes all). Returns 202; requires `transcribeVideos` enabled (422 otherwise)

**Items** (client-scoped):
- `GET /api/items` — List feed items (paginated, 50 per page). Each item exposes `mediaStatus` and absolute `photoUrls`/`videoUrl` for any media stored on the server
- `GET /api/items/{id}` — Get single item
- `POST /api/items` — Create item
- `PUT /api/items/{id}` — Update item
- `POST /api/items/{id}/download-media` — Queue a media (re)download for this single item. Returns 202; requires the item's profile to have `savePhotos`/`saveVideos` enabled (422 otherwise)
- `POST /api/items/{id}/transcribe` — Queue a (re)transcription of this item's video. Returns 202; requires `transcribeVideos` enabled and a downloaded video (422 otherwise). The transcript is available in the `transcript` field on the single-item GET

Media downloads triggered via the API are processed asynchronously by the `app:download-media --pending` cron (see Media Download above). Once stored, an item's `photoUrls`/`videoUrl` point to the locally hosted files under `/media/...` instead of the original CDN URLs.

**Groups** (client-scoped): bundle a client's profiles and read their combined feed. A group belongs to exactly one client (it is *not* shared across clients like profiles are).
- `GET /api/groups` — List the client's groups (slim: includes `profileCount`, not the embedded profiles)
- `GET /api/groups/{id}` — Get a single group with its embedded `profiles`
- `POST /api/groups` — Create a group. Body: `{"name": "My Mix", "color": "#16a34a", "description": "...", "profiles": ["/api/profiles/42"]}` (all but `name` optional)
- `PUT /api/groups/{id}` — Replace a group in place (full replacement, including the `profiles` list)
- `PATCH /api/groups/{id}` — Partial update (e.g. `{"name": "Renamed"}`, Content-Type `application/merge-patch+json`)
- `DELETE /api/groups/{id}` — Delete the group (the profiles themselves stay untouched)
- `POST /api/groups/{id}/profiles` — Add profiles (idempotent). Body: `{"profileIds": [42, 43]}` *or* `{"profiles": ["/api/profiles/42"]}`
- `DELETE /api/groups/{id}/profiles/{profileId}` — Remove a single profile from the group
- `GET /api/groups/{groupId}/items` — Combined feed of all member profiles, `dateTime` DESC, paginated (50/page, max 200). Filters: `since`, `until` (ISO 8601), `network` (identifier). Hidden / soft-deleted items and items of soft-deleted profiles are excluded.
- `GET /api/feeds/groups/{id}.rss` — The same feed as RSS 2.0

  Every profile referenced when creating/updating a group or adding members must already be linked to the authenticated client (otherwise `400`); foreign or unknown groups return `404`.

  A group can also expose a **public page** (see below). The public-page settings are read/written on the same group resource: `publicPageEnabled`, `publicTitle`, `publicDescription`, `showPhotos`, `showVideos`, `showTranscript`, `showCaptions`, `timeWindowDays`, and the write-only `publicPassword` (send `""` to remove it, never returned). The response carries the generated `publicSlug`, the absolute `publicUrl`, and `publicPasswordProtected`. Enabling the page generates the slug automatically.

### Public group page

Each group can be published as an unauthenticated, mobile-first feed page at `/p/{slug}` (Instagram-style single column with photos, videos, transcripts and captions). Configure it in the group's settings in the Web UI (or via the API):

- **Enable / disable** the page and set an optional **title** and **description**.
- **Content toggles**: show photos, show videos, show video transcription, show captions.
- **Time window**: how many days back to show (empty = all).
- **Optional password**: protects the page behind an unlock form.
- The URL uses an unguessable slug; the *"Link neu erzeugen"* action rotates it (invalidating the old link).

Disabled media is filtered out server-side, so e.g. an unpublished transcript is never sent to the browser.

**Timeline**:
- `GET /api/timeline` — Chronological feed (default: last 24h, max 100 items)
  - Query params: `limit`, `since`, `until`, `network`

**Networks** (read-only):
- `GET /api/networks` — List all networks
- `GET /api/networks/{id}` — Get single network

Networks are global configuration shared by every client, so `POST`/`PUT`
on `/api/networks` are refused for Bearer-token clients (403). Create and
edit networks in the Web UI (`/networks/new`) or via a migration.

**Documentation**:
- `GET /api/docs` — Interactive OpenAPI documentation

### Multi-tenancy

Profiles are shared across clients via a join table. Each client sees only its linked profiles and their items. Creating a profile that already exists links it to the client (idempotent). Deleting a profile unlinks it; it is soft-deleted only when no clients reference it. Profiles and items are never physically deleted.

## Outbound HTTP safety

Permalinks, media URLs and profile identifiers are third-party data, so every
fetch built on them runs through `App\Http\UrlGuard` / `App\Http\SafeHttpFetcher`:
only `http(s)` without embedded credentials, no host that resolves into a
loopback/private/link-local network, every redirect hop re-checked, the
validated IP pinned for the connection, TLS verification on, and a response
size cap. URLs handed to `yt-dlp` are scheme-checked and passed after `--`; its
generic extractor is only available for direct media URLs on `cdninstagram.com`
and `fbcdn.net`. Item permalinks are only stored and returned if they are `http(s)`
addresses.

## Architecture

### Feed fetching flow

```
fetch-feed command
    |
    v
FeedFetcher (orchestrator)
    |
    +-- ProfileFetcher -----------> Load profiles (DB or API)
    |
    +-- NetworkFeedFetcher -------> Network API (fetch feed items)
    |   (Mastodon, Bluesky, ...)
    |
    +-- FeedItemPersister --------> Persist items
    |
    +-- ProfilePersister ---------> Update profile metadata + fetch timestamps
    |
    +-- MediaDownloadService -----> Download photos/videos (if profile flags set)
```

After each fetch, the profile's `lastFetchSuccessDateTime` or `lastFetchFailureDateTime`/`lastFetchFailureError` fields are updated.

### Service wiring

Network fetchers are auto-discovered: any class implementing `NetworkFeedFetcherInterface` gets tagged via `Kernel::build()` and injected into `FeedFetcher` through the `SocialNetworkFetcherPass` compiler pass. No manual service registration needed.

### Network fetcher types

- **Direct API fetchers**: `MastodonFeedFetcher`, `BlueskyFeedFetcher`, `HomepageFeedFetcher` — call the network's API directly

### Each network fetcher directory contains

```
src/NetworkFeedFetcher/YourNetwork/
    *FeedFetcher.php       — implements NetworkFeedFetcherInterface
    IdentifierParser.php   — extracts handle/username from URL identifiers
    EntryConverter.php     — converts API response to SocialNetworkFeedItem
```

### Entities

| Entity | Purpose |
|---|---|
| `Profile` | Social network profile (URL identifier, optional title, network reference, fetch metadata, savePhotos/saveVideos/transcribeVideos flags) |
| `Item` | Feed item (text, title, permalink, timestamps, hidden/deleted flags, photoPaths, videoPath, mediaStatus, transcript/transcriptStatus) |
| `Network` | Social network definition (name, icon, colors, cron expression) |
| `Client` | API client (name, Bearer token, enabled flag, linked profiles) |

### Security

- **Web UI** (`/`): Form-based login, `ROLE_ADMIN`, in-memory user via env vars
- **API** (`/api/*`): Stateless Bearer token authentication, `ROLE_API_CLIENT`
- **API docs** (`/api/docs`): Public access

## Adding a New Network Fetcher

1. Create directory `src/NetworkFeedFetcher/YourNetwork/`
2. Create `YourNetworkFeedFetcher` extending `AbstractNetworkFeedFetcher`
3. Override `getNetworkIdentifier()` if the class name doesn't follow the `{Network}FeedFetcher` pattern
4. Create `IdentifierParser` to extract handles from URL-based identifiers
5. Create `EntryConverter` to map API data to `SocialNetworkFeedItem`
6. Add tests in `tests/NetworkFeedFetcher/YourNetwork/`
7. Register the network in the database (via Web UI or migration)

No service registration needed — autoconfiguration handles it.

## Testing

```bash
bin/phpunit                                          # run all tests
bin/phpunit tests/NetworkFeedFetcher/Bluesky/        # run test directory
bin/phpunit --filter testParseHandleFormat            # run single test
```

## Tech Stack

- **Framework**: Symfony 8.1
- **PHP**: 8.5+
- **Database**: PostgreSQL 16
- **API**: API Platform 5.0
- **Frontend**: Bootstrap 5.3, Stimulus 3.2, Handlebars 4.7
- **Assets**: Symfony Asset Mapper (no build step)
- **Testing**: PHPUnit 13
- **API Docs**: NelmioApiDocBundle (OpenAPI/Swagger)

## Git Workflow

- Never commit directly to `main`. Every feature, fix, or refactoring gets its own branch.
- Never squash commits. Keep individual commits as logical, reviewable work packages so each step remains traceable.
- PRs must have appropriate labels (e.g. `bug`, `enhancement`, `AI-generated`) and be assigned to `maltehuebner`.
- PRs may only be merged after all tests have passed.
- Delete remote branches after merging.

## License

Private repository. All rights reserved.
