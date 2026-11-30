<?php
declare(strict_types=1);

/** Strict type allowlist. No arbitrary ZIP, HTML, SVG, scripts or executables. */
function complaint_evidence_type(string $name,string $mime,string $path): ?array
{
    $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
    $types=[
        'jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','webp'=>'image/webp',
        'pdf'=>'application/pdf','doc'=>'application/msword','xls'=>'application/vnd.ms-excel',
        'docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','mp4'=>'video/mp4'
    ];
    if (!isset($types[$ext])) return null;
    if (in_array($ext,['docx','xlsx'],true)) {
        if (!in_array($mime,[$types[$ext],'application/zip','application/x-zip-compressed'],true) || !class_exists('ZipArchive')) return null;
        $zip=new ZipArchive();
        if ($zip->open($path)!==true) return null;
        try {
            $main=$ext==='docx'?'word/document.xml':'xl/workbook.xml';
            if ($zip->locateName('[Content_Types].xml')===false || $zip->locateName($main)===false || $zip->numFiles>10000) return null;
            for($i=0;$i<$zip->numFiles;$i++){
                $entry=$zip->getNameIndex($i);
                if ($entry===false || preg_match('~(?:vbaProject|activeX/|embeddings/|(?:^|/)\.\.(?:/|$))~i',$entry)) return null;
            }
        } finally { $zip->close(); }
    } elseif ($mime!==$types[$ext]) return null;
    if (str_starts_with($types[$ext],'image/')) {
        $image=@getimagesize($path);
        if (!$image || ($image['mime']??'')!==$types[$ext]) return null;
    }
    return ['extension'=>$ext==='jpeg'?'jpg':$ext,'mime_type'=>$types[$ext]];
}

function complaint_evidence_validate(?array $input): array
{
    if ($input===null) return [];
    foreach (['name','tmp_name','error','size'] as $key) {
        if (!isset($input[$key]) || !is_array($input[$key])) throw new RuntimeException('Invalid evidence upload.');
    }
    $files=[];$finfo=new finfo(FILEINFO_MIME_TYPE);
    foreach ($input['error'] as $i=>$error) {
        if ($error===UPLOAD_ERR_NO_FILE) continue;
        if ($error!==UPLOAD_ERR_OK) throw new RuntimeException('A supporting file failed to upload. Check the file size and retry.');
        if (count($files)>=MAX_ATTACHMENTS) throw new RuntimeException('Too many supporting files.');
        $tmp=$input['tmp_name'][$i]??null;$raw=$input['name'][$i]??null;
        if (!is_string($tmp) || !is_string($raw) || !is_uploaded_file($tmp)) throw new RuntimeException('Invalid supporting file.');
        $size=filesize($tmp);
        if (!$size || $size>MAX_UPLOAD_BYTES) throw new RuntimeException('Supporting files must be nonempty and within the configured size limit.');
        $name=basename(str_replace('\\','/',$raw));
        $name=preg_replace('/[\x00-\x1f\x7f]/u','',$name);
        if (!$name || mb_strlen($name)>255) throw new RuntimeException('Invalid supporting filename.');
        $type=complaint_evidence_type($name,$finfo->file($tmp)?:'',$tmp);
        if (!$type) throw new RuntimeException('Unsupported or invalid supporting file: '.$name);
        $files[]=$type+['name'=>$name,'tmp'=>$tmp,'size'=>$size];
    }
    return $files;
}

function complaint_evidence_save(PDO $pdo,array $files,int $complaintId,int $historyId,int $actorId,int $officerId,bool $publish,array &$written): void
{
    if (!$files) return;
    if (!$pdo->inTransaction() || min($complaintId,$historyId,$actorId)<=0) throw new LogicException('Evidence requires an active complaint transaction.');
    $base=dirname(__DIR__);
    $relative='storage/uploads/complaints/'.$complaintId.'/officer-evidence/';
    $dir=$base.'/'.$relative;
    if (!is_dir($dir) && !mkdir($dir,0750,true) && !is_dir($dir)) throw new RuntimeException('Cannot create evidence storage.');
    // The root Apache rewrite also denies direct requests to this directory.
    if (file_put_contents($dir.'.htaccess',"Require all denied\n",LOCK_EX)===false) throw new RuntimeException('Cannot protect evidence storage.');
    foreach ($files as $file) {
        $name=bin2hex(random_bytes(20)).'.'.$file['extension'];
        $target=$dir.$name;
        if (!move_uploaded_file($file['tmp'],$target)) throw new RuntimeException('Unable to store supporting file.');
        $written[]=$target;
        $pdo->prepare('INSERT INTO complaint_attachments (complaint_id,file_path,original_name,mime_type,file_size) VALUES (?,?,?,?,?)')
            ->execute([$complaintId,$relative.$name,$file['name'],$file['mime_type'],$file['size']]);
        $attachmentId=(int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO audit_logs (user_id,action,entity_type,entity_id,details_json) VALUES (?,'officer_evidence_uploaded','complaint_attachment',?,?)")
            ->execute([$actorId,$attachmentId,json_encode(['history_id'=>$historyId,'complaint_id'=>$complaintId,'responsible_officer_id'=>$officerId,'public'=>$publish],JSON_THROW_ON_ERROR)]);
    }
}

/** Never remove committed files, and never touch existing attachments. */
function complaint_evidence_cleanup(array $paths): void
{
    foreach ($paths as $path) if (is_file($path)) @unlink($path);
}

function complaint_evidence_is_new(string $path): bool
{
    return str_contains(str_replace('\\','/',$path),'/officer-evidence/');
}

/** For new officer evidence, publication must be explicit and the linked remark must remain public. */
function complaint_evidence_access(PDO $pdo,array $attachment): array
{
    if (!complaint_evidence_is_new((string)$attachment['file_path'])) return ['history_id'=>0,'public'=>true,'evidence'=>false];
    $s=$pdo->prepare("SELECT details_json FROM audit_logs WHERE entity_type='complaint_attachment' AND entity_id=? AND action='officer_evidence_uploaded' ORDER BY id DESC LIMIT 1");
    $s->execute([(int)$attachment['id']]);
    $data=json_decode((string)$s->fetchColumn(),true);
    $id=(int)($data['history_id']??0);
    $out=['history_id'=>0,'public'=>false,'evidence'=>true];
    if ($id<=0 || (int)($data['complaint_id']??0)!==(int)$attachment['complaint_id']) return $out;
    $s=$pdo->prepare("SELECT h.id,(SELECT a.action FROM audit_logs a WHERE a.entity_type='complaint_status_history' AND a.entity_id=h.id AND a.action IN ('citizen_remark_published','citizen_remark_private') ORDER BY a.id DESC LIMIT 1) visibility FROM complaint_status_history h WHERE h.id=? AND h.complaint_id=?");
    $s->execute([$id,(int)$attachment['complaint_id']]);
    $row=$s->fetch(PDO::FETCH_ASSOC);
    if (!$row) return $out;
    return ['history_id'=>$id,'public'=>($data['public']??false)===true && $row['visibility']==='citizen_remark_published','evidence'=>true];
}

function complaint_evidence_split(PDO $pdo,array $attachments,bool $staff): array
{
    $regular=[];$byHistory=[];
    foreach ($attachments as $file) {
        $access=complaint_evidence_access($pdo,$file);
        if (!$access['evidence']) {$regular[]=$file;continue;}
        if (!$staff && !$access['public']) continue;
        if (!$access['history_id']) continue;
        $file['public']=$access['public'];
        $byHistory[$access['history_id']][]=$file;
    }
    return [$regular,$byHistory];
}
