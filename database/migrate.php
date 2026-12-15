#!/usr/bin/env php
<?php
/**
 * CLI migration runner.
 *
 * Usage:
 *   php database/migrate.php                     apply every pending migration
 *   php database/migrate.php --status            list applied and pending files
 *   php database/migrate.php --only=001_x.sql     apply a single pending file
 *   php database/migrate.php --mark-applied=001_x.sql   record a hand-applied file without running it
 */
$root = dirname(__DIR__);
require $root . '/config/config.php';        // defines $conn, or prints why it cannot connect
require $root . '/api/lib/Migrate.php';

$args = array_slice($argv, 1);

if (in_array('--status', $args, true)) {
    $applied = Migrate::applied($conn);
    $pending = Migrate::pending($conn);
    echo 'applied: ' . ($applied ? implode(', ', $applied) : '(none)') . PHP_EOL;
    echo 'pending: ' . ($pending ? implode(', ', $pending) : '(none)') . PHP_EOL;
    exit(0);
}

$only = null;
foreach ($args as $a) {
    if (strpos($a, '--only=') === 0) $only = substr($a, 7);
    if (strpos($a, '--mark-applied=') === 0) {
        $file = substr($a, 15);
        try {
            Migrate::markApplied($conn, $file);
            echo "marked applied: $file" . PHP_EOL;
            exit(0);
        } catch (RuntimeException $e) {
            fwrite(STDERR, $e->getMessage() . PHP_EOL);
            exit(1);
        }
    }
}

try {
    $done = Migrate::run($conn, $only);
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
echo $done ? ('applied: ' . implode(', ', $done) . PHP_EOL) : "nothing to apply" . PHP_EOL;
