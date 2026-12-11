<?php
declare(strict_types=1);
$root=dirname(__DIR__);
function officer_view_check(bool $condition,string $label):void{if(!$condition)throw new RuntimeException($label);}
$m=file_get_contents($root.'/employee/master-control.php');
$o=file_get_contents($root.'/employee/officers.php');
$i=file_get_contents($root.'/employee/allocation-inspector.php');
officer_view_check(str_contains($m,'FROM officers WHERE is_active=1) AS officer_total'),'active master count');
officer_view_check(str_contains($m,'WHERE o.is_active=1 AND (?='),'active master lists');
officer_view_check(str_contains($o,'pending_inactive')&&str_contains($o,'complaint_escalations he'),'historical and pending views');
officer_view_check(str_contains($i,'WHERE o.is_active=1 AND (o.officer_name LIKE'),'active inspector lookup');
echo "PASS: officer view filters present. Database counts and role scope require local integration verification.\n";
