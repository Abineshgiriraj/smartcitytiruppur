<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$o=file_get_contents($root.'/employee/officer-complaint-report.php');
$i=file_get_contents($root.'/employee/icts-reports.php');
foreach(["<td>Zone <?php"," / Ward <?php",">Zone <?php echo e(\$z['zone_no']);",">Ward <?php echo e(\$w['ward_no']);"] as $bad){
 if(str_contains($o,$bad))throw new RuntimeException('Duplicate location label: '.$bad);
}
if(str_contains($i,"CONCAT('Zone ', z.zone_no") || str_contains($i,"' / Ward ', w.ward_no"))throw new RuntimeException('Duplicate ICTS location label');
echo "PASS: report location labels use stored master names without duplicated prefixes. Browser verification required.\n";
