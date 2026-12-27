<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\DataCollection;

use BrainAppeal\BrainImport\Exception\ApiLimitReachedException;
use BrainAppeal\BrainImport\Exception\ApiRecordNotFoundException;
use BrainAppeal\BrainImport\Exception\ApiUnreachableException;
use BrainAppeal\BrainImport\Utility\UrlUtility;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Class AbstractApiConnector
 *
 * Provides functionality for interacting with an external API using a configurable set of parameters.
 * This class enables retrieval of data for specific sources, handles caching for API responses,
 * manages API limits, and parses memory limits for large-scale operations.
 */
abstract class AbstractApiConnector
{
    /**
     * Limits in seconds, so that an API that doesn't respond can't block the import; Guzzle waits forever by default
     */
    protected const CONNECT_TIMEOUT = 10;
    protected const REQUEST_TIMEOUT = 120;

    protected int $countApiCalls = 0;
    protected int $countCachedApiCalls = 0;
    private float $httpRequestDuration = 0.0;
    protected int $maxApiCallsPerRun = -1;

    protected ?DevelopmentConnectorCache $developmentConnectorCache = null;
    private bool $developmentCacheReplayOnly = false;

    protected string $requestMethod = 'GET';

    protected string $apiKeyHeaderName = 'Authorization';

    private ?ClientInterface $httpClient;

    public function __construct(
        private readonly LoggerInterface $logger,
        protected ?string $apiKey = null,
        protected ?string $baseUrl = null,
        int $developmentLocalCacheAgeInDays = 0,
        ?string $developmentLocalCacheRelativePath = null,
        ?ClientInterface $httpClient = null
    ) {
        $this->httpClient = $httpClient;
        $this->configureDevelopmentCache($developmentLocalCacheAgeInDays, $developmentLocalCacheRelativePath);
    }

    public function configureDevelopmentCache(int $maxAgeInDays, ?string $relativePath, bool $replayOnly = false): void
    {
        $this->developmentConnectorCache = null;
        $this->developmentCacheReplayOnly = $replayOnly;
        if ($maxAgeInDays > 0 && $relativePath && Environment::getContext()->isDevelopment()) {
            $this->developmentConnectorCache = new DevelopmentConnectorCache($this->logger, $relativePath, $maxAgeInDays);
        }
    }

    /**
     * @param ?array $additionalHeaders Optional additional headers to include in the request.
     * @return array Returns an array of client options, including the headers, the time limits and the check of redirects.
     */
    protected function getClientOptions(?array $additionalHeaders = null): array
    {
        $headers = [];
        if ($this->apiKeyHeaderName) {
            $headers[$this->apiKeyHeaderName] = $this->apiKey;
        }
        if (!empty($additionalHeaders)) {
            $headers = array_merge($headers, $additionalHeaders);
        }
        $clientOptions = [
            'connect_timeout' => static::CONNECT_TIMEOUT,
            'timeout' => static::REQUEST_TIMEOUT,
            'allow_redirects' => ['on_redirect' => $this->checkRedirectTarget(...)],
        ];
        if (!empty($headers)) {
            $clientOptions['headers'] = $headers;
        }
        return $clientOptions;
    }

    /**
     * Guzzle only removes the headers "Authorization" and "Cookie" if a redirect leaves the server, so the API key would
     * be sent to the other server. Only redirects on the same server and the switch from HTTP to HTTPS are followed.
     */
    private function checkRedirectTarget(RequestInterface $request, ResponseInterface $response, UriInterface $target): void
    {
        $source = $request->getUri();
        $isSameServer = strcasecmp($source->getHost(), $target->getHost()) === 0;
        $isSameOrigin = $source->getScheme() === $target->getScheme() && $source->getPort() === $target->getPort();
        // The port is null if it is the default port of the scheme
        $isUpgradeToHttps = $source->getScheme() === 'http' && $target->getScheme() === 'https'
            && $source->getPort() === null && $target->getPort() === null;
        if (!$isSameServer || (!$isSameOrigin && !$isUpgradeToHttps)) {
            throw new \RuntimeException(sprintf('The redirect to another server (%s://%s) is not allowed', $target->getScheme(), $target->getHost()), 1798329600);
        }
    }

