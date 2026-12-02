<?php

declare(strict_types=1);

use App\Core\Migrator;
use App\Database\Database;

$rootPath = require __DIR__ . '/bootstrap.php';

$results = (new Migrator(Database::shared(), $rootPath . '/database/migrations'))->run();

foreach ($results as $result) {
    if ($result['status'] === 'executed') {
        echo "Executed {$result['migration']}\n";
    } elseif ($result['status'] === 'skipped') {
        echo "Skipping {$result['migration']}\n";
    } elseif ($result['status'] === 'empty') {
        echo "Skipping empty migration {$result['migration']}\n";
    } else {
        fwrite(STDERR, "Failed {$result['migration']}: {$result['error']}\n");
        exit(1);
    }
}

echo "Migrations completed\n";
