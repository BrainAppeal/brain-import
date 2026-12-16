<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Examples\Publications\Model;

use BrainAppeal\BrainImport\Model\AbstractImportOptions;

final class PublicationImportOptions extends AbstractImportOptions
{
    public const IMPORT_SOURCE = 'publications';

    protected array $optionalExtensionConfigurationFields = [
        'forceUpdate',
        'completeUpdate',
        'debug',
        'chunkSize',
        'pageSize',
    ];

    private string $apiBaseUrl;
    private string $query;
    private string $coverDirectory;
    private int $pageSize;

    /**
     * @param array<string, mixed> $configuration Requires "importStoragePid", "apiBaseUrl", "query",
     *                                            "coverDirectory" and "importTargetResourceIdentifier"
     *                                            (FAL folder for the covers, e.g. "1:/publications/")
     */
    public function __construct(array $configuration)
    {
        parent::__construct(self::IMPORT_SOURCE, $configuration);
        $this->apiBaseUrl = (string)$configuration['apiBaseUrl'];
        $this->query = (string)$configuration['query'];
        $this->coverDirectory = rtrim((string)$configuration['coverDirectory'], '/');
        $this->pageSize = (int)($configuration['pageSize'] ?? 0) ?: 50;
    }

    public function getPageSize(): int
    {
        return $this->pageSize;
    }

    public function getApiBaseUrl(): string
    {
        return $this->apiBaseUrl;
    }

    public function getQuery(): string
    {
        return $this->query;
    }

    public function getCoverDirectory(): string
    {
        return $this->coverDirectory;
    }

    public function getCachePrefix(): string
    {
        return 'example_publications';
    }
}
