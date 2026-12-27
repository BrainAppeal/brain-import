<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\Writer;

use BrainAppeal\BrainImport\Model\ImportFileMappingModel;
use BrainAppeal\BrainImport\Repository\FileReferenceRepository;
use BrainAppeal\BrainImport\Repository\FileRepository;
use BrainAppeal\BrainImport\Writer\FileWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class FileWriterTest extends FunctionalTestCase
{
    private const IMAGE = 'tx_examplepublications_publication';

    protected array $testExtensionsToLoad = [IMPORT_PACKAGE_PATH, IMPORT_PACKAGE_PATH . '/Examples/example_publications'];

    #[DataProvider('translatedImageUpdates')]
    public function testTranslatedAlternativeTextIsSavedInTheFileReferenceOnly(bool $isForceUpdate): void
    {
        $pool = $this->get(ConnectionPool::class);
        $pool->getConnectionForTable(self::IMAGE)->insert(self::IMAGE, ['uid' => 1, 'pid' => 1, 'cover' => 1]);
        $pool->getConnectionForTable(self::IMAGE)->insert(self::IMAGE, ['uid' => 2, 'pid' => 1, 'cover' => 1, 'external_id' => 'translation']);
        $pool->getConnectionForTable('sys_file')->insert('sys_file', ['uid' => 101, 'identifier' => '/import/image.png']);
        $references = $pool->getConnectionForTable('sys_file_reference');
        foreach ([1 => 0, 2 => 1] as $imageUid => $languageUid) {
            $references->insert('sys_file_reference', [
                'uid' => 200 + $imageUid,
                'pid' => 1,
                'uid_local' => 101,
                'uid_foreign' => $imageUid,
                'tablenames' => self::IMAGE,
                'fieldname' => 'cover',
                'sys_language_uid' => $languageUid,
                'l10n_parent' => $languageUid > 0 ? 201 : 0,
            ]);
        }
        $file = self::createStub(File::class);
        $file->method('getUid')->willReturn(101);
        $file->method('getModificationTime')->willReturn(2000);
        $fileRepository = $this->createMock(FileRepository::class);
        $fileRepository->method('getFolderByIdentifier')->willReturn(self::createStub(Folder::class));
        $fileRepository->method('getValidFileOrNull')->willReturn($file);
        $fileRepository->expects(self::never())->method('updateFileMetaData');
        $image = new ImportFileMappingModel(self::IMAGE, 1, 'cover', 2, 1, 1000, 'image.png', 'https://example.test/image.png', 1);
        $image->setMetaData(['alternative' => 'Translated text']);
        $image->setIsForceUpdate($isForceUpdate);

        $referenceRepository = new FileReferenceRepository($this->get(ResourceFactory::class), new NullLogger(), $pool);
        (new FileWriter(new NullLogger(), $fileRepository, $referenceRepository))->processImportFileModelList([$image], '1:/import/');

        self::assertSame(
            [201 => '', 202 => 'Translated text'],
            array_map(strval(...), $references->select(['uid', 'alternative'], 'sys_file_reference', [], [], ['uid' => 'ASC'])->fetchAllKeyValue())
        );
    }

    public static function translatedImageUpdates(): iterable
    {
        yield 'file is up to date' => [false];
        yield 'file is saved again' => [true];
    }
}
