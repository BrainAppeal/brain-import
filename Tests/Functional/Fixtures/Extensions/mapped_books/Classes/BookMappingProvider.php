<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Fixtures\MappedBooks;

use BrainAppeal\BrainImport\Configuration\ImportDefinition;
use BrainAppeal\BrainImport\Configuration\ImportMappingProviderInterface;

final readonly class BookMappingProvider implements ImportMappingProviderInterface
{
    private const MAPPING = [
        'tx_mappedbooks_book' => [
            'options' => [
                'importGroupKey' => 'mapped',
                'referenceUid' => 'external_id',
                'targetImportSourceField' => 'catalog',
                'deleteMissing' => true,
            ],
            'fields' => [
                'external_id' => ['field' => 'id'],
                'title' => ['field' => 'name'],
            ],
        ],
    ];

    public function getTableOptions(ImportDefinition $definition, string $table): array
    {
        return self::MAPPING[$table]['options'] ?? [];
    }

    public function getFieldMappings(ImportDefinition $definition, string $table): array
    {
        return self::MAPPING[$table]['fields'] ?? [];
    }
}
