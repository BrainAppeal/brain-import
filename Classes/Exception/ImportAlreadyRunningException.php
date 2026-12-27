<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Exception;

/**
 * Exception thrown when an import process is already running.
 */
class ImportAlreadyRunningException extends \Exception
{
    /**
     * Constructor for initializing the exception when an import is already running.
     *
     * @param int $importId The identifier of the import process.
     * @param int $code The error code for the exception. Default is 429.
     * @param \Throwable|null $previous The previous throwable used for exception chaining, if any.
     */
    public function __construct(int $importId, int $code = 429, ?\Throwable $previous = null)
    {
        $message = sprintf('Import %d is already running.', $importId);
        parent::__construct($message, $code, $previous);
    }

    /**
     * Another process holds the lock of the import source; the uid of its import entry is not known
     */
    public static function forImportSource(string $importSource, ?\Throwable $previous = null): self
    {
        $exception = new self(0, 429, $previous);
        $exception->message = sprintf('Another import for source %s is already running.', $importSource);
        return $exception;
    }
}
