<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Unit\Utility;

use BrainAppeal\BrainImport\Utility\UrlUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UrlUtilityTest extends TestCase
{
    #[DataProvider('texts')]
    public function testCredentialsAreRemovedFromUrls(string $text, string $expected): void
    {
        self::assertSame($expected, UrlUtility::removeCredentials($text));
    }

    public static function texts(): iterable
    {
        yield 'user and password' => ['https://user:secret@example.test/api', 'https://example.test/api'];
        yield 'user only' => ['http://user@example.test', 'http://example.test'];
        yield 'at sign in the password' => ['https://user:se@cret@example.test:8080/', 'https://example.test:8080/'];
        yield 'multiple URLs in a text' => [
            'GET "https://a:b@example.test/1" failed: `https://c:d@example.test/2`',
            'GET "https://example.test/1" failed: `https://example.test/2`',
        ];
        yield 'at sign in the path or query' => ['https://example.test/@user?mail=a@example.test', 'https://example.test/@user?mail=a@example.test'];
        yield 'mail address next to a URL' => ['https://example.test a@example.test', 'https://example.test a@example.test'];
        yield 'other scheme' => ['ftp://user:secret@example.test/file', 'ftp://example.test/file'];
        yield 'API key in the query' => ['https://example.test/api?page=1&api_key=secret&lang=de', 'https://example.test/api?page=1&api_key=***&lang=de'];
        yield 'signed file URL' => ['"https://example.test/a.pdf?X-Amz-Signature=secret"', '"https://example.test/a.pdf?X-Amz-Signature=***"'];
        yield 'encoded token' => ['https://example.test/?a=1&amp;access_token=secret', 'https://example.test/?a=1&amp;access_token=***'];
        yield 'harmless parameters' => ['https://example.test/?monkey=1&author=2', 'https://example.test/?monkey=1&author=2'];
        yield 'no URL' => ['File not found', 'File not found'];
    }

    public function testMissingSchemeIsAdded(): void
    {
        self::assertSame('https://http-server.example.test', UrlUtility::ensureScheme('http-server.example.test'));
        self::assertSame('http://example.test', UrlUtility::ensureScheme('http://example.test'));
    }
}
