# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

Symfony 8.2 application (PHP 8.5) that fetches social media feeds from various networks (Mastodon, Bluesky, Instagram, Facebook, Threads, Twitter, TikTok, Homepage/RSS). Supports multi-tenancy: API clients authenticate via Bearer token and see only their linked profiles. Console commands for feed fetching, Web-UI for administration, REST API (API Platform) for client access.

Can run in two modes:
- **Upstream mode**: Fetches profiles from and pushes items to the criticalmass.in API
- **Standalone mode**: Imports data from criticalmass.in into a local database, served via Web-UI and REST API. **This is how production runs** (feeds.maltehuebner.dev); criticalmass.in no longer stores feed items itself but reads them live from this app's API.

## Commands

```bash
bin/phpunit                                          # run all tests
bin/phpunit --filter testParseHandleFormat            # run single test
bin/phpunit tests/NetworkFeedFetcher/Bluesky/         # run test directory

php bin/console fetch-feed mastodon -c 50              # fetch feeds (actual command name)
php bin/console fetch-feed bluesky_profile --count=100 # fetch specific network
php bin/console feed:list instagram_profile           # list profiles
php bin/console network:list                          # list registered fetchers
php bin/console app:fetch-scheduled                   # run scheduled fetches (cron-based, per-network lock skips networks still running; per-profile rhythm via fetchMode)
php bin/console fetch-feed instagram_profile --ignore-schedule  # also fetch profiles whose own rhythm is not due yet
php bin/console app:import-profiles                   # import profiles from criticalmass.in API (service token: CRITICALMASS_API_TOKEN)
php bin/console app:import-items -v                   # import items from criticalmass.in API
php bin/console app:import-items --network=twitter    # import only one network
php bin/console app:import-items --dry-run            # preview without writing

php bin/console app:client:create <name>              # create API client, outputs token
php bin/console app:client:list                       # list all clients
php bin/console app:client:regenerate-token <name>    # regenerate token
php bin/console app:client:disable <name>             # disable client
php bin/console app:client:enable <name>              # enable client

php bin/console app:brightdata:sync                   # import finished Bright Data collections, request due profiles (own cron)
php bin/console app:brightdata:sync --dry-run         # list due profiles without requesting

php bin/console app:download-media                    # download media for all enabled profiles
php bin/console app:download-media --profile=42       # download for specific profile
php bin/console app:download-media --pending          # process items queued via the API (mediaStatus=pending)
php bin/console app:download-media --retry-failed     # retry previously failed downloads
php bin/console app:download-media --photos-only      # only photos
php bin/console app:download-media --videos-only      # only videos

php bin/console app:media:relocate                    # move media from public/media (old place) to var/media

php bin/console app:transcribe                        # transcribe videos for all profiles with transcribeVideos enabled
php bin/console app:transcribe --profile-id=42        # transcribe a specific profile's videos
php bin/console app:transcribe --item-id=99           # transcribe a single item's video
php bin/console app:transcribe --pending              # process items queued via the API/fetch (transcriptStatus=pending)
php bin/console app:transcribe --retry-failed         # retry previously failed transcriptions
```

## Architecture

### Feed Fetching Flow

```
Command → FeedFetcher → ProfileFetcher (loads profiles)
                      → NetworkFeedFetcher.fetch() (per profile, network-specific)
                      → FeedItemPersister (persists items)
                      → ProfilePersister (updates profile metadata + fetch timestamps)
                      → MediaDownloadService (downloads photos/videos if profile flags set)
```

A failing profile never stops the run: `FeedFetcher` resets the EntityManager (Doctrine closes it after a database error), records the error on the profile and goes on. Only if that cannot be stored either, the run ends with an exception. Model items shorten identifiers over 255 characters to a hash, the direct API converters skip entries with an implausible date, and `HomepageFeedFetcher` keeps the newest `FetchInfo::getCount()` entries.

After each fetch, `FeedFetcher` updates `lastFetchSuccessDateTime` / `lastFetchFailureDateTime` / `lastFetchFailureError` on the profile. Errors caught via exception or `markAsFailed()` (e.g. invalid identifier) are both persisted.

### Service Wiring

Network fetchers are auto-discovered: any class implementing `NetworkFeedFetcherInterface` gets tagged via `Kernel::build()` and injected into `FeedFetcher` via `SocialNetworkFetcherPass` compiler pass. No manual registration needed.

### Network Fetcher Types

- **Direct API fetchers**: `MastodonFeedFetcher`, `BlueskyFeedFetcher`, `HomepageFeedFetcher` — each extends `AbstractNetworkFeedFetcher` and calls the network's API directly
- **ScrapeCreators-based fetchers**: `InstagramScrapeCreatorsFeedFetcher`, `ThreadsScrapeCreatorsFeedFetcher` — extend `ScrapeCreators\Fetcher` and read the paid ScrapeCreators API. They only take profiles with `Profile.fetchProvider = scrapecreators`.
- **No fetcher for `fetchProvider = null`** on Instagram, Threads, Facebook, Twitter and TikTok since RSS.app was removed (21.12.2026): such profiles are skipped by the fetch run. Bright Data profiles go through `app:brightdata:sync` instead. See "ScrapeCreators" below.

### Each Network Fetcher Directory Contains

- `*FeedFetcher.php` — implements `NetworkFeedFetcherInterface`, orchestrates fetching
- `IdentifierParser.php` — extracts handle/username from URL-based identifiers stored in the DB
- `EntryConverter.php` — converts API response to `SocialNetworkFeedItem`

### Entities

- **Profile** — Social network profile: `id`, `identifier` (URL), `title` (optional display name), `network` (FK), `autoFetch`, `fetchMode`/`fetchIntervalHours` (per-profile rhythm), `fetchSource`, `savePhotos`, `saveVideos`, `transcribeVideos`, `additionalData` (JSON), `deleted`/`deletedAt` (soft delete). `getDisplayName()` returns `title` if set, otherwise `identifier`.
- **Item** — Feed item: `id`, `profile` (FK), `uniqueIdentifier`, `text`, `title`, `dateTime`, `permalink`, `raw`, `hidden`, `deleted`, `photoPaths` (JSON array), `videoPath`, `mediaStatus`, `mediaError`, `transcript` (text), `transcriptStatus`, `transcriptError`. Supports soft-delete, hide toggles, media downloads, and video transcription.
- **Network** — Social network definition: `id`, `identifier`, `name`, `icon`, `backgroundColor`, `textColor`, `cronExpression`.
- **Client** — API client: `id`, `name`, `tokenHash` (SHA-256; the token itself is shown once, on creation or regeneration), `enabled`, `readOnly` (role `ROLE_API_READER`: only GET, does not count in `Profile::getOwningClients()`, so it neither keeps a profile alive nor blocks changes by its owner; for `activity`), `profiles` (ManyToMany via `client_profile` join table), `createdAt`.
- **Group** — Named bundle of a client's profiles (table `profile_group`, unique `(client_id, name)`): `id`, `name`, `description`, `color`, `client` (ManyToOne, NOT NULL — a group belongs to exactly one client, unlike shared profiles), `profiles` (ManyToMany via `profile_group_profile`), `createdAt`. Also carries the **public page** config: `publicPageEnabled`, `publicSlug` (unique), `publicPasswordHash`, `publicTitle`, `publicDescription`, `showPhotos`, `showVideos`, `showTranscript`, `showCaptions`, `timeWindowDays`. Serialization groups `group:read` (incl. `profileCount`, `publicUrl`, `publicPasswordProtected`), `group:detail` (embeds `profiles`), `group:write` (incl. write-only `publicPassword`). Used to read a combined feed per group. See "Public Group Page" below.
- **PushSubscription** (table `push_subscription`) — a browser Web Push subscription for a group's public page: `id`, `group` (FK, cascade delete), `endpoint`, `p256dh`, `auth`, `createdAt`. See "Push Notifications".
- **PublicPageEvent** (table `public_page_event`) — public-page views and outbound-link clicks, one row per group, day and link with a counter: `id`, `group` (FK, cascade delete), `type` (`view`|`click`), `url` (nullable, for clicks), `occurredAt` (start of the day), `hits`. Rows from before 24.12.2026 stand for one event each (`hits` = 1, exact time). See "Public Page Analytics".

