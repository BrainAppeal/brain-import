<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Configuration;

use BrainAppeal\BrainImport\DataTransformer\ImportDataTransformerInterface;
use BrainAppeal\BrainImport\Normalizer\Strategy\NormalizerStrategyRegistry;

/**
 * Checks the options of an import mapping, independent of where the mapping is stored.
 *
 * It works with the raw options, so all problems of a table can be reported at once.
 */
final readonly class ImportConfigurationValidator
{
    private const TABLE_OPTIONS = [
        'apiEndpoint', 'apiFilterParameter', 'apiListItemContainsAllData', 'attributeList', 'childRecordTypes',
        'completeList', 'dataTransformerClass', 'deleteMissing', 'excludeFromUpdateFields', 'importField', 'importGroupKey',
        'listImportField', 'priority', 'referenceUid', 'targetImportSourceField',
    ];

    private const FIELD_OPTIONS = [
        'additional_fields', 'alt_text_source_field', 'attribute', 'collection_normalizer', 'custom_process',
        'exclude_values', 'fallback_field', 'field', 'file_meta_data_fields', 'force_processing', 'foreign_match_field', 'is_local',
        'is_optional', 'language', 'mapValues', 'mm_table', 'name_import_field', 'normalizer',
        'on_reference_not_found', 'postProcessing', 'precision', 'reference_table', 'strict_length',
        'timestamp_import_field', 'timestamp_normalizer', 'type',
    ];

    private const CHILD_RECORD_OPTIONS = ['identifier', 'isListType', 'isManyToMany', 'referenceFieldName'];

    public function __construct(
        private ImportDefinitionRegistry $definitions,
        private ImportTableConfigurationProvider $configurationProvider,
    ) {}

    /**
     * @return list<ImportConfigurationProblem>
     */
    public function validate(string $table): array
    {
        $definition = $this->definitions->forTable($table);
        if ($definition === null) {
            return [];
        }
        $columns = $this->configurationProvider->getTableColumnNames($table);
        // Options set to null are treated as not set. This allows conditional options.
        $options = $this->withoutNull($definition->mappingProvider->getTableOptions($definition, $table));
        $problems = $this->validateTableOptions($definition, $table, $options, $columns);
        foreach ($definition->mappingProvider->getFieldMappings($definition, $table) as $column => $fieldOptions) {
            array_push($problems, ...$this->validateFieldOptions(
                $definition,
                $table,
                $column,
                $this->withoutNull($fieldOptions),
                $columns,
            ));
        }
        return $problems;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, string> $columns
     * @return list<ImportConfigurationProblem>
     */
    private function validateTableOptions(ImportDefinition $definition, string $table, array $options, array $columns): array
    {
        $problems = $this->findUnknownOptions($definition, $table, null, $options, self::TABLE_OPTIONS);
        $error = static function (string $message) use (&$problems, $table): void {
            $problems[] = new ImportConfigurationProblem($table, null, $message, true);
        };
        foreach (['referenceUid', 'targetImportSourceField'] as $option) {
            if (isset($options[$option]) && !$this->hasColumn($columns, $options[$option])) {
                $error(sprintf('The column %s of the option "%s" does not exist.', $this->export($options[$option]), $option));
            }
        }
        // Other truthy values such as 1 would silently disable the deletion
        foreach (['deleteMissing', 'completeList'] as $option) {
            if (isset($options[$option]) && !is_bool($options[$option])) {
                $error(sprintf('The option "%s" must be true or false.', $option));
            }
        }
        if (isset($options['excludeFromUpdateFields']) && !is_array($options['excludeFromUpdateFields'])) {
            $error('The option "excludeFromUpdateFields" must be an array.');
        }
        $transformer = $options['dataTransformerClass'] ?? null;
        if ($transformer !== null && (!is_string($transformer) || !is_a($transformer, ImportDataTransformerInterface::class, true))) {
            $error(sprintf('The class %s of the option "dataTransformerClass" does not exist or does not implement %s.', $this->export($transformer), ImportDataTransformerInterface::class));
        }
        $childRecordTypes = $options['childRecordTypes'] ?? [];
        if (!is_array($childRecordTypes)) {
            $error('The option "childRecordTypes" must be an array.');
            return $problems;
        }
        foreach ($childRecordTypes as $childTable => $childOptions) {
            if ($this->definitions->forTable((string)$childTable) !== $definition) {
                $error(sprintf('The table "%s" in "childRecordTypes" is not part of the import "%s".', $childTable, $definition->id));
            }
            if (!is_array($childOptions) || !isset($childOptions['identifier'], $childOptions['isListType'])) {
                $error(sprintf('The options "identifier" and "isListType" are required for "%s" in "childRecordTypes".', $childTable));
                continue;
            }
            array_push($problems, ...$this->findUnknownOptions($definition, $table, null, $childOptions, self::CHILD_RECORD_OPTIONS));
        }
        return $problems;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, string> $columns
     * @return list<ImportConfigurationProblem>
     */
    private function validateFieldOptions(ImportDefinition $definition, string $table, string $column, array $options, array $columns): array
    {
        $problems = $this->findUnknownOptions($definition, $table, $column, $options, self::FIELD_OPTIONS);
        $error = static function (string $message) use (&$problems, $table, $column): void {
            $problems[] = new ImportConfigurationProblem($table, $column, $message, true);
        };
        if (!$this->hasColumn($columns, $column)) {
            $problems[] = new ImportConfigurationProblem($table, $column, 'The column does not exist in the database.', false);
        }
        $field = $options['field'] ?? '';
        if (!is_scalar($field) && (!is_array($field) || $field === [] || array_filter($field, is_scalar(...)) !== $field)) {
            $error('The option "field" must be a field name or a list of field names.');
        }
        if (isset($options['fallback_field']) && !is_string($options['fallback_field'])) {
            $error('The option "fallback_field" must be a field name.');
        }
        foreach (['normalizer', 'collection_normalizer', 'timestamp_normalizer'] as $option) {
            $normalizer = $options[$option] ?? '';
            if ($normalizer !== '' && (!is_string($normalizer) || !NormalizerStrategyRegistry::supports($normalizer))) {
                $error(sprintf('Unknown normalizer %s in the option "%s".', $this->export($normalizer), $option));
            }
        }
        foreach (['mapValues', 'exclude_values', 'file_meta_data_fields', 'additional_fields', 'postProcessing'] as $option) {
            if (isset($options[$option]) && !is_array($options[$option])) {
                $error(sprintf('The option "%s" must be an array.', $option));
            }
        }
        if (isset($options['on_reference_not_found']) && $options['on_reference_not_found'] !== 'set_empty_value') {
            $error('The option "on_reference_not_found" only supports "set_empty_value".');
        }
        if (!in_array($options['custom_process'] ?? 'default', ['default', 'files'], true)) {
            $problems[] = new ImportConfigurationProblem(
                $table,
                $column,
                sprintf('The process %s is not handled by Brain Import. The column is only imported if your own code processes it.', $this->export($options['custom_process'])),
                false,
            );
        }
        return $problems;
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $knownOptions
     * @return list<ImportConfigurationProblem>
     */
    private function findUnknownOptions(ImportDefinition $definition, string $table, ?string $column, array $options, array $knownOptions): array
    {
        $problems = [];
        foreach (array_diff(array_keys($options), $knownOptions, $definition->customOptions) as $option) {
            $message = sprintf('Unknown option "%s".', $option);
            foreach ($knownOptions as $knownOption) {
                if (levenshtein(strtolower((string)$option), strtolower($knownOption)) <= 2) {
                    $message .= sprintf(' Did you mean "%s"?', $knownOption);
                    break;
                }
            }
            $problems[] = new ImportConfigurationProblem($table, $column, $message, false);
        }
        return $problems;
    }

    /**
     * @param array<string, string> $columns Column names by lowercase column name
     */
    private function hasColumn(array $columns, mixed $column): bool
    {
        return is_string($column) && isset($columns[strtolower($column)]);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function withoutNull(array $options): array
    {
        return array_filter($options, static fn(mixed $value): bool => $value !== null);
    }

    private function export(mixed $value): string
    {
        return is_scalar($value) ? '"' . $value . '"' : get_debug_type($value);
    }
}