    /**
     * Sends an HTTP request to the specified API URL.
     *
     * @param string $apiUrl The URL of the API endpoint to send the request to.
     * @param ?array $additionalHeaders Optional additional headers to include in the request.
     * @return ResponseInterface The response returned from the API.
     */
    protected function sendRequest(string $apiUrl, ?array $additionalHeaders = null): ResponseInterface
    {
        $requestMethod = $this->requestMethod;
        $clientOptions = $this->getClientOptions($additionalHeaders);
        $start = hrtime(true);
        try {
            if ($this->httpClient !== null) {
                return $this->httpClient->request($requestMethod, $apiUrl, $clientOptions);
            }
            // Applies the HTTP settings of the TYPO3 installation, e.g. the proxy
            return GeneralUtility::makeInstance(RequestFactory::class)->request($apiUrl, $requestMethod, $clientOptions);
        } finally {
            $duration = (hrtime(true) - $start) / 1_000_000_000;
            $this->httpRequestDuration += $duration;
            $this->logger->debug('API HTTP request', [
                'path' => parse_url($apiUrl, PHP_URL_PATH),
                'language' => $additionalHeaders['Accept-Language'] ?? null,
                'duration_seconds' => $duration,
            ]);
        }
    }

    /**
     * @param string $apiUrlPath The path to be appended to the base URL.
     * @return string The full API URL constructed by combining the base URL and the specified path.
     */
    protected function createApiUrl(string $apiUrlPath): string
    {
        return rtrim($this->baseUrl, '/') . '/' . ltrim($apiUrlPath, '/');
    }

    /**
     * Retrieves data from an external API based on the specified api url path
     *
     * @param string $apiUrlPath The relative path for the API endpoint
     * @param array|null $additionalHeaders
     * @param bool $isJsonResponse
     * @return array|string|null The API response data as an associative array, or null if no response is available.
     *
     * @throws ApiLimitReachedException If the maximum number of API calls per run is exceeded.
     * @throws ApiRecordNotFoundException If the HTTP response indicates a missing record.
     */
    protected function getApiResponseForPath(string $apiUrlPath, ?array $additionalHeaders = null, bool $isJsonResponse = true): array|string|null
    {
        if ($this->maxApiCallsPerRun > 0 && $this->countApiCalls >= $this->maxApiCallsPerRun) {
            throw new ApiLimitReachedException(sprintf('Maximum number of API calls reached (%d).', $this->maxApiCallsPerRun));
        }
        // Currently only supports GET requests. This is used to prepare support for sending authentication in the header
        $apiUrl = $this->createApiUrl($apiUrlPath);
        ++$this->countApiCalls;

        $localCacheFilePath = null;
        // Use locally cache files in development environment to prevent excessive API usage
        if ($this->developmentConnectorCache) {
            $localCacheFilePath = $this->developmentConnectorCache->getLocalCachePathForDevelopment($apiUrl, $additionalHeaders);
            $localResponse = $this->developmentConnectorCache->getLocalResponseCachedFile($localCacheFilePath, $isJsonResponse);
            if ($localResponse !== null) {
                ++$this->countCachedApiCalls;
                return $localResponse;
            }
        }

        if ($this->developmentCacheReplayOnly) {
            throw new ApiUnreachableException(sprintf('Development API cache miss for "%s".', parse_url($apiUrl, PHP_URL_PATH)));
        }

        $publicApiUrl = UrlUtility::removeCredentials($apiUrl);
        try {
            $response = $this->sendRequest($apiUrl, $additionalHeaders);
            if ($response->getStatusCode() === 404) {
                throw new ApiRecordNotFoundException(sprintf('API resource "%s" was not found.', $publicApiUrl));
            }
            if ($response->getStatusCode() === 200) {
                $responseContent = $response->getBody()->getContents();
                if ($isJsonResponse) {
                    $result = json_decode($responseContent, true);
                } else {
                    $result = $responseContent;
                }
                if ($isJsonResponse ? !is_array($result) : $result === '') {
                    $this->logger->error(sprintf(
                        'API request for URL "%s" returned status code %d but was empty or invalid JSON',
                        $publicApiUrl,
                        $response->getStatusCode()
                    ));
                    return null;
                }
                if ($isJsonResponse && array_key_exists('error', $result)) {
                    $errorMessage = sprintf(
                        'API request for URL "%s" returned status code %d but was invalid: %s',
                        $publicApiUrl,
                        $response->getStatusCode(),
                        $result['error']
                    );
                    $this->logger->error($errorMessage);
                    throw new ApiUnreachableException($errorMessage);
                }
                // Write to local dev cache only if content is not empty and in the development context
                if (!empty($responseContent) && $localCacheFilePath
                    && file_put_contents($localCacheFilePath, $responseContent) === false) {
                    $this->logger->warning(sprintf('Failed to write to local cache file: %s', $localCacheFilePath));
                }
                return $result;
            }

            $this->logger->error(sprintf(
                'API request for URL "%s" failed with status code %d: %s',
                $publicApiUrl,
                $response->getStatusCode(),
                $response->getReasonPhrase()
            ));
            return null;
        } catch (ApiRecordNotFoundException | ApiUnreachableException $e) {
            throw $e;
        } catch (RequestException $e) {
            // In Guzzle 8 only the exceptions with a response provide this method
            $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;
            if ($response !== null) {
                $message = sprintf(
                    'API request for URL "%s" failed with status code %d: %s',
                    $publicApiUrl,
                    $response->getStatusCode(),
                    UrlUtility::removeCredentials($this->getErrorDetail($response) ?? $response->getReasonPhrase())
                );
            } else {
                $message = sprintf(
                    'API request for URL "%s" failed with Guzzle exception: %s',
                    $publicApiUrl,
                    UrlUtility::removeCredentials($e->getMessage())
                );
            }
            $this->logger->error($message);
            if ($response?->getStatusCode() === 404) {
                throw new ApiRecordNotFoundException($message, 0, $e);
            }
            throw new ApiUnreachableException($message, 1735485432, $e);
        } catch (\Throwable $e) {
            // Catch any other potential errors during the API call or processing
            $message = sprintf(
                'An unexpected error occurred during API request or processing for URL "%s": %s',
                $publicApiUrl,
                UrlUtility::removeCredentials($e->getMessage())
            );
            $this->logger->error($message);
            throw new ApiUnreachableException($message, 1735485433, $e);
        }
    }

