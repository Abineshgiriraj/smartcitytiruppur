<?php
require_once __DIR__ . '/../includes/bootstrap.php';
$pdo = db();
$n = $pdo->exec("UPDATE complaint_categories SET is_active = 1 WHERE id IN (175, 230, 264)");
echo "Activated categories: $n\n";
