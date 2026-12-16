<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional;

use BrainAppeal\BrainImport\Configuration\ImportDefinition;
use BrainAppeal\BrainImport\Configuration\ImportDefinitionRegistry;
use BrainAppeal\BrainImport\DataTransformer\DataTransformerFactory;
use BrainAppeal\BrainImport\Exception\ImportTcaConfigurationException;
use BrainAppeal\BrainImport\Importer;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class StandaloneTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [IMPORT_PACKAGE_PATH];

    public function testContainerBootsWithoutAnySource(): void
    {
        self::assertInstanceOf(Importer::class, $this->get(Importer::class));
        self::assertSame([], $this->get(DataTransformerFactory::class)->getRegisteredGroupKeys());
        $this->expectException(ImportTcaConfigurationException::class);
        $this->get(ImportDefinitionRegistry::class)->forGroup('missing');
    }

    public function testGroupCannotPointAtTwoStoragePairs(): void
    {
        $this->expectException(ImportTcaConfigurationException::class);
        $this->expectExceptionMessage('Duplicate import group: shared');
        new ImportDefinitionRegistry([
            new ImportDefinition('one', 'one_key', 'one_runs', 'one_rows', ['shared']),
            new ImportDefinition('two', 'two_key', 'two_runs', 'two_rows', ['shared']),
        ]);
    }
}
