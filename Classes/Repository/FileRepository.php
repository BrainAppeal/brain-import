<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Repository;

use BrainAppeal\BrainImport\DataCollection\DevelopmentMediaCache;
use BrainAppeal\BrainImport\Event\FileDownloadFailedException;
use BrainAppeal\BrainImport\Exception\ApiUnreachableException;
use BrainAppeal\BrainImport\Exception\ForbiddenDownloadTargetException;
use BrainAppeal\BrainImport\Utility\CategoryUtility;
use BrainAppeal\BrainImport\Utility\DownloadTargetValidator;
use BrainAppeal\BrainImport\Utility\UrlUtility;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriComparator;
use GuzzleHttp\Psr7\UriResolver;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Mime\MimeTypes;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Resource\Exception\ExistingTargetFileNameException;
use TYPO3\CMS\Core\Resource\Exception\FolderDoesNotExistException;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\Index\Indexer;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class FileRepository extends AbstractFileRepository
{
    /**
     * Local cache for allowed file extension for given table and field names
     * @var array<string, string[]>
     */
    protected array $localCacheAllowedFileTypes = [];

    private static ?int $indexedStorageUid = null;

    /**
     * Limits in seconds, so that a server that doesn't respond can't block the import; Guzzle waits forever by default
     */
    private const DOWNLOAD_TIME_LIMITS = ['connect_timeout' => 10, 'timeout' => 300];

    /**
     * Upper limit in seconds for the waiting time requested by a server, so that it can't block the import
     */
    private const MAX_RETRY_DELAY = 120;

    private const MAX_DOWNLOAD_REDIRECTS = 5;

    public function checkTargetFolderIsAccessible(string $targetFolderIdentifier, bool $refreshStorageIndex = true): ?Folder
    {
        if ($refreshStorageIndex) {
            self::$indexedStorageUid = null;
        }
        try {
            return $this->initializeFolder($targetFolderIdentifier);
        } catch (FolderDoesNotExistException) {
            $this->logger->error(sprintf('The target folder identifier %s does not exist', $targetFolderIdentifier));
        }
        return null;
    }

    /**
     * @param string $targetFolderIdentifier
     * @return Folder
     * @throws FolderDoesNotExistException
     */
    public function getFolderByIdentifier(string $targetFolderIdentifier): Folder
    {
        return $this->initializeFolder($targetFolderIdentifier);
    }

    /**
     * Initializes a folder based on the given target folder identifier. If the folder does not exist,
     * it will attempt to create the folder. Handles errors and logs issues during the process.
     *
     * @param string $targetFolderIdentifier The identifier of the target folder to initialize.
     * @return Folder The initialized or newly created folder object.
     * @throws FolderDoesNotExistException If the folder cannot be found or created.
     * @throws \Exception If any unexpected error occurs during the folder initialization.
     */
    protected function initializeFolder(string $targetFolderIdentifier): Folder
    {
        try {
            $folder = $this->resourceFactory->getFolderObjectFromCombinedIdentifier($targetFolderIdentifier);
        } /** @noinspection PhpRedundantCatchClauseInspection */ catch (FolderDoesNotExistException $e) {
            $parts = GeneralUtility::trimExplode(':', $targetFolderIdentifier);
            if (count($parts) === 2) {
                /** @var StorageRepository $storageRepository */
                $storageRepository = GeneralUtility::makeInstance(StorageRepository::class);
                $storage = $storageRepository->findByCombinedIdentifier($targetFolderIdentifier);
                /** @noinspection NullPointerExceptionInspection */
                $folder = $storage->createFolder($parts[1]);
            } else {
                $this->logger->error(sprintf('The target folder identifier %s is invalid', $targetFolderIdentifier));
                throw $e;
            }
        } catch (\Exception $e) {
            $this->logger->error(sprintf('Initializing the target folder failed for %s: %s', $targetFolderIdentifier, $e->getMessage()));
            throw $e;
        }
        $this->runStorageIndexing($folder->getStorage());
        return $folder;
    }

    /**
     * Runs the storage indexing for the specified storage ID.
     *
     * @param ResourceStorage $storage The resource storage to index.
     */
    protected function runStorageIndexing(ResourceStorage $storage): void
    {
        if (self::$indexedStorageUid === $storage->getUid()) {
            return;
        }
        $currentEvaluatePermissionsValue = $storage->getEvaluatePermissions();
        try {
            $storage->setEvaluatePermissions(false);
            $indexer = $this->getIndexer($storage);
            $indexer->processChangesInStorages();
        } catch (\Exception $e) {
            $this->logger->error(sprintf(
                'Storage indexing failed for storage %d. Message: %s',
                $storage->getUid(),
                $e->getMessage()
            ));
        } finally {
            $storage->setEvaluatePermissions($currentEvaluatePermissionsValue);
        }
        self::$indexedStorageUid = $storage->getUid();
    }

    /**
     * Gets the indexer
     *
     * @return \TYPO3\CMS\Core\Resource\Index\Indexer
     */
    protected function getIndexer(ResourceStorage $storage)
    {
        return GeneralUtility::makeInstance(Indexer::class, $storage);
    }

    /**
     * Downloads a file from a given URL and stores it in a temporary location.
     *
     * @param string $url URL of the file to be downloaded.
     * @param string[] $allowedExtensions Optional list of allowed file extensions
     * @param array $clientOptions
     * @param int $downloadAttemptCount
     * @param string|null $sourceBaseUri Base URI of the API; files of this server are always downloaded, all other
     *        files only if the server has a public address or is part of the extension setting "allowed_file_hosts"
     * @return array{file: string, extension: string, mimeType: string|null}
     */
    public function downloadFile(
        string $url,
        array $allowedExtensions = [],
        array $clientOptions = [],
        int $downloadAttemptCount = 0,
        ?string $sourceBaseUri = null
    ): array {
        $tempFile = GeneralUtility::tempnam('import_');
        $publicUrl = UrlUtility::removeCredentials($url);

        $cacheMode = getenv('BRAIN_IMPORT_MEDIA_CACHE_MODE');
        $mediaCache = in_array($cacheMode, ['record', 'replay'], true) && Environment::getContext()->isDevelopment()
            ? new DevelopmentMediaCache()
            : null;
        $cachePath = $mediaCache?->getPath($url, $clientOptions);
        $cachedMimeType = $cachePath !== null ? $mediaCache->restore($cachePath, $tempFile) : null;
        if ($cachedMimeType !== null) {
            $response = new Response(200, ['Content-Type' => $cachedMimeType]);
        } elseif ($mediaCache !== null && $cacheMode === 'replay') {
            @unlink($tempFile);
            throw new ApiUnreachableException(sprintf('Development media cache miss (%s).', basename($cachePath)));
        } else {
            try {
                $response = $this->requestFile($url, ['sink' => $tempFile] + $clientOptions + self::DOWNLOAD_TIME_LIMITS, $sourceBaseUri);
            } catch (ForbiddenDownloadTargetException $e) {
                @unlink($tempFile);
                throw new FileDownloadFailedException(sprintf('Download of %s was blocked: %s', $publicUrl, $e->getMessage()), true, 0, $e);
            } catch (GuzzleException $e) {
                $keepExistingFile = true;
                $statusCode = $e->getCode();
                // Add detailed information about the Request and Response (if available).
                // In Guzzle 8 only the exceptions with a response provide this method
                $response = $e instanceof RequestException && method_exists($e, 'getResponse') ? $e->getResponse() : null;
                if ($response !== null) {
                    $statusCode = $response->getStatusCode();
                    if ($downloadAttemptCount < 3 && $response->getStatusCode() === 429) {
                        $retryAfter = (int)($response->getHeader('Retry-After')[0] ?? 5);
                        $waitForSeconds = min(max($retryAfter, 5) + 3, self::MAX_RETRY_DELAY);
                        $this->logger->warning(sprintf('Rate limit exceeded for URL %s. Retrying in %d seconds.', $publicUrl, $waitForSeconds));
                        @unlink($tempFile);
                        sleep($waitForSeconds);
                        return $this->downloadFile($url, $allowedExtensions, $clientOptions, $downloadAttemptCount + 1, $sourceBaseUri);
                    }
                    $keepExistingFile = $response->getStatusCode() !== 404;
                }
                @unlink($tempFile);
                $message = sprintf('Download of %s failed: %s', $publicUrl, UrlUtility::removeCredentials($e->getMessage()));
                throw new FileDownloadFailedException($message, $keepExistingFile, $statusCode, $e);
            } catch (\Throwable $e) {
                @unlink($tempFile);
                $message = sprintf('An unexpected error occurred during attempted file download of %s: %s', $publicUrl, UrlUtility::removeCredentials($e->getMessage()));
                throw new FileDownloadFailedException($message, true, $e->getCode(), $e);
            }
        }

        if ($response->getStatusCode() !== 200) {
            @unlink($tempFile);
            $keepExistingFile = $response->getStatusCode() !== 404;
            $message = sprintf('Download of %s failed: %s', $publicUrl, $response->getReasonPhrase());
            throw new FileDownloadFailedException($message, $keepExistingFile, $response->getStatusCode());
        }
        $mimeType = $response->getHeader('Content-Type')[0] ?? null;
        $extension = null;
        if ($mimeType) {
            $mimeTypes = new MimeTypes();
            if (str_contains($mimeType, ';')) {
                $mimeType = explode(';', $mimeType)[0];
            }
            $extensions = $mimeTypes->getExtensions($mimeType);
            if (!empty($extensions[0])) {
                $extension = $extensions[0];
            }
        }
        if (!$extension) {
            @unlink($tempFile);
            $message = sprintf('The file extension cannot be determined for the url: %s (Response content type: %s)', $publicUrl, $mimeType);
            throw new FileDownloadFailedException($message, true);
        }
        if (!empty($allowedExtensions) && !in_array($extension, $allowedExtensions, true)) {
            @unlink($tempFile);
            $message = sprintf('The file extension %s for the url %s is not allowed (%s)', $extension, $publicUrl, implode(', ', $allowedExtensions));
            throw new FileDownloadFailedException($message, false);
        }
        if ($cachePath !== null && $cachedMimeType === null) {
            try {
                $mediaCache->store($cachePath, $tempFile, $mimeType);
            } catch (ApiUnreachableException $exception) {
                @unlink($tempFile);
                throw $exception;
            }
        }
        return ['file' => $tempFile, 'mimeType' => $mimeType, 'extension' => $extension];
    }

    /**
     * Requests a file and follows redirects. The address of each server is checked before the request, therefore the
     * redirects can't be left to Guzzle.
     *
     * @param array<string, mixed> $options
     * @throws GuzzleException
     * @throws ForbiddenDownloadTargetException
     */
    private function requestFile(string $url, array $options, ?string $sourceBaseUri): ResponseInterface
    {
        // Applies the HTTP settings of the TYPO3 installation, e.g. the proxy
        $requestFactory = GeneralUtility::makeInstance(RequestFactory::class);
        $targetValidator = GeneralUtility::makeInstance(DownloadTargetValidator::class);
        $curlOptions = ($options['curl'] ?? []) + ($GLOBALS['TYPO3_CONF_VARS']['HTTP']['curl'] ?? []);
        $uri = new Uri($url);
        for ($redirectCount = 0; $redirectCount <= self::MAX_DOWNLOAD_REDIRECTS; ++$redirectCount) {
            $uri = $targetValidator->normalize($uri);
            $options['allow_redirects'] = false;
            $options['curl'] = $targetValidator->validate($uri, $sourceBaseUri) + $curlOptions;
            $response = $requestFactory->request((string)$uri, 'GET', $options);
            $location = $response->getHeaderLine('Location');
            if ($location === '' || !in_array($response->getStatusCode(), [301, 302, 303, 307, 308], true)) {
                return $response;
            }
            $nextUri = UriResolver::resolve($uri, new Uri($location));
            if (UriComparator::isCrossOrigin($uri, $nextUri)) {
                // Headers and credentials are only intended for the original server
                unset($options['headers'], $options['auth'], $options['cookies'], $options['cert'], $options['ssl_key']);
            }
            $uri = $nextUri;
        }
        throw new ForbiddenDownloadTargetException('Too many redirects', 1798329610);
    }

    /**
     * Copies a local file to a temporary file. The temporary file can be moved to the FAL storage
     * without removing the local source file.
     *
     * @param string $filePath The absolute path of the local file
     * @return string The path of the temporary file
     * @throws \RuntimeException If the file could not be copied
     */
    public function copyLocalFile(string $filePath): string
    {
        $tempFile = GeneralUtility::tempnam('import_');
        if (!@copy($filePath, $tempFile)) {
            @unlink($tempFile);
            throw new \RuntimeException(sprintf('Local file %s could not be copied', $filePath), 1779020400);
        }
        return $tempFile;
    }

    /**
     * Downloads a file from a given URL, stores it in a temporary location,
     * and moves it to the specified target folder in the File Abstraction Layer (FAL) with a given prefix.
     *
     * @param Folder $targetFolder The target folder where the downloaded file should be stored.
     * @param string $tempFile The path to the temporary file
     * @param string $filename The target filename
     * @param int|null $existingFileUid Optional id of an existing file to be replaced.
     * @return File The resulting file object created in the FAL storage.
     * @throws ExistingTargetFileNameException
     */
    public function saveTempFileToFal(
        Folder $targetFolder,
        string $tempFile,
        string $filename,
        ?int $existingFileUid
    ): File {
        $storage = $targetFolder->getStorage();
        // TYPO3 > 13
        if (class_exists(DuplicationBehavior::class)) {
            $conflictMode = DuplicationBehavior::REPLACE;
        } /** @noinspection PhpUndefinedClassInspection */ elseif (class_exists(\TYPO3\CMS\Core\Resource\DuplicationBehavior::class)) {
            // TYPO3 < 14
            $conflictMode = \TYPO3\CMS\Core\Resource\DuplicationBehavior::REPLACE;
        } else {
            throw new \RuntimeException('Unsupported TYPO3 version for file conflict handling', 1694575200);
        }
        if ($existingFileUid) {

            try {
                $fileObject = $this->resourceFactory->getFileObject($existingFileUid);
                if ($fileObject->getName() !== $filename) {
                    $storage->renameFile($fileObject, $filename, $conflictMode);
                }
                $storage->replaceFile($fileObject, $tempFile);
                // Delete the temporary file
                @unlink($tempFile);
                return $fileObject;
            } catch (\Throwable) {
            }
        }
        $file = $storage->addFile($tempFile, $targetFolder, $filename, $conflictMode);
        /** @var File $file */
        // Delete the temporary file
        @unlink($tempFile);
        return $file;
    }

    /**
     * Updates the metadata for a specified file with the provided metadata values.
     *
     * @param File $file The file object whose metadata is to be updated.
     * @param array $metaDataValues An associative array of metadata keys and corresponding values to update.
     * @param int[]|null $categoryUidList Optional category UIDs to be added to the file's metadata.'
     */
    public function updateFileMetaData(File $file, array $metaDataValues, ?array $categoryUidList = null): void
    {
        if (empty($metaDataValues) && empty($categoryUidList)) {
            return;
        }
        $table = 'sys_file_metadata';
        $tableColumns = $this->getTableColumns($table);
        $metaDataAspect = $file->getMetaData();
        $hasChanges = false;
        if (!empty($categoryUidList)) {
            $metaDataValues['categories'] = count($categoryUidList);
        }
        foreach ($metaDataValues as $key => $value) {
            $column = $tableColumns[$key] ?? null;
            if ($column && $column->getLength() > 0) {
                $value = $this->ensureMaxBytes((string)$value, $column->getLength());
            }
            if (!$metaDataAspect->offsetExists($key) || $metaDataAspect->offsetGet($key) !== $value) {
                $metaDataAspect->offsetSet($key, $value);
                $hasChanges = true;
            }
        }
        if ($hasChanges) {
            try {
                $metaDataAspect->save();
            } catch (\Throwable $e) {
                $this->logger->error(sprintf('Saving the file metadata failed for %s: %s (%s:%s; %s)', $file->getPublicUrl(), $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString()), ['metadata' => $metaDataAspect->get()]);
            }
        }
        if (!empty($categoryUidList)) {
            foreach ($categoryUidList as $categoryUid) {
                CategoryUtility::addReference($file->getUid(), $categoryUid, $table, 'categories');
            }
        }
    }

    /**
     * Returns the list of allowed file extension for the given table and field.
     * Returns an empty array if no restrictions exist
     *
     * @return string[]
     */
    public function getAllowedFileExtensionsForTableAndField(string $table, string $field): array
    {
        $cacheKey = $table . '-' . $field;
        if (!array_key_exists($cacheKey, $this->localCacheAllowedFileTypes)) {
            $allowedTypesGroup = $GLOBALS['TCA'][$table]['columns'][$field]['config']['allowed'] ?? null;
            $returnValue = [];
            if ($allowedTypesGroup) {
                if (is_array($allowedTypesGroup)) {
                    $returnValue = $allowedTypesGroup;
                } elseif ((string)$allowedTypesGroup !== '') {
                    $returnValue = GeneralUtility::trimExplode(',', $allowedTypesGroup);
                }

                if (!empty($returnValue)) {
                    $returnValue = array_unique(array_map('strtolower', $returnValue));
                }
            }
            $this->localCacheAllowedFileTypes[$cacheKey] = $returnValue;
        }
        return $this->localCacheAllowedFileTypes[$cacheKey];
    }
}
