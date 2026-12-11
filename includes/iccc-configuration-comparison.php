<?php
declare(strict_types=1);
/** ICCC Grievance comparison only. No persistence, routing changes or complaint updates. */
require_once __DIR__.'/routing-configuration-drafts.php';
function igc_tabs():array{return ['SI','AE/JE','BILL COLLECTORS','OFFICER RESPONSIBILITIES'];}
function igc_reference_headers():array{return ['Zone','Employee Name','Designation','Mobile No','Ward Nos','Department'];}
function igc_reference_header_matches(array $row):bool{
 return array_map(static fn($v)=>strtolower(trim((string)$v)),array_values($row))===array_map('strtolower',igc_reference_headers());
}
function igc_reference_xlsx():string{return rcd_template_xlsx(igc_reference_headers(),'Officer Responsibilities');}
function igc_tab_key(string $s):string{
 $s=strtoupper(trim($s));return in_array($s,['AE_JE','AE-JE','AE JE','AEJE'],true)?'AE/JE':$s;
}
function igc_template(string $tab):array{
 return match($tab){
 'OFFICER RESPONSIBILITIES'=>[igc_reference_headers()],
 'SI'=>[['SANITARY INSPECTOR WARD DETAILS'],['S.No','Zone','SI Details','Ward','Contact Number']],
 'AE/JE'=>[['Zone','Employee Name','Designation','Mobile No','Ward','Department']],
 'BILL COLLECTORS'=>[['BILL COLLECTOR NUMBER'],['S.NO','ZONE','NAME','WARD','PHONE NUMBER']],
 default=>throw new RuntimeException('Unsupported template.')
 };
}
function igc_zone(string $s):int{return preg_match('/^(?:zone\s*[- ]*)?([1-4])(?:\s|$|\()/i',trim($s),$m)?(int)$m[1]:0;}
function igc_wards(string $s):?array{
 $s=trim($s);if(!preg_match('/^\d{1,2}(?:\s*[,\.]\s*\d{1,2})*$/D',$s))return null;
 $a=array_values(array_unique(array_map('intval',preg_split('/\s*[,\.]\s*/',$s))));sort($a);return $a;
}
function igc_phones(string $s):array{
 preg_match_all('/(?<!\d)[6-9]\d{4}\s?\d{5}(?!\d)/',$s,$m);
 return array_values(array_unique(array_map(static fn($x)=>preg_replace('/\s/','',$x),$m[0])));
}
function igc_name_key(string $s):string{
 $s=preg_replace('/^\s*\d+[. ]+/','',$s);
 return strtolower(preg_replace('/[^a-z0-9]/i','',$s));
}
function igc_csv(string $path):array{
 $f=fopen($path,'rb');if(!$f)throw new RuntimeException('Unable to open CSV.');
 $out=[];
 try{
  while(($r=fgetcsv($f,65536,',','"',''))!==false){
   if(!$out)$r[0]=preg_replace('/^\xEF\xBB\xBF/','',(string)$r[0]);
   foreach(array_slice($r,0,6) as $v)if(!preg_match('//u',(string)$v)||str_contains((string)$v,"\0"))throw new RuntimeException('CSV must contain valid UTF-8 text.');
   $out[]=array_slice($r,0,6);if(count($out)>1000)throw new RuntimeException('CSV exceeds 1,000 rows. Export only the responsibility tab.');
  }
 }finally{fclose($f);}
 return $out;
}
/** Read only named responsibility tabs, only A:F, never evaluate formulas. */
function igc_workbook(string $path):array{
 if(!class_exists('ZipArchive')||!class_exists('DOMDocument'))throw new RuntimeException('PHP zip/DOM unavailable. Use three CSV exports.');
 $z=new ZipArchive();if($z->open($path,ZipArchive::RDONLY)!==true)throw new RuntimeException('Invalid Excel workbook.');
 try{
  if($z->numFiles>300)throw new RuntimeException('Too many workbook parts.');
  for($i=0;$i<$z->numFiles;$i++){
   $st=$z->statIndex($i);if(!$st)throw new RuntimeException('Invalid workbook part.');
   if(preg_match('~(?:vbaProject|externalLinks|embeddings|\.bin$)~i',$st['name']))throw new RuntimeException('Macro/external link workbooks are not supported.');
  }
  $read=static function(string $part,int $cap=2000000)use($z):DOMDocument{
   $st=$z->statName($part);if(!$st||(int)$st['size']>$cap)throw new RuntimeException('Missing or oversized workbook part. Use CSV exports.');
   $xml=$z->getFromName($part);if($xml===false||strlen($xml)>$cap)throw new RuntimeException('Unable to read workbook part.');
   return rcd_xml($xml);
  };
  $book=$read('xl/workbook.xml');$x=new DOMXPath($book);
  $rels=$read('xl/_rels/workbook.xml.rels');$rx=new DOMXPath($rels);$targets=[];
  foreach($rx->query('//*[local-name()="Relationship"]') as $rel){
   if(strcasecmp($rel->getAttribute('TargetMode'),'External')===0)throw new RuntimeException('External workbook relationships are unsupported.');
   $target=$rel->getAttribute('Target');
   if(str_ends_with($rel->getAttribute('Type'),'/worksheet')&&preg_match('~^(?:/xl/)?worksheets/sheet[0-9]+\.xml$~D',$target)){
    $id=$rel->getAttribute('Id');if(isset($targets[$id]))throw new RuntimeException('Duplicate worksheet relationship.');
    $targets[$id]=str_starts_with($target,'/')?substr($target,1):'xl/'.$target;
   }
  }
  $shared=[];
  if($z->locateName('xl/sharedStrings.xml')!==false){
   $doc=$read('xl/sharedStrings.xml',6000000);$sx=new DOMXPath($doc);
   foreach($sx->query('//*[local-name()="si"]') as $si){
    $v='';foreach($sx->query('.//*[local-name()="t"]',$si) as $n)$v.=$n->textContent;
    $shared[]=$v;if(count($shared)>100000)throw new RuntimeException('Too many shared strings. Export the three CSV tabs instead.');
   }
   unset($sx,$doc);
  }
  $result=[];
  foreach($x->query('//*[local-name()="sheet"]') as $sheet){
   $tab=igc_tab_key($sheet->getAttribute('name'));if(!in_array($tab,igc_tabs(),true))continue;
   if(isset($result[$tab]))throw new RuntimeException('Duplicate responsibility tab.');
   $rid=$sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships','id');
   if(!isset($targets[$rid]))throw new RuntimeException('Unsupported worksheet location.');
   $doc=$read($targets[$rid]);$dx=new DOMXPath($doc);$matrix=[];$last=0;
   foreach($dx->query('//*[local-name()="sheetData"]/*[local-name()="row"]') as $row){
    $n=(int)$row->getAttribute('r');$cells=array_fill(0,6,'');$seen=[];
    foreach($dx->query('./*[local-name()="c"]',$row) as $c){
     if(!preg_match('/^([A-F])([1-9][0-9]*)$/D',$c->getAttribute('r'),$m))continue;
     if((int)$m[2]!==$n||isset($seen[$m[1]]))throw new RuntimeException('Invalid cell reference.');
     $seen[$m[1]]=true;
     if($dx->query('./*[local-name()="f"]',$c)->length)throw new RuntimeException('Formula in responsibility columns. Export CSV instead.');
     $type=$c->getAttribute('t');$v=$dx->evaluate('string(./*[local-name()="v"])',$c);
     if($type==='s'){
      if(!preg_match('/^[0-9]+$/D',$v)||!isset($shared[(int)$v]))throw new RuntimeException('Invalid shared string.');
      $v=$shared[(int)$v];
     }elseif($type==='inlineStr'){
      $v='';foreach($dx->query('.//*[local-name()="t"]',$c) as $node)$v.=$node->textContent;
     }elseif(!in_array($type,['','n','str'],true))throw new RuntimeException('Unsupported cell value. Use CSV.');
     $cells[ord($m[1])-65]=$v;
    }
    if($n<1||$n<=$last)throw new RuntimeException('Invalid row order.');
    if($n>1000){if(array_filter($cells,static fn($v)=>trim($v)!==''))throw new RuntimeException('Responsibility rows exceed 1,000. Use CSV.');continue;}
    while($last+1<$n){$matrix[]=array_fill(0,6,'');$last++;}
    $matrix[]=$cells;$last=$n;
   }
   $result[$tab]=$matrix;
  }
  if(!$result)throw new RuntimeException('Workbook has no Officer Responsibilities, SI, AE/JE or BILL COLLECTORS tabs.');
  if(isset($result['OFFICER RESPONSIBILITIES'])&&count($result)>1)throw new RuntimeException('Use the common Officer Responsibilities sheet or the original tabs, not both.');
  return $result;
 }finally{$z->close();}
}
/** Match the observed grouped layout. Never infer missing departments as authoritative. */
function igc_parse(array $matrix,string $tab):array{
 if(!in_array($tab,igc_tabs(),true))throw new RuntimeException('Unsupported responsibility tab.');
 if($tab==='OFFICER RESPONSIBILITIES'){
  if(!$matrix||!igc_reference_header_matches(array_slice($matrix[0],0,6)))throw new RuntimeException('Use the downloaded officer responsibility template: Zone, Employee Name, Designation, Mobile No, Ward Nos, Department.');
  $out=[];
  foreach(array_slice($matrix,1) as $i=>$raw){
   $r=array_pad(array_map(static fn($v)=>trim((string)$v),array_slice($raw,0,6)),6,'');
   if(!array_filter($r,static fn($v)=>$v!==''))continue;
   [$zoneText,$name,$role,$phone,$scope,$dept]=$r;$zone=igc_zone($zoneText);$notes=[];
   if(!$zone)$notes[]='Zone missing or unrecognized; enter a zone on every row';
   if($name==='')$notes[]='Employee name missing';
   if($phone==='')$notes[]='Mobile number missing';
   $out[]=['tab'=>$tab,'row'=>$i+2,'name'=>$name,'role'=>$role,'phones'=>igc_phones($phone),'zone'=>$zone,'scope'=>$scope,'department'=>$dept,'notes'=>$notes];
  }
  if(!$out)throw new RuntimeException('The officer responsibility template is blank. Add officer details before comparing.');
  return $out;
 }
 $out=[];$zone=0;$section=$tab;$groupDept='';$recognized=false;
 foreach($matrix as $i=>$raw){
  $r=array_pad(array_map(static fn($v)=>trim((string)$v),array_slice($raw,0,6)),6,'');
  $r[0]=preg_replace('/^\xEF\xBB\xBF/','',$r[0]);$line=$i+1;$notes=[];
  if($tab==='AE/JE'){
   if($line===1){
    if(stripos($r[0],'AE/JE')!==false||(strcasecmp($r[0],'Zone')===0&&strcasecmp($r[1],'Employee Name')===0&&strcasecmp($r[2],'Designation')===0)){$recognized=true;continue;}
   }
   if(stripos($r[1],'SRI - REVENUE')!==false||strtoupper($r[4])==='LOCATION'||strtoupper($r[5])==='LOCATION')break;
   if($r[0]!==''){
    $z=igc_zone($r[0]);if($z){$zone=$z;$groupDept='';}else{$zone=0;$groupDept='';$notes[]='Unrecognized zone heading';}
   }
   [$name,$role,$phone,$scope,$dept]=array_slice($r,1,5);
   if($name===''&&($scope===''||stripos($scope,'zone')===false))continue;
   if($dept!=='')$groupDept=$dept;
   elseif($groupDept!=='')$notes[]='Earlier department heading: '.$groupDept.' — verify; not assumed';
  }else{
   if($tab==='SI'&&preg_match('/^S\.?R\.?I\.?$/i',$r[0])){$section='SRI';$zone=0;continue;}
   if(stripos($r[0],'S.No')!==false||stripos($r[0],'DETAILS')!==false||stripos($r[0],'NUMBER')!==false){
    if(stripos($r[0],'S.No')!==false){
     if($tab==='SI'&&preg_match('/^S(?:R)?I\s+Details$/i',$r[2]))$recognized=true;
     if($tab==='BILL COLLECTORS'&&strcasecmp($r[2],'NAME')===0&&stripos($r[4],'PHONE')!==false)$recognized=true;
    }
    continue;
   }
   if($r[1]!==''){$zone=igc_zone($r[1]);if(!$zone)$notes[]='Unrecognized zone heading';}
   $name=$r[2];$phone=$r[4];$scope=$r[3];$dept='';
   $role=$section==='SRI'?'SRI':($tab==='SI'?'SI':'Bill Collector');
   if($tab==='SI'&&preg_match('/^SO\s*-/i',$scope))$role='SO';
   if($tab==='BILL COLLECTORS'&&preg_match('/\((SRI|ARO)\)/i',$r[1],$m))$role=strtoupper($m[1]);
   if($name===''&&$scope==='')continue;
   if($name===''&&igc_wards($scope)!==null&&$out&&$out[count($out)-1]['role']==='SO'){
    $out[count($out)-1]['scope'].=' / continuation: '.$scope;continue;
   }
   if(!ctype_digit($r[0])&&$name!=='')continue;
  }
  if(!$zone)$notes[]='Zone not identified';
  $out[]=['tab'=>$tab,'row'=>$line,'name'=>$name,'role'=>$role,'phones'=>igc_phones($phone),'zone'=>$zone,'scope'=>$scope,'department'=>$dept,'notes'=>$notes];
 }
 if(!$recognized||!$out)throw new RuntimeException($tab.': no recognizable officer responsibility rows. Check the selected tab.');
 return $out;
}
function igc_department_keys(string $s):array{
 $alias=['engworks'=>'engineeringworks','newinfrastructureworks'=>'newinfrastructureworks','engsewage'=>'engineeringsewage','engtownplan'=>'engineeringtownplan','enggworks'=>'engineeringworks','watersupply'=>'engineeringwatersupply','engwatersupply'=>'engineeringwatersupply','engstreetlight'=>'engineeringstreetlight'];
 $out=[];foreach(preg_split('/[,;|]+/',$s) as $part){$key=igc_name_key($part);if($key!=='')$out[]=$alias[$key]??$key;}
 return array_values(array_unique($out));
}
/** Pure comparison, testable without database. Extra mappings are not deletion instructions. */
function igc_compare_rows(array $rows,array $people,array $masterWards,callable $getMappings):array{
 $phones=[];$names=[];$wardZones=[];$zoneWards=[];$result=[];
 foreach($people as $p){
  foreach(igc_phones((string)$p['mobile_no']) as $ph)$phones[$ph][(int)$p['id']]=$p;
  $k=igc_name_key((string)$p['officer_name']);if($k!=='')$names[$k][(int)$p['id']]=$p;
 }
 foreach($masterWards as $w){
  if(preg_match('/\d+/',$w['ward_no'],$a)&&preg_match('/\d+/',$w['zone_no'],$b)){
   $wn=(int)$a[0];$zn=(int)$b[0];$wardZones[$wn][]=$zn;$zoneWards[$zn][]=$wn;
  }
 }
 foreach($rows as $r){
  $notes=$r['notes'];$matches=[];$person=null;$status='Unmatched';$candidateIds=[];
  foreach($r['phones'] as $ph)foreach($phones[$ph]??[] as $id=>$p)$matches[$id]=$p;
  $active=array_values(array_filter($matches,static fn($p)=>(int)$p['is_active']===1));
  if($r['name']==='')$status='Missing officer';
  elseif(count($r['phones'])>1)$status='Multiple contacts — review';
  elseif(count($active)===1){
   $person=$active[0];$key=igc_name_key($r['name']);$status=$key!==''&&igc_name_key($person['officer_name'])===$key?'Phone and normalized name match':'Unique active phone — review name';
   if(count($matches)>1)$notes[]='Phone also appears on historical profiles';
  }elseif(count($active)>1)$status='Ambiguous active phone';
  elseif($matches)$status='Inactive phone match — review';
  elseif(isset($names[igc_name_key($r['name'])])){$status='Name candidate only — review';$candidateIds=array_keys($names[igc_name_key($r['name'])]);}
  if($matches)$candidateIds=array_keys($matches);
  $target=igc_wards($r['scope']);
  if($target===null&&preg_match('/^zone\s*-?\s*([1-4])\s+full(?:\s+water supply)?$/i',trim($r['scope']),$m)&&$r['zone']===(int)$m[1]){$target=$zoneWards[$r['zone']]??null;if($target){$target=array_values(array_unique($target));sort($target);}}
  $scopeValid=$target!==null;
  if($target===null)$notes[]='Special/unclear ward scope — review';
  else foreach($target as $w)if(count($wardZones[$w]??[])!==1||$wardZones[$w][0]!==$r['zone']){$scopeValid=false;$notes[]='Ward '.$w.' does not uniquely belong to sheet zone';}
  if($r['department']==='')$notes[]='Department not explicitly stated in row; check grouped context';
  if($r['role']==='')$notes[]='Designation missing';
  $current=[];$zones=[];$deps=[];$cats=[];$missing=[];$extra=[];$deptMissing=[];$designationDiff=false;$zoneDiff=false;
  if($person){
   $mapping=$getMappings((int)$person['id']);$deps=$mapping['departments'];$cats=$mapping['categories'];
   foreach($mapping['wards'] as $w){if(preg_match('/\d+/',$w['ward_no'],$m))$current[]=(int)$m[0];if(preg_match('/\d+/',$w['zone_no'],$m))$zones[]=(int)$m[0];}
   $current=array_values(array_unique($current));sort($current);$zones=array_values(array_unique($zones));sort($zones);
   if($target!==null){$missing=array_values(array_diff($target,$current));$extra=array_values(array_diff($current,$target));}
   if($scopeValid&&$r['zone']>0&&!in_array($r['zone'],$zones,true))$zoneDiff=true;
   $designationDiff=$r['role']===''||igc_name_key($r['role'])!==igc_name_key((string)$person['designation']);
   if($designationDiff)$notes[]='Designation wording differs or is missing; do not overwrite specialized titles';
   $deptMissing=array_values(array_diff(igc_department_keys($r['department']),igc_department_keys(implode('|',$deps))));
   if($deptMissing)$notes[]='Explicit department text not matched to current mapping; verify aliases and authority';
  }
  $result[]=['source_file'=>$r['source_file']??'','tab'=>$r['tab'],'row'=>$r['row'],'name'=>$r['name'],'role'=>$r['role'],'zone'=>$r['zone'],'scope'=>$r['scope'],'department'=>$r['department'],'status'=>$status,'candidate_ids'=>$candidateIds,'officer_id'=>$person?(int)$person['id']:null,'current_name'=>$person['officer_name']??'','designation'=>$person['designation']??'','departments'=>$deps,'categories'=>$cats,'current_zones'=>$zones,'current_wards'=>$current,'target'=>$target,'scope_valid'=>$scopeValid,'missing'=>$missing,'extra'=>$extra,'department_difference'=>$deptMissing!==[],'designation_difference'=>$designationDiff,'zone_difference'=>$zoneDiff,'notes'=>$notes];
 }
 // Cross-row flag: the same officer has multiple source responsibilities. Do not infer removals.
 $byOfficer=[];foreach($result as $i=>$r)if($r['officer_id'])$byOfficer[$r['officer_id']][]=$i;
 foreach($byOfficer as $indices)if(count($indices)>1)foreach($indices as $i)$result[$i]['notes'][]='Officer appears in multiple source rows; compare all responsibilities together';
 return $result;
}
function igc_compare(PDO $pdo,array $rows):array{
 if($pdo->inTransaction())throw new RuntimeException('Comparison needs its own read-only transaction.');
 $pdo->exec('START TRANSACTION READ ONLY');
 try{
  $people=$pdo->query('SELECT id,officer_name,designation,mobile_no,is_active FROM officers')->fetchAll(PDO::FETCH_ASSOC);
  $wards=$pdo->query('SELECT w.ward_no,z.zone_no FROM wards w JOIN zones z ON z.id=w.zone_id WHERE w.is_active=1 AND z.is_active=1')->fetchAll(PDO::FETCH_ASSOC);
  $qw=$pdo->prepare('SELECT w.ward_no,z.zone_no FROM officer_ward_map m JOIN wards w ON w.id=m.ward_id JOIN zones z ON z.id=w.zone_id WHERE m.officer_id=?');
  $qd=$pdo->prepare('SELECT d.department_name FROM officer_department_map m JOIN departments d ON d.id=m.department_id WHERE m.officer_id=? ORDER BY d.department_name');
  $qc=$pdo->prepare('SELECT c.category_name FROM officer_category_map m JOIN complaint_categories c ON c.id=m.category_id WHERE m.officer_id=? ORDER BY c.category_name');
  $cache=[];$get=static function(int $id)use(&$cache,$qw,$qd,$qc):array{
   if(!isset($cache[$id])){$qw->execute([$id]);$w=$qw->fetchAll(PDO::FETCH_ASSOC);$qd->execute([$id]);$d=$qd->fetchAll(PDO::FETCH_COLUMN);$qc->execute([$id]);$c=$qc->fetchAll(PDO::FETCH_COLUMN);$cache[$id]=['wards'=>$w,'departments'=>$d,'categories'=>$c];}return $cache[$id];
  };
  return igc_compare_rows($rows,$people,$wards,$get);
 }finally{$pdo->exec('ROLLBACK');}
}
function igc_summary(array $rows):array{
 $s=['rows'=>count($rows),'active_ids'=>0,'ward_diff'=>0,'identity_review'=>0,'invalid_scope'=>0,'department_diff'=>0,'designation_diff'=>0,'zone_diff'=>0];$ids=[];
 foreach($rows as $r){
  if($r['officer_id'])$ids[$r['officer_id']]=true;
  if($r['status']!=='Phone and normalized name match')$s['identity_review']++;
  if(!$r['scope_valid'])$s['invalid_scope']++;
  if($r['scope_valid']&&$r['officer_id']&&($r['missing']||$r['extra']))$s['ward_diff']++;
  foreach(['department','designation','zone'] as $k)if($r[$k.'_difference'])$s[$k.'_diff']++;
 }
 $s['active_ids']=count($ids);return $s;
}
/** Detect by content, never filename. Reject ambiguous/unsupported formats. */
function igc_detect_csv(array $matrix):array{
 if($matrix&&igc_reference_header_matches(array_slice($matrix[0],0,6)))return igc_parse($matrix,'OFFICER RESPONSIBILITIES');
 $matches=[];
 foreach(['SI','AE/JE','BILL COLLECTORS'] as $tab){
  try{$matches[$tab]=igc_parse($matrix,$tab);}catch(RuntimeException $e){}
 }
 if(count($matches)!==1)throw new RuntimeException(count($matches)>1?'Ambiguous CSV layout. Use the common responsibility template.':'Unsupported or empty CSV. Use the common responsibility template or an existing ICCC SI, AE/JE or Bill Collectors export.');
 return reset($matches);
}
/** Normalize PHP multi-upload structure. Server limit applies even without JavaScript. */
function igc_upload_entries(array $f):array{
 foreach(['name','tmp_name','size','error'] as $key)if(!isset($f[$key])||!is_array($f[$key])||!array_is_list($f[$key]))throw new RuntimeException('Invalid batch upload.');
 $n=count($f['name']);
 if($n<1||$n>5)throw new RuntimeException('Select between one and five files.');
 foreach(['tmp_name','size','error'] as $key)if(count($f[$key])!==$n)throw new RuntimeException('Invalid batch upload.');
 $out=[];$bytes=0;
 for($i=0;$i<$n;$i++){
  if(!is_int($f['error'][$i])||!is_int($f['size'][$i])||!is_string($f['name'][$i])||!is_string($f['tmp_name'][$i]))throw new RuntimeException('Invalid file metadata.');
  if($f['error'][$i]===UPLOAD_ERR_NO_FILE)continue;
  $name=basename(str_replace('\\','/',$f['name'][$i]));
  if($name===''||strlen($name)>255||!preg_match('//u',$name)||preg_match('/[\x00-\x1F\x7F]/',$name))throw new RuntimeException('Invalid filename.');
  $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));$size=$f['size'][$i];
  if($f['error'][$i]!==UPLOAD_ERR_OK)throw new RuntimeException($name.': upload failed; check PHP upload limits.');
  if(!in_array($ext,['csv','xlsx'],true))throw new RuntimeException($name.': only CSV and XLSX are supported.');
  if($size<1||$size>($ext==='csv'?1000000:8000000))throw new RuntimeException($name.': exceeds per-file size limit (CSV 1 MB, XLSX 8 MB).');
  $bytes+=$size;if($bytes>16000000)throw new RuntimeException('Combined file size exceeds 16 MB.');
  $out[]=['name'=>$name,'path'=>$f['tmp_name'][$i],'ext'=>$ext,'size'=>$size];
 }
 if(!$out)throw new RuntimeException('Select at least one CSV or Excel file.');
 return $out;
}
/** Parse a complete batch before querying DB; no partial comparison on rejected files. */
function igc_batch_rows(array $files):array{
 if(!$files||count($files)>5)throw new RuntimeException('Select between one and five files.');
 $rows=[];$hashes=[];
 foreach($files as $f){
  try{
   $hash=hash_file('sha256',$f['path']);if($hash===false)throw new RuntimeException('Cannot read file.');
   if(isset($hashes[$hash]))throw new RuntimeException('Duplicate file content already selected: '.$hashes[$hash].'.');
   $hashes[$hash]=$f['name'];
   if($f['ext']==='csv')$parsed=igc_detect_csv(igc_csv($f['path']));
   elseif($f['ext']==='xlsx'){
    $parsed=[];foreach(igc_workbook($f['path']) as $tab=>$matrix){
     // A recognized blank header-only template sheet is optional when other tabs contain data.
     $data=igc_template($tab);
     $clean=static fn(array $r)=>array_values(array_filter(array_map(static fn($x)=>trim((string)$x),$r),static fn($x)=>$x!==''));
     $nonblank=array_values(array_filter(array_map($clean,$matrix)));
     if($nonblank===array_map($clean,$data))continue;
     $parsed=array_merge($parsed,igc_parse($matrix,$tab));
    }
    if(!$parsed)throw new RuntimeException('Workbook contains no officer responsibility records.');
   }else throw new RuntimeException('Unsupported file type.');
   foreach($parsed as $row){$row['source_file']=$f['name'];$rows[]=$row;if(count($rows)>5000)throw new RuntimeException('Maximum 5,000 source rows per batch.');}
  }catch(RuntimeException $e){throw new RuntimeException($f['name'].': '.$e->getMessage(),0,$e);}
 }
 return $rows;
}
function igc_from_uploads():array{
 $files=igc_upload_entries($_FILES['igc_files']??[]);
 foreach($files as $f)if(!is_uploaded_file($f['path'])||filesize($f['path'])!==$f['size'])throw new RuntimeException($f['name'].': invalid uploaded file.');
 return igc_batch_rows($files);
}
