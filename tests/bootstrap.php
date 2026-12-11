<?php

declare(strict_types=1);

use Pimcore\Bootstrap;

// The tests run inside a Pimcore app that has the bundle installed - the
// current directory (see phpunit.xml.dist and tests/ci/setup-app.sh).
$loader = require getcwd().'/vendor/autoload.php';
$loader->addPsr4('Itspirit\\JobRunnerBundle\\Tests\\', __DIR__);

Bootstrap::setProjectRoot();
Bootstrap::bootstrap();
