<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Examples\Events\Model;

use BrainAppeal\BrainImport\Model\AbstractImportOptions;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Options of a single event import run.
 *
 * The generic options (storage page, chunk size, force update, ...) are handled by the parent class.
 * This class adds the API access data and the API call budget.
 */
final class EventImportOptions extends AbstractImportOptions
{
    /**
     * The import group from the TCA ("importGroupKey") and the import definition ("groups")
     */
    public const IMPORT_SOURCE = 'events';

    protected array $optionalExtensionConfigurationFields = [
        'developmentLocalCacheAgeInDays',
        'forceUpdate',
        'completeUpdate',
        'debug',
        'targetImportSource',
        'chunkSize',
        'maxApiCalls',
        // The command passes the storage page as argument
        'importStoragePid',
    ];

    private string $apiBaseUrl;
    private string $apiKey;
    private int $maxApiCalls;

    /**
     * @param array<string, mixed> $extensionConfiguration
     */
    public function __construct(array $extensionConfiguration, ?InputInterface $input = null)
    {
        parent::__construct(self::IMPORT_SOURCE, $extensionConfiguration, $input);
        $this->apiBaseUrl = (string)$extensionConfiguration['apiBaseUrl'];
        $this->apiKey = (string)$extensionConfiguration['apiKey'];
        $this->maxApiCalls = (int)($extensionConfiguration['maxApiCalls'] ?? 0);
        if ($input !== null && $input->hasOption('max-api-calls') && $input->getOption('max-api-calls') !== null) {
            $this->maxApiCalls = (int)$input->getOption('max-api-calls');
        }
    }

    public function getApiBaseUrl(): string
    {
        return $this->apiBaseUrl;
    }

    public function getApiKey(): string
    {
        return $this->apiKey;
    }

    /**
     * Maximum number of API requests per run. 0 means unlimited.
     */
    public function getMaxApiCalls(): int
    {
        return $this->maxApiCalls;
    }

    public function getCachePrefix(): string
    {
        return 'example_events';
    }

    /**
     * A run that stops at the API call limit is continued by the next run.
     */
    public function supportsContinuedImport(): bool
    {
        return true;
    }
}
