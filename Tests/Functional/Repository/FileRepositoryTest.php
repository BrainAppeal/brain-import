<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\Repository;

use BrainAppeal\BrainImport\Event\FileDownloadFailedException;
use BrainAppeal\BrainImport\Repository\FileRepository;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class FileRepositoryTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [IMPORT_PACKAGE_PATH];

    #[DataProvider('failedDownloads')]
    public function testExistingFileIsOnlyGivenUpIfTheRemoteFileIsMissing(TransferException $exception, bool $keepExistingFile): void
    {
        // The request factory of the core applies the HTTP settings of the installation, e.g. the proxy
        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->expects(self::once())->method('request')->willThrowException($exception);
        GeneralUtility::addInstance(RequestFactory::class, $requestFactory);
        $repository = $this->createRepository();

        try {
            $repository->downloadFile('https://user:secret@example.test/image.png', ['png'], sourceBaseUri: 'https://example.test/');
            self::fail('Expected the download to fail.');
        } catch (FileDownloadFailedException $e) {
            self::assertSame($keepExistingFile, $e->getKeepExistingFile());
            self::assertStringContainsString('https://example.test/image.png', $e->getMessage());
            self::assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    public static function failedDownloads(): iterable
    {
        $request = new Request('GET', 'https://example.test/image.png');
        yield 'missing file' => [new ClientException('Not found', $request, new Response(404)), false];
        yield 'server error' => [new ServerException('Unavailable', $request, new Response(503)), true];
        yield 'request without a response' => [new RequestException('Request failed', $request), true];
    }

    public function testRedirectToAnInternalServerIsBlocked(): void
    {
        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->expects(self::once())->method('request')
            ->with('https://example.test/image.png', 'GET', self::callback(static fn(array $options): bool => $options['allow_redirects'] === false))
            ->willReturn(new Response(302, ['Location' => 'http://127.0.0.1/image.png']));
        GeneralUtility::addInstance(RequestFactory::class, $requestFactory);

        try {
            $this->createRepository()->downloadFile('https://example.test/image.png', ['png'], sourceBaseUri: 'https://example.test/');
            self::fail('Expected the download to fail.');
        } catch (FileDownloadFailedException $e) {
            self::assertStringContainsString('was blocked', $e->getMessage());
            self::assertTrue($e->getKeepExistingFile());
        }
    }

    public function testRedirectIsFollowedWithoutHeadersOfTheOriginalServer(): void
    {
        $requests = [];
        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->expects(self::exactly(2))->method('request')
            ->willReturnCallback(static function (string $uri, string $method, array $options) use (&$requests): Response {
                $requests[$uri] = $options['headers'] ?? [];
                return count($requests) === 1
                    ? new Response(302, ['Location' => 'https://93.184.215.14/image.png'])
                    : new Response(200, ['Content-Type' => 'image/png']);
            });
        GeneralUtility::addInstance(RequestFactory::class, $requestFactory);

        $result = $this->createRepository()->downloadFile('https://example.test/image.png', ['png'], ['headers' => ['X-Test' => '1']], sourceBaseUri: 'https://example.test/');
        unlink($result['file']);

        self::assertSame('png', $result['extension']);
        self::assertSame(['https://example.test/image.png' => ['X-Test' => '1'], 'https://93.184.215.14/image.png' => []], $requests);
    }

    #[DataProvider('attachments')]
    public function testAttachmentTypesAreRestricted(string $contentType, bool $isAllowed): void
    {
        $requestFactory = self::createStub(RequestFactory::class);
        $requestFactory->method('request')->willReturn(new Response(200, ['Content-Type' => $contentType]));
        GeneralUtility::addInstance(RequestFactory::class, $requestFactory);
        $repository = $this->createRepository();
        $GLOBALS['TCA']['pages']['columns']['media']['config']['allowed'] = 'pdf,docx,ics,svg';
        $allowedExtensions = $repository->getAllowedFileExtensionsForTableAndField('pages', 'media');

        if (!$isAllowed) {
            $this->expectException(FileDownloadFailedException::class);
            $this->expectExceptionMessage('is not allowed');
        }
        $result = $repository->downloadFile('https://example.test/file', $allowedExtensions, sourceBaseUri: 'https://example.test/');
        unlink($result['file']);
        self::assertContains($result['extension'], $allowedExtensions);
    }

    public static function attachments(): iterable
    {
        yield 'pdf' => ['application/pdf', true];
        yield 'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', true];
        yield 'calendar' => ['text/calendar; charset=utf-8', true];
        yield 'html' => ['text/html; charset=utf-8', false];
        yield 'xhtml' => ['application/xhtml+xml', false];
        yield 'svg' => ['image/svg+xml', true];
        yield 'xml' => ['text/xml', false];
        yield 'javascript' => ['text/javascript', false];
    }

    private function createRepository(): FileRepository
    {
        return new FileRepository($this->get(ResourceFactory::class), new NullLogger(), $this->get(ConnectionPool::class));
    }
}