### Outbound HTTP Safety (SSRF guard)

Most URLs this app fetches are not ours — item permalinks and media URLs come
out of third-party feed payloads, profile identifiers come in through the API.
Everything on that path goes through `src/Http/`:

- **`UrlGuard`** — allows only `http`/`https` without embedded credentials, and
  rejects hosts that resolve into loopback / private / link-local / CGNAT /
  multicast / TEST-NET ranges. `resolve()` returns the validated IP;
  `assertFetchableUrl()` is the cheap scheme-only check used for URLs handed to
  an external process. `$allowPrivateNetworks` is bound to `false` everywhere
  and only flipped to `true` in `config/services_test.yaml`.
- **`SafeHttpFetcher`** — the only way third-party URLs get fetched. It follows
  redirects **by hand** so every hop is guarded (a public URL redirecting to
  `http://127.0.0.1/` would otherwise walk straight past the check), pins the
  validated IP via HttpClient's `resolve` option, spells out
  `verify_peer`/`verify_host`, and caps the response body.
  Used by `SourceFetcher`, `Homepage\EntryConverter`, `PhotoDownloader` (also for
  the ScrapeCreators CDN photo URLs) and `MastodonFeedFetcher` (instance host from
  the profile identifier).
- **yt-dlp** (`VideoDownloader`, `YtDlpPhotoDownloader`) — the permalink is
  checked with `assertFetchableUrl()` and passed after a `--` separator, so it
  can never be read as an option (`--exec …` would be remote code execution).
  `YtDlpUrlPolicy` leaves the generic extractor on only for `cdninstagram.com` and
  `fbcdn.net` (direct video files from ScrapeCreators/Bright Data need it) and
  rejects redirect pages. `mediaError` gets a short message, the output goes to the log.
- **`WebAddress`** — `Item::setPermalink()`/`getPermalink()` turn everything that is
  not an http(s) address into null, `public_out()` turns it into `#`.
- `framework.http_client.default_options` caps redirects at 5 for every client.

### Media Download System

Profiles can opt into automatic photo/video downloads via `savePhotos` and `saveVideos` flags. Media is stored via Flysystem (local adapter at `var/media/` — data, never clear it).

- **Delivery**: `MediaController` (`/media/…`) checks a signature from `MediaUrlGenerator` plus the visibility of item and profile. `permanentUrl()` for API and RSS (consumers store them), `temporaryUrl()` for public pages. Never build `/media/` addresses by hand outside the admin UI. Unsigned addresses work for items imported before `MEDIA_UNSIGNED_BEFORE`. `app:media:relocate` moves files from the old place `public/media`; `MediaFileLocator` reads both.

- **`MediaUrlExtractor`** — extracts photo URLs from `raw` JSON (RSS.app `description_html` img tags, RSS.app `thumbnail` fallback, Bluesky `post.embed` images, Mastodon `media_attachments[]`). Supports multiple photos per item. Video URL is the item's `permalink` — for Mastodon/Bluesky only when the raw payload actually contains a video attachment/embed (posts without video are skipped instead of failing in yt-dlp); all other networks are probed blindly.
- **`PhotoDownloader`** — downloads images via HttpClient, stores as `{profileId}/{itemId}/photo_{index}.{ext}` in Flysystem
- **`YtDlpPhotoDownloader`** — extracts photos (including carousel/album images) via `yt-dlp` in original quality. Used for Instagram, Threads, and Facebook where RSS.app only provides a single thumbnail. Falls back to `PhotoDownloader` if `yt-dlp` is unavailable or returns no results.
- **`VideoDownloader`** — downloads videos via `yt-dlp` process, stores as `{profileId}/{itemId}/video.{ext}` on disk. Requires `yt-dlp` to be installed; gracefully skips if unavailable.
- **`YtDlpRunner`** — runs `yt-dlp` for both downloaders in its own directory under `var/media-incoming/`, which is always removed; only finished files are moved to `var/media`. `ulimit -f` caps every file at 100 MB, because `--max-filesize` does not cover HLS and thumbnails.
- **`MediaDownloadService`** — orchestrates downloads, manages `mediaStatus` lifecycle (`pending` → `downloading` → `completed`/`failed`). Selects download strategy per network: `yt-dlp` for RSS.app-based networks (Instagram, Threads, Facebook), direct URL download for Bluesky/Mastodon. `queueItem()`/`queueProfile()` mark items `pending` (used by the API trigger); `downloadPendingItems()` processes the queue.
- **`DownloadMediaCommand`** — CLI for bulk downloads with `--profile-id`, `--pending`, `--retry-failed`, `--photos-only`, `--videos-only` options. `--pending` drains the API-queued items.
- Auto-download triggers after feed fetch when profile has `savePhotos`/`saveVideos` enabled
- Manual download via button on item detail page (Stimulus `media_download_controller`)
- **API-triggered (re)download**: `POST /api/items/{id}/download-media` and `POST /api/profiles/{id}/download-media` (`?force=true` to re-queue all) mark items `pending` via `ItemMediaDownloadProcessor`/`ProfileMediaDownloadProcessor` (client-scoped, 202, require `savePhotos`/`saveVideos`); the actual download runs out-of-band via the `app:download-media --pending` cron. No Messenger — the queue is the `mediaStatus=pending` column.
- Item entity stores `photoPaths` (JSON array of relative paths), `videoPath` (string), `mediaStatus`, `mediaError`
- **Video-only failures** (photos saved, video failed) keep `mediaStatus=completed` with the video error in `mediaError`; the item detail page surfaces it as an amber "Video fehlgeschlagen" warning so a missing video isn't mistaken for success.
- **Instagram media is largely un-fetchable server-side** (Instagram blocks datacenter IPs); use the browser Media Upload path (see "Browser Media Upload"). Keep `yt-dlp` on the nightly channel.

### Video Transcription System

Profiles can opt into automatic transcription of downloaded videos via the `transcribeVideos` flag (only meaningful together with `saveVideos` — a video must be downloaded first). Transcription runs local via whisper.cpp, decoupled from the fetch/download run through a `transcriptStatus` queue (`null` → `pending` → `running` → `completed`/`failed`), mirroring the media-download queue.

- **`WhisperTranscriber`** (`src/Transcription/`) — low-level: extracts a 16 kHz mono WAV from the downloaded video with `ffmpeg`, then runs the whisper.cpp CLI (`-otxt`) and returns the transcript text. `isAvailable()` gracefully reports false unless the whisper binary, the model file and `ffmpeg` are all present. Configured via `$whisperCliPath`/`$whisperModelPath`/`$whisperLanguage` binds.
- **`TranscriptionService`** (`src/Transcription/`) — orchestrates the status lifecycle and persistence. `transcribe(Item)` does the work; `queueItem()`/`queueProfile()` mark items `pending` (used by the API trigger); `transcribePendingItems()` drains the queue.
- **Auto-queue**: after a video is downloaded, `MediaDownloadService::downloadMedia()` marks the item `transcriptStatus=pending` when the profile has `transcribeVideos` enabled. The actual transcription runs out-of-band via `app:transcribe --pending` (cron). No Messenger — the queue is the `transcriptStatus=pending` column, same pattern as media downloads.
- **`TranscribeCommand`** (`app:transcribe`) — CLI for bulk/targeted transcription with `--profile-id`, `--item-id`, `--pending`, `--retry-failed`. Backfills videos downloaded before the flag was enabled. Errors out cleanly if whisper.cpp/ffmpeg are unavailable.
- **API-triggered (re)transcription**: `POST /api/items/{id}/transcribe` and `POST /api/profiles/{id}/transcribe` (`?force=true` to re-queue all) mark items `pending` via `ItemTranscriptionProcessor`/`ProfileTranscriptionProcessor` (client-scoped, 202, require `transcribeVideos`; item route also requires a downloaded video).
- The transcript is shown on the item detail page (Web-UI) and exposed on the single-item API GET (`item:detail` group). `transcriptStatus`/`transcriptError` are in `item:read`.
- **Ops**: whisper.cpp binary + ggml model are a manual server-side install (see `WHISPER_*` env vars). Schedule `app:transcribe --pending` in cron alongside `app:download-media --pending`.

