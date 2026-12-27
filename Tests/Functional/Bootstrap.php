<?php

declare(strict_types=1);

use TYPO3\TestingFramework\Core\Testbase;

$loader = require getcwd() . '/vendor/autoload.php';
$packageRoot = dirname(__DIR__, 2);
$loader->addPsr4('BrainAppeal\\BrainImport\\', $packageRoot . '/Classes');
$loader->addPsr4('BrainAppeal\\BrainImport\\Tests\\', $packageRoot . '/Tests');
$extensionManifests = [
    ...glob($packageRoot . '/Examples/*/composer.json'),
    ...glob($packageRoot . '/Tests/Functional/Fixtures/Extensions/*/composer.json'),
];
foreach ($extensionManifests as $composerFile) {
    $manifest = json_decode((string)file_get_contents($composerFile), true, flags: JSON_THROW_ON_ERROR);
    foreach ($manifest['autoload']['psr-4'] ?? [] as $namespace => $path) {
        $loader->addPsr4($namespace, dirname($composerFile) . '/' . $path);
    }
}

$testbase = new Testbase();
$testbase->defineOriginalRootPath();
$webRoot = $testbase->getWebRoot();
$testbase->createDirectory($webRoot . 'typo3temp/var/tests');
$testbase->createDirectory($webRoot . 'typo3temp/var/transient');

// Resolve the checkout from the project root even before the path repository is registered.
$projectRoot = dirname(rtrim($webRoot, '/'));
if (!str_starts_with($packageRoot, $projectRoot . '/')) {
    throw new RuntimeException('Run the tests from a TYPO3 project containing this checkout.');
}
define('IMPORT_PACKAGE_PATH', '..' . substr($packageRoot, strlen($projectRoot)));
