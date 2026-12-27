<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\TargetResolution;

use BrainAppeal\BrainImport\Model\AbstractImportOptions;
use BrainAppeal\BrainImport\TargetResolution\ReferenceResolver;
use BrainAppeal\BrainImport\Workflow\ImportContextRegistry;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class ReferenceResolverTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [IMPORT_PACKAGE_PATH, IMPORT_PACKAGE_PATH . '/Examples/example_books'];

    public function testReferencesAreResolvedWithinTheImportSource(): void
    {
        $table = 'tx_examplebooks_book';
        $pool = $this->get(ConnectionPool::class);
        foreach ([1 => 'first.test', 2 => 'second.test'] as $uid => $source) {
            $pool->getConnectionForTable($table)->insert($table, ['uid' => $uid, 'external_id' => 7, 'catalog' => $source]);
        }
        $options = self::createStub(AbstractImportOptions::class);
        $options->method('getImportSource')->willReturn('books');
        $options->method('getTargetImportSource')->willReturn('first.test');
        $contexts = $this->get(ImportContextRegistry::class);
        $context = $contexts->create($options);

        (new ReferenceResolver(new NullLogger(), $pool, $contexts))->mapDependencies($context, [$table => ['external_id']]);

        self::assertSame(1, $context->getTargetRecordMapping()->getTargetReferenceId($table, 'external_id', 7, 0));
    }
}