### ScrapeCreators (replacement for RSS.app, per profile)

RSS.app keeps deactivating Instagram feeds, so Instagram and Threads can be read through `https://api.scrapecreators.com` instead (`src/ScrapeCreators/`). Facebook and Twitter are **not** covered: in a test (11/2026) the Facebook endpoint skipped posts and the Twitter endpoint returned no retweets.

- **Switch**: `Profile.fetchProvider` (nullable string, `Profile::FETCH_PROVIDERS`) — form field "Abrufdienst", API field in `profile:read`/`profile:write`. `RssApp\Fetcher::supports()` steps aside for switched profiles, `ScrapeCreators\Fetcher::supports()` takes them.
- **`ScrapeCreators`** — HTTP client (`x-api-key`, `SCRAPECREATORS_API_KEY`), one request = one credit. `getInstagramPostsPage()` pages with `next_max_id`; Threads has no paging. Errors arrive as JSON, partly with `"success": true` and HTTP 404 (private profile) — everything with an `error` key or status ≥ 400 becomes a `ScrapeCreatorsException` and thereby a fetch failure on the profile. Failed requests are not charged.
- **Throttle**: the network cron runs every 15 minutes, a credit per request would be ~100 per profile and day. `ScrapeCreators\Fetcher::supports()` therefore declines a profile whose last attempt (success or failure) is younger than `SCRAPECREATORS_MIN_INTERVAL_HOURS` (default 24); the run then finds no fetcher and skips it. The manual fetch (`ProfileController`) builds a model profile without fetch dates and is never throttled.
- **Instagram paging** (`InstagramScrapeCreatorsFeedFetcher::loadPosts`): after the first page, further pages (`MAX_PAGES` = 4 in total) are only requested while a page holds nothing older than `lastFetchSuccessDateTime` minus one day; the first three posts of page one are ignored for that check because pinned posts can be arbitrarily old. A profile without a previous success gets one page. In prod data (60 days to 11/2026) a day with more than twelve posts per profile occurred four times, so the extra credits are rare. A failing further page keeps the earlier pages and is only logged.
- **`PostConverter`** — builds the item. The permalink deliberately has the exact form RSS.app stored (`https://www.instagram.com/p/<code>` without trailing slash, also for reels; `https://threads.net/@<name>/post/<code>`), because the persister dedupes on `uniqueIdentifier` — changing the form would duplicate every item of a switched profile. `raw` is a compact summary with `provider: scrapecreators` and `media[]` (direct CDN URLs, largest version each).
- **Media**: `MediaUrlExtractor` recognises that payload (`hasDirectMedia()`), returns the picture URLs / the video file URL, and `MediaDownloadService` skips the yt-dlp photo extraction for such items. The server can load these CDN URLs although Instagram itself blocks it. The URLs expire; every fetch rewrites `raw`, so a later retry uses fresh ones.

### Bright Data (Instagram, Facebook pages, Threads, TikTok, per profile)

`src/BrightData/`, switched by `Profile.fetchProvider = brightdata`. **New profiles default to it:** `DefaultFetchProvider` (via the `prePersist` listener `ProfileDefaultFetchProviderListener`, and on API reactivation) sets `brightdata` for Instagram, Threads, Facebook pages and TikTok when no provider was given — except links to single Facebook events or groups (`facebook.com/events/…`, `/groups/…`). Unlike the other providers it has **no NetworkFeedFetcher**: a collection takes minutes, so `app:brightdata:sync` (own cron) requests it in one run and imports it in a later one.

- **`SnapshotRunner`** — `collect()` closes finished collections, `findDue()` picks profiles (`BRIGHTDATA_MIN_INTERVAL_HOURS`, or `FetchScheduler` when `fetchMode` is set), `request()` orders one collection per network. `FeedFetcher` filters these profiles out entirely; passing them through would write back stale fetch dates.
- **`BrightDataSnapshot`** (table `bright_data_snapshot`) — stored *before* the request, so a crash or timeout never orders (and bills) twice. Open snapshots block their profiles; given up after 24 hours. A database error leaves the snapshot open too, reduced to the profiles that could not be stored (the records are paid for and loading them again is free); all others are imported in the same run. A collection that was loaded once has the status `delivered`, also after a retry; when Bright Data does not answer at the 24-hour limit it is therefore not treated as a failed order. After 24 hours it becomes `not_stored` and keeps blocking those profiles, so nothing is ordered twice, until `app:brightdata:sync --retry-not-stored`.
- **Cost guard**: billed per returned post, rows without posts are free. Start date = last success − 1 day (at most 90 days), 100 posts per profile, and the ids of posts we already have from that period go along as `posts_to_not_include` (`PostConverter::knownPostId()`: Instagram decodes the shortcode, so RSS.app items work too; Facebook reads `facebook.com/<post_id>` or `raw.id`; TikTok the number in `/video/<id>`). **Threads** rejects `posts_to_not_include` (and `url`/`num_of_posts`: it takes only `profile_url` and dates), so its overlap is billed — negligible at its volume. Excluded posts are not billed (tested 20.12.2026), so the interval (default 6 h) does not change the cost. A failed request counts as an attempt.
- **`SnapshotImporter`** — `error_code` is `dead_page` for quiet, private and deleted accounts alike; only the message ("… for the specified period") marks a quiet one as success. `lastFetchSuccessDateTime` is the time of the request. Media is queued (`mediaStatus=pending`).
- **`PostConverter`** — Instagram uses the same permalink form as RSS.app. Facebook's `pfbid` URLs are unstable: new items use `https://www.facebook.com/<post_id>` as `uniqueIdentifier`, existing ones are matched by profile and publishing second and keep theirs. Text and pictures of shared posts come from `original_post`. Threads uses RSS.app's `https://threads.net/@<name>/post/<code>`, TikTok `https://www.tiktok.com/@<name>/video/<id>`. A TikTok video entry names the post, not the expiring CDN file, so yt-dlp fetches it.

### Per-Profile Fetch Rhythm

`app:fetch-scheduled` still triggers per network cron; **`FetchScheduler`** (`src/FeedFetcher/`) then filters which of the network's profiles are due (`FeedFetcher::fetch()`, skipped with `FetchInfo::setIgnoreSchedule(true)` / `fetch-feed --ignore-schedule`).

- `Profile.fetchMode`: `null` = every network run (old behaviour), `smart` = interval from posting frequency (window ÷ item count, clamped to min/max hours; counted via `ItemRepository::countByProfileIdsSince`, one grouped query per run), `interval` = every `fetchIntervalHours` (1–720, required for that mode).
- **Smart bounds are admin settings** (`/settings`, `SettingsController`/`SettingsType`): min hours, max hours, window days (default 3/72/60). Stored in table `app_setting` (entity `Setting`, name ⇒ value) and read through **`AppSettings`** (`src/Settings/`); unsaved values fall back to `SMART_FETCH_MIN_HOURS`/`SMART_FETCH_MAX_HOURS` and 60 days. `AppSettings` also holds the ScrapeCreators price per 1,000 credits (default 1.88 $).
- Due = last attempt (success **or** failure) + interval − 15 min slack (keeps the profile in its cron slot). Never attempted = due.
- For ScrapeCreators profiles with a `fetchMode`, `ScrapeCreators\Fetcher::isDue()` steps aside — the rhythm replaces `SCRAPECREATORS_MIN_INTERVAL_HOURS`. **Credit trap:** `smart` can fetch an active ScrapeCreators profile every 3 h (8 credits/day).
- The manual "fetch now" button bypasses `FeedFetcher` and is never held back. Form fields "Abrufrhythmus"/"Intervall (Stunden)"; the profile page shows effective interval and next due time. API: `fetchMode`/`fetchIntervalHours` in `profile:read`/`profile:write`.

### ScrapeCreators Usage & Cost

