<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Plus\RemoveDeadZeroAndOneOperationRector;
use Rector\Php84\Rector\Foreach_\ForeachToArrayAllRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/benchmarks',
        __DIR__.'/src',
        __DIR__.'/tests',
    ])
    ->withPhpSets()
    ->withPreparedSets(
        deadCode: true,
        typeDeclarations: true,
    )
    ->withSkip([
        // called for every row, a callback per cell is slower
        ForeachToArrayAllRector::class => [
            __DIR__.'/src/Common/Entity/Row.php',
        ],
        // "1 * 1024 * 1024" reads better in the list of sizes
        RemoveDeadZeroAndOneOperationRector::class => [
            __DIR__.'/tests/Reader/XLSX/Manager/SharedStringsCaching/CachingStrategyFactoryTest.php',
        ],
    ])
;
