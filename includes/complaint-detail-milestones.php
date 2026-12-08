<?php
declare(strict_types=1);

/**
 * Build a concise, chronological presentation of actual recorded status milestones.
 * Internal assignment/escalation states are not public status transitions.
 * A first-view receipt, when required by the rollout, establishes the first Pending date.
 * Never infer a first staff-view date for older complaints.
 */
function complaint_detail_milestones(array $history, string $current, ?string $createdAt, bool $tracked, ?string $firstViewedAt, ?string $completionAt = null): array
{
    $events = [];
    if ($createdAt) $events[] = ['status'=>'Registered','at'=>$createdAt,'order'=>-2];
    if ($tracked && $firstViewedAt) $events[] = ['status'=>'Pending','at'=>$firstViewedAt,'order'=>-1];
    foreach ($history as $i=>$row) {
        $status = match ((string)($row['new_status']??'')) {
            'Registered'=>'Registered',
            'Assigned','Acknowledged','In Progress','Pending'=>'Pending',
            'Resolved','Closed'=>'Closed',
            'Rejected'=>'Rejected',
            'Reopened'=>'Reopened',
            default=>null,
        };
        if ($status===null) continue;
        $at = trim((string)($row['changed_at']??''));
        $events[] = ['status'=>$status,'at'=>$at!==''?$at:null,'order'=>(int)$i];
    }
    usort($events,static function(array $a,array $b):int {
        return strcmp($a['at']??'9999-12-31',$b['at']??'9999-12-31') ?: ($a['order']<=>$b['order']);
    });
    $out=[]; $last=null; $registeredSeen=false; $pastInitialCycle=false; $pendingSeen=false;
    foreach ($events as $event) {
        $status=$event['status'];
        if ($status==='Registered') {
            if ($registeredSeen || $last!==null) continue;
            $registeredSeen=true;
        }
        if ($status==='Pending') {
            if ($current==='Registered') continue;
            if ($tracked && !$pastInitialCycle && $event['order']!==-1 &&
                (!$firstViewedAt || !$event['at'] || $event['at']<$firstViewedAt)) continue;
            if ($pendingSeen) continue;
            $pendingSeen=true;
        }
        if ($status===$last) continue;
        if (in_array($status,['Closed','Rejected','Reopened'],true)) {
            $pastInitialCycle=true;
            $pendingSeen=false;
        }
        $out[]=['status'=>$status,'at'=>$event['at']];
        $last=$status;
    }
    // A historical import may have no corresponding event for its current state.
    // Use only a known completion/first-view date; never use an unrelated update date.
    if ($last!==$current && in_array($current,['Registered','Pending','Closed','Rejected','Reopened'],true)) {
        $at=$current==='Registered'?$createdAt:($current==='Closed'?$completionAt:($current==='Pending'&&!$pastInitialCycle?$firstViewedAt:null));
        $out[]=['status'=>$current,'at'=>$at];
    }
    return $out;
}