- Every API request is recorded in `scrape_creators_request` (entity `ScrapeCreatorsRequest`) by **`ScrapeCreatorsUsageRecorder`** — a plain DBAL insert from `ScrapeCreators::request()`, independent of the fetch run's EntityManager, errors only logged. `credits` = 1 for success, 0 for failures (not charged). The free `/v1/account/credit-balance` call (`getCreditBalance()`) is not recorded.
- Admin page `/scrapecreators` (`ScrapeCreatorsController`, **`UsageOverview`**): live balance (+ days it lasts), credits/cost per period, per day (30 days), top handles, and a projection of credits/day from the current profile rhythms (default mode = `SCRAPECREATORS_MIN_INTERVAL_HOURS`). Cost = credits × the price setting. Only requests since this table exists are counted.

### Changing a Profile Identifier

When an account is renamed (e.g. a new Instagram username), the profile's `identifier` can be changed while preserving the profile row and all its items.

- **`IdentifierChanger`** (`src/Profile/`) — shared orchestration: validates the new identifier (non-empty, matches `Network.profileUrlPattern`, not already used by another profile in the same network — throws `IdentifierChangeException` otherwise), sets it, flushes. Returns whether the identifier changed.
- **Web UI**: "Identifier ändern" card on the profile show page → `POST /profiles/{id}/change-identifier` (`ProfileController::changeIdentifier`).
- **API**: `POST /api/profiles/{id}/change-identifier` (body `{"identifier": "…"}`) via `ProfileChangeIdentifierProcessor` (200, client-scoped; 422 on invalid/duplicate identifier). The generic `PATCH`/`PUT` change `identifier` as a plain field without the duplicate check.

### Public Group Page

A group can expose an unauthenticated, mobile-first feed page (Instagram-style
single column) at `/p/{publicSlug}`, configurable per group.

- **`Group` public-page fields** (see the entity above): `publicPageEnabled` gates reachability, `publicSlug` (unique, unguessable) is the URL token, `publicPasswordHash` an optional password, `publicTitle`/`publicDescription` the heading, `showPhotos`/`showVideos`/`showTranscript`/`showCaptions` the content toggles, `timeWindowDays` the look-back window (null = all).
- **`PublicSlugGenerator`** (`src/Group/`) — 16-char base62 slug, collision-checked against `public_slug`. A slug is generated automatically the first time the page is enabled (Web-UI controller and API processor); it is never overwritten on later edits and can be rotated via the regenerate action.
- **`PublicGroupController`** (`/p/{slug}`, no auth) — `page` renders the feed, `more` returns the next infinite-scroll fragment, `unlock` handles the password gate (at most 10 attempts per visitor and group in 15 minutes; the session keeps a fingerprint of the password hash, so a new password locks the page again). **Media/caption exposure is decided server-side** in `buildViewItems()` — disabled photos/videos/transcripts never reach the browser. Uses `ItemRepository::findPaginatedForPublicGroup()` / `countForPublicGroup()` (live members, hidden/deleted excluded, optional time window). 404 when the group is missing or its page is disabled.
- **Security**: `/p/` is opened as `PUBLIC_ACCESS` in `security.yaml` (before the admin catch-all). Password-protected pages are gated purely in the controller via a session flag — no user/login system.
- **Rendering**: standalone Twig under `templates/public/` (`base` with its own light/dark CSS, `group`, `_cards`, `_card`, `password`), a dedicated `public` importmap entrypoint (`assets/public.js`) that boots only the `public_feed` Stimulus controller (infinite scroll, "… mehr" caption clamp, `playVideo` action), and Twig filters/functions in `src/Twig/`: `public_linkify` (escapes then linkifies URLs/hashtags/mentions), `public_profile_name` (shows the profile title, else the handle derived from the identifier, not the full URL), `public_out(group, url)` (see Analytics).
- **Card behaviour**: profile name/avatar, photos, the post **date/time**, and the collapsible profile list all link to the original post/network via `public_out` (counted clicks). **Videos do not autoplay** — the cover links to the Instagram post; a separate "Video hier abspielen" button (`playVideo`) reveals the local `<video>`. The header shows a collapsible "N Profile in dieser Gruppe" list (live members, linked to their network pages).
- **Admin Web-UI**: "Öffentliche Seite" section in `GroupType` (enable, title, description, time window, content toggles, optional password with a remove toggle — a blank password field keeps the existing one), a status/URL card on the group show page, and `POST /groups/{id}/regenerate-slug`.
- **REST API**: the public-page fields are in `group:read`/`group:write`; `publicPassword` is write-only (hashed by the entity, never returned) and `publicUrl` is a computed absolute URL added by `GroupPublicUrlNormalizer`. Enabling the page via POST/PUT/PATCH auto-generates the slug; PUT preserves the non-writable slug.

### Public Page Analytics

Admin-only view/click statistics for public group pages, backed by the
`PublicPageEvent` table (one counter row per day; always sum `hits`, never count rows).

- **`PublicPageAnalytics`** (`src/PublicPage/`) — `recordView(Group)`, `recordClick(Group, url)`, and `summary(Group)` (total views/clicks, views in the last 7/30 days, top clicked links). Uses `PublicPageEventRepository`.
- **Views**: `PublicGroupController::page` records a view on every `GET /p/{slug}` (server-side, counts every hit).
- **Clicks**: outbound links are rewritten by the `public_out(group, url)` Twig function to `GET /p/{slug}/go?u=<url>&s=<sig>`. `trackOutbound` verifies the HMAC signature (`OutboundLinkSigner`, keyed by `%kernel.secret%`), records the click, and 302-redirects to the target. The signature prevents the redirect from being an open redirect; an invalid signature redirects to the public page without recording. This replaced an earlier `sendBeacon` approach that ad-blockers silently dropped.
- **Display**: `GroupController::show` computes the summary only when `is_granted('ROLE_ADMIN')` and passes it as `stats`; the group show page renders a "Statistik (nur Admin)" card. Client-token users don't see it.

### Push Notifications

Web Push for public group pages is **fully implemented but the public-page
subscribe button is currently hidden** (removed from `templates/public/group.html.twig`
pending rework; backend + endpoints stay in place). Re-enable by re-adding the
`data-controller="push-subscribe"` button block.

- **`src/Push/`** — `WebPushSender` (minishlink/web-push + VAPID; prunes expired 404/410 subscriptions; no-op without VAPID keys), `GroupPushNotifier` (accumulates new-item counts per public group during a fetch run, dispatches one bundled notification per group — "3 neue Beiträge …"), `WebPushSenderInterface`.
- **Failures stay contained**: every subscription is sent on its own and an unusable one is skipped; `dispatch()` logs errors instead of stopping the fetch run.
- **Trigger**: `FeedFetcher` records the per-profile new-item delta (`FeedItemPersisterInterface::getNewCount()`) and calls `GroupPushNotifier::dispatch()` at the end of the run (bundled-per-fetch).
- **Endpoints** (public, under `/p/`): `POST /p/{slug}/push/subscribe` + `/unsubscribe`. `subscribe` checks endpoint and keys (`PushEndpointPolicy`, `PushKeyPolicy`), allows 20 requests per visitor and hour and 500 subscriptions per group, and answers 404 without VAPID keys. Service worker served as a static file at `public/push-sw.js` (root scope covers `/p/`). Stimulus `push_subscribe_controller`. VAPID keys via `VAPID_*` env (empty disables push); `DEFAULT_URI` drives absolute notification links from the fetch cron.

### Browser Media Upload & Chrome Extension

Instagram media **cannot be downloaded server-side** — Instagram returns 404/"empty
media response" for `/p/` posts from datacenter IPs even with valid cookies (only
Facebook videos download reliably; keep `yt-dlp` on the **nightly** channel). The
workaround pushes media in from a logged-in browser (residential IP).

- **`MediaUploadController`** — `POST /media-upload` (bearer `MEDIA_UPLOAD_TOKEN`, opened as `PUBLIC_ACCESS`, token checked in the controller). Attaches an uploaded video/photos to the item matching the given `permalink` (matches `/p/`, `/reel/`, `/reels/`, `/tv/` forms and trailing slash), marks `mediaStatus=completed`, and queues transcription for videos on transcribe-enabled profiles. If no item exists yet, it **creates one** from the posted `author` (matched to a profile via `ProfileRepository::findOneByAccountName`), `text` and `dateTime`, using the permalink as `uniqueIdentifier` so a later RSS.app fetch dedupes instead of duplicating. Stores files via the Flysystem media storage.
- **`browser-extension/`** (Manifest V3) — on an Instagram post page, resolves the media via Instagram's own API (`api/v1/media/{id}/info/`, media id derived from the shortcode, `X-IG-App-ID`; falls back to `og:`/page-JSON), downloads the bytes with the browser session and uploads them to `/media-upload`. Options page holds the token (`chrome.storage.local`); the app URL is fixed in `settings.js`. See `browser-extension/README.md`.

