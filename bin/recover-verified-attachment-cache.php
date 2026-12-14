<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/remote-attachments.php';

$apply=false; $dbName=''; $reference=null; $limit=500; $maxMiB=512;
foreach (array_slice($argv,1) as $arg) {
    if ($arg==='--apply') $apply=true;
    elseif ($arg==='--dry-run') {}
    elseif (str_starts_with($arg,'--expect-db=')) $dbName=substr($arg,12);
    elseif (preg_match('/^--reference=([0-9]+)$/D',$arg,$m)) $reference=$m[1];
    elseif (preg_match('/^--limit=([1-9][0-9]*)$/D',$arg,$m)) $limit=min(2000,(int)$m[1]);
    elseif (preg_match('/^--max-mib=([1-9][0-9]*)$/D',$arg,$m)) $maxMiB=min(2048,(int)$m[1]);
    else { fwrite(STDERR,"Unknown argument: ".$arg.PHP_EOL); exit(2); }
}
$pdo=db();
if ($dbName!=='smartcitytiruppur' || $pdo->query('SELECT DATABASE()')->fetchColumn()!==$dbName) {
    fwrite(STDERR,"STOP: use --expect-db=smartcitytiruppur against the intended database.\n"); exit(2);
}
$service=new RemoteAttachmentService($pdo);
$config=require __DIR__.'/../config/remote_attachments.php';
if (empty($config['cache_enabled']) || !$service->isRemoteReachable()) {
    fwrite(STDERR,"STOP: cache disabled or original share not reachable in this session.\n"); exit(1);
}
$cacheRoot=realpath($service->getCacheDir());
$storageRoot=realpath(dirname(__DIR__).'/storage/uploads/complaints');
if (!$cacheRoot || !is_dir($cacheRoot) || !is_file($cacheRoot.DIRECTORY_SEPARATOR.'.htaccess') ||
    !preg_match('/^\s*Require\s+all\s+denied\s*$/mi',(string)file_get_contents($cacheRoot.DIRECTORY_SEPARATOR.'.htaccess'))) {
    fwrite(STDERR,"STOP: existing protected cache directory or deny rule not found. Do not expose cached files directly.\n"); exit(1);
}
$project=strtolower(str_replace('\\','/',(string)realpath(dirname(__DIR__))));
if (strtolower(str_replace('\\','/',$cacheRoot))!==$project.'/storage/cache/remote_attachments') {
    fwrite(STDERR,"STOP: cache path differs from the expected project cache directory.\n"); exit(1);
}
$free=disk_free_space($cacheRoot); $reserve=20*1024*1024*1024; $budget=$maxMiB*1024*1024;
if ($free===false || ($apply && $free<=$reserve)) { fwrite(STDERR,"STOP: insufficient confirmed free disk space (20 GiB reserve).\n"); exit(1); }
$lock=null;
if ($apply) {
    $lock=fopen($cacheRoot.DIRECTORY_SEPARATOR.'.verified-recovery.lock','c');
    if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) { fwrite(STDERR,"STOP: another recovery is running.\n"); exit(1); }
}
$validPath=static function(string $path, $root): bool {
    $real=@realpath($path);
    return $real && $root && str_starts_with(strtolower(str_replace('\\','/',$real)),rtrim(strtolower(str_replace('\\','/',$root)),'/').'/') && is_file($real) && @filesize($real)>0;
};
$local=[];
foreach ($pdo->query('SELECT complaint_id,original_name,file_path FROM complaint_attachments') as $row) {
    $key=(int)$row['complaint_id'].'|'.strtolower((string)$row['original_name']);
    $ok=$validPath(dirname(__DIR__).'/'.$row['file_path'],$storageRoot);
    $local[$key]=($local[$key]??false)||$ok;
}
$sql="SELECT DISTINCT i.id AS index_id,i.filename,i.attachment_kind,c.id,c.reference_no
FROM remote_attachment_index i
JOIN complaints c ON c.reference_no=i.reference_no AND c.is_deleted=0
AND (i.attachment_kind='citizen' OR (i.attachment_kind='closure' AND c.id=i.source_complaint_id))
WHERE EXISTS (SELECT 1 FROM raw_complaints r WHERE r.ComplaintID=c.id AND r.ComplaintReferenceNo=c.reference_no)";
if ($reference!==null) $sql.=' AND c.reference_no=?';
$sql.=' ORDER BY i.id,c.id';
$q=$pdo->prepare($sql); $q->execute($reference!==null?[$reference]:[]);
$stats=['indexed_verified'=>0,'local_present'=>0,'cache_present'=>0,'missing_available'=>0,'missing_citizen'=>0,'missing_closure'=>0,'required_bytes'=>0,'copied'=>0,'copied_bytes'=>0,'deferred'=>0,'source_unavailable'=>0,'stale_local_rows'=>0,'invalid_mapping'=>0,'cache_conflict'=>0,'errors'=>0];
$reported=0;
$report=static function(string $message) use (&$reported):void { if ($reported++<30) echo $message.PHP_EOL; };
echo json_encode(['mode'=>$apply?'APPLY':'DRY RUN','share'=>$service->getSharePath(),'cache'=>$cacheRoot,'free_gib'=>round($free/1073741824,2),'reserve_gib'=>20,'limit'=>$limit,'max_mib'=>$maxMiB],JSON_UNESCAPED_SLASHES).PHP_EOL;
while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
    $stats['indexed_verified']++;
    $id=(int)$row['id']; $ref=(string)$row['reference_no']; $name=(string)$row['filename'];
    $p=$service->parseVerifiedFilename($name);
    if (!$p || $p['attachment_kind']!==$row['attachment_kind'] ||
        ($p['attachment_kind']==='citizen' ? $p['reference_no']!==$ref : (int)$p['source_complaint_id']!==$id)) {
        $stats['invalid_mapping']++; $report("[INVALID] $ref $name"); continue;
    }
    $key=$id.'|'.strtolower($name);
    if (!empty($local[$key])) { $stats['local_present']++; continue; }
    if (array_key_exists($key,$local)) {
        $stats['stale_local_rows']++; $report("[STALE LOCAL ROW] $ref $name"); continue;
    }
    $target=$service->getCacheFilePath($id,$name);
    if ($validPath($target,$cacheRoot)) { $stats['cache_present']++; continue; }
    if (file_exists($target) || is_link($target)) {
        $stats['cache_conflict']++; $report("[CACHE CONFLICT] $ref $name"); continue;
    }
    $source=$service->resolveSafeRemoteFile($name);
    $bytes=$source && is_file($source) && is_readable($source)?@filesize($source):false;
    if ($bytes===false || $bytes<=0) { $stats['source_unavailable']++; $report("[SOURCE UNAVAILABLE] $ref $name"); continue; }
    $stats['missing_available']++; $stats['missing_'.$p['attachment_kind']]++; $stats['required_bytes']+=(int)$bytes;
    if (!$apply) continue;
    if ($stats['copied']>=$limit || $stats['copied_bytes']+$bytes>$budget) { $stats['deferred']++; continue; }
    $currentFree=disk_free_space($cacheRoot);
    if ($currentFree===false || $currentFree-$bytes<$reserve) { $stats['deferred']++; continue; }
    $parent=dirname($target);
    if (is_dir($parent)) {
        $parentReal=realpath($parent);
        if (!$parentReal || strtolower(str_replace('\\','/',$parentReal))!==strtolower(str_replace('\\','/',$cacheRoot)).'/'.$id) {
            $stats['cache_conflict']++; $report("[UNSAFE CACHE DIRECTORY] $ref $name"); continue;
        }
    }
    try {
        // Use existing original-identity validation, MIME check and atomic cache write.
        // Staff flag permits caching closure documents; download handlers still enforce audience access.
        $result=$service->resolveForServing(['id'=>$id,'reference_no'=>$ref],$name,true);
        clearstatcache(true,$target);
        if (!$result || !$validPath($target,$cacheRoot) || (int)filesize($target)!==(int)$bytes) {
            $stats['errors']++; $report("[FAILED] $ref $name"); continue;
        }
        $stats['copied']++; $stats['copied_bytes']+=(int)$bytes;
        $report("[CACHED] $ref $name ($bytes bytes)");
    } catch (Throwable $e) { $stats['errors']++; $report("[ERROR] $ref $name: ".$e->getMessage()); }
}
$q->closeCursor();
$stats['required_gib']=round($stats['required_bytes']/1073741824,3);
$stats['copied_mib']=round($stats['copied_bytes']/1048576,2);
$stats['remaining_available']=max(0,$stats['missing_available']-$stats['copied']);
echo json_encode($stats,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;
echo "Finished. No original files or complaint/index rows changed by this utility.\n";
if ($lock) { flock($lock,LOCK_UN); fclose($lock); }
exit(($stats['errors']||$stats['cache_conflict']||$stats['invalid_mapping'])?1:0);
