<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\Repository;

use BrainAppeal\BrainImport\Model\ImportFileReferenceModel;
use BrainAppeal\BrainImport\Repository\FileReferenceRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class FileReferenceRepositoryTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [IMPORT_PACKAGE_PATH, IMPORT_PACKAGE_PATH . '/Examples/example_publications'];

    public function testMissingFileRemovesAllReferencesAndUpdatesTheirOwningRecords(): void
    {
        $pool = $this->get(ConnectionPool::class);
        $folderHash = sha1('/import/');
        $pool->getConnectionForTable('sys_file')->insert('sys_file', [
            'uid' => 101,
            'identifier' => '/import/missing.png',
            'folder_hash' => $folderHash,
        ]);
        $imageTable = 'tx_examplepublications_publication';
        $imageConnection = $pool->getConnectionForTable($imageTable);
        $references = $pool->getConnectionForTable('sys_file_reference');
        foreach ([3 => 201, 4 => 202] as $imageUid => $referenceUid) {
            $imageConnection->insert($imageTable, ['uid' => $imageUid, 'external_id' => 'P-' . $imageUid, 'cover' => 1]);
            $references->insert('sys_file_reference', [
                'uid' => $referenceUid,
                'uid_local' => 101,
                'uid_foreign' => $imageUid,
                'tablenames' => $imageTable,
                'fieldname' => 'cover',
            ]);
        }

        $storage = self::createStub(ResourceStorage::class);
        $storage->method('getFilesInFolder')->willReturn([]);
        $folder = self::createStub(Folder::class);
        $folder->method('getStorage')->willReturn($storage);
        $folder->method('getHashedIdentifier')->willReturn($folderHash);
        $repository = new FileReferenceRepository($this->get(ResourceFactory::class), new NullLogger(), $pool);

        $repository->checkFileReferencesInFolder($folder);

        self::assertSame(0, $references->count('*', 'sys_file_reference', ['uid_local' => 101]));
        foreach ([3, 4] as $imageUid) {
            self::assertSame(0, (int)$imageConnection->select(['cover'], $imageTable, ['uid' => $imageUid])->fetchOne());
        }
    }

    public function testOnlyUnusedFilesOfTheImportAreDeleted(): void
    {
        $pool = $this->get(ConnectionPool::class);
        $references = $pool->getConnectionForTable('sys_file_reference');
        $references->insert('sys_file_reference', ['uid_local' => 2, 'uid_foreign' => 1, 'tablenames' => 'tt_content', 'fieldname' => 'image']);
        $pool->getConnectionForTable('sys_refindex')->insert('sys_refindex', [
            'hash' => 'link',
            'tablename' => 'tt_content',
            'recuid' => 1,
            'field' => 'bodytext',
            'ref_table' => 'sys_file',
            'ref_uid' => 3,
        ]);
        $hash = sha1('https://example.test/image.png');
        $files = [
            $this->createFile(1, 'unused_' . $hash . '.png', true),
            $this->createFile(2, 'referenced_' . $hash . '.png', false),
            $this->createFile(3, 'linked_' . $hash . '.png', false),
            $this->createFile(4, 'uploaded-by-editor.png', false),
        ];
        $storage = self::createStub(ResourceStorage::class);
        $storage->method('getFilesInFolder')->willReturn($files);
        $folder = self::createStub(Folder::class);
        $folder->method('getStorage')->willReturn($storage);
        $folder->method('getHashedIdentifier')->willReturn(sha1('/import/'));

        (new FileReferenceRepository($this->get(ResourceFactory::class), new NullLogger(), $pool))->checkFileReferencesInFolder($folder);
    }

    public function testReferencesOfMissingRecordsAreDeleted(): void
    {
        $pool = $this->get(ConnectionPool::class);
        $imageTable = 'tx_examplepublications_publication';
        $pool->getConnectionForTable($imageTable)->insert($imageTable, ['uid' => 1, 'cover' => 1]);
        $references = $pool->getConnectionForTable('sys_file_reference');
        foreach ([[201, 1, $imageTable], [202, 2, $imageTable], [203, 2, 'tt_content']] as [$uid, $recordUid, $table]) {
            $references->insert('sys_file_reference', ['uid' => $uid, 'uid_local' => 101, 'uid_foreign' => $recordUid, 'tablenames' => $table, 'fieldname' => 'cover']);
        }

        (new FileReferenceRepository($this->get(ResourceFactory::class), new NullLogger(), $pool))->deleteReferencesOfMissingRecords([$imageTable]);

        self::assertEquals([201, 203], $references->select(['uid'], 'sys_file_reference', [], [], ['uid' => 'ASC'])->fetchFirstColumn());
    }

    #[DataProvider('unknownFields')]
    public function testReferenceOfAnUnknownFieldIsDeletedWithoutUpdatingRecords(string $table, string $fieldName): void
    {
        $pool = $this->get(ConnectionPool::class);
        $pool->getConnectionForTable('pages')->insert('pages', ['uid' => 1, 'sorting' => 5, 'media' => 5]);
        $references = $pool->getConnectionForTable('sys_file_reference');
        $reference = ['uid' => 201, 'uid_local' => 101, 'uid_foreign' => 1, 'tablenames' => $table, 'fieldname' => $fieldName];
        $references->insert('sys_file_reference', $reference);

        (new FileReferenceRepository($this->get(ResourceFactory::class), new NullLogger(), $pool))->deleteFileReference(new ImportFileReferenceModel($reference));

        self::assertSame(0, $references->count('*', 'sys_file_reference', ['uid' => 201]));
        $page = $pool->getConnectionForTable('pages')->select(['sorting', 'media'], 'pages', ['uid' => 1])->fetchAssociative();
        self::assertSame([5, 5], array_map(intval(...), array_values($page)));
    }

    public static function unknownFields(): iterable
    {
        yield 'no file field' => ['pages', 'sorting'];
        yield 'text that is no field name' => ['pages', 'media, sorting'];
        yield 'text that is no table name' => ['pages p', 'media'];
        yield 'empty' => ['', ''];
    }

    private function createFile(int $uid, string $name, bool $isDeleted): File
    {
        $file = $this->createMock(File::class);
        $file->method('getUid')->willReturn($uid);
        $file->method('getName')->willReturn($name);
        $file->expects($isDeleted ? self::once() : self::never())->method('delete')->willReturn(true);
        return $file;
    }
}
