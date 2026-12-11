<?php
declare(strict_types=1);

/** These guards are called within the writer's transaction. */
function administration_account_guard(PDO $pdo,array $actor,array $target,bool $removingAccess): void {
    if ((int)$actor['id']===(int)$target['id'] && $removingAccess)
        throw new RuntimeException('You cannot disable or remove your own account.');
    if (($target['role']??'')==='Super Admin' && ($actor['role']??'')!=='Super Admin')
        throw new RuntimeException('Only a Super Admin can manage a protected Super Admin account.');
    if ($removingAccess && ($target['role']??'')==='Super Admin' && (int)$target['is_active']===1) {
        $q=$pdo->prepare("SELECT id FROM users WHERE role='Super Admin' AND is_active=1 AND id<>? FOR UPDATE");
        $q->execute([(int)$target['id']]);
        if(!$q->fetchColumn())throw new RuntimeException('At least one active Super Admin must remain.');
    }
}
function administration_officer_link_guard(PDO $pdo,int $userId,int $keepOfficer=0): void {
    // Do not remove operational access or break an active officer link by a generic account action.
    $q=$pdo->prepare('SELECT o.id,o.officer_name,o.is_active FROM officers o WHERE o.user_id=? ORDER BY o.id FOR UPDATE');
    $q->execute([$userId]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $o) {
        if ((int)$o['id']===$keepOfficer)continue;
        administration_officer_unlink_guard($pdo,(int)$o['id']);
    }
}
function administration_officer_unlink_guard(PDO $pdo,int $officerId): void {
    $q=$pdo->prepare('SELECT id,is_active FROM officers WHERE id=? FOR UPDATE');$q->execute([$officerId]);
    $o=$q->fetch(PDO::FETCH_ASSOC);if(!$o)throw new RuntimeException('Officer profile not found.');
    $q=$pdo->prepare("SELECT COUNT(*) FROM complaints WHERE assigned_officer_id=? AND is_deleted=0 AND status NOT IN ('Closed','Resolved','Rejected')");
    $q->execute([$officerId]);
    if((int)$o['is_active']===1 || (int)$q->fetchColumn()>0)
        throw new RuntimeException('This login belongs to an active officer or officer with pending complaints. Complete Officer Transfer / retirement review first.');
}
function administration_count(PDO $pdo,string $sql,array $params): int {
    $q=$pdo->prepare($sql);$q->execute($params);return (int)$q->fetchColumn();
}
/** Conservative dependency checks for deactivation. No cascading changes. */
function administration_master_dependencies(PDO $pdo,string $table,int $id): array {
    $open="is_deleted=0 AND status NOT IN ('Closed','Resolved','Rejected')";
    $columns=['departments'=>'department_id','complaint_categories'=>'category_id','zones'=>'zone_id','wards'=>'ward_id','streets'=>'street_id'];
    if(!isset($columns[$table]))throw new RuntimeException('Unsupported master type.');
    $col=$columns[$table];$checks=[
        'pending complaints'=>["SELECT COUNT(*) FROM complaints WHERE {$col}=? AND {$open}",[$id]],
    ];
    if($table!=='streets'){
        $checks['active allocation rules']=["SELECT COUNT(*) FROM department_allocations WHERE {$col}=? AND is_active=1",[$id]];
        if($table!=='complaint_categories')$checks['active scoped users']=["SELECT COUNT(*) FROM users WHERE {$col}=? AND is_active=1",[$id]];
    }
    switch($table){
        case 'departments':
            $checks['active complaint categories']=['SELECT COUNT(*) FROM complaint_categories WHERE department_id=? AND is_active=1',[$id]];
            $checks['active officer responsibilities']=['SELECT COUNT(*) FROM officer_department_map m JOIN officers o ON o.id=m.officer_id AND o.is_active=1 WHERE m.department_id=?',[$id]];break;
        case 'complaint_categories':
            $checks['active officer responsibilities']=['SELECT COUNT(*) FROM officer_category_map m JOIN officers o ON o.id=m.officer_id AND o.is_active=1 WHERE m.category_id=?',[$id]];
            $checks['active legacy escalation rules']=['SELECT COUNT(*) FROM escalation_officer_levels WHERE category_id=? AND is_active=1',[$id]];
            $checks['recorded officer approvals']=['SELECT COUNT(*) FROM officer_stage_approvals WHERE category_id=? AND revoked_at IS NULL',[$id]];break;
        case 'zones':
            $checks['active wards']=['SELECT COUNT(*) FROM wards WHERE zone_id=? AND is_active=1',[$id]];break;
        case 'wards':
            $checks['active street records']=['SELECT COUNT(*) FROM streets WHERE ward_id=? AND is_active=1',[$id]];
            $checks['active officer responsibilities']=['SELECT COUNT(*) FROM officer_ward_map m JOIN officers o ON o.id=m.officer_id AND o.is_active=1 WHERE m.ward_id=?',[$id]];break;
    }
    $found=[];foreach($checks as $label=>[$sql,$params]){ $n=administration_count($pdo,$sql,$params);if($n>0)$found[$label]=$n; }
    return $found;
}
function administration_require_active_parent(PDO $pdo,string $table,int $id): void {
    if(!in_array($table,['departments','zones','wards'],true)||$id<1)throw new RuntimeException('Select a valid parent record.');
    if(!administration_count($pdo,"SELECT COUNT(*) FROM {$table} WHERE id=? AND is_active=1",[$id]))
        throw new RuntimeException('Select an active department, zone or ward.');
}
function administration_master_status(PDO $pdo,string $table,int $id): array {
    if(!in_array($table,['departments','complaint_categories','zones','wards','streets'],true))throw new RuntimeException('Unsupported master status change.');
    $q=$pdo->prepare("SELECT * FROM {$table} WHERE id=? FOR UPDATE");$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new RuntimeException('Record not found.');
    $active=(int)$row['is_active']===1;
    if($active){
        $dependencies=administration_master_dependencies($pdo,$table,$id);
        if($dependencies){$items=[];foreach($dependencies as $label=>$n)$items[]="$n $label";throw new RuntimeException('Cannot deactivate: '.implode(', ',$items).'. Resolve these dependencies first.');}
    }else{
        if($table==='complaint_categories')administration_require_active_parent($pdo,'departments',(int)$row['department_id']);
        if($table==='wards')administration_require_active_parent($pdo,'zones',(int)$row['zone_id']);
        if($table==='streets')administration_require_active_parent($pdo,'wards',(int)$row['ward_id']);
    }
    $pdo->prepare("UPDATE {$table} SET is_active=? WHERE id=?")->execute([$active?0:1,$id]);
    return ['previous'=>$active?1:0,'new'=>$active?0:1];
}
