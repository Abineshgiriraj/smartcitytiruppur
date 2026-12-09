<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403); exit('CLI only'); }
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/complaint-routing-engine.php';
$pdo=db(); $engine=new ComplaintRoutingEngine($pdo);
$mode='dry-run'; $limit=100; $after=0;
foreach(array_slice($argv,1) as $arg) {
    if(in_array($arg,['--dry-run','--stats','--reconstruct-all'],true)) $mode=substr($arg,2);
    elseif(preg_match('/^--limit=(\d+)$/',$arg,$m)) $limit=max(1,min(500,(int)$m[1]));
    elseif(preg_match('/^--after-id=(\d+)$/',$arg,$m)) $after=(int)$m[1];
    else { fwrite(STDERR,"Unknown option: {$arg}\n"); exit(2); }
}
if($mode==='stats') {
    foreach($pdo->query("SELECT plan_status,COUNT(*) AS total FROM complaint_reassignment_plans GROUP BY plan_status") as $r)
        echo $r['plan_status'].": ".$r['total']."\n";
    exit(0);
}
if($mode==='reconstruct-all') {
    if(APP_ENV!=='local' || !in_array(DB_HOST,['127.0.0.1','localhost','::1'],true)) {
        fwrite(STDERR,"Historical CLI reconstruction is local only.\n"); exit(2);
    }
    do {
        $batch=$engine->reconstructAfter($after,$limit);
        echo json_encode($batch)."\n"; $after=$batch['last_id'];
    } while($batch['scanned']===$limit);
    exit(0);
}
$q=$pdo->prepare("SELECT c.*,o.is_active AS current_officer_active FROM complaints c LEFT JOIN officers o ON o.id=c.assigned_officer_id WHERE c.is_deleted=0 AND c.status NOT IN ('Closed','Resolved','Rejected') AND c.id>? ORDER BY c.id LIMIT {$limit}");
$q->execute([$after]); $counts=[];
foreach($q->fetchAll(PDO::FETCH_ASSOC) as $c) {
    $a=$engine->assessComplaint($c); $counts[$a['state']]=($counts[$a['state']]??0)+1; $after=(int)$c['id'];
}
echo json_encode(['counts'=>$counts,'last_id'=>$after],JSON_PRETTY_PRINT)."\nNo records changed.\n";
