<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/complaint-detail-milestones.php';
function expect_milestones(array $events, string $current, bool $tracked, ?string $first, array $expected): void {
    $history=[];
    foreach ($events as $i=>$status) $history[]=['new_status'=>$status,'changed_at'=>sprintf('2026-12-05 10:%02d:00',$i+1)];
    $out=complaint_detail_milestones($history,$current,'2026-12-05 10:00:00',$tracked,$first);
    if (array_column($out,'status')!==$expected) throw new RuntimeException(json_encode($out));
}
expect_milestones(['Registered','Assigned','In Progress','Assigned'],'Pending',false,null,['Registered','Pending']);
expect_milestones(['Registered','Assigned','In Progress'],'Registered',true,null,['Registered']);
expect_milestones(['Registered','Assigned','In Progress'],'Pending',true,'2026-12-05 10:02:30',['Registered','Pending']);
expect_milestones(['Registered','Assigned','In Progress','Resolved','Closed'],'Closed',false,null,['Registered','Pending','Closed']);
expect_milestones(['Registered','Assigned','Closed','Reopened','In Progress','Assigned','Closed'],'Closed',false,null,['Registered','Pending','Closed','Reopened','Pending','Closed']);
expect_milestones(['Registered','Assigned','Rejected'],'Rejected',true,null,['Registered','Rejected']);
expect_milestones([],'Pending',false,null,['Registered','Pending']);
$timeline=complaint_detail_milestones([['new_status'=>'Assigned','changed_at'=>'2026-12-05 10:01:00']], 'Pending','2026-12-05 10:00:00',true,'2026-12-05 10:05:00');
if ($timeline[1]['at']!=='2026-12-05 10:05:00') throw new RuntimeException('Wrong Pending timestamp');
echo "Milestone tests passed.\n";
