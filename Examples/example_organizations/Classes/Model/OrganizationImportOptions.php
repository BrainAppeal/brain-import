<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Examples\Organizations\Model;

use BrainAppeal\BrainImport\Model\AbstractImportOptions;

final class OrganizationImportOptions extends AbstractImportOptions
{
    public const IMPORT_SOURCE = 'organizations';

    private string $exportFile;

    /**
     * @param array<string, mixed> $configuration Requires "importStoragePid" and "exportFile"
     */
    public function __construct(array $configuration)
    {
        parent::__construct(self::IMPORT_SOURCE, $configuration);
        $this->exportFile = (string)$configuration['exportFile'];
    }

    public function getExportFile(): string
    {
        return $this->exportFile;
    }

    public function getCachePrefix(): string
    {
        return 'example_organizations';
    }

    /**
     * Without a TYPO3 backend user (e.g. in the scheduler) update the slugs directly in the database
     */
    public function useDataHandlerForSlugUpdates(): bool
    {
        return false;
    }
}
