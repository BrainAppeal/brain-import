<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Unit\DataCollection;

use BrainAppeal\BrainImport\DataCollection\AbstractApiConnector;
use BrainAppeal\BrainImport\Exception\ApiRecordNotFoundException;
use BrainAppeal\BrainImport\Exception\ApiUnreachableException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class AbstractApiConnectorTest extends TestCase
{
    private array $requests = [];

    #[DataProvider('errorResponses')]
    public function testErrorDescriptionOfTheApiIsPartOfTheMessage(string $body, string $expected): void
    {
        $connector = $this->createConnector(new NullLogger(), new Response(500, [], $body));

        $this->expectException(ApiUnreachableException::class);
        $this->expectExceptionMessage('failed with status code 500: ' . $expected);
        $connector->fetchPath('events/1');
    }

    public static function errorResponses(): iterable
    {
        $detail = 'The file "' . str_repeat('long-path/', 20) . 'image.png" does not exist';
        yield 'problem details' => [json_encode(['@type' => 'hydra:Error', 'detail' => $detail], JSON_THROW_ON_ERROR), $detail];
        yield 'hydra description' => [json_encode(['hydra:description' => $detail], JSON_THROW_ON_ERROR), $detail];
        yield 'HTML' => ['<!DOCTYPE html><html></html>', 'Internal Server Error'];
        yield 'empty' => ['', 'Internal Server Error'];
    }

    #[DataProvider('failuresWithCredentials')]
    public function testCredentialsOfTheBaseUrlAreNeitherLoggedNorPartOfMessages(Response|TransferException $response): void
    {
        $logger = new class () extends AbstractLogger {
            public string $messages = '';

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages .= $message . json_encode($context, JSON_THROW_ON_ERROR);
            }
        };
        $connector = $this->createConnector($logger, $response)->setBaseUrl('https://user:secret@example.test/');

        try {
            // Invalid JSON is only logged
            self::assertNull($connector->fetchPath('events/1'));
        } catch (ApiUnreachableException | ApiRecordNotFoundException $exception) {
            self::assertStringNotContainsString('secret', $exception->getMessage());
        }
        self::assertStringContainsString('example.test', $logger->messages);
        self::assertStringNotContainsString('secret', $logger->messages);
        self::assertStringNotContainsString('test-key', $logger->messages);
        self::assertSame('user:secret', $this->requests[0]['request']->getUri()->getUserInfo());
    }

    public static function failuresWithCredentials(): iterable
    {
        yield 'missing record' => [new Response(404)];
        yield 'server error' => [new Response(500)];
        yield 'URL in the error description' => [new Response(500, [], '{"detail":"Failed for https://user:secret@example.test/"}')];
        yield 'invalid JSON' => [new Response(200, [], '{')];
        yield 'API error' => [new Response(200, [], '{"error":"Service unavailable"}')];
        yield 'URL in the message of the client' => [new ConnectException('Failed for https://user:secret@example.test/events/1', new Request('GET', 'https://example.test/events/1'))];
    }

    public function testRequestsHaveTimeLimits(): void
    {
        $this->createConnector(new NullLogger(), new Response(200, [], '{}'))->fetchPath('events/1');

        self::assertGreaterThan(0, $this->requests[0]['options']['connect_timeout']);
        self::assertGreaterThan(0, $this->requests[0]['options']['timeout']);
    }

    #[DataProvider('forbiddenRedirects')]
    public function testApiKeyIsNotSentToAnotherServer(string $baseUrl, string $location): void
    {
        $connector = $this->createConnector(new NullLogger(), new Response(302, ['Location' => $location]), new Response(200, [], '{}'))->setBaseUrl($baseUrl);

        try {
            $connector->fetchPath('events/1');
            self::fail('Expected the redirect to be rejected.');
        } catch (ApiUnreachableException $exception) {
            self::assertStringContainsString('redirect to another server', $exception->getMessage());
            self::assertCount(1, $this->requests);
        }
    }

    public static function forbiddenRedirects(): iterable
    {
        yield 'other host' => ['https://example.test', 'https://other.test/events/1'];
        yield 'subdomain' => ['https://example.test', 'https://www.example.test/events/1'];
        yield 'other port' => ['https://example.test', 'https://example.test:8443/events/1'];
        yield 'without encryption' => ['https://example.test', 'http://example.test/events/1'];
    }

    #[DataProvider('allowedRedirects')]
    public function testRedirectsOnTheSameServerAreFollowed(string $baseUrl, string $location, string $expected): void
    {
        $connector = $this->createConnector(new NullLogger(), new Response(302, ['Location' => $location]), new Response(200, [], '{"@id":"/events/1"}'))->setBaseUrl($baseUrl);

        self::assertSame(['@id' => '/events/1'], $connector->fetchPath('events/1'));
        self::assertSame($expected, (string)$this->requests[1]['request']->getUri());
        self::assertSame('test-key', $this->requests[1]['request']->getHeaderLine('X-API-KEY'));
    }

    public static function allowedRedirects(): iterable
    {
        yield 'same origin' => ['https://example.test', '/events/2', 'https://example.test/events/2'];
        yield 'switch to HTTPS' => ['http://example.test', 'https://example.test/events/1', 'https://example.test/events/1'];
    }

    public function testBaseUrlRequiresHttp(): void
    {
        $this->createConnector(new NullLogger(), new Response(200, [], '{}'))->setBaseUrl('http-server.example.test')->fetchPath('events/1');
        self::assertSame('https://http-server.example.test/events/1', (string)$this->requests[0]['request']->getUri());

        $this->expectException(\InvalidArgumentException::class);
        $this->createConnector(new NullLogger())->setBaseUrl('ftp://http.example.test');
    }

    private function createConnector(LoggerInterface $logger, Response|TransferException ...$responses): TestApiConnector
    {
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($this->requests));
        return new TestApiConnector($logger, 'test-key', 'https://example.test', httpClient: new Client(['handler' => $handler]));
    }
}

final class TestApiConnector extends AbstractApiConnector
{
    protected string $apiKeyHeaderName = 'X-API-KEY';

    public function fetchPath(string $path): ?array
    {
        return $this->getApiResponseForPath($path);
    }
}
