<?php
declare(strict_types=1);

/** Legacy report headings, not legacy hard-coded sample values. */
function periodical_columns(): array {
    return [
        'label'=>'Zone','opening'=>'Opening Balance','during'=>'During Period','pending'=>'Total Pending',
        'accounts'=>'Accounts','sewage'=>'Engg-Sewage','streetlight'=>'Engg-Street Light',
        'water'=>'Engg-Water Supply','works'=>'Engg-Works','town'=>'Engg-Town Plan',
        'health'=>'Public Health','revenue'=>'Revenue','egov'=>'eGovernance','other_departments'=>'Other Departments',
        'age0'=>'Below 30 days','age30'=>'30-60 days','age60'=>'60-90 days','age90'=>'Above 90 days',
    ];
}
function periodical_department_key(string $name): ?string {
    $name=strtolower(trim(preg_replace('/[^a-z0-9]+/i',' ',$name)));
    return match($name){
        'accounts'=>'accounts',
        'engineering sewage','engineering sewerage','engg sewage','engg sewerage'=>'sewage',
        'engineering street light','engg street light','engineering streetlight'=>'streetlight',
        'engineering water supply','engg water supply'=>'water',
        'engineering works','engg works'=>'works',
        'engineering town plan','engineering town planning','engg town plan','town planning','town plan'=>'town',
        'public health'=>'health','revenue'=>'revenue',
        'egovernance','e governance'=>'egov',
        default=>null,
    };
}
function periodical_data(array $raw,array $emptyZones=[]): array {
    $zero=array_fill_keys(array_slice(array_keys(periodical_columns()),1),0);
    $rows=[];$other=[];$total=$zero;
    foreach($emptyZones as $z)$rows[(int)$z['id']]=['label'=>(string)$z['zone_no']]+$zero;
    foreach($raw as $r){
        $id=(int)$r['zone_id'];$label=(string)($r['zone_no']??'Unknown zone');
        if(!isset($rows[$id]))$rows[$id]=['label'=>$label]+$zero;
        $n=(int)$r['pending'];
        foreach(['opening','during','pending','age0','age30','age60','age90'] as $k)$rows[$id][$k]+=(int)$r[$k];
        $name=(string)($r['department_name']??'Unknown department');
        $key=periodical_department_key($name);
        if($key!==null)$rows[$id][$key]+=$n;
        else{$rows[$id]['other_departments']+=$n;if($n>0)$other[$id][$name]=($other[$id][$name]??0)+$n;}
    }
    uasort($rows,static function($a,$b){
        preg_match('/[0-9]+/',$a['label'],$am);preg_match('/[0-9]+/',$b['label'],$bm);
        return ((int)($am[0]??PHP_INT_MAX)<=>(int)($bm[0]??PHP_INT_MAX))?:strnatcasecmp($a['label'],$b['label']);
    });
    $notes=[];
    foreach($rows as $id=>$row){
        $expected=$row['pending'];
        if($row['opening']+$row['during']!==$expected ||
            $row['age0']+$row['age30']+$row['age60']+$row['age90']!==$expected)
            throw new RuntimeException('Periodical report counts do not reconcile.');
        $departmentSum=0;foreach(['accounts','sewage','streetlight','water','works','town','health','revenue','egov'] as $key)$departmentSum+=$row[$key];
        if($departmentSum+$row['other_departments']!==$expected || $row['other_departments']!==array_sum($other[$id]??[]))throw new RuntimeException('Periodical department counts do not reconcile.');
        foreach($zero as $key=>$unused)$total[$key]+=$row[$key];
        if(!empty($other[$id])){ksort($other[$id]);$parts=[];foreach($other[$id] as $name=>$n)$parts[]=$name.' ('.$n.')';$notes[]=$row['label'].': '.implode(', ',$parts);}
    }
    return ['rows'=>array_values($rows),'total'=>$total,'other'=>$notes];
}
function periodical_note(array $data): string {
    $note='Current pending complaints only, registered on or before the selected end date. Opening Balance = currently pending complaints registered before the start date; During Period = currently pending complaints registered in the selected date range. This is not a historical opening-balance snapshot. Age is measured at report generation: 0-29, 30-59, 60-90, and 91+ calendar days (future registration dates treated as age 0).';
    if($data['other'])$note.=' Other Departments includes the following pending complaints (already included in Total Pending and ageing): '.implode('; ',$data['other']).'.';
    return $note;
}
