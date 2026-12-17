<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require $root . '/config/db.php';
date_default_timezone_set('Asia/Manila');

// Export the local CELCO schema only. Ignore any legacy phpMyAdmin placeholders.
$tables = $pdo->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
$tables = array_filter($tables, static fn(string $name): bool => !str_starts_with($name, 'v_'));
if (!in_array('inventory_stocks', $tables, true)) {
    throw new RuntimeException('Check the configured CELCO database before exporting.');
}
$tables = array_map(static fn(string $table): string => '`' . str_replace('`', '``', $table) . '`', $tables);

$path = $root . '/database/celco_ims_infinityfree_' . date('Ymd_His') . '.sql';
$file = fopen($path, 'xb');
if (!$file) {
    throw new RuntimeException('Could not create a new export in database/.');
}
$write = static function (string $text) use ($file): void {
    if (fwrite($file, $text) !== strlen($text)) {
        throw new RuntimeException('Could not finish writing the SQL export.');
    }
};

try {
    $pdo->exec("SET SESSION time_zone='+00:00', sql_mode='STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO'");
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->beginTransaction();
    $write("-- CELCO IMS. Import into an empty, selected database.\nSET NAMES utf8mb4;\n"
        . "SET time_zone='+00:00';\nSET SQL_MODE='STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO';\n");
    $foreignKeys = [];
    foreach ($tables as $name) {
        $ddl = $pdo->query("SHOW CREATE TABLE $name")->fetchColumn(1);
        // Add relations after loading the rows so the server validates even circular references.
        $ddl = preg_replace_callback('/,\n  (CONSTRAINT `[^`]+` FOREIGN KEY [^\n]+?)(?=,?\n)/',
            static function (array $match) use (&$foreignKeys, $name): string {
                $foreignKeys[] = "ALTER TABLE $name ADD " . $match[1] . ";\n";
                return '';
            }, $ddl);
        // MariaDB can reuse auto-generated check names across tables. Let the target assign them.
        $ddl = preg_replace('/^  CONSTRAINT `CONSTRAINT_\d+` CHECK /m', '  CHECK ', $ddl);
        $write("\n$ddl;\n");
    }

    $write("\nSTART TRANSACTION;\n");
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $count = 0;
    foreach ($tables as $name) {
        $rows = $pdo->query("SELECT * FROM $name");
        while ($row = $rows->fetch(PDO::FETCH_NUM)) {
            $values = array_map(static fn($value) => $value === null ? 'NULL' : $pdo->quote((string)$value), $row);
            $write("INSERT INTO $name VALUES (" . implode(',', $values) . ");\n");
            $count++;
        }
        $rows->closeCursor();
    }
    $pdo->commit();
    $write("COMMIT;\n\n" . implode('', $foreignKeys));
    fclose($file);
    echo count($tables) . " tables, $count rows exported to $path\n";
} catch (Throwable $error) {
    fclose($file);
    unlink($path);
    throw $error;
}
