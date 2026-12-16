<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\Examples;

use BrainAppeal\BrainImport\Examples\Organizations\DataCollection\UnitTreeCollection;
use BrainAppeal\BrainImport\Examples\Organizations\Model\OrganizationImportOptions;
use BrainAppeal\BrainImport\Importer;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class OrganizationTreeImportTest extends FunctionalTestCase
{
    private const UNITS = 'tx_exampleorganizations_unit';
    private const CONTACTS = 'tx_exampleorganizations_contact';

    protected array $testExtensionsToLoad = [
        IMPORT_PACKAGE_PATH,
        IMPORT_PACKAGE_PATH . '/Examples/example_organizations',
    ];

    public function testTreeIsFlattenedIntoUnitsWithParentsAndContactPoints(): void
    {
        self::assertSame(9, $this->import('organization.json'));

        $units = $this->units();
        self::assertSame(['U-1', 'U-10', 'U-11', 'U-12', 'U-20'], array_keys($units));
        self::assertSame(0, (int)$units['U-1']['parent']);
        self::assertSame($units['U-1']['uid'], $units['U-10']['parent']);
        self::assertSame($units['U-10']['uid'], $units['U-11']['parent']);
        self::assertSame([1, 2, 3, 3, 2], array_map('intval', array_column($units, 'unit_type')));
        self::assertSame('faculty-of-science', $units['U-10']['slug']);

        $contacts = $this->contacts();
        self::assertSame(['U-1:info', 'U-10:advice', 'U-10:office', 'U-20:office'], array_keys($contacts));
        self::assertSame($units['U-10']['uid'], $contacts['U-10:advice']['unit']);
        self::assertSame('', $contacts['U-10:advice']['email']);
        // Relation count of the inline field
        self::assertSame(2, (int)$units['U-10']['contacts']);
    }

    public function testCompleteExportMovesUnitsAndRemovesMissingContactPoints(): void
    {
        $this->import('organization.json');
        $before = $this->units();

        // Records are only removed after a complete run without skipped rows, i.e. with "forceUpdate"
        $this->import('organization-restructured.json', complete: true);
        self::assertCount(4, $this->contacts());
        $this->import('organization-restructured.json', complete: true, force: true);

        $units = $this->units();
        self::assertSame(array_column($before, 'uid'), array_column($units, 'uid'));
        self::assertSame($units['U-20']['uid'], $units['U-12']['parent']);
        self::assertSame('Institute of Chemistry and Society', $units['U-12']['title']);
        self::assertSame('faculty-of-natural-sciences', $units['U-10']['slug']);
        self::assertSame(['U-1:info', 'U-10:office', 'U-20:office'], array_keys($this->contacts()));
    }

    public function testUnchangedExportDoesNotTouchAnyRecord(): void
    {
        $this->import('organization.json');
        $units = $this->units();
        $contacts = $this->contacts();

        self::assertSame(0, $this->import('organization.json'));

        self::assertSame($units, $this->units());
        self::assertSame($contacts, $this->contacts());
    }

    private function import(string $file, bool $complete = false, bool $force = false): int
    {
        $options = new OrganizationImportOptions([
            'importStoragePid' => 1,
            'exportFile' => dirname(__DIR__, 3) . '/Examples/example_organizations/Resources/Private/Data/' . $file,
            'completeUpdate' => $complete,
            'forceUpdate' => $force,
        ]);
        return $this->get(Importer::class)->run($this->get(UnitTreeCollection::class), $options);
    }

    private function units(): array
    {
        return $this->rowsByExternalId(self::UNITS);
    }

    private function contacts(): array
    {
        return $this->rowsByExternalId(self::CONTACTS);
    }

    private function rowsByExternalId(string $table): array
    {
        $rows = $this->get(ConnectionPool::class)->getConnectionForTable($table)
            ->select(['*'], $table, ['deleted' => 0], [], ['external_id' => 'ASC'])
            ->fetchAllAssociative();
        return array_column($rows, null, 'external_id');
    }
}
