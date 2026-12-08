<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/remote-attachments.php';
$pdo=db();
$expected=null;$ref=null;$all=false;
foreach(array_slice($argv,1) as $arg){
    if(str_starts_with($arg,'--expect-db='))$expected=substr($arg,12);
    elseif(str_starts_with($arg,'--reference='))$ref=substr($arg,12);
    elseif($arg==='--all')$all=true;
    else{fwrite(STDERR,"Unknown argument\n");exit(2);}
}
if($expected!=='smartcitytiruppur'||$pdo->query('SELECT DATABASE()')->fetchColumn()!==$expected||($all===($ref!==null))||($ref!==null&&!preg_match('/^[0-9]+$/D',$ref))){
    fwrite(STDERR,"Use --expect-db=smartcitytiruppur and exactly one of --reference=28001 or --all\n");exit(2);
}
$service=new RemoteAttachmentService($pdo);
$hasTable=static function(string $name)use($pdo):bool{$q=$pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$q->execute([$name]);return (bool)$q->fetchColumn();};
$select="SELECT c.id,c.reference_no FROM complaints c JOIN raw_complaints r ON r.ComplaintID=c.id AND r.ComplaintReferenceNo=c.reference_no WHERE c.is_deleted=0";
$q=$pdo->prepare($select.($ref!==null?' AND c.reference_no=?':''));$q->execute($ref!==null?[$ref]:[]);
$byId=[];$byRef=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $c){$byId[(int)$c['id']]=$c;$byRef[(string)$c['reference_no']]=$c;}
if(!$byId){echo "No verified original ICTS complaint found.\n";exit(1);}
$index=[];if($hasTable('remote_attachment_index')){foreach($pdo->query('SELECT filename,reference_no,attachment_kind,source_complaint_id FROM remote_attachment_index') as $row)$index[strtolower($row['filename'])]=$row;}
$local=[];$sql='SELECT a.id,a.complaint_id,a.original_name,a.file_path FROM complaint_attachments a';if($ref!==null)$sql.=' WHERE a.complaint_id IN ('.implode(',',array_map('intval',array_keys($byId))).')';
foreach($pdo->query($sql) as $row){if(isset($byId[(int)$row['complaint_id']]))$local[(int)$row['complaint_id']][strtolower($row['original_name'])][]=$row;}
$imports=[];if($ref!==null&&$hasTable('historical_attachment_imports')){foreach($pdo->query('SELECT filename,status,error_message FROM historical_attachment_imports') as $row)$imports[strtolower($row['filename'])]=$row;}
$root=realpath(dirname(__DIR__).'/storage/uploads/complaints');
$counts=[];$unsupported=[];$details=[];
$reach=$service->isRemoteReachable();$dir=$reach?@opendir($service->getSharePath()):false;
echo json_encode(['database'=>$expected,'share'=>$service->getSharePath(),'share_readable'=>(bool)$dir,'verified_complaints'=>count($byId),'index_rows'=>count($index)],JSON_UNESCAPED_SLASHES).PHP_EOL;
if(!$dir){echo "STOP: source share unavailable. Cannot establish full attachment coverage. Check SMB permissions or configured proofs path.\n";exit(1);}
while(($name=readdir($dir))!==false){
    if($name==='.'||$name==='..')continue;
    $p=$service->parseVerifiedFilename($name);
    if(!$p){if($all){$pattern=preg_replace('/[0-9]+/','#',$name);$unsupported[$pattern]=($unsupported[$pattern]??0)+1;}continue;}
    $kind=$p['attachment_kind'];$c=$kind==='citizen'?($byRef[$p['reference_no']]??null):($byId[(int)$p['source_complaint_id']]??null);
    if(!$c){if($all)$counts[$kind]['unmatched_original']=($counts[$kind]['unmatched_original']??0)+1;continue;}
    $id=(int)$c['id'];$lower=strtolower($name);
    $entry=$index[$lower]??null;
    $indexed=$entry&&$entry['attachment_kind']===$kind&&(string)$entry['reference_no']===(string)$c['reference_no']&&($kind!=='closure'||(int)$entry['source_complaint_id']===$id);
    $cached=$service->getCacheFilePath($id,$name);$hasCache=is_file($cached)&&@filesize($cached)>0;
    $localRows=$local[$id][$lower]??[];$hasLocal=false;
    foreach($localRows as $row){$real=realpath(dirname(__DIR__).'/'.$row['file_path']);if($root&&$real&&str_starts_with(strtolower($real),strtolower(rtrim($root,"\\/").DIRECTORY_SEPARATOR))&&is_file($real)&&@filesize($real)>0){$hasLocal=true;break;}}
    $sourceFile=$service->resolveSafeRemoteFile($name);$readable=$sourceFile&&is_file($sourceFile)&&is_readable($sourceFile)&&@filesize($sourceFile)>0;
    $counts[$kind]['source_matched']=($counts[$kind]['source_matched']??0)+1;
    foreach(['missing_index'=>!$indexed,'cached'=>$hasCache,'local_available'=>$hasLocal,'local_record_missing_file'=>!$hasLocal&&count($localRows)>0,'source_unreadable'=>!$readable,'not_cached_or_local'=>!$hasCache&&!$hasLocal] as $k=>$flag)if($flag)$counts[$kind][$k]=($counts[$kind][$k]??0)+1;
    if($ref!==null)$details[]=['filename'=>$name,'kind'=>$kind,'id'=>$id,'reference'=>$c['reference_no'],'indexed'=>(bool)$indexed,'cached'=>$hasCache,'local_rows'=>count($localRows),'local_file_available'=>$hasLocal,'source_readable'=>(bool)$readable,'old_import_status'=>$imports[$lower]['status']??null,'old_import_note'=>$imports[$lower]['error_message']??null];
}
closedir($dir);arsort($unsupported);
echo json_encode(['coverage'=>$counts,'files'=>$details,'unrecognized_filename_patterns_top_30'=>array_slice($unsupported,0,30,true)],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES).PHP_EOL;
echo "Audit finished. No complaint, attachment or index records changed.\n";
