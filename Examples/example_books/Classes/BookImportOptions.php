<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Examples\Books;

use BrainAppeal\BrainImport\Model\AbstractImportOptions;

/**
 * Options for the "books" and the "archive" import group.
 *
 *     new BookImportOptions('books', ['importStoragePid' => 1, 'chunkSize' => 500]);
 */
final class BookImportOptions extends AbstractImportOptions
{
    /**
     * Prefix of the cache tags that are flushed after records have been written
     */
    public function getCachePrefix(): string
    {
        return $this->getImportSource();
    }

    /**
     * Keep an unfinished run (e.g. after reaching the chunk size) and continue it with the next call
     */
    public function supportsContinuedImport(): bool
    {
        return true;
    }
}
