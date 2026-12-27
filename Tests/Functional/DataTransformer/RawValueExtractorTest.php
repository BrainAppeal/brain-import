<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\DataTransformer;

use BrainAppeal\BrainImport\Configuration\ImportFieldConfigurationModel;
use BrainAppeal\BrainImport\Configuration\ImportTableConfigurationProvider;
use BrainAppeal\BrainImport\DataTransformer\RawValueExtractor;
use BrainAppeal\BrainImport\Exception\MappingException;
use PHPUnit\Framework\Attributes\DataProvider;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class RawValueExtractorTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [IMPORT_PACKAGE_PATH, IMPORT_PACKAGE_PATH . '/Examples/example_books'];

    public static function prices(): \Generator
    {
        yield 'current API' => [['grossPrice' => 119.0, 'netPrice' => 100.0], 119.0];
        yield 'older API' => [['price' => 119.0], 119.0];
        yield 'current field is preferred' => [['price' => 1.0, 'grossPrice' => 119.0], 119.0];
        yield 'zero' => [['price' => 1.0, 'grossPrice' => 0.0], 0.0];
        yield 'empty price' => [['price' => 1.0, 'grossPrice' => null], null];
    }

    #[DataProvider('prices')]
    public function testValueIsReadFromTheCurrentOrTheFallbackField(array $rawData, ?float $expected): void
    {
        self::assertSame($expected, (new RawValueExtractor())->getRawValueForMapEntry($rawData, $this->getMapEntry()));
    }

    public function testMissingValueIsReportedWithTheCurrentFieldName(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('grossPrice');

        (new RawValueExtractor())->getRawValueForMapEntry(['netPrice' => 100.0], $this->getMapEntry());
    }

    private function getMapEntry(): ImportFieldConfigurationModel
    {
        $table = 'tx_examplebooks_book';
        $GLOBALS['TCA'][$table]['columns']['title']['book_import'] = ['field' => 'grossPrice', 'fallback_field' => 'price'];

        return $this->get(ImportTableConfigurationProvider::class)->getConfiguration($table)->getImportFieldMap()['title'];
    }
}
