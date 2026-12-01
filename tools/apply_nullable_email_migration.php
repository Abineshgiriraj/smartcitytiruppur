<?php
require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = db();
$backupDir = __DIR__ . '/../database/backups';
if (!is_dir($backupDir)) {
    mkdir($backupDir, 0777, true);
}

$timestamp = date('Ymd_His');
$backupFile = "{$backupDir}/users_table_backup_{$timestamp}.sql";

echo "1. Backing up `users` table to {$backupFile}...\n";

// Get SHOW CREATE TABLE
$createTable = $pdo->query("SHOW CREATE TABLE users")->fetch(PDO::FETCH_ASSOC)['Create Table'];

// Get all existing rows
$rows = $pdo->query("SELECT * FROM users")->fetchAll(PDO::FETCH_ASSOC);

$dump = "-- Smart City Tiruppur `users` table backup\n";
$dump .= "-- Generated: " . date('Y-m-d H:i:s') . "\n\n";
$dump .= "DROP TABLE IF EXISTS `users_backup_{$timestamp}`;\n";
$dump .= str_replace('CREATE TABLE `users`', "CREATE TABLE `users_backup_{$timestamp}`", $createTable) . ";\n\n";

if (!empty($rows)) {
    $dump .= "INSERT INTO `users_backup_{$timestamp}` VALUES\n";
    $valLines = [];
    foreach ($rows as $row) {
        $vals = array_map(function($v) use ($pdo) {
            return $v === null ? 'NULL' : $pdo->quote((string)$v);
        }, array_values($row));
        $valLines[] = "(" . implode(', ', $vals) . ")";
    }
    $dump .= implode(",\n", $valLines) . ";\n";
}

file_put_contents($backupFile, $dump);
echo "Backup created successfully (" . strlen($dump) . " bytes).\n\n";

// Also create a backup table in the database
echo "2. Creating backup table in DB `users_backup_{$timestamp}`...\n";
$pdo->exec("CREATE TABLE `users_backup_{$timestamp}` LIKE users");
$pdo->exec("INSERT INTO `users_backup_{$timestamp}` SELECT * FROM users");
$countBackup = $pdo->query("SELECT COUNT(*) FROM `users_backup_{$timestamp}`")->fetchColumn();
echo "Created `users_backup_{$timestamp}` with {$countBackup} rows.\n\n";

// 3. Preview ALTER TABLE
echo "3. Previewing ALTER TABLE:\n";
echo "SQL: ALTER TABLE users MODIFY COLUMN email VARCHAR(250) NULL;\n\n";

// 4. Apply schema change
echo "4. Applying schema change...\n";
$pdo->exec("ALTER TABLE users MODIFY COLUMN email VARCHAR(250) NULL");

// 5. Verify schema change
$stmt = $pdo->prepare("SELECT IS_NULLABLE, COLUMN_TYPE, COLUMN_KEY FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='email'");
$stmt->execute();
$col = $stmt->fetch(PDO::FETCH_ASSOC);

echo "Verification:\n";
print_r($col);

if ($col['IS_NULLABLE'] === 'YES') {
    echo "\nSUCCESS: `email` column is now nullable in `users` table!\n";
} else {
    echo "\nFAILURE: `email` is still not nullable!\n";
}
