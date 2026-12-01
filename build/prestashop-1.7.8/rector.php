<?php

declare(strict_types=1);

// Rector configuration of the PrestaShop 1.7.8 build: PHP 8.1 -> PHP 7.4.
// The directory to process comes from the M178 environment variable (set by build.sh).

use Rector\Config\RectorConfig;
use Rector\Set\ValueObject\DowngradeLevelSetList;

$dir = (string) getenv('M178');

return RectorConfig::configure()
    ->withPaths([$dir . '/classes', $dir . '/controllers', $dir . '/mintymcpserver.php', $dir . '/upgrade', $dir . '/sql'])
    ->withSkip(['*/index.php'])
    ->withSets([DowngradeLevelSetList::DOWN_TO_PHP_74])
    ->withParallel(300, 4, 20);
