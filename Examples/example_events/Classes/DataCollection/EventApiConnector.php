<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Examples\Events\DataCollection;

use BrainAppeal\BrainImport\DataCollection\AbstractApiConnector;
use BrainAppeal\BrainImport\Exception\ApiUnreachableException;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * HTTP access to the (fictional) event API.
 *
 * List endpoints are paginated:
 *
 *     GET /api/events?page=1
 *     {"items": [{"id": 101, "title": "…", "modified": "…"}], "next": "/api/events?page=2"}
 *
 * Detail endpoints return a single record:
 *
 *     GET /api/events/101
 *     {"id": 101, "title": "…", "teaser": "…", "description": "…", "startDate": "…", "categories": [1, 2]}
 *
 * The parent class adds the API key header, counts the requests, enforces the request budget and maps
 * HTTP failures to ApiRecordNotFoundException (404) and ApiUnreachableException (everything else).
 */
class EventApiConnector extends AbstractApiConnector
{
    /**
     * Stop following "next" links after this number of pages
     */
    private const MAX_PAGES = 1000;

    protected string $apiKeyHeaderName = 'X-Api-Key';

    public function __construct(LoggerInterface $logger, ClientInterface $httpClient)
    {
        // Use TYPO3's preconfigured Guzzle client (proxy, TLS and handler settings from $GLOBALS['TYPO3_CONF_VARS']['HTTP'])
        parent::__construct($logger, httpClient: $httpClient);
    }

    /**
     * Fetches all items of a paginated list endpoint.
     *
     * @return array<int, array<string, mixed>> The list items indexed by their ID
     * @throws ApiUnreachableException If a page is invalid or the pagination does not end
     */
    public function fetchList(string $endpoint, ?string $language = null): array
    {
        $items = [];
        $path = '/api/' . $endpoint . '?page=1';
        $visited = [];
        while ($path !== null) {
            if (isset($visited[$path]) || count($visited) >= self::MAX_PAGES) {
                throw new ApiUnreachableException(sprintf('The pagination of "%s" does not end.', $endpoint));
            }
            $visited[$path] = true;
            $response = $this->getApiResponseForPath($path, $this->languageHeader($language));
            if (!is_array($response) || !is_array($response['items'] ?? null)) {
                // Never treat an invalid page as the end of the list: a complete import would delete the missing records.
                throw new ApiUnreachableException(sprintf('Invalid list response for "%s".', $path));
            }
            foreach ($response['items'] as $item) {
                $items[(int)$item['id']] = $item;
            }
            $path = $this->nextPath($endpoint, $response['next'] ?? null);
        }
        return $items;
    }

    /**
     * Fetches the full record from a detail endpoint.
     *
     * @return array<string, mixed>
     */
    public function fetchDetail(string $endpoint, int $id, ?string $language = null): array
    {
        $response = $this->getApiResponseForPath('/api/' . $endpoint . '/' . $id, $this->languageHeader($language));
        if (!is_array($response) || (int)($response['id'] ?? 0) !== $id) {
            throw new ApiUnreachableException(sprintf('Invalid detail response for "%s/%d".', $endpoint, $id));
        }
        return $response;
    }

    /**
     * Only follow links to the same list endpoint. Anything else ends the import with an error.
     */
    private function nextPath(string $endpoint, mixed $next): ?string
    {
        if ($next === null) {
            return null;
        }
        $prefix = '/api/' . $endpoint . '?';
        if (!is_string($next) || !str_starts_with($next, $prefix)) {
            throw new ApiUnreachableException(sprintf('Invalid next link for "%s".', $endpoint));
        }
        return $next;
    }

    /**
     * @return array<string, string>|null
     */
    private function languageHeader(?string $language): ?array
    {
        return $language === null ? null : ['Accept-Language' => $language];
    }
}
