<?php declare(strict_types=1);
/**
 * AiChatPlugin test bootstrap.
 *
 * Two execution modes, selected by the requested PHPUnit testsuite:
 *
 *  1. Unit mode (`phpunit --testsuite Unit`): no Shopware kernel and no
 *     database. The suite only needs an autoloader that resolves the plugin
 *     sources and the Shopware classes from the surrounding project's vendor
 *     directory.
 *
 *  2. Integration mode (default / --testsuite Integration): boots the Shopware
 *     test kernel through TestBootstrapper with this plugin as an active
 *     plugin and the database from TEST_DATABASE_URL (falls back to
 *     DATABASE_URL of the project). This mode requires an installed Shopware
 *     instance, see tests/Integration/run-shopware.sh.
 *
 * Environment contract (kept identical between run-shopware.sh and the CI
 * workflow php-tests.yml):
 *
 *   TEST_DATABASE_URL   database the integration kernel uses
 *   AICHAT_SHOPWARE_ROOT Shopware project root, auto-detected when unset
 */

use Shopware\Core\TestBootstrapper;
use Symfony\Component\Dotenv\Dotenv;

function aichatRequestedTestsuites(): array
{
    $argv = $_SERVER['argv'] ?? [];

    foreach ($argv as $index => $argument) {
        if ($argument === '--testsuite' && isset($argv[$index + 1])) {
            return array_map('trim', explode(',', (string) $argv[$index + 1]));
        }
    }

    return [];
}

function aichatUnitModeOnly(): bool
{
    $suites = aichatRequestedTestsuites();

    return $suites !== [] && !in_array('Integration', $suites, true);
}

/** Shopware project root: AICHAT_SHOPWARE_ROOT when set, otherwise the nearest ancestor with bin/console. */
function aichatShopwareRoot(): string
{
    $configured = $_SERVER['AICHAT_SHOPWARE_ROOT'] ?? $_ENV['AICHAT_SHOPWARE_ROOT'] ?? null;
    if (is_string($configured) && $configured !== '' && is_dir($configured)) {
        return rtrim($configured, '/');
    }

    $dir = dirname(__DIR__);
    while (true) {
        if (file_exists($dir . '/bin/console')) {
            return $dir;
        }

        $parent = dirname($dir);
        if ($parent === $dir) {
            throw new RuntimeException(
                'Could not locate the Shopware project root from ' . dirname(__DIR__) . '. '
                . 'Run the tests inside a Shopware installation or set AICHAT_SHOPWARE_ROOT.'
            );
        }

        $dir = $parent;
    }
}

if (aichatUnitModeOnly()) {
    $pluginVendorAutoload = dirname(__DIR__) . '/vendor/autoload.php';

    if (file_exists($pluginVendorAutoload)) {
        $pluginLoader = require $pluginVendorAutoload;
        $pluginLoader->addPsr4('AiChat\\Tests\\', __DIR__);
    }

    try {
        $rootLoader = require aichatShopwareRoot() . '/vendor/autoload.php';
        // Static plugins are not part of the project autoloader.
        $rootLoader->addPsr4('AiChat\\', dirname(__DIR__) . '/src/');
        $rootLoader->addPsr4('AiChat\\Tests\\', __DIR__);
    } catch (RuntimeException $exception) {
        if (!file_exists($pluginVendorAutoload)) {
            throw new RuntimeException(
                'Unit mode needs either a plugin-local vendor directory (composer install inside '
                . 'the plugin) or a surrounding Shopware project. Neither was found.',
                0,
                $exception
            );
        }
    }

    return;
}

$testProjectDir = aichatShopwareRoot();

if (file_exists($testProjectDir . '/.env')) {
    (new Dotenv())->usePutenv()->load($testProjectDir . '/.env');
}

$testDatabaseUrl = $_SERVER['TEST_DATABASE_URL'] ?? $_ENV['TEST_DATABASE_URL'] ?? getenv('TEST_DATABASE_URL');
if (!is_string($testDatabaseUrl) || $testDatabaseUrl === '') {
    $testDatabaseUrl = getenv('DATABASE_URL') ?: null;
}

echo 'AiChatPlugin test bootstrap: project dir ' . $testProjectDir
    . ', database ' . (is_string($testDatabaseUrl) ? preg_replace('#//[^@]+@#', '//***@', $testDatabaseUrl) : '(DATABASE_URL)')
    . PHP_EOL;

$bootstrapper = (new TestBootstrapper())
    ->addCallingPlugin()
    ->setDatabaseUrl(is_string($testDatabaseUrl) && $testDatabaseUrl !== '' ? $testDatabaseUrl : null)
    ->bootstrap();

$loader = $bootstrapper->getClassLoader();
$loader->addPsr4('AiChat\\Tests\\', __DIR__);
