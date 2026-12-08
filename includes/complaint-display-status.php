<?php
declare(strict_types=1);

// Presentation state is deliberately separate from the allocation/escalation enum.
function complaint_display_statuses(): array {
    return ['Registered','Pending','Closed','Rejected','Reopened'];
}
function complaint_view_rollout(PDO $pdo): ?array {
    static $memo=[];
    $key=spl_object_id($pdo);
    if (array_key_exists($key,$memo)) return $memo[$key];
    try {
        $row=$pdo->query('SELECT baseline_complaint_id, enabled_at FROM complaint_view_rollout WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (!$row) return $memo[$key]=null;
        $pdo->query('SELECT complaint_id FROM complaint_first_views LIMIT 0');
        return $memo[$key]=$row;
    } catch (PDOException $e) {
        if (($e->errorInfo[1]??null)!==1146) throw $e;
        // Safe compatibility before the migration; do not pretend first-view tracking is active.
        return $memo[$key]=null;
    }
}
function complaint_display_status_sql(PDO $pdo, string $alias='c'): string {
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$alias)) throw new InvalidArgumentException('Invalid SQL alias');
    $rollout=complaint_view_rollout($pdo);
    $new=$rollout ? "$alias.id > ".(int)$rollout['baseline_complaint_id']." AND $alias.created_at >= ".$pdo->quote($rollout['enabled_at'])." AND NOT EXISTS (SELECT 1 FROM complaint_first_views fv WHERE fv.complaint_id=$alias.id)" : "$alias.status='Registered'";
    return "(CASE WHEN $alias.status IN ('Resolved','Closed') THEN 'Closed'
      WHEN $alias.status IN ('Rejected','Reopened') THEN $alias.status
      WHEN $alias.status IN ('Registered','Assigned','Acknowledged','In Progress') THEN CASE WHEN ($new) THEN 'Registered' ELSE 'Pending' END
      ELSE $alias.status END)";
}
function complaint_display_status(PDO $pdo,array $complaint): string {
    if (isset($complaint['display_status'])) return (string)$complaint['display_status'];
    $expr=complaint_display_status_sql($pdo);
    $q=$pdo->prepare("SELECT $expr FROM complaints c WHERE c.id=?");
    $q->execute([(int)$complaint['id']]);
    return (string)($q->fetchColumn()?:$complaint['status']);
}
// Officer workload presentation: assignment means work is pending even before first view.
// Keep the citizen-facing first-view status and the stored complaint enum unchanged.
function complaint_officer_display_status_sql(PDO $pdo, string $alias='c'): string {
    $normal=complaint_display_status_sql($pdo,$alias);
    return "(CASE WHEN $alias.assigned_officer_id > 0
        AND $alias.status IN ('Registered','Assigned','Acknowledged','In Progress') THEN 'Pending'
        ELSE $normal END)";
}
function complaint_officer_display_status(PDO $pdo,array $complaint): string {
    if ((int)($complaint['assigned_officer_id']??0)>0
        && in_array($complaint['status']??'', ['Registered','Assigned','Acknowledged','In Progress'],true)) {
        return 'Pending';
    }
    return complaint_display_status($pdo,$complaint);
}
function complaint_record_first_view(PDO $pdo,array $complaint,int $actor): void {
    $rollout=complaint_view_rollout($pdo);
    if (!$rollout || $actor<=0) return;
    // Revalidate the scope snapshot against the current row atomically.
    // An assignment or area change during authorization must not record a stale view.
    $q=$pdo->prepare("INSERT INTO complaint_first_views (complaint_id,first_viewed_by,first_viewed_at)
        SELECT c.id,?,NOW() FROM complaints c
        WHERE c.id=? AND c.is_deleted=0 AND c.id>? AND c.created_at>=?
          AND c.status IN ('Registered','Assigned','Acknowledged','In Progress')
          AND c.assigned_officer_id <=> ? AND c.department_id <=> ?
          AND c.zone_id <=> ? AND c.ward_id <=> ?
        ON DUPLICATE KEY UPDATE complaint_id=complaint_first_views.complaint_id");
    $q->execute([$actor,(int)$complaint['id'],(int)$rollout['baseline_complaint_id'],$rollout['enabled_at'],
        $complaint['assigned_officer_id']??null,$complaint['department_id']??null,$complaint['zone_id']??null,$complaint['ward_id']??null]);
}
function complaint_update_status_options(): array {
    return ['Pending','Closed','Rejected','Reopened'];
}
function complaint_status_from_choice(string $choice,string $old): ?string {
    if (!in_array($choice,complaint_update_status_options(),true)) return null;
    if ($choice!=='Pending') return $choice;
    if (in_array($old,['Registered','Assigned','Acknowledged','In Progress'],true)) return $old;
    if ($old==='Reopened') return 'In Progress';
    return null; // Closed/rejected cases must be explicitly reopened.
}
