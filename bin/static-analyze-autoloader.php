<?php declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

$projectRoot = $_SERVER['PROJECT_ROOT'] ?? dirname(__DIR__, 4);

$rootLoader = require $projectRoot . '/vendor/autoload.php';
$rootLoader->addPsr4('AiChat\\', dirname(__DIR__) . '/src/');
$rootLoader->addPsr4('AiChat\\Tests\\', dirname(__DIR__) . '/tests/');

if (file_exists($projectRoot . '/.env')) {
    (new Dotenv())->usePutEnv()->load($projectRoot . '/.env');
}