    /**
     * Returns the description of the error provided by the API. The message of the Guzzle exception can't be used,
     * because it contains only the first characters of the response.
     */
    private function getErrorDetail(ResponseInterface $response): ?string
    {
        $error = json_decode((string)$response->getBody(), true);
        $detail = is_array($error) ? ($error['detail'] ?? $error['hydra:description'] ?? null) : null;
        return is_string($detail) && $detail !== '' ? mb_substr($detail, 0, 1000) : null;
    }

    /**
     * @param string $apiKey
     * @return static
     */
    public function setApiKey(string $apiKey): static
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    /**
     * @param string $baseUrl
     * @return static
     */
    public function setBaseUrl(string $baseUrl): static
    {
        $baseUrl = UrlUtility::ensureScheme(trim($baseUrl));
        $scheme = strtolower((string)strstr($baseUrl, '://', true));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException('The base URL of the API must start with https:// or http://', 1798329601);
        }
        if ($scheme === 'http') {
            $this->logger->warning('The base URL of the API uses HTTP, so the API key is transmitted without encryption');
        }
        $this->baseUrl = $baseUrl;

        return $this;
    }

    /**
     * Sets the maximum number of API calls allowed per run.
     *
     **/
    public function setMaxApiCallsPerRun(int $maxApiCallsPerRun): void
    {
        $this->maxApiCallsPerRun = $maxApiCallsPerRun;
    }

    public function isConfigured(): bool
    {
        return !empty($this->apiKey) && !empty($this->baseUrl);
    }

    /**
     * Retrieves the total count of API calls made.
     *
     * @return int The number of API calls made.
     */
    public function getCountApiCalls(): int
    {
        return $this->countApiCalls;
    }

    /**
     * Retrieves the count of API calls that have been retrieved from the cache.
     *
     * @return int The number of cached API calls.
     */
    public function getCountCachedApiCalls(): int
    {
        return $this->countCachedApiCalls;
    }

    public function getHttpRequestDuration(): float
    {
        return $this->httpRequestDuration;
    }

    public function resetRequestStatistics(): void
    {
        $this->countApiCalls = 0;
        $this->countCachedApiCalls = 0;
        $this->httpRequestDuration = 0.0;
    }

    public function __destruct()
    {
        $this->developmentConnectorCache?->deleteOldLocalCacheFiles();
    }
}
