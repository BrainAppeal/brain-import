<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\DataCollection;

use BrainAppeal\BrainImport\Exception\ApiUnreachableException;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class DevelopmentMediaCache
{
    private const MAX_AGE_SECONDS = 14 * 86400;

    public function getPath(string $url, array $clientOptions): string
    {
        $directory = Environment::getVarPath() . '/transient/brain-import/media';
        $key = hash('sha256', serialize([$url, $clientOptions]));
        return $directory . '/' . $key;
    }

    public function restore(string $path, string $destination): ?string
    {
        if (!is_file($path) || filemtime($path) < time() - self::MAX_AGE_SECONDS) {
            return null;
        }
        $source = fopen($path, 'rb');
        if ($source === false) {
            return null;
        }
        try {
            $header = fgets($source, 512);
            if ($header === false || !str_ends_with($header, "\n") || trim($header) === '') {
                return null;
            }
            $target = fopen($destination, 'wb');
            if ($target === false) {
                return null;
            }
            try {
                $bytes = stream_copy_to_stream($source, $target);
                $stat = fstat($source);
                return $bytes !== false && $stat !== false && $bytes === $stat['size'] - strlen($header)
                    ? trim($header)
                    : null;
            } finally {
                fclose($target);
            }
        } finally {
            fclose($source);
        }
    }

    public function store(string $path, string $sourcePath, string $mimeType): void
    {
        $directory = dirname($path);
        GeneralUtility::mkdir_deep($directory);
        $temporaryPath = tempnam($directory, 'download-');
        if ($temporaryPath === false) {
            throw new ApiUnreachableException('Unable to create a temporary media cache file.');
        }
        try {
            $source = fopen($sourcePath, 'rb');
            $target = fopen($temporaryPath, 'wb');
            try {
                $header = $mimeType . "\n";
                $size = filesize($sourcePath);
                if ($source === false || $target === false || $size === false
                    || fwrite($target, $header) !== strlen($header)
                    || stream_copy_to_stream($source, $target) !== $size
                    || !fflush($target)
                ) {
                    throw new ApiUnreachableException('Unable to store a media cache response.');
                }
            } finally {
                if (is_resource($source)) {
                    fclose($source);
                }
                if (is_resource($target)) {
                    fclose($target);
                }
            }
            if (!rename($temporaryPath, $path)) {
                throw new ApiUnreachableException('Unable to publish a media cache response.');
            }
        } finally {
            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }
        }
    }
}
