<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Utility;

/**
 * Helper methods for URLs
 */
final class UrlUtility
{
    /**
     * Removes the credentials from all URLs in the given text. The base URI of the API may contain a user name and a
     * password (https://user:password@example.com/), and file URLs may contain a token in the query string. Both must
     * not be written to log files, messages or records.
     */
    public static function removeCredentials(string $text): string
    {
        $text = preg_replace('#\b([a-z][a-z0-9+.-]*://)[^/?\#\s"\'`<>]*@#i', '$1', $text) ?? '';
        return preg_replace(
            '/([?&](?:amp;)?(?:[\w.-]*(?:api[_-]?key|token|password|passwd|secret|signature|credential)|key|auth|sig)=)[^&#\s"\'`<>]+/i',
            '$1***',
            $text
        ) ?? '';
    }

    /**
     * Adds the scheme "https" to the given address if it has no scheme
     */
    public static function ensureScheme(string $url): string
    {
        return preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) === 1 ? $url : 'https://' . $url;
    }
}
