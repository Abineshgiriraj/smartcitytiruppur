<?php
declare(strict_types=1);

/** Scoped report data only. No application writes; all status categories are disjoint. */
function icts_structured_types(): array {
    return ['department','department-category','zone-source','zone-category','ward'];
}
function icts_structured_columns(string $type): array {
    $status=['received'=>'Received','resolved'=>'Resolved','pending'=>'Pending','rejected'=>'Rejected'];
    return match($type){
        'department'=>['label'=>'Department']+$status+['escalated'=>'Ever Escalated'],
        'department-category'=>['label'=>'Complaint Category']+$status+['escalated'=>'Ever Escalated'],
        'zone-category'=>['label'=>'Department Name','received'=>'Received','resolved'=>'Closed','pending'=>'Pending','rejected'=>'Rejected'],
        'zone-source'=>['label'=>'Complaint Source','new'=>'New','pending'=>'Pending','resolved'=>'Resolved','rejected'=>'Rejected','received'=>'Total'],
        'ward'=>['label'=>'Department Name','age0'=>'Below 30 days','age30'=>'30–59 days','age60'=>'60–90 days','age90'=>'Above 90 days','received'=>'Total'],
        default=>throw new InvalidArgumentException('Invalid structured report'),
    };
}
function icts_structured_note(string $type): string {
    return match($type){
        'department','department-category'=>'Complaints registered in the selected dates, using current status. Ever Escalated is a distinct complaint count and overlaps status counts. Repeated complaints are not shown until the legacy definition is verified; Reopened is not equivalent.',
        'zone-category'=>'Current status of complaints registered in the selected dates. Closed includes Resolved. Rejected is separate. Zero rows are included for permitted active departments.',
        'zone-source'=>'Current status of complaints registered in the selected dates. New follows the portal Registered display status (first-view tracking when available, stored Registered fallback otherwise); Pending includes Reopened and all other non-terminal complaints. Closed and Resolved are combined. Rejected is separate. Tapal is retained as a historical source; unknown sources remain visible.',
        'ward'=>'Currently pending complaints registered on or before the selected end date, including older backlog. Age at generation: 0–29, 30–59, 60–90, 91+ calendar days. Future registration dates count in the first bucket. This is not a historical as-of snapshot.',
        default=>'',
    };
}
/** Query expressions are fixed per report; WHERE and parameters are provided by authorized controller. */
function icts_structured_query(string $type,string $where,string $displayStatus=''): string {
    $status="COUNT(*) received,
        SUM(CASE WHEN c.status IN ('Closed','Resolved') THEN 1 ELSE 0 END) resolved,
        SUM(CASE WHEN c.status='Rejected' THEN 1 ELSE 0 END) rejected,
        SUM(CASE WHEN COALESCE(c.status,'') NOT IN ('Closed','Resolved','Rejected') THEN 1 ELSE 0 END) pending";
    $escalated=", SUM(EXISTS(SELECT 1 FROM complaint_escalations ce WHERE ce.complaint_id=c.id)) escalated";
    $dept="c.department_id item_id, COALESCE(d.department_name,CONCAT('Unknown department #',c.department_id)) item_label";
    $deptGroup="c.department_id,d.department_name";
    $zone="c.zone_id group_id,COALESCE(z.zone_no,CONCAT('Unknown zone #',c.zone_id)) group_label";
    $zoneGroup="c.zone_id,z.zone_no";
    $from=" FROM complaints c LEFT JOIN departments d ON d.id=c.department_id
        LEFT JOIN zones z ON z.id=c.zone_id LEFT JOIN wards w ON w.id=c.ward_id
        LEFT JOIN complaint_categories cc ON cc.id=c.category_id WHERE ".$where;
    return match($type){
        'department'=>"SELECT 0 group_id,'' group_label,$dept,$status$escalated $from GROUP BY $deptGroup",
        'department-category'=>"SELECT c.department_id group_id,COALESCE(d.department_name,CONCAT('Unknown department #',c.department_id)) group_label,
            c.category_id item_id,COALESCE(cc.category_name,CONCAT('Unknown category #',c.category_id)) item_label,$status$escalated
            $from GROUP BY $deptGroup,c.category_id,cc.category_name",
        'zone-category'=>"SELECT $zone,$dept,$status $from GROUP BY $zoneGroup,$deptGroup",
        'zone-source'=>$displayStatus===''?throw new InvalidArgumentException('Display status required'):
            "SELECT $zone, COALESCE(NULLIF(TRIM(c.source),''),'Unknown') item_id,
            COALESCE(NULLIF(TRIM(c.source),''),'Unknown') item_label,COUNT(*) received,
            SUM(CASE WHEN c.status IN ('Closed','Resolved') THEN 1 ELSE 0 END) resolved,
            SUM(CASE WHEN c.status='Rejected' THEN 1 ELSE 0 END) rejected,
            SUM(CASE WHEN COALESCE(c.status,'') NOT IN ('Closed','Resolved','Rejected') AND $displayStatus='Registered' THEN 1 ELSE 0 END) AS `new`,
            SUM(CASE WHEN COALESCE(c.status,'') NOT IN ('Closed','Resolved','Rejected') AND COALESCE($displayStatus,'')<>'Registered' THEN 1 ELSE 0 END) pending
            $from GROUP BY $zoneGroup,COALESCE(NULLIF(TRIM(c.source),''),'Unknown')",
        'ward'=>"SELECT c.ward_id group_id,COALESCE(w.ward_no,CONCAT('Unknown ward #',c.ward_id)) group_label,$dept,COUNT(*) received,
            SUM(CASE WHEN DATEDIFF(CURRENT_DATE(),c.created_at)<30 THEN 1 ELSE 0 END) age0,
            SUM(CASE WHEN DATEDIFF(CURRENT_DATE(),c.created_at)>=30 AND DATEDIFF(CURRENT_DATE(),c.created_at)<60 THEN 1 ELSE 0 END) age30,
            SUM(CASE WHEN DATEDIFF(CURRENT_DATE(),c.created_at) BETWEEN 60 AND 90 THEN 1 ELSE 0 END) age60,
            SUM(CASE WHEN DATEDIFF(CURRENT_DATE(),c.created_at)>90 THEN 1 ELSE 0 END) age90
            $from AND COALESCE(c.status,'') NOT IN ('Closed','Resolved','Rejected') GROUP BY c.ward_id,w.ward_no,$deptGroup",
        default=>throw new InvalidArgumentException('Invalid structured report'),
    };
}
function icts_structured_source_names(): array {
    return ['Call Centre','Website','Facebook','CM Cell Petition','Collector Office','By Post','By Commissioner','WhatsApp','Twitter','Instagram',"Hon'ble Mayor",'Email','Tapal','News Paper','Collectorate WhatsApp','Collectorate Paper News','Mobile App'];
}
function icts_structured_source_name(string $name): string {
    $name=trim($name);
    $key=strtolower($name);
    if(in_array($key,['honble mayor',"hon'ble mayor",'hon’ble mayor'],true))return "Hon'ble Mayor";
    foreach(icts_structured_source_names() as $known)if(strcasecmp($known,$name)===0)return $known;
    return $name===''?'Unknown':$name;
}
/** $emptyGroups and $emptyItems are explicitly scope-filtered by the controller. */
function icts_structured_data(string $type,array $raw,array $emptyGroups=[],array $emptyItems=[]): array {
    $fields=array_keys(icts_structured_columns($type));array_shift($fields);
    $zero=array_fill_keys($fields,0);$groups=[];$grand=$zero;
    $addGroup=static function($id,string $label)use(&$groups,$zero):void{
        if(!isset($groups[$id]))$groups[$id]=['label'=>$label,'items'=>[],'total'=>$zero];
    };
    foreach($emptyGroups as $g)$addGroup($g['id'],(string)$g['label']);
    foreach($raw as $row){
        $id=$row['group_id'];$addGroup($id,(string)$row['group_label']);
        $label=(string)$row['item_label'];
        $key=$type==='zone-source'?icts_structured_source_name($label):$row['item_id'];
        if($type==='zone-source')$label=(string)$key;
        if(!isset($groups[$id]['items'][$key]))$groups[$id]['items'][$key]=['label'=>$label]+$zero;
        foreach($zero as $field=>$unused){
            if(!isset($row[$field]) || !is_numeric($row[$field]) || (int)$row[$field]<0)throw new RuntimeException('Invalid report count: '.$field);
            $n=(int)$row[$field];$groups[$id]['items'][$key][$field]+=$n;$groups[$id]['total'][$field]+=$n;$grand[$field]+=$n;
        }
    }
    foreach($groups as &$g){
        foreach($emptyItems as $item){
            $key=$item['id'];if(!isset($g['items'][$key]))$g['items'][$key]=['label'=>$item['label']]+$zero;
        }
        if($type==='zone-source'){
            $ordered=[];foreach(icts_structured_source_names() as $name)if(isset($g['items'][$name]))$ordered[$name]=$g['items'][$name];
            $rest=array_diff_key($g['items'],$ordered);uasort($rest,static fn($a,$b)=>strnatcasecmp($a['label'],$b['label']));
            $g['items']=$ordered+$rest;
        }else uasort($g['items'],static fn($a,$b)=>strnatcasecmp($a['label'],$b['label']));
        foreach($g['items'] as $item){
            $parts=match($type){
                'zone-source'=>$item['new']+$item['pending']+$item['resolved']+$item['rejected'],
                'ward'=>$item['age0']+$item['age30']+$item['age60']+$item['age90'],
                default=>$item['resolved']+$item['pending']+$item['rejected'],
            };
            if($parts!==$item['received'] || (isset($item['escalated']) && $item['escalated']>$item['received']))throw new RuntimeException('Report totals failed reconciliation.');
        }
    }unset($g);
    uasort($groups,static fn($a,$b)=>strnatcasecmp($a['label'],$b['label']));
    $rows=[];$count=0;
    foreach($groups as $g){
        if($type!=='department')$rows[]=['_kind'=>'group','label'=>$g['label']];
        foreach($g['items'] as $item){$rows[]=$item+['_kind'=>'data','_group'=>$g['label']];$count++;}
        if($type!=='department')$rows[]=['_kind'=>'subtotal','label'=>$g['label'].' Total']+$g['total'];
    }
    $rows[]=['_kind'=>'grand','label'=>'Grand Total']+$grand;
    return ['groups'=>$groups,'rows'=>$rows,'grand'=>$grand,'count'=>$count];
}
function icts_structured_zone_source_print_data(array $data): array {
    $groups=[];foreach($data['groups'] as $g)$groups[]=['label'=>$g['label'],'rows'=>array_values($g['items']),'total'=>$g['total']];
    return ['groups'=>$groups,'grand'=>$data['grand']];
}
function icts_structured_table(array $columns,array $rows,bool $compact=false,bool $showSerial=false): void {
    $esc=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    echo '<div class="table-responsive"><table class="table table-hover table-bordered align-middle mb-0"><thead><tr>';
    if($showSerial)echo '<th>S.No</th>';
    foreach($columns as $label)echo '<th>'.$esc($label).'</th>';echo '</tr></thead><tbody>';$serial=0;
    foreach($rows as $row){
        $kind=$row['_kind']??'data';
        if($kind==='group'){if(!$compact)echo '<tr class="table-primary"><th colspan="'.(count($columns)+($showSerial?1:0)).'">'.$esc($row['label']).'</th></tr>';continue;}
        echo '<tr'.($kind==='data'?'':' class="table-info fw-bold"').'>';
        if($showSerial)echo '<td>'.($kind==='data'?++$serial:'').'</td>';
        foreach($columns as $key=>$label){$v=$row[$key]??'';if($compact && $kind==='data' && $key==='label')$v=$row['_group'].' / '.$v;
            echo '<td'.($key==='label'?'':' class="text-end"').'>'.$esc($v).'</td>';}
        echo '</tr>';
    }echo '</tbody></table></div>';
}
