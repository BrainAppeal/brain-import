<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\DataTransformer;

use BrainAppeal\BrainImport\Configuration\ImportFieldConfigurationModel;
use BrainAppeal\BrainImport\Model\ImportFileMappingModel;
use BrainAppeal\BrainImport\Model\ImportRecordModel;
use BrainAppeal\BrainImport\Normalizer\Strategy\NormalizerStrategyRegistry;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * A helper class for transforming and processing file-related import data.
 * This class provides utilities for determining file processing requirements
 * and generating import file mappings with associated metadata and processing types.
 */
class FileDataTransformerHelper
{
    /**
     * @var RawValueExtractor
     */
    private RawValueExtractor $rawValueExtractor;

    /**
     * Optional base URI for retrieving remote files.
     * @var string|null $baseUri
     */
    private ?string $baseUri = null;

    /**
     * @param ImportFieldConfigurationModel[] $fileImportMap
     */
    public function __construct(private readonly array $fileImportMap)
    {
        $this->rawValueExtractor = GeneralUtility::makeInstance(RawValueExtractor::class);
    }

    /**
     * Determines if file processing is required based on the provided import data.
     * If no import data is provided, the method will return true if the import configuration contains any file import fields.
     *
     * @param ?array $importData An array containing the data to be imported.
     * @return bool Returns true if file processing is required, otherwise false.
     */
    public function requiresFileProcessing(?array $importData): bool
    {
        foreach ($this->fileImportMap as $fieldMap) {
            if (!empty($importData[$fieldMap->getSourceField()]) || $fieldMap->get('force_processing')) {
                return true;
            }
            foreach ($this->getAdditionalImportFields($fieldMap) as $additionalImportField) {
                if (!empty($importData[$additionalImportField])) {
                    return true;
                }
            }
            $fileModifiedAt = $this->getFileModifiedAtValue($importData, $fieldMap);
            if (!empty($fileModifiedAt)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Generates a mapping of importable file data with associated metadata and processing types.
     * This method evaluates the presence and modification timestamps of files within the import data
     * to determine the required processing action (e.g. check for deletion, update, or creation).
     *
     * @param ImportRecordModel $importRecordModel
     * @return array<ImportFileMappingModel> An array representing the mapping of file fields to their metadata and processing instructions.
     */
    public function getImportFileMapping(ImportRecordModel $importRecordModel): array
    {
        $targetRecordId = $importRecordModel->getTargetRecordId();
        if (!$targetRecordId) {
            return [];
        }
        $mapping = [];
        $importData = $importRecordModel->getImportData();
        foreach ($this->fileImportMap as $fieldMap) {
            $isLocal = (bool)$fieldMap->get('is_local');
            $importFields = [$fieldMap->getFieldOrFieldList(), ...$this->getAdditionalImportFields($fieldMap)];
            foreach ($importFields as $importField) {
                $fileUri = trim((string)$this->rawValueExtractor->getRawValueForMapEntry($importData, $fieldMap, $importField));
                $fileModifiedAt = $this->getFileModifiedAtValue($importData, $fieldMap);
                $fileName = $this->getFileName($importRecordModel, $fieldMap);
                $fileIsLocal = $isLocal && $fileUri !== '' && !str_starts_with($fileUri, 'http');
                if ($fileIsLocal) {
                    $fileUri = $this->getLocalFilePath($fileUri);
                    if ($fileUri === null) {
                        continue;
                    }
                    // The modification time of the local file is used to detect changed files
                    $fileModifiedAt = (int)filemtime($fileUri);
                    // Local files are stored with the given file name, so it must contain the file extension
                    $fileName = $fieldMap->get('name_import_field')
                        ? $fileName . '.' . pathinfo($fileUri, PATHINFO_EXTENSION)
                        : basename($fileUri);
                } elseif ($fileUri !== '' && $this->baseUri && !str_starts_with($fileUri, 'http')) {
                    $fileUri = rtrim($this->baseUri, '/') . '/' . ltrim($fileUri, '/');
                }
                $importFileModel = new ImportFileMappingModel(
                    $importRecordModel->getTargetTable(),
                    $importRecordModel->getSourceRecordIdentifier(),
                    $fieldMap->getTargetField(),
                    $targetRecordId,
                    $importRecordModel->getPid(),
                    $fileModifiedAt,
                    $fileName,
                    $fileUri,
                    $importRecordModel->getLanguageUid(),
                );
                $importFileModel->setIsLocal($fileIsLocal);
                $importFileModel->setSourceBaseUri($this->baseUri);
                $this->addImportFileMetaData($importFileModel, $importRecordModel, $fieldMap);
                $mapping[] = $importFileModel;
            }
        }
        return $mapping;
    }

    protected function addImportFileMetaData(ImportFileMappingModel $importFileModel, ImportRecordModel $importRecordModel, ImportFieldConfigurationModel $fieldMap): void
    {
        $metaDataImportFields = $fieldMap->get('file_meta_data_fields');
        if (empty($metaDataImportFields)) {
            $metaDataImportFields = [];
        }
        $alternativeImportField = $fieldMap->get('alt_text_source_field');
        if (!empty($alternativeImportField)) {
            $metaDataImportFields['alternative'] = $alternativeImportField;
        }
        if (empty($metaDataImportFields)) {
            return;
        }
        $importData = $importRecordModel->getImportData();
        foreach ($metaDataImportFields as $metaKey => $importField) {
            try {
                $rawValue = $this->rawValueExtractor->getRawValueForMapEntry($importData, $fieldMap, $importField);
                if (!empty($rawValue) && is_scalar($rawValue)) {
                    $importFileModel->addMetaData($metaKey, (string)$rawValue);
                }
            } catch (\Exception) {
            }
        }
    }

    /**
     * Generates the file name based on the provided import record and field mapping configuration.
     *
     * @param ImportRecordModel $importRecordModel The import record model containing the target table and associated data.
     * @param ImportFieldConfigurationModel $fieldMap The configuration model that defines how to map and optionally extract the name from import data.
     * @return string The generated file name as a string.
     */
    protected function getFileName(ImportRecordModel $importRecordModel, ImportFieldConfigurationModel $fieldMap): string
    {
        $targetField = $fieldMap->getTargetField();
        $fileName = $importRecordModel->getTargetTable() . '-' . $targetField;
        if ($nameImportField = $fieldMap->get('name_import_field')) {
            $importData = $importRecordModel->getImportData();
            try {
                $rawValue = $this->rawValueExtractor->getRawValueForMapEntry($importData, $fieldMap, $nameImportField);
                if (!empty($rawValue) && is_scalar($rawValue)) {
                    $lastDotPos = strrpos($rawValue, '.');
                    $fileName = $lastDotPos > 0 ? substr($rawValue, 0, $lastDotPos) : $rawValue;
                }
            } catch (\Exception) {
            }
        }
        return $fileName;
    }

    /**
     * Retrieves the file modified timestamp value from the provided import data using the specified field mapping configuration.
     *
     * @param array<string, mixed> $importData The import data, where keys represent identifiers and values represent the associated data.
     * @param ImportFieldConfigurationModel $fieldMap The configuration model that defines how to map and normalize the timestamp field.
     * @return int The normalized file modified timestamp as an integer.
     */
    protected function getFileModifiedAtValue(array $importData, ImportFieldConfigurationModel $fieldMap): int
    {
        $fileModifiedAt = null;
        if ($timestampImportField = $fieldMap->get('timestamp_import_field')) {
            try {
                $fileModifiedAt = $this->rawValueExtractor->getRawValueForMapEntry($importData, $fieldMap, $timestampImportField);
            } catch (\Exception) {
                return 0;
            }
            if (!empty($fileModifiedAt) && $normalizerKey = (string)$fieldMap->get('timestamp_normalizer')) {
                $normalizer = NormalizerStrategyRegistry::getNormalizerForImportField($normalizerKey, $fieldMap);
                if ($normalizer) {
                    $fileModifiedAt = $normalizer->normalize($fileModifiedAt);
                }
            }
        }
        return (int)$fileModifiedAt;
    }

    /**
     * Returns the import fields configured in "additional_fields". Each of them provides a further file
     * for the same target field (e.g. a second image path in a separate column of the import data).
     *
     * @return string[]
     */
    protected function getAdditionalImportFields(ImportFieldConfigurationModel $fieldMap): array
    {
        $additionalFields = $fieldMap->get('additional_fields');
        return is_array($additionalFields) ? array_values($additionalFields) : [];
    }

    /**
     * Resolves the path of a local file ("is_local" configuration). Relative paths are resolved
     * against the project path.
     *
     * @return string|null The absolute path or null, if the file does not exist
     */
    protected function getLocalFilePath(string $filePath): ?string
    {
        if (is_file($filePath)) {
            return $filePath;
        }
        $filePath = Environment::getProjectPath() . '/' . ltrim($filePath, '/');
        return is_file($filePath) ? $filePath : null;
    }

    public function getBaseUri(): ?string
    {
        return $this->baseUri;
    }

    public function setBaseUri(?string $baseUri): void
    {
        $this->baseUri = $baseUri;
    }
}
