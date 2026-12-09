<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if ($argc>2 || ($argc===2 && $argv[1]!=='--preview')) {
    fwrite(STDERR,"Legacy bulk execution and rollback are disabled. A proposed or legacy approved row is not authorization to change a complaint. Use the verified Officer Transfer / allocation workflow.\n");
    exit(2);
}
require_once __DIR__.'/../includes/bootstrap.php';
$pdo=db();
$rows=$pdo->query("SELECT plan_status,COUNT(*) AS total FROM complaint_reassignment_plans GROUP BY plan_status")->fetchAll(PDO::FETCH_ASSOC);
echo "Read-only stored plan counts (not verified assignments):\n";
foreach($rows as $r) echo $r['plan_status'].": ".$r['total']."\n";
echo "No assignments or plan records changed.\n";
