<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Exception;

/**
 * Exception thrown if a file must not be downloaded from the given server
 */
class ForbiddenDownloadTargetException extends \RuntimeException {}