### Creating Profiles & Network Detection

- **New-profile form** (`/profiles/new`): only the identifier is required. The numeric `id` (not auto-generated — imported profiles keep their criticalmass.in id) is assigned via `ProfileRepository::findNextFreeId()`, and the network is auto-detected via **`NetworkDetector`** (`src/Profile/`), which matches the identifier against each `Network.profileUrlPattern` — the catch-all `homepage` network is only a fallback so real Instagram/Facebook/... URLs resolve to their actual network. Ambiguous/unknown → the network dropdown stays available for a manual pick.

### Serializer

Custom `App\Serializer\Serializer` (not Symfony's framework serializer). Uses `NullableDateTimeNormalizer` to handle null values and Unix timestamps from the API. CamelCase-to-snake_case name conversion. `SKIP_NULL_VALUES` on serialization.

### Multi-Tenancy (Client System)

- `Client` entity authenticates via Bearer token (`Authorization: Bearer <token>`)
- Profiles are shared between clients via `client_profile` join table (ManyToMany)
- Writing is stricter than reading: a client may change a profile or its items (PUT/PATCH, change-identifier, POST/PUT items) only while it is the profile's only client (`ExclusiveProfileVoter`), otherwise 403. `rssAppFeedId` is read-only in the API
- `PUT /api/yt-dlp-cookies` is open only to the client named in `YT_DLP_COOKIES_CLIENT` (empty = nobody)
- yt-dlp URLs pass `YtDlpUrlPolicy`: hosts outside its platform list run without the generic extractor. A new video platform has to be added there
- API endpoints (`/api/*`) are client-scoped via custom State Providers/Processors
- POST a profile: creates or links existing profile (idempotent), reactivates soft-deleted profiles
- DELETE a profile: unlinks from client; soft-deletes (`deleted=true`) when no clients remain
- Profiles and items are never physically deleted — historical data is preserved
- CLI commands and feed fetching run system-wide, no client context
- Security: `ApiTokenAuthenticator` + `ClientTokenUserProvider`, stateless firewall for `/api/*`

### Web UI

- **Authentication**: Form login at `/login`, in-memory admin user via `WEB_ADMIN_USERNAME`/`WEB_ADMIN_PASSWORD_HASH` env vars, implemented in `WebUserProvider`
- **Controllers**: `DashboardController`, `NetworkController`, `ProfileController`, `ItemController`, `ClientController`, `GroupController`, `LoginController`, `MediaUploadController` (browser media upload). `PublicGroupController` serves the unauthenticated public group page at `/p/{slug}` (see "Public Group Page").
- **Login**: form login also offers "Angemeldet bleiben" — signature-based `remember_me` on the `main` firewall (30 days, no DB table), issued only when the `_remember_me` checkbox is sent.
- **Passkeys** (`web-auth/webauthn-symfony-bundle`, needs `ext-gmp` or `ext-bcmath`): the admin can also log in with a passkey; password and client-token login are unchanged. Managed at `/settings/passkeys` (`PasskeyController`). The bundle serves the ceremonies: `/login/passkey[/options]` (login) and `POST /settings/passkeys[/options]` (add).
  - **Admin only.** Client-token users must never see, add or remove passkeys: `ROLE_ADMIN` on `/settings/passkeys`, and `PasskeyUserEntityRepository` knows only the configured admin. `PasskeyWebTest` covers it.
  - There is no user entity. Every passkey carries the fixed handle `PasskeyUserEntityRepository::USER_HANDLE`. **Never change that handle or `WEBAUTHN_RP_ID`** once passkeys exist: they would all stop working. `WEB_ADMIN_USERNAME` may change.
  - The login throttling does not cover the passkey (`LoginThrottlingExceptPasskeys`), so wrong passwords never lock it.
  - **Autofill and Safari:** the login's e-mail field has `autocomplete="username webauthn"` and the page starts a `mediation: 'conditional'` request on load, so browsers and password managers (1Password) offer the passkey right in the field. The button's options are fetched in advance because Safari only opens the dialog when it directly follows the click; the server keeps every set of options until it is used. Fetch the prefetched and the autofill options **one after the other**: without a session, parallel requests each create their own and one set of options is lost (401). The button aborts the autofill request first, since only one WebAuthn request may run at a time. Code: `assets/controllers/passkey_login_controller.js` and `passkey_register_controller.js`. Not yet checked on real devices (Safari, iPhone, 1Password) as of 2026-12-21.
- **Frontend stack**: Bootstrap 5.3, Stimulus controllers, Handlebars templates, Symfony Asset Mapper (no build step)
- **Stimulus controllers** (`assets/controllers/`): `profile_list_controller` (also drives sorting — see below), `item_list_controller`, `profile_fetch_controller`, `profile_toggle_controller`, `toggle_controller`, `confirm_controller`, `flash_controller`, `media_download_controller`, `searchable_select_controller` (Tom Select on `<select>` carrying `data-controller="searchable-select"`, e.g. the group profile picker — searches label + per-option `data-title`/`data-identifier`), `push_subscribe_controller` (public page), `public_feed_controller` (public group page, separate `public` importmap entrypoint).
- **Profile list** (`/profiles`): AJAX search + network/status filters **and a sort dropdown** (`ProfileRepository::findPaginated($sort)`: `identifier`, `fetch_desc`/`fetch_asc` by `lastFetchSuccessDateTime`, `created_desc`/`created_asc` by `createdAt`; date sorts keep NULLs last on both MySQL and PostgreSQL via a `HIDDEN` flag).
- **Group profile membership**: the `GroupType` profiles field uses the searchable select; on save `GroupController::reconcileGroupProfilesWithClient` auto-links an admin-added profile to the group's client (client-token users stay restricted to their own profiles), so the group ⊆ client invariant holds.
- **Security headers**: `SecurityHeadersSubscriber` sets them for every response. Public pages (`/p/…`) may be embedded by other sites, everything else may not. The full CSP is report-only. Static files get `nosniff` from `public/.htaccess`.
- **Fonts and icons are served locally**: Font Awesome and Inter come through `importmap.php`; no template or stylesheet loads from a CDN. Font Awesome is linked with `asset()` in both base templates because the password page has no JavaScript.
- **RSS output** (`FeedController`): `App\Rss\ItemContentRenderer` escapes the plain texts and sanitizes the HTML of `homepage` and `mastodon` items (sanitizer `feed_item`). A new network that delivers HTML has to be added there.
- **CSS**: Custom design system in `assets/styles/app.css` (dark sidebar, stat cards, network cards, data tables)
- **AJAX patterns**: Profile and item lists use Stimulus + Handlebars for client-side rendering with AJAX pagination, search, and filtering. Controllers return JSON when `X-Requested-With: XMLHttpRequest` header is present.

### REST API (API Platform)

- All endpoints under `/api/` require Bearer token (except `/api/docs`)
- Profiles, items: client-scoped via custom State Providers/Processors
- Timeline endpoint: `GET /api/timeline` (chronological feed, filters: limit, since, until, network)
- `PATCH /api/profiles/{id}` (merge-patch): partial profile update, e.g. toggle `savePhotos`/`saveVideos`
- `POST /api/profiles/{id}/change-identifier`: change a profile's identifier (body `{"identifier": "…"}`), re-linking the RSS.app feed for RSS.app networks (200, client-scoped, `ProfileChangeIdentifierProcessor`). See "Changing a Profile Identifier" below
- `POST /api/profiles/{id}/download-media` and `POST /api/items/{id}/download-media`: queue media (re)download (202, client-scoped, drained by `app:download-media --pending`)
- `POST /api/profiles/{id}/transcribe` and `POST /api/items/{id}/transcribe`: queue video (re)transcription (202, client-scoped, require `transcribeVideos`, drained by `app:transcribe --pending`)
- Groups: full CRUD `GET/POST/PUT/PATCH/DELETE /api/groups[/{id}]` (writes via `ClientScopedGroupProcessor`, GET scoped by `ClientScopedGroupExtension`). Membership convenience routes `POST /api/groups/{id}/profiles` + `DELETE /api/groups/{id}/profiles/{profileId}` in `GroupMembershipController`. Combined feed `GET /api/groups/{groupId}/items` via `GroupItemsProvider` (filters since/until/network, excludes hidden/deleted), plus RSS at `GET /api/feeds/groups/{id}.rss`. Public-page settings (incl. write-only `publicPassword`, computed `publicUrl`) are read/written on the same resource — see "Public Group Page". Referenced profiles must belong to the client (400); foreign groups 404.
- Networks: read access for every client (`GET` with any valid token; without a token `/api/networks` answers 401 like the rest of `/api`). Writes are not restricted to admins until #147 is merged.
- Collection filters are declared as `parameters: [... => new QueryParameter(filter: ...)]` on the main `GetCollection` of `Item`/`Profile`/`Group` (the legacy `#[ApiFilter]` attribute is deprecated since API Platform 4.4). Relation filters (`profile`, `profile.network`, `network`, `profiles`) use `App\Doctrine\Filter\IriOrIdFilter`, which accepts an IRI or a plain numeric id.
- OpenAPI docs at `/api/docs`

## Adding a New Network Fetcher

1. Create directory `src/NetworkFeedFetcher/YourNetwork/`
2. Create `YourNetworkFeedFetcher` extending `AbstractNetworkFeedFetcher`
3. Override `getNetworkIdentifier()` if class name doesn't follow `{Network}FeedFetcher` pattern
4. Create `IdentifierParser` (profiles in DB use URLs as identifiers)
5. Create `EntryConverter` to map API data to `SocialNetworkFeedItem`
6. Add tests in `tests/NetworkFeedFetcher/YourNetwork/`
7. Register the network in the database (via Web UI at `/networks/new` or migration)

No service registration needed — autoconfiguration handles it.

## Git Workflow

- Never commit directly to `main`. Every feature, fix, or refactoring gets its own branch — **create the branch (`git checkout -b <name> main`) as the first step, before any edit** (it is easy to keep editing on `main` after a `git checkout main && git pull`).
- Never squash commits. Keep individual commits as logical, reviewable work packages so each step remains traceable. Merge PRs with `--merge` (or rebase), never `--squash`.
- PRs must have appropriate labels (e.g. `bug`, `enhancement`, `AI-generated`) and be assigned to `maltehuebner`.
- PRs may only be merged after all tests have passed (`bin/phpunit`).
- Delete remote branches after merging.
- **Deploy** = `git pull` on `main` on the server; new PHP classes need `composer dump-autoload --classmap-authoritative`, JS/asset changes need `asset-map:compile` (+ `importmap:install` for new packages), migrations need `doctrine:migrations:migrate --env=prod`, then always `cache:clear --env=prod`.

## Documentation

Keep `README.md` up to date when adding new networks, commands, or changing project structure.

## Standalone Mode (Import Commands)

The app can run as a standalone instance that imports data from the criticalmass.in API into a local database:

- `app:import-profiles` — imports profile metadata
- `app:import-items` — imports feed items per profile (paginated API, batch DB writes)
  - `MAX_ITEMS_PER_PROFILE = 5000` prevents stalling on profiles with excessive items
  - Uses `BATCH_SIZE = 200` for EntityManager flush/clear cycles

## Environment Variables

Key vars in `.env`: `CRITICALMASS_HOSTNAME` (API base URL), `WEB_ADMIN_USERNAME`, `WEB_ADMIN_PASSWORD_HASH`, `DATABASE_URL`, `WHISPER_CLI_PATH`/`WHISPER_MODEL_PATH`/`WHISPER_LANGUAGE` (video transcription; empty model path disables it), `YT_DLP_COOKIES_FILE`. Added since: `DEFAULT_URI` (absolute URLs in CLI/cron contexts — set to the public origin; drives `framework.router.default_uri`), `VAPID_PUBLIC_KEY`/`VAPID_PRIVATE_KEY`/`VAPID_SUBJECT` (web push; empty disables it), `MEDIA_UPLOAD_TOKEN` (bearer for `POST /media-upload`; empty disables the endpoint), `WEBAUTHN_RP_ID`/`WEBAUTHN_ORIGIN` (passkeys: hostname and full origin of the Web UI), `SCRAPECREATORS_API_KEY` (ScrapeCreators fetchers; empty makes switched profiles fail with a clear message), `BRIGHTDATA_API_KEY` (same for Bright Data). Real secrets live in `.env.local` (prod) / `.env.test` uses dummies. Binds are in `services.yaml` (`$criticalmassHostname`, `$vapidPublicKey`, `$mediaUploadToken`, `$appSecret` = `%kernel.secret%`, …).

## Local Development

See „Lokale Entwicklung“ below — a fresh database can **not** be built with `doctrine:migrations:migrate` alone.

---

# Erkenntnisse aus Entwicklung und Betrieb (Stand 11.12.2026)

Die Abschnitte oben beschreiben den Code. Hier steht, was man nicht aus dem Code ablesen kann: Fallen,
Entscheidungen und der aktuelle Stand. **Server-Interna wie Pfade, Benutzer, Crontab und Zahlen aus der
Produktion stehen bewusst nicht hier, weil dieses Repo öffentlich ist.** Sie stehen in der nicht versionierten
`CLAUDE.local.md` neben dieser Datei.

## Drei Datenbank-Plattformen

| Umgebung | Plattform | Quelle |
|---|---|---|
| Produktion | **MariaDB 10.6** (Plesk) | `DATABASE_URL` in der `.env.local` auf dem Server |
| lokal | PostgreSQL 16 (Docker, `compose.yaml`) | Symfony CLI setzt den Port |
| Tests | SQLite (`.env.test`) | `var/data_test.db` |

- **Die Produktion läuft auf MariaDB, nicht auf PostgreSQL.** Andere Notizen im Umfeld behaupten Letzteres;
  das stimmt nicht (am 11.12.2026 am Server nachgesehen).
- **Migrationen nur über die Schema-API** schreiben (`$schema->createTable()`, `$table->addColumn()`), nicht
  per `addSql('CREATE TABLE …')`. Nicht erlaubt in rohem SQL, weil es auf MariaDB bricht:
  `GENERATED BY DEFAULT AS IDENTITY`, `TIMESTAMP(0) WITHOUT TIME ZONE`, `COMMENT ON COLUMN`, `ILIKE`, `::`-Casts.
- **Es gibt keine Anfangs-Migration.** Das Schema entstand ursprünglich per `doctrine:schema:create`; die erste
  Migration (`Version20260214120000`) ist schon ein `ALTER`. Auf einer leeren DB scheitert `migrate` mit
  „relation/table 'profile' does not exist“ (siehe „Lokale Entwicklung“).
- In der Produktion wurden die Migrationen bis `Version20260316152552` nur per
  `doctrine:migrations:version --add` registriert, nicht ausgeführt. Seitdem laufen sie normal; Stand 11.12.2026
  sind 14 von 14 ausgeführt, ohne verwaiste Einträge.
- **Meldet eine Migration in der Produktion „column already exists“ oder „can't drop column“:** Zuerst den
  tatsächlichen Zustand über `information_schema` prüfen. Ist die Änderung schon drin, die Migration per
  `doctrine:migrations:version 'DoctrineMigrations\VersionXXX' --add` als erledigt markieren.
- **Abfragen portabel halten:** Bei Datumssortierung stehen NULL-Werte auf beiden Plattformen hinten (über ein
  `HIDDEN`-Feld, siehe `ProfileRepository::findPaginated`). `LIKE` unterscheidet in PostgreSQL Groß- und
  Kleinschreibung, in MariaDB (Collation) nicht. Ein lokaler Test findet dann also weniger als die Produktion.
- **DQL-Fehler zeigen Unit-Tests nie**, weil DQL erst vom EntityManager geparst wird. Repository-Methoden
  brauchen einen `KernelTestCase`.

## Profil-IDs: zugewiesen, nicht generiert

- `Profile.id` ist **zugewiesen**: Importierte Profile behalten ihre criticalmass.in-ID
  (`app:import-profiles`), alle anderen Anlagewege (Formular, API) nehmen `ProfileRepository::findNextFreeId()`.
  Die beiden ID-Räume können kollidieren. `app:import-profiles` stürzte deshalb mit `Duplicate entry … for
  PRIMARY` ab; PR #130 behebt den Absturz.
- Die saubere Lösung (echte Auto-ID und eine eigene, eindeutige Spalte `criticalmass_id`) liegt auf dem Zweig
  `feature/decouple-profile-id-from-criticalmass`. Er ist **nur lokal und nicht gepusht**, die Migration
  `Version20260723120000` ist auf keiner der beiden Plattformen getestet. Das ist nicht dringend: Der API-Anlageweg
  funktioniert.
- **Schreibvarianten derselben URL erzeugen Dubletten** (`instagram.com` gegenüber `www.instagram.com`,
  abschließender Schrägstrich). Ein POST mit der anderen Schreibweise legt ein zweites Profil an. Vor Massenanlagen nach beiden Varianten suchen.

## Clients: Wer nichts verknüpft hat, sieht nichts

- Die API ist **je Client eingeschränkt** (`client_profile`). Fehlt die Verknüpfung, liefert die API eine
  gültige, aber **leere** Antwort. Der größte Abnehmer, criticalmass.in, fängt Fehler und leere Antworten still ab.
  Bei „es kommen keine Beiträge an“ deshalb **zuerst die Verknüpfung prüfen** und erst danach den Abruf.
  So war es 2026: Fast alle Profile existierten, hingen aber nur am Client von `activity`.
- criticalmass.in verknüpft per `criticalmass:social-network:migrate-to-feeds` (POST je Profil, idempotent).
  Der Befehl **überspringt Profile, die schon eine `feedsProfileId` tragen**. Fehlt dort nur die Verknüpfung,
  muss sie hier nachgezogen werden.
- **Testsuites anderer Apps schreiben in die Produktion:** Die API-Tests von criticalmass.in und activity
  benutzen einen echten Token. Daher stammen die `test_profile_*`-Profile. Nicht als echte Profile behandeln.
- Profile und Beiträge werden **nie physisch gelöscht** (Soft-Delete). Das gilt auch für Datenpflege von Hand:
  deaktivieren (`auto_fetch = 0`, `deleted = 1`), nicht `DELETE`.

## Abrufplanung

- `app:fetch-scheduled` läuft **jede Minute** und prüft je Netzwerk `Network.cronExpression`
  (`isDue($now)`). Netzwerke **ohne** `cronExpression` werden nie geplant abgerufen (z. B. `facebook_event`,
  `telegram_chat`, `whatsapp_chat`). Das ist so gewollt, nicht kaputt.
- **Sperre je Netzwerk** (PR #134, `symfony/lock`, `LOCK_DSN`, Sperrdateien in `var/lock`): Läuft ein Netzwerk noch, wird es in
  dieser Minute übersprungen. **Die Cron-Zeile nie in ein globales `flock` packen.** Verpasste Minuten
  holt niemand nach, Instagram und Threads fielen sonst hinter langen Facebook-Läufen aus.
- `autoFetch = false` wird seit PR #141 auf allen Abrufwegen beachtet.
- **Zustand richtig lesen:** `lastFetchSuccessDateTime` wird bei jedem Lauf überschrieben. Gesunde Profile tragen
  also alle den letzten Lauf, ein alter Erfolgsstempel heißt „schlägt seitdem fehl“. Zahlen von vor PR #135
  (01.11.2026) schönen die Lage: Profile ohne RSS.app-Feed sprangen jeden zweiten Lauf zurück auf „Erfolg“.

## RSS.app — entfernt am 21.12.2026

Das Abo lief am 21.12.2026 aus. Code, Befehle (`app:rssapp:*`, `app:import-rssapp-profiles`), Admin-Seiten,
`RSS_APP_*` und die Spalte `profile.rss_app_feed_id` sind weg (Sicherung der Feed-IDs auf server2 unter
`/root/datenpflege-20261221/`). Ältere Beiträge tragen weiter RSS.app-Rohdaten in `raw`; `MediaUrlExtractor` liest
sie noch, und die Permalinks der neuen Anbieter haben bewusst dieselbe Form, damit nichts doppelt angelegt wird.
Profile mit `fetch_provider = NULL` auf Instagram, Threads, Facebook, Twitter und TikTok werden nicht mehr abgerufen.
Aufräumaktionen von früher stehen in `docs/profile-migrations/`.

## Abschied von RSS.app: Bright Data

**Stand 20.12.2026, abends: umgestellt.** Alle aktiven Instagram-Profile (auch die 52 von ScrapeCreators) und alle
echten Facebook-Seiten laufen über Bright Data (PR #156, #157). Erster Lauf: 52 Profile, 358 Beiträge nachgeholt, Medien
vom Server ladbar. Veranstaltungs- und Gruppen-Links in `facebook_page` werden seit dem Ende von RSS.app nicht mehr abgerufen.

Bright Data hat Instagram und Facebook übernommen, statt dass ein ScrapeCreators-Paket gekauft wurde.
Im Test lieferte es 57 von 59 Facebook-Beiträgen (20 Seiten) und 67 von 72 Instagram-Beiträgen (20 Profile); fast
alle Lücken lagen nur an der Testgrenze je Profil. 5.000 Datensätze im Monat sind frei, danach 1,50 $ je 1.000.
Antworten ohne Beiträge (ruhige, private, gelöschte Konten) werden nicht berechnet: Am 20.12.2026 zählte Bright Data genau die gelieferten Beiträge als abrechenbar (277), die 10 Fehlerzeilen nicht.

- Die ScrapeCreators-Credits sind seit dem 18.11.2026 aufgebraucht; die 52 Profile sind seit dem 20.12. bei Bright Data,
  die Lücke ist nachgeholt.
- **Profil-URLs ohne `www`:** Bright Data schreibt die Profiladresse in Beitragszeilen in eigener Schreibweise zurück
  (`https://www.instagram.com/name/`). Die Zuordnung ignoriert deshalb Schema, `www.`/`m.` und Schrägstrich (PR #157).
- Von den 1.231 Profilen in `facebook_page` sind 1.057 Links auf einzelne Veranstaltungen. Nur 174 sind echte Seiten.
  **Veranstaltungs-Links nie auf Bright Data umstellen.**
- **Threads und TikTok** (Test 20.12.2026): 8 von 8 bzw. 9 von 9 Beiträgen, Kennungen und Zeiten identisch mit dem Bestand.
  Threads-Dataset: `discover_by=profile` mit `profile_url`, ohne Ausschlussliste.
- **Entscheidung 21.12.2026: Twitter/X, Facebook-Gruppen sowie Gruppen- und Veranstaltungs-Links unter `facebook_page`
  werden nicht mehr abgerufen** und nicht an Bright Data angebunden (Twitter: nur noch 4 von 221 Profilen aktiv). Die
  Profile bleiben mit ihren Beiträgen erhalten; ohne Fetcher überspringt der Abruflauf sie. Nicht neu vorschlagen, solange
  der Nutzer nicht selbst danach fragt.

## ScrapeCreators (bisheriger Plan, überholt durch Bright Data)

Ersatz für Instagram und Threads ist ScrapeCreators (1 Credit je Abruf,
47 $ für 25.000 Credits). Umgeschaltet wird **je Profil** über `profile.fetch_provider` (`scrapecreators`). **`fetchSource` ist etwas anderes** (Quelltext laden).

1. Fetcher für Instagram und Threads: erledigt (PRs #142–#144).
2. Probebetrieb: Am 17.11.2026 wurden die 52 Instagram-Profile mit deaktiviertem Feed umgestellt. Erster Lauf:
   45 erfolgreich, 55 neue Beiträge, 7 Konten gelöscht oder privat (kostet nichts), 46 Credits. Die 24-Stunden-Bremse
   hält. Stand 11.12.2026 laufen weiterhin genau diese 52 Profile über ScrapeCreators, Threads noch keines.
3. Alle Instagram- und Threads-Profile umstellen. Das kostet rund 316 Credits am Tag, 25.000 reichen also gut
   2,5 Monate.
4. Facebook und Twitter klären. **Facebook** liefert nur 3 Beiträge je Abruf und hatte im Test Lücken (Graz);
   es bräuchte Blättern per `cursor`, alternativ Apify. **Twitter** liefert keine Retweets; nur noch 4 Profile
   posten überhaupt (70 Beiträge im halben Jahr, davon 12 Retweets).
5. RSS.app kündigen.

**Entscheidungen, die beim Nutzer liegen:** bezahltes Paket buchen (die Gratis-Credits waren nach dem ersten
Lauf praktisch aufgebraucht, danach schlagen die Abrufe fehl), Ablauftermin der RSS.app-Jahreszahlung, und ob
Retweets wichtig sind.

**Kostenfalle:** Der Netzwerk-Cron läuft alle 15 Minuten. Ohne `SCRAPECREATORS_MIN_INTERVAL_HOURS` (24) wären es
rund 100 Credits je Profil und Tag. **Vor jeder weiteren Umstellung Credits und Abrufhäufigkeit durchrechnen.**
Der API-Schlüssel steht nur in der `.env.local` auf dem Server und wird nie ausgegeben.

## Instagram-Medien und Lücken

- **Der Server kann Instagram nicht abrufen.** Instagram antwortet Rechenzentrums-IPs auch mit gültigen Cookies
  mit 404 bzw. „empty media response“. Keine Zeit mit neuen Versuchen auf dem Server verschwenden. Nur
  Facebook-Videos laden dort zuverlässig.
- **Ausnahme ScrapeCreators:** Dessen CDN-Adressen lädt der Server problemlos. Die Adressen verfallen, jeder Abruf
  schreibt `raw` aber neu.
- **`yt-dlp` muss auf dem Nightly-Kanal laufen.** Die stabile Fassung hatte einen kaputten Instagram-Extractor.
  Achtung: Ein wöchentliches `yt-dlp -U` zieht wieder die stabile Fassung. Bricht Instagram erneut, zuerst
  `yt-dlp --update-to nightly` ausführen.
- **Lücken von Hand schließen:** Die Chrome-Erweiterung `browser-extension/` lädt einzelne Beiträge über
  `POST /media-upload` hoch. Für viele Beiträge gibt es den Skill `instagram-browser-fetch`
  (`.claude/skills/`, **nicht versioniert**, weil `.claude` ignoriert wird). Er liest über den angemeldeten
  Chrome und lädt hoch. So wurden am 15./16.11.2026 324 Beiträge nachgetragen. Nicht mehr vorhanden sind
  benjamin_widegreen, cmerfurt, criticalmassnara, kidicalmass.brussels und ladymasacritica; privat sind
  drb.john und susanne_hastedt.

## Transkription und Push

- Stumme Videos (Bild ohne Tonspur) scheitern mit „ffmpeg audio extraction failed“. Das ist erwartbar und kein
  Konfigurationsfehler.
- **Web Push ist fertig gebaut, der Knopf auf der öffentlichen Seite aber bewusst versteckt** (seit 29.07.2026,
  „da müssen wir noch mal dran“). Zum Wiedereinschalten nur den `push-subscribe`-Block in
  `templates/public/group.html.twig` zurückholen, das Backend nicht neu bauen.

## Abnehmer der API

- **criticalmass.in** liest die Beiträge live (`FeedsApiClient`) und wärmt seinen Cache alle 30 Minuten per Cron
  vor. Neue Social-Media-Profile entstehen dort und werden per `migrate-to-feeds` hierher übertragen.
- **activity** (Aktivitätswert der Städte) liest Beiträge über einen eigenen Client.
- Weitere Clients, u. a. wahlkampf.app.
- **Die API ist langsam:** Eine Seite mit 50 Beiträgen braucht 5–10 s, das SQL darunter nur rund 60 ms. Die Zeit
  geht oberhalb der Datenbank verloren (API Platform und Normalisierung, `raw` im Schnitt 5,4 KB). Das ist offen,
  criticalmass.in umgeht es mit seinem Cache.

## Lokale Entwicklung

```bash
docker compose up -d database                 # PostgreSQL, Port vergibt Docker (compose.override.yaml)
symfony console doctrine:schema:create        # NICHT migrate, siehe „Drei Datenbank-Plattformen“
symfony console doctrine:migrations:version --add --all --no-interaction
symfony server:start -d                       # https://127.0.0.1:8000
```

- **Immer `symfony console …`, nicht `php bin/console …`**, wenn die DB beteiligt ist. Die Symfony CLI setzt den
  echten Docker-Port. Die `.env.local` enthält eine veraltete `DATABASE_URL` mit altem Port; **die Zeile bleibt
  so stehen** (Entscheidung des Nutzers, nicht „aufräumen“).
- Anmeldung: Benutzer aus `WEB_ADMIN_USERNAME`, Hash in der `.env.local`, neuer Hash per
  `symfony console security:hash-password`.
- Test-DB nach Schemaänderungen: `var/data_test.db` löschen, dann
  `php bin/console doctrine:schema:create --env=test`.
- Die „Risky“-Warnungen zu Exception-Handlern in der Testsuite sind alt und kein neuer Fehler.

## Deploy

- **Es gibt keine CI.** `bin/phpunit` vor jedem Merge lokal laufen lassen.
- `deploy.sh` im Projekt nach dem `git pull` (kein Fast-forward-Zwang im Skript; besser `git merge --ff-only`).
  Das Skript löscht `var/cache/prod`, ruft `composer install --no-dev --classmap-authoritative` auf, migriert,
  leert und wärmt den Cache, führt `importmap:install` und `asset-map:compile` aus.
- **Classmap-authoritative:** Neue PHP-Klassen findet die Produktion erst nach einem neuen Autoloader
  (`composer install` bzw. `dump-autoload --classmap-authoritative`).
- **Seit Symfony 8.2 ist `asset-map:compile --env=prod` Pflicht**, sonst fehlt Prod das JavaScript. Es gibt kein
  npm; `importmap:install` entspricht `npm install`.
- Migrationen vor `cache:clear` ausführen (das Skript tut das). Nach einem Tausch von `vendor/` den PHP-FPM
  neu laden, sonst kann alter OPcache-Bytecode weiterlaufen.
- Server, Benutzer, Pfade und Ablauf im Detail: `CLAUDE.local.md`.

## Offene PRs und Zweige (11.12.2026)

| PR / Zweig | Inhalt | Stand |
|---|---|---|
| #130 | Absturz von `app:import-profiles` bei ID-Kollision | gemergt 09.12., deployt 11.12. |
| #147 `security/audit-port-2026-12` | Sicherheitsfixes aus dem August-Audit (u. a. Schreiben über Client-Grenzen, SSRF) auf `main` portiert | offen; vor dem Merge `bin/phpunit`, vor dem Deploy prüfen, dass die Server-`.env.local` alle Geheimnisse selbst setzt |
| #132 `fix/security-audit-2026-08` | ursprünglicher Audit-PR | am 11.12. geschlossen, ersetzt durch #147; Zweig besteht weiter |
| #146 | Gruppenname leer/doppelt als Formularfehler statt 500 | offen |
| #107 | Punkte in Instagram-Benutzernamen erlauben | offen |
| #96 | Gruppenverwaltung: 500er, durchsuchbarer Profil-Picker | offen |
| `fix/client-login-target-path` | Anmelde-Rücksprung auf den Gruppenbereich begrenzen | nur lokal, kein PR |
| `feature/decouple-profile-id-from-criticalmass` | echte Auto-ID für Profile | nur lokal, ungetestet |

**Zu rotieren** (stehen in der Git-History der `.env`): `APP_SECRET` (macht Remember-me, Sitzungen und signierte
`/p/…/go`-Links ungültig), RSS.app-Key und -Secret, Admin-Passworthash. Dazu das DB-Passwort der Produktion.
