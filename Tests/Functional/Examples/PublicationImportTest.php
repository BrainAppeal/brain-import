<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\Examples;

use BrainAppeal\BrainImport\Examples\Publications\DataCollection\DiscoveryCollection;
use BrainAppeal\BrainImport\Examples\Publications\Model\PublicationImportOptions;
use BrainAppeal\BrainImport\Importer;
use BrainAppeal\BrainImport\Tests\Functional\Support\JsonFixtureApi;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class PublicationImportTest extends FunctionalTestCase
{
    private const TABLE = 'tx_examplepublications_publication';

    protected array $testExtensionsToLoad = [
        IMPORT_PACKAGE_PATH,
        IMPORT_PACKAGE_PATH . '/Examples/example_publications',
    ];

    private JsonFixtureApi $api;

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new JsonFixtureApi([$this->fixtures('initial')]);
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['fixture_api'] = $this->api->middleware();
        // File references are written with the DataHandler, which requires a backend user.
        // The import command (AbstractImportCommand) initializes the CLI user itself.
        $this->importCSVDataSet(dirname(__DIR__) . '/Fixtures/be_users_and_pages.csv');
        $this->setUpBackendUser(1);
        // FAL storage for the covers
        $this->get(StorageRepository::class)->createLocalStorage('fileadmin', 'fileadmin/', 'relative', '', true);
    }

    public function testNestedDocumentsAreFlattenedAndCoversAreStoredInFal(): void
    {
        $this->import();

        self::assertSame(['search.offset-0', 'search.offset-2'], $this->api->requests);
        $publications = $this->publications();
        self::assertSame(['ex-1001', 'ex-1002', 'ex-1003'], array_keys($publications), 'The suppressed record is dropped');
        self::assertSame([2019, 2021, 2018], array_map('intval', array_column($publications, 'publication_year')));
        self::assertSame([1, 2, 3], array_map('intval', array_column($publications, 'resource_type')));
        self::assertSame(['Example Press', '', 'Example University'], array_column($publications, 'publisher'));
        self::assertSame('https://repository.example.org/records/1001', $publications['ex-1001']['link']);
        self::assertSame(strtotime('2026-10-01T08:00:00+00:00'), (int)$publications['ex-1001']['source_modified']);

        $cover = $this->coverReferences((int)$publications['ex-1001']['uid']);
        self::assertCount(1, $cover);
        // "alt_text_source_field" is stored in the file metadata
        self::assertSame('Open data in practice', $cover[0]['alternative']);
        self::assertStringStartsWith('/publications/', $cover[0]['identifier']);
        self::assertFileExists($this->instancePath . '/fileadmin' . $cover[0]['identifier']);
        self::assertSame([], $this->coverReferences((int)$publications['ex-1003']['uid']));
    }

    public function testRecordsAreOnlyUpdatedIfTheirModificationDateIsNewer(): void
    {
        $this->import();
        $this->api->useDirectories([$this->fixtures('updated'), $this->fixtures('initial')]);

        $this->import();

        $publications = $this->publications();
        self::assertSame('Open data in practice', $publications['ex-1001']['title']);
        self::assertSame('Reproducible research workflows revisited', $publications['ex-1002']['title']);
        self::assertSame(2, (int)$this->latestRun()['skipped_row_count']);
        self::assertCount(1, $this->coverReferences((int)$publications['ex-1002']['uid']));
    }

    private function import(): int
    {
        $options = new PublicationImportOptions([
            'importStoragePid' => 1,
            'apiBaseUrl' => 'https://discovery.example.org',
            'query' => 'open science',
            'pageSize' => 2,
            'coverDirectory' => dirname(__DIR__, 3) . '/Examples/example_publications/Resources/Private/Data/covers',
            'importTargetResourceIdentifier' => '1:/publications/',
        ]);
        return $this->get(Importer::class)->run($this->get(DiscoveryCollection::class), $options);
    }

    private function publications(): array
    {
        $rows = $this->get(ConnectionPool::class)->getConnectionForTable(self::TABLE)
            ->select(['*'], self::TABLE, ['deleted' => 0], [], ['external_id' => 'ASC'])
            ->fetchAllAssociative();
        return array_column($rows, null, 'external_id');
    }

    private function coverReferences(int $uid): array
    {
        $queryBuilder = $this->get(ConnectionPool::class)->getQueryBuilderForTable('sys_file_reference');
        return $queryBuilder->select('m.alternative', 'f.identifier')
            ->from('sys_file_reference', 'r')
            ->join('r', 'sys_file', 'f', 'f.uid = r.uid_local')
            ->join('f', 'sys_file_metadata', 'm', 'm.file = f.uid')
            ->where(
                $queryBuilder->expr()->eq('r.tablenames', $queryBuilder->createNamedParameter(self::TABLE)),
                $queryBuilder->expr()->eq('r.fieldname', $queryBuilder->createNamedParameter('cover')),
                $queryBuilder->expr()->eq('r.uid_foreign', $queryBuilder->createNamedParameter($uid)),
                $queryBuilder->expr()->eq('r.deleted', 0),
            )
            ->executeQuery()
            ->fetchAllAssociative();
    }

    private function latestRun(): array
    {
        return $this->get(ConnectionPool::class)->getConnectionForTable('tx_examplepublications_import')
            ->select(['*'], 'tx_examplepublications_import', [], [], ['uid' => 'DESC'], 1)
            ->fetchAssociative();
    }

    private function fixtures(string $scenario): string
    {
        return dirname(__DIR__) . '/Fixtures/DiscoveryApi/' . $scenario;
    }
}
