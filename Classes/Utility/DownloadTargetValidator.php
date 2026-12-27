<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Utility;

use BrainAppeal\BrainImport\Exception\ForbiddenDownloadTargetException;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\UriInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Prevents that a file URL provided by the API is used to access servers of the internal network. The downloaded files
 * are public, so the response of an internal server would be public as well.
 */
class DownloadTargetValidator
{
    /**
     * Returns the URI with the host name that is used for the name resolution
     */
    public function normalize(UriInterface $uri): UriInterface
    {
        $host = rtrim($uri->getHost(), '.');
        if (preg_match('/[^\x00-\x7F]/', $host) === 1 && function_exists('idn_to_ascii')) {
            $host = idn_to_ascii(rawurldecode($host)) ?: $host;
        }
        return $host === $uri->getHost() ? $uri : $uri->withHost($host);
    }

    /**
     * Checks if a file may be downloaded from the given URI
     *
     * @param string|null $sourceBaseUri Base URI of the API, its server is always allowed
     * @return array<int, mixed> cURL options which ensure that the request is sent to the checked address
     * @throws ForbiddenDownloadTargetException
     */
    public function validate(UriInterface $uri, ?string $sourceBaseUri): array
    {
        $host = $uri->getHost();
        if ($host === '' || !in_array($uri->getScheme(), ['http', 'https'], true)) {
            throw new ForbiddenDownloadTargetException('Only URLs with HTTP or HTTPS are supported', 1798329611);
        }
        if ($this->isSourceServer($uri, $sourceBaseUri) || $this->isAllowedHost($host)) {
            return [];
        }
        $ipAddress = trim($host, '[]');
        $isIpAddress = filter_var($ipAddress, FILTER_VALIDATE_IP) !== false;
        $ipAddresses = $isIpAddress ? [$ipAddress] : $this->resolveHost($host);
        foreach ($ipAddresses as $ipAddress) {
            if (!$this->isPublicAddress($ipAddress)) {
                throw new ForbiddenDownloadTargetException(sprintf(
                    'The server %s has no public address. Add it to the setting "allowed_file_hosts" of the extension brain_import if this is intended',
                    $host
                ), 1798329612);
            }
        }
        if ($ipAddresses === []) {
            // Behind a proxy, external names often can't be resolved by the web server itself
            if ($this->isProxyConfigured()) {
                return [];
            }
            throw new ForbiddenDownloadTargetException(sprintf('The address of the server %s could not be resolved', $host), 1798329613);
        }
        if ($isIpAddress || !defined('CURLOPT_RESOLVE')) {
            return [];
        }
        // Without this option, the name would be resolved again and could return a different address
        $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
        $addressList = array_map(static fn(string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, $ipAddresses);
        return [CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $host, $port, implode(',', $addressList))]];
    }

    /**
     * @return string[] IPv4 and IPv6 addresses
     */
    protected function resolveHost(string $host): array
    {
        $ipAddresses = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            $ipAddresses[] = $record['ipv6'];
        }
        return array_values(array_unique($ipAddresses));
    }

    private function isPublicAddress(string $ipAddress): bool
    {
        if (filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        // PHP treats the following networks as public
        $binaryAddress = (string)inet_pton($ipAddress);
        if (strlen($binaryAddress) === 4) {
            // Multicast
            return ord($binaryAddress[0]) < 224;
        }
        // Multicast and IPv4 addresses embedded in IPv6 addresses (compatible and NAT64)
        return $binaryAddress[0] !== "\xff"
            && !str_starts_with($binaryAddress, str_repeat("\0", 12))
            && !str_starts_with($binaryAddress, "\x00\x64\xff\x9b" . str_repeat("\0", 8));
    }

    /**
     * Other ports of the API server are not included, because they may belong to internal services
     */
    private function isSourceServer(UriInterface $uri, ?string $sourceBaseUri): bool
    {
        if ($sourceBaseUri === null || $sourceBaseUri === '') {
            return false;
        }
        $sourceUri = $this->normalize(new Uri($sourceBaseUri));
        return $sourceUri->getHost() === $uri->getHost()
            && ($uri->getPort() === null || $uri->getPort() === $sourceUri->getPort());
    }

    private function isAllowedHost(string $host): bool
    {
        // The class ExtensionConfiguration would change the system settings if "extension:setup" was not executed yet
        $extensionConfiguration = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['brain_import'] ?? [];
        $allowedHosts = GeneralUtility::trimExplode(',', strtolower((string)($extensionConfiguration['allowed_file_hosts'] ?? '')), true);
        return in_array($host, $allowedHosts, true);
    }

    private function isProxyConfigured(): bool
    {
        if (!empty($GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy'])) {
            return true;
        }
        foreach (['HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY'] as $name) {
            if (getenv($name, true) || getenv(strtolower($name), true)) {
                return true;
            }
        }
        return false;
    }
}
