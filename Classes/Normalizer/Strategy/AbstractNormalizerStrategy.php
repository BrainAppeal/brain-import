<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Normalizer\Strategy;

use BrainAppeal\BrainImport\Configuration\ImportFieldConfigurationModel;
use BrainAppeal\BrainImport\Utility\DataParser;

/**
 * Abstract strategy for normalizing values.
 */
abstract readonly class AbstractNormalizerStrategy implements NormalizerStrategyInterface
{
    protected bool $isNullable;
    protected DataParser $parser;

    public function __construct(ImportFieldConfigurationModel $mapEntry)
    {
        $this->parser = new DataParser();
        $this->isNullable = $mapEntry->isNullable();
    }
}
