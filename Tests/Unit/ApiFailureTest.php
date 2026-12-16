<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Unit;

use BrainAppeal\BrainImport\DataCollection\AbstractApiConnector;
use BrainAppeal\BrainImport\Exception\ApiRecordNotFoundException;
use BrainAppeal\BrainImport\Exception\ApiUnreachableException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ApiFailureTest extends TestCase
{
    public function testFailureWithoutResponseKeepsTheRequestException(): void
    {
        $error = new RequestException('Request failed', new Request('GET', 'https://example.test/books'));
        try {
            $this->fetch($error);
            self::fail('Expected an unavailable API.');
        } catch (ApiUnreachableException $exception) {
            self::assertSame($error, $exception->getPrevious());
        }
    }

    public function testNotFoundRemainsDistinctFromAnUnavailableApi(): void
    {
        $this->expectException(ApiRecordNotFoundException::class);
        $this->fetch(new Response(404));
    }

    private function fetch(Response|RequestException $result): void
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([$result]))]);
        $source = new class (new NullLogger(), 'fixture', 'https://example.test', httpClient: $client) extends AbstractApiConnector {
            public function fetch(): void
            {
                $this->getApiResponseForPath('books');
            }
        };
        $source->fetch();
    }
}
