<?php

declare(strict_types=1);

namespace BrainAppeal\BrainImport\Tests\Functional\Utility;

use BrainAppeal\BrainImport\Exception\ForbiddenDownloadTargetException;
use BrainAppeal\BrainImport\Utility\DownloadTargetValidator;
use GuzzleHttp\Psr7\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class DownloadTargetValidatorTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [IMPORT_PACKAGE_PATH];

    #[DataProvider('forbiddenTargets')]
    public function testInternalTargetsAreBlocked(string $url, array $ipAddresses = []): void
    {
        $validator = $this->createValidator($ipAddresses);

        $this->expectException(ForbiddenDownloadTargetException::class);
        $validator->validate($validator->normalize(new Uri($url)), 'https://api.example.test:8443/');
    }

    public static function forbiddenTargets(): iterable
    {
        yield 'other scheme' => ['ftp://example.test/image.png', ['93.184.215.14']];
        yield 'loopback' => ['http://127.0.0.1/image.png'];
        yield 'private network' => ['http://10.1.2.3/image.png'];
        yield 'metadata service' => ['http://169.254.169.254/latest'];
        yield 'multicast' => ['http://224.0.0.1/'];
        yield 'IPv6 loopback' => ['http://[::1]/'];
        yield 'IPv6 private network' => ['http://[fd00::1]/'];
        yield 'mapped IPv4 address' => ['http://[::ffff:127.0.0.1]/'];
        yield 'compatible IPv4 address' => ['http://[::7f00:1]/'];
        yield 'NAT64 address' => ['http://[64:ff9b::7f00:1]/'];
        yield 'name with a private address' => ['https://media.example.test/', ['192.168.1.1']];
        yield 'name with a public and a private address' => ['https://media.example.test/', ['93.184.215.14', '::1']];
        yield 'unknown name' => ['https://media.example.test/'];
        yield 'other port of the API server' => ['https://api.example.test:6379/', ['10.0.0.1']];
    }

    public function testRequestIsBoundToTheCheckedAddress(): void
    {
        $validator = $this->createValidator(['93.184.215.14', '2606:4700::1111']);

        self::assertSame(
            [CURLOPT_RESOLVE => ['media.example.test:443:93.184.215.14,[2606:4700::1111]']],
            $validator->validate($validator->normalize(new Uri('https://media.example.test./image.png')), null)
        );
        self::assertSame(
            [CURLOPT_RESOLVE => ['media.example.test:8080:93.184.215.14,[2606:4700::1111]']],
            $validator->validate(new Uri('http://media.example.test:8080/image.png'), null)
        );
    }

    public function testApiServerAndConfiguredHostsMayHaveAPrivateAddress(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['brain_import']['allowed_file_hosts'] = 'cdn.example.test, Media.example.test';
        $validator = $this->createValidator(['10.0.0.1']);

        self::assertSame([], $validator->validate(new Uri('http://api.example.test:8080/image.png'), 'http://API.example.test:8080/'));
        self::assertSame([], $validator->validate(new Uri('https://api.example.test/image.png'), 'http://api.example.test/'));
        self::assertSame([], $validator->validate(new Uri('https://media.example.test/image.png'), null));
    }

    public function testNamesAreResolvedByTheProxy(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy'] = 'http://proxy.example.test:3128';

        self::assertSame([], $this->createValidator([])->validate(new Uri('https://media.example.test/image.png'), null));

        $this->expectException(ForbiddenDownloadTargetException::class);
        $this->createValidator(['10.0.0.1'])->validate(new Uri('https://media.example.test/image.png'), null);
    }

    /**
     * @param string[] $ipAddresses
     */
    private function createValidator(array $ipAddresses): DownloadTargetValidator
    {
        return new class ($ipAddresses) extends DownloadTargetValidator {
            /**
             * @param string[] $ipAddresses
             */
            public function __construct(private readonly array $ipAddresses) {}

            protected function resolveHost(string $host): array
            {
                return $this->ipAddresses;
            }
        };
    }
}
