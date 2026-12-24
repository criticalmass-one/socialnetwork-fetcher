<?php declare(strict_types=1);

namespace App\BrightData;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client for Bright Data's Web Scraper API (https://docs.brightdata.com). It is
 * billed per returned record, so every request is limited by date and count.
 */
class BrightData implements BrightDataInterface
{
    /** Posts per profile and collection, as a cost ceiling. */
    public const MAX_POSTS_PER_PROFILE = 100;

    private const BASE_URI = 'https://api.brightdata.com/datasets/v3';

    private const DATASETS = [
        // Instagram posts are discovered from the profile URL, Facebook has a
        // dataset that takes the page URL directly.
        self::NETWORK_INSTAGRAM => [
            'dataset_id' => 'gd_lk5ns7kz21pck8jpis',
            'type' => 'discover_new',
            'discover_by' => 'url',
            'limit_per_input' => self::MAX_POSTS_PER_PROFILE,
        ],
        self::NETWORK_FACEBOOK => ['dataset_id' => 'gd_lkaxegm826bjpoo9m5'],
        // The Threads dataset takes only profile_url and dates: no post limit, no exclusion list.
        self::NETWORK_THREADS => [
            'dataset_id' => 'gd_md75myxy14rihbjksa',
            'type' => 'discover_new',
            'discover_by' => 'profile',
        ],
        self::NETWORK_TIKTOK => [
            'dataset_id' => 'gd_lu702nij2f790tmv9h',
            'type' => 'discover_new',
            'discover_by' => 'profile_url',
        ],
    ];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $brightDataApiKey = '',
    ) {
    }

    public function trigger(string $network, array $inputs): string
    {
        $query = self::DATASETS[$network] ?? throw new BrightDataException(sprintf('Netzwerk "%s" wird nicht unterstützt.', $network));

        [$status, $data] = $this->request('POST', '/trigger', [
            'query' => $query + ['include_errors' => 'true'],
            'json' => array_map(static fn (array $input): array => self::input($network, $input), $inputs),
        ]);

        $snapshotId = $data['snapshot_id'] ?? null;

        if (!is_string($snapshotId) || $snapshotId === '') {
            throw new BrightDataException(sprintf('HTTP %d: Antwort ohne snapshot_id', $status));
        }

        return $snapshotId;
    }

    /** @param array{url: string, since: \DateTimeInterface, until: \DateTimeInterface, exclude?: list<string>} $input */
    private static function input(string $network, array $input): array
    {
        $dates = [
            'start_date' => $input['since']->format('m-d-Y'),
            'end_date' => $input['until']->format('m-d-Y'),
        ];

        if ($network === self::NETWORK_THREADS) {
            return ['profile_url' => $input['url']] + $dates;
        }

        $exclude = array_map(strval(...), array_values($input['exclude'] ?? []));

        return ['url' => $input['url'], 'num_of_posts' => self::MAX_POSTS_PER_PROFILE] + $dates
            + ($exclude !== [] ? ['posts_to_not_include' => $exclude] : []);
    }

    public function isReady(string $snapshotId): bool
    {
        [, $data] = $this->request('GET', '/progress/' . rawurlencode($snapshotId));
        $status = $data['status'] ?? null;

        return match ($status) {
            'ready' => true,
            'failed', 'canceled' => throw new BrightDataSnapshotFailedException(sprintf('Sammelabruf %s: %s', $snapshotId, $status)),
            default => false,
        };
    }

    public function download(string $snapshotId): ?array
    {
        [$status, $data] = $this->request('GET', '/snapshot/' . rawurlencode($snapshotId), ['query' => ['format' => 'json']]);

        if ($status === 202) {
            return null;
        }

        if (!array_is_list($data)) {
            throw new BrightDataException('Ergebnis ist keine Liste');
        }

        return array_values(array_filter($data, 'is_array'));
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{int, array<mixed>}
     */
    private function request(string $method, string $path, array $options = []): array
    {
        if ($this->brightDataApiKey === '') {
            throw new BrightDataException('Kein API-Schlüssel gesetzt (BRIGHTDATA_API_KEY).');
        }

        try {
            $response = $this->httpClient->request($method, self::BASE_URI . $path, $options + [
                'auth_bearer' => $this->brightDataApiKey,
                'timeout' => 120,
            ]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            throw new BrightDataException($e->getMessage(), 0, $e);
        }

        // Errors partly come as plain text ("Customer is not active").
        if ($status >= 400) {
            $error = json_decode($body, true);

            // One invalid address rejects the whole request; "line" repeats its input as JSON.
            if (is_array($error) && ($error['code'] ?? null) === 'validation_error' && is_string($error['line'] ?? null)) {
                $input = json_decode($error['line'], true);
                $url = $input['url'] ?? $input['profile_url'] ?? null;

                if (is_string($url)) {
                    throw new InvalidInputException($url, sprintf('Adresse nicht angenommen: %s', mb_substr((string) json_encode($error['errors'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 200)));
                }
            }

            throw new BrightDataException(sprintf('HTTP %d: %s', $status, mb_substr(trim($body), 0, 300)));
        }

        $data = json_decode($body, true);

        if (!is_array($data)) {
            throw new BrightDataException(sprintf('HTTP %d, keine JSON-Antwort', $status));
        }

        return [$status, $data];
    }
}
