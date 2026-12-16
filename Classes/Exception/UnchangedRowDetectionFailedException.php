<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Exception;

/**
 * Exception thrown when the import rows cannot be compared with the already imported records.
 *
 * Without this comparison every record would be imported again on each run, so the import is stopped instead.
 */
class UnchangedRowDetectionFailedException extends \RuntimeException
{
    /**
     * @param int $importId The identifier of the import process.
     * @param string $table The target table whose records could not be compared.
     * @param \Throwable $previous The database error that caused the comparison to fail.
     */
    public function __construct(int $importId, string $table, \Throwable $previous)
    {
        $message = sprintf(
            'Detecting unchanged records failed for import entry %d (table %s): %s',
            $importId,
            $table,
            $previous->getMessage()
        );
        if (str_contains($previous->getMessage(), 'Illegal mix of collations')) {
            $message .= ' The import tables and the target table use different collations. Convert them to the same'
                . ' collation and set it in $GLOBALS[\'TYPO3_CONF_VARS\'][\'DB\'][\'Connections\'][\'Default\'][\'defaultTableOptions\'].';
        }
        parent::__construct($message, 1796810127, $previous);
    }
}
