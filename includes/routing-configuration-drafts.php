<?php
declare(strict_types=1);
/** Draft import only. This module never publishes, changes mappings or writes complaints. */
function rcd_fields(): array {
 return ['department_id','category_id','zone_id','ward_id','stage_no','new_officer_id'];
}
function rcd_normalize(array $matrix): array {
 if(!$matrix || array_map(static fn($x)=>trim((string)$x),$matrix[0])!==rcd_fields())
  throw new RuntimeException('Use the exact six template headers in the supplied order.');
 $out=[];$seen=[];
 foreach(array_slice($matrix,1) as $i=>$cells){
  if(!array_filter($cells,static fn($v)=>trim((string)$v)!==''))continue;
  if(count($cells)!==6)throw new RuntimeException('Row '.($i+2).': expected six fields.');
  $row=[];
  foreach(rcd_fields() as $j=>$key){
   $v=trim((string)$cells[$j]);
   if(!preg_match('/^[1-9][0-9]{0,9}$/D',$v) || (float)$v>4294967295)
    throw new RuntimeException('Row '.($i+2).': invalid positive integer '.$key.'.');
   $row[$key]=(int)$v;
  }
  if($row['stage_no']>6)throw new RuntimeException('Row '.($i+2).': stage must be 1–6.');
  $slot=implode(':',array_slice(array_values($row),0,5));
  if(isset($seen[$slot]))throw new RuntimeException('Row '.($i+2).': duplicate routing slot.');
  $seen[$slot]=true;$row['row_no']=$i+2;$out[]=$row;
  if(count($out)>1000)throw new RuntimeException('Maximum 1,000 proposed rules per draft.');
 }
 if(!$out)throw new RuntimeException('No configuration changes supplied.');
 return $out;
}
function rcd_csv_matrix(string $path):array {
 $f=fopen($path,'rb');if(!$f)throw new RuntimeException('Cannot open CSV.');
 $rows=[];
 try{
  while(($row=fgetcsv($f,65536,',','"',''))!==false){
   if(!$rows)$row[0]=preg_replace('/^\xEF\xBB\xBF/','',(string)$row[0]);
   $rows[]=$row;if(count($rows)>1001)throw new RuntimeException('Maximum 1,000 data rows.');
  }
 }finally{fclose($f);}
 return $rows;
}
function rcd_xml(string $xml):DOMDocument {
 if(str_contains($xml,"\0") || !preg_match('//u',$xml) || stripos($xml,'<!DOCTYPE')!==false || stripos($xml,'<!ENTITY')!==false)throw new RuntimeException('Unsafe workbook XML.');
 $doc=new DOMDocument();$doc->resolveExternals=false;$doc->substituteEntities=false;
 if(!@$doc->loadXML($xml,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))throw new RuntimeException('Invalid workbook XML.');
 return $doc;
}
/** Restricted single-sheet XLSX template. No formulas, macros or external links are processed. */
function rcd_xlsx_matrix(string $path):array {
 if(!class_exists('ZipArchive')||!class_exists('DOMDocument'))throw new RuntimeException('Enable PHP zip and DOM or upload CSV.');
 $z=new ZipArchive();if($z->open($path,ZipArchive::RDONLY)!==true)throw new RuntimeException('Invalid XLSX.');
 try{
  if($z->numFiles>100)throw new RuntimeException('Workbook has too many parts.');
  $total=0;$sheets=0;
  for($i=0;$i<$z->numFiles;$i++){
   $s=$z->statIndex($i);$n=(string)$s['name'];$total+=(int)$s['size'];
   if($total>12000000 || (int)$s['size']>5000000)throw new RuntimeException('Workbook exceeds expanded size limit.');
   if(preg_match('~(?:vbaProject|externalLinks|embeddings|\.bin$)~i',$n))throw new RuntimeException('Macro or external-link workbooks are unsupported.');
   if(preg_match('~^xl/worksheets/[^/]+\.xml$~',$n))$sheets++;
  }
  if($sheets!==1)throw new RuntimeException('Use the single-sheet template.');
  $read=static function(string $name)use($z):string{$s=$z->getFromName($name);if($s===false)throw new RuntimeException('Missing workbook part: '.$name);return $s;};
  $book=rcd_xml($read('xl/workbook.xml'));$xp=new DOMXPath($book);
  $rels=rcd_xml($read('xl/_rels/workbook.xml.rels'));$rx=new DOMXPath($rels);
  $sheetRel=$xp->query('//*[local-name()="sheet"]')->item(0);
  if(!$sheetRel)throw new RuntimeException('Missing worksheet.');
  $rid=$sheetRel->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships','id');
  $matched=0;foreach($rx->query('//*[local-name()="Relationship"]') as $rel){
   if(strcasecmp($rel->getAttribute('TargetMode'),'External')===0)throw new RuntimeException('External workbook relationships are unsupported.');
   if($rid!=='' && $rel->getAttribute('Id')===$rid && str_ends_with($rel->getAttribute('Type'),'/worksheet') && in_array($rel->getAttribute('Target'),['worksheets/sheet1.xml','/xl/worksheets/sheet1.xml'],true))$matched++;
  }
  if($matched!==1)throw new RuntimeException('Workbook does not use the supported worksheet.');
  if($xp->query('//*[local-name()="sheet"]')->length!==1)throw new RuntimeException('Only one worksheet is supported.');
  $shared=[];
  if($z->locateName('xl/sharedStrings.xml')!==false){
   $doc=rcd_xml($read('xl/sharedStrings.xml'));$x=new DOMXPath($doc);
   foreach($x->query('//*[local-name()="si"]') as $si){
    $v='';foreach($x->query('.//*[local-name()="t"]',$si) as $node)$v.=$node->textContent;
    $shared[]=$v;if(count($shared)>20000)throw new RuntimeException('Too many shared strings.');
   }
  }
  $doc=rcd_xml($read('xl/worksheets/sheet1.xml'));$x=new DOMXPath($doc);$matrix=[];$last=0;
  foreach($x->query('//*[local-name()="sheetData"]/*[local-name()="row"]') as $row){
   $rn=(int)$row->getAttribute('r');if($rn<1||$rn>1001||$rn<=$last)throw new RuntimeException('Invalid worksheet row number.');
   while($last+1<$rn){$matrix[]=array_fill(0,6,'');$last++;}
   $cells=array_fill(0,6,'');$seen=[];
   foreach($x->query('./*[local-name()="c"]',$row) as $c){
    if($x->query('./*[local-name()="f"]',$c)->length)throw new RuntimeException('Formulas are not accepted.');
    if(!preg_match('/^([A-F])([1-9][0-9]*)$/D',$c->getAttribute('r'),$m)){
     if(trim($c->textContent)==='')continue;
     throw new RuntimeException('Unexpected workbook column.');
    }
    if((int)$m[2]!==$rn||isset($seen[$m[1]]))throw new RuntimeException('Invalid cell reference.');
    $seen[$m[1]]=true;$type=$c->getAttribute('t');$v=$x->evaluate('string(./*[local-name()="v"])',$c);
    if($type==='s'){
     if(!preg_match('/^[0-9]+$/D',$v)||!isset($shared[(int)$v]))throw new RuntimeException('Invalid shared string.');
     $v=$shared[(int)$v];
    }elseif($type==='inlineStr'){
     $v='';foreach($x->query('.//*[local-name()="t"]',$c) as $node)$v.=$node->textContent;
    }elseif(!in_array($type,['','n','str'],true))throw new RuntimeException('Unsupported cell type.');
    $cells[ord($m[1])-65]=$v;
   }
   $matrix[]=$cells;$last=$rn;
  }
  return $matrix;
 }finally{$z->close();}
}
function rcd_template_xlsx(?array $headers=null,string $sheetName='Routing Changes'):string {
 $headers=$headers??rcd_fields();
 if(count($headers)!==6)throw new InvalidArgumentException('Expected six template columns.');
 if(!class_exists('ZipArchive'))throw new RuntimeException('PHP zip extension is unavailable. Use CSV.');
 $path=tempnam(sys_get_temp_dir(),'rcd');if($path===false)throw new RuntimeException('Cannot create workbook.');
 $z=new ZipArchive();if($z->open($path,ZipArchive::OVERWRITE)!==true){unlink($path);throw new RuntimeException('Cannot create workbook.');}
 $ns='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
 $rel='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
 $cells='';foreach($headers as $i=>$field)$cells.='<c r="'.chr(65+$i).'1" t="inlineStr"><is><t>'.htmlspecialchars((string)$field,ENT_XML1|ENT_QUOTES,'UTF-8').'</t></is></c>';
 $parts=[
 '[Content_Types].xml'=>'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
 '_rels/.rels'=>'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="'.$rel.'/officeDocument" Target="xl/workbook.xml"/></Relationships>',
 'xl/workbook.xml'=>'<workbook xmlns="'.$ns.'" xmlns:r="'.$rel.'"><sheets><sheet name="'.htmlspecialchars($sheetName,ENT_XML1|ENT_QUOTES,'UTF-8').'" sheetId="1" r:id="rId1"/></sheets></workbook>',
 'xl/_rels/workbook.xml.rels'=>'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="'.$rel.'/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
 'xl/worksheets/sheet1.xml'=>'<worksheet xmlns="'.$ns.'"><cols><col min="1" max="6" width="22" customWidth="1"/></cols><sheetData><row r="1">'.$cells.'</row></sheetData></worksheet>'
 ];
 foreach($parts as $name=>$xml)if(!$z->addFromString($name,$xml)){$z->close();unlink($path);throw new RuntimeException('Workbook creation failed.');}
 if(!$z->close()){unlink($path);throw new RuntimeException('Workbook creation failed.');}
 return $path;
}
function rcd_metadata(string $date,string $reference):void {
 $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
 if(!$dt||$dt->format('Y-m-d')!==$date||$date<date('Y-m-d'))throw new RuntimeException('Choose today or a future effective date.');
 if(mb_strlen(trim($reference))<8||mb_strlen($reference)>255||str_starts_with(strtoupper(trim($reference)),'SIMULATION-LOCAL-TEST-'))throw new RuntimeException('Supply a real official order reference (8–255 characters).');
}
function rcd_validate(PDO $pdo,array $rows):array {
 $scope=$pdo->prepare('SELECT cc.id FROM complaint_categories cc JOIN departments d ON d.id=cc.department_id AND d.is_active=1 JOIN wards w ON w.id=? AND w.zone_id=? AND w.is_active=1 JOIN zones z ON z.id=w.zone_id AND z.is_active=1 WHERE cc.id=? AND cc.department_id=? AND cc.is_active=1');
 $off=$pdo->prepare('SELECT id,officer_name,designation FROM officers WHERE id=? AND is_active=1');
 $old=$pdo->prepare('SELECT id,officer_id FROM department_allocations WHERE department_id=? AND category_id=? AND zone_id=? AND ward_id=? AND stage_no=? AND is_active=1');
 $policies=[];$validated=[];
 foreach($rows as $r){
  $n=$r['row_no'];$cat=$r['category_id'];$stage=$r['stage_no'];$oid=$r['new_officer_id'];
  $scope->execute([$r['ward_id'],$r['zone_id'],$cat,$r['department_id']]);
  if(!$scope->fetchColumn())throw new RuntimeException("Row $n: invalid active department/category or zone/ward pair.");
  if(!array_key_exists($cat,$policies))$policies[$cat]=pdf_policy_routing_ready($pdo,$cat);
  $policy=$policies[$cat];$step=$policy?pdf_policy_stage($policy,$stage):null;
  if(!$step)throw new RuntimeException("Row $n: no valid imported PDF policy stage.");
  $off->execute([$oid]);$person=$off->fetch(PDO::FETCH_ASSOC);
  if(!$person||officer_stage_is_test_or_operator($oid,$person['officer_name'])||!pdf_policy_role_matches($step['role_label'],$person['designation']))throw new RuntimeException("Row $n: officer is inactive, excluded or does not match the required designation.");
  $old->execute([$r['department_id'],$cat,$r['zone_id'],$r['ward_id'],$stage]);$prior=$old->fetch(PDO::FETCH_ASSOC);
  $r['previous_rule_id']=$prior?(int)$prior['id']:null;$r['previous_officer_id']=$prior?(int)$prior['officer_id']:null;
  $r['period_days']=(int)$step['period_days'];
  $r['eligibility_now']=officer_stage_authorized($pdo,$cat,$stage,$oid,$r['department_id'],$r['ward_id'])?1:0;
  $validated[]=$r;
 }
 return $validated;
}
function rcd_save(PDO $pdo,array $rows,string $source,string $reference,string $date,string $hash,int $actor):int {
 if(!in_array($source,['manual','csv','xlsx'],true)||!preg_match('/^[a-f0-9]{64}$/D',$hash)||$actor<1)throw new InvalidArgumentException('Invalid draft metadata.');
 rcd_metadata($date,$reference);
 $pdo->beginTransaction();
 try{
  $rows=rcd_validate($pdo,$rows);
  $q=$pdo->prepare('INSERT INTO routing_configuration_drafts(source_type,order_reference,effective_date,source_sha256,created_by) VALUES(?,?,?,?,?)');
  $q->execute([$source,$reference,$date,$hash,$actor]);$id=(int)$pdo->lastInsertId();
  $q=$pdo->prepare('INSERT INTO routing_configuration_draft_rows(draft_id,row_no,department_id,category_id,zone_id,ward_id,stage_no,new_officer_id,previous_officer_id,previous_rule_id,period_days,eligibility_now) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
  foreach($rows as $r)$q->execute([$id,$r['row_no'],$r['department_id'],$r['category_id'],$r['zone_id'],$r['ward_id'],$r['stage_no'],$r['new_officer_id'],$r['previous_officer_id'],$r['previous_rule_id'],$r['period_days'],$r['eligibility_now']]);
  $pdo->commit();return $id;
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
