<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Examples\Publications\DataCollection;

use BrainAppeal\BrainImport\DataCollection\AbstractApiConnector;
use BrainAppeal\BrainImport\Exception\ApiUnreachableException;
use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Search endpoint of a (fictional) library discovery API with offset pagination:
 *
 *     GET /api/search?q=…&offset=0&limit=50
 *     {"info": {"total": 123}, "docs": [{"pnx": {…}, "delivery": {…}, "lastModified": "…"}]}
 */
class DiscoveryApiConnector extends AbstractApiConnector
{
    /**
     * The search API of this example does not require a key
     */
    protected string $apiKeyHeaderName = '';

    public function __construct(LoggerInterface $logger, ClientInterface $httpClient)
    {
        parent::__construct($logger, httpClient: $httpClient);
    }

    public function isConfigured(): bool
    {
        return !empty($this->baseUrl);
    }

    /**
     * Returns all documents of a search.
     *
     * @return list<array<string, mixed>>
     */
    public function search(string $query, int $pageSize): array
    {
        $documents = [];
        $offset = 0;
        do {
            $path = '/api/search?' . http_build_query(['q' => $query, 'offset' => $offset, 'limit' => $pageSize]);
            $response = $this->getApiResponseForPath($path);
            if (!is_array($response) || !is_array($response['docs'] ?? null) || !isset($response['info']['total'])) {
                throw new ApiUnreachableException(sprintf('Invalid search response at offset %d.', $offset));
            }
            $total = (int)$response['info']['total'];
            array_push($documents, ...$response['docs']);
            $offset += $pageSize;
            // An empty page before the announced end means that the result list changed during the import
            if ($response['docs'] === [] && $offset < $total) {
                throw new ApiUnreachableException(sprintf('Incomplete search result: %d of %d documents.', count($documents), $total));
            }
        } while ($offset < $total);
        return $documents;
    }
}
