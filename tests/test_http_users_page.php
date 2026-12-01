<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = db();
$superAdmin = $pdo->query("SELECT * FROM users WHERE role = 'Super Admin' LIMIT 1")->fetch(PDO::FETCH_ASSOC);

$_SESSION['user_id'] = (int)$superAdmin['id'];
$_SESSION['csrf_token'] = bin2hex(random_bytes(16));
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/test/smartcitytiruppur/employee/users.php';
$_SERVER['HTTP_HOST'] = 'localhost';

ob_start();
include __DIR__ . '/../employee/users.php';
$html = ob_get_clean();

echo "Rendered Users & Roles page size: " . strlen($html) . " bytes\n";
assert(str_contains($html, 'Users &amp; Roles Management'), 'Title present');
assert(str_contains($html, 'Create All Eligible Officer Logins'), 'Bulk action button present');
assert(str_contains($html, 'One-Click Bulk Officer Provisioning'), 'Modal present');
assert(str_contains($html, 'Officer Profile'), 'Officer Profile selector present');
assert(str_contains($html, 'Unprovisioned Officers Audit Report'), 'Skipped report modal present');
assert(!str_contains($html, 'The database still requires email'), 'Warning banner removed');
echo "[SUCCESS] employee/users.php rendered completely with all required elements!\n";
