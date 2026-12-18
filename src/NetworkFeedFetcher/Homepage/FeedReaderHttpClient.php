<?php declare(strict_types=1);

namespace App\NetworkFeedFetcher\Homepage;

use Laminas\Feed\Reader\Http\HeaderAwareClientInterface;
use Laminas\Feed\Reader\Http\Response;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Lets the Laminas feed reader use the Symfony HttpClient. Without it, the reader
 * falls back to laminas/laminas-http, which is not installed.
 */
class FeedReaderHttpClient implements HeaderAwareClientInterface
{
    private const int MAX_REDIRECTS = 5;
    private const int TIMEOUT_SECONDS = 10;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    /**
     * @param string                              $uri
     * @param array<string, list<string|numeric>> $headers
     */
    public function get($uri, array $headers = []): Response
    {
        $response = $this->httpClient->request('GET', $uri, [
            'headers' => $headers,
            'max_redirects' => self::MAX_REDIRECTS,
            'timeout' => self::TIMEOUT_SECONDS,
        ]);

        // Pass false so that error statuses reach the reader, which reports them itself.
        return new Response(
            $response->getStatusCode(),
            $response->getContent(false),
            array_map(
                static fn (array $values): string => implode(', ', $values),
                $response->getHeaders(false),
            ),
        );
    }
}
