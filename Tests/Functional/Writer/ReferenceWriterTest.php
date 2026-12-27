<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\Writer;

use BrainAppeal\BrainImport\Configuration\ImportTableConfigurationProvider;
use BrainAppeal\BrainImport\Model\AbstractImportOptions;
use BrainAppeal\BrainImport\Workflow\ImportContextRegistry;
use BrainAppeal\BrainImport\Writer\ReferenceWriter;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class ReferenceWriterTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [IMPORT_PACKAGE_PATH, IMPORT_PACKAGE_PATH . '/Examples/example_events'];

    public function testOnlyRelationsOfImportedRecordsAreChanged(): void
    {
        $mmTable = 'tx_exampleevents_event_category_mm';
        $pool = $this->get(ConnectionPool::class);
        $connection = $pool->getConnectionForTable($mmTable);
        // Event 2 belongs to another import source or is a manual translation
        foreach ([[1, 10], [1, 11], [2, 10], [2, 12]] as [$eventUid, $categoryUid]) {
            $connection->insert($mmTable, ['uid_local' => $eventUid, 'uid_foreign' => $categoryUid]);
        }
        $options = self::createStub(AbstractImportOptions::class);
        $options->method('getImportSource')->willReturn('events');
        $contexts = $this->get(ImportContextRegistry::class);
        $context = $contexts->create($options);
        $context->getTargetRecordMapping()->addManyToManyReference('tx_exampleevents_event', 1, ['categories' => ['110' => 10, '113' => 13]]);

        (new ReferenceWriter($this->get(ImportTableConfigurationProvider::class), new NullLogger(), $pool, $contexts))->updateManyToManyReferences($context);

        $relations = $connection->select(['uid_local', 'uid_foreign'], $mmTable, [], [], ['uid_local' => 'ASC', 'uid_foreign' => 'ASC'])->fetchAllNumeric();
        self::assertEquals([[1, 10], [1, 13], [2, 10], [2, 12]], $relations);
    }
}
