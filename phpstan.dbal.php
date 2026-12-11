<?php

declare(strict_types=1);

// Each DBAL middleware is analysed against the DBAL major it is for, the one installed.
$dbal3 = is_file(__DIR__.'/vendor/doctrine/dbal/src/Driver/ServerInfoAwareConnection.php');

return ['parameters' => ['excludePaths' => ['analyse' => [__DIR__.'/src/Symfony/'.($dbal3 ? 'TracingDbalMiddleware.php' : 'TracingDbal3Middleware.php')]]]];
