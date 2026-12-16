<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\Examples;

use BrainAppeal\BrainImport\Examples\Events\Command\ImportEventsCommand;
use BrainAppeal\BrainImport\Examples\Events\DataCollection\EventApiCollection;
use BrainAppeal\BrainImport\Examples\Events\Model\EventImportOptions;
use BrainAppeal\BrainImport\Importer;
use BrainAppeal\BrainImport\Tests\Functional\Support\JsonFixtureApi;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Registry;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class EventApiImportTest extends FunctionalTestCase
{
    private const EVENTS = 'tx_exampleevents_event';
    private const CATEGORIES = 'tx_exampleevents_category';
    private const LIST_REQUESTS = ['categories.page-1', 'events.page-1.en', 'events.page-2.en', 'events.page-1.de', 'events.page-2.de'];

    protected array $testExtensionsToLoad = [
        IMPORT_PACKAGE_PATH,
        IMPORT_PACKAGE_PATH . '/Examples/example_events',
    ];

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => [
            'example_events' => [
                'apiBaseUrl' => 'https://events.example.org',
                'apiKey' => 'example-key',
                'importStoragePid' => 1,
                'chunkSize' => 500,
                'maxApiCalls' => 0,
            ],
        ],
    ];

    private JsonFixtureApi $api;

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new JsonFixtureApi([$this->fixtures('initial')]);
        // Must be registered before the first Guzzle client is created
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['fixture_api'] = $this->api->middleware();
    }

    public function testFirstRunImportsEventsWithTranslationsAndCategories(): void
    {
        self::assertSame(8, $this->import());

        self::assertSame(['Workshop', 'Lecture'], array_column($this->rows(self::CATEGORIES), 'title'));
        $events = $this->events(0);
        self::assertSame(['Open lab day', 'Robotics workshop', 'Evening lecture: soil and climate'], array_column($events, 'title'));
        self::assertSame('Build and program a small robot.', $events[1]['teaser']);
        self::assertSame(strtotime('2027-03-06T10:00:00+01:00'), (int)$events[0]['start_date']);
        self::assertSame(['Workshop', 'Lecture'], $this->categoryTitles((int)$events[1]['uid']));

        $translations = $this->events(1);
        self::assertSame('Robotik-Workshop', $translations[1]['title']);
        self::assertSame(array_column($events, 'uid'), array_column($translations, 'l10n_parent'));

        self::assertSame(
            [...self::LIST_REQUESTS, 'events-101.en', 'events-102.en', 'events-103.en', 'events-101.de', 'events-102.de', 'events-103.de'],
            $this->api->requests
        );
        $lastImport = $this->get(Registry::class)->get('example_events', 'lastImport');
        self::assertSame(8, $lastImport['totalRowCount']);
    }

    public function testUnchangedListItemsSkipTheDetailRequests(): void
    {
        $this->import();
        $before = $this->rows(self::EVENTS);
        $this->api->requests = [];

        self::assertSame(0, $this->import());

        self::assertSame(self::LIST_REQUESTS, $this->api->requests);
        self::assertSame($before, $this->rows(self::EVENTS));
    }

    public function testChangedListItemReloadsOnlyItsOwnDetails(): void
    {
        $this->import();
        $this->api->useDirectories([$this->fixtures('changed'), $this->fixtures('initial')]);
        $this->api->requests = [];

        $this->import();

        // 104 is listed, but its detail request returns 404: the row is dropped without an error
        self::assertSame([...self::LIST_REQUESTS, 'events-102.en', 'events-104.en'], $this->api->requests);
        self::assertSame('Robotics workshop for beginners', $this->events(0)[1]['title']);
        self::assertSame('Robotik-Workshop', $this->events(1)[1]['title']);
        self::assertCount(3, $this->events(0));
        self::assertSame(['Workshop', 'Lecture'], $this->categoryTitles((int)$this->events(0)[1]['uid']));
    }

    public function testRunStoppedByTheApiCallBudgetIsContinuedByTheNextRun(): void
    {
        // Five list requests and three of the six detail requests. Nothing is written yet.
        self::assertSame(0, $this->import(['maxApiCalls' => 8]));
        self::assertSame([], $this->rows(self::EVENTS));
        self::assertSame([], $this->rows(self::CATEGORIES));
        self::assertSame(0, (int)$this->latestRun()['import_end']);

        $this->import(['maxApiCalls' => 8]);

        self::assertCount(11, $this->api->requests, 'Every detail is requested exactly once');
        self::assertCount(3, $this->events(0));
        self::assertCount(3, $this->events(1));
        self::assertGreaterThan(0, (int)$this->latestRun()['import_end']);
    }

    public function testCommandImportsIntoTheGivenStoragePage(): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('pages')
            ->insert('pages', ['uid' => 7, 'pid' => 0, 'title' => 'Events']);
        $tester = new CommandTester($this->get(ImportEventsCommand::class));

        $tester->execute(['pid' => '7']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('11 API calls were', $tester->getDisplay());
        self::assertSame([7], array_unique(array_map('intval', array_column($this->rows(self::EVENTS), 'pid'))));
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function import(array $configuration = []): int
    {
        $options = new EventImportOptions(array_merge(
            $this->configurationToUseInTestInstance['EXTENSIONS']['example_events'],
            $configuration
        ));
        // A new collection per run, see Configuration/Services.yaml
        return $this->get(Importer::class)->run($this->get(EventApiCollection::class), $options);
    }

    private function events(int $language): array
    {
        return array_values(array_filter(
            $this->rows(self::EVENTS),
            static fn(array $row): bool => (int)$row['sys_language_uid'] === $language
        ));
    }

    private function categoryTitles(int $eventUid): array
    {
        $queryBuilder = $this->get(ConnectionPool::class)->getQueryBuilderForTable(self::CATEGORIES);
        return $queryBuilder->select('c.title')
            ->from('tx_exampleevents_event_category_mm', 'mm')
            ->join('mm', self::CATEGORIES, 'c', 'c.uid = mm.uid_foreign')
            ->where($queryBuilder->expr()->eq('mm.uid_local', $queryBuilder->createNamedParameter($eventUid, Connection::PARAM_INT)))
            ->orderBy('mm.sorting')
            ->executeQuery()
            ->fetchFirstColumn();
    }

    private function rows(string $table): array
    {
        $orderBy = $table === self::EVENTS ? ['sys_language_uid' => 'ASC', 'external_id' => 'ASC'] : ['external_id' => 'ASC'];
        return $this->get(ConnectionPool::class)->getConnectionForTable($table)
            ->select(['*'], $table, ['deleted' => 0], [], $orderBy)
            ->fetchAllAssociative();
    }

    private function latestRun(): array
    {
        return $this->get(ConnectionPool::class)->getConnectionForTable('tx_exampleevents_import')
            ->select(['*'], 'tx_exampleevents_import', [], [], ['uid' => 'DESC'], 1)
            ->fetchAssociative();
    }

    private function fixtures(string $scenario): string
    {
        return dirname(__DIR__) . '/Fixtures/EventApi/' . $scenario;
    }
}
