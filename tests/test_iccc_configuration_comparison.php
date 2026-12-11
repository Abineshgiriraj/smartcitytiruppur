<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/iccc-configuration-comparison.php';
function igc_test(bool $ok,string $msg):void{if(!$ok)throw new RuntimeException($msg);}
igc_test(igc_tab_key('AE_JE')==='AE/JE'&&igc_tab_key('AE-JE')==='AE/JE','Excel-safe tab names');
$si=igc_parse([['SANITARY INSPECTOR WARD DETAILS'],['S.No','Zone','SI Details','Ward','Contact Number'],['1','1','A Person','1,9','9999912345'],['2','','B Person','SO - Zone 1','8888812345'],['','','','21,22'],['S.R.I'],['S.No','Zone','SRI Details','Ward','Contact Number'],['1','4','C Person','36.37','7777712345']],'SI');
igc_test(count($si)===3&&$si[1]['role']==='SO'&&str_contains($si[1]['scope'],'continuation')&&$si[2]['role']==='SRI','SI sections and continuation');
$ae=igc_parse([['AE/JE DETAILS'],['ZONE 1','A Person','AE/JE','9999912345','1,9','ENG-WORKS'],['','B Person','AE/JE','8888812345','old 23',''],['ZONE 2','C Person','AE/JE','7777712345','ZONE -2 FULL','WATER SUPPLY'],['','','','','ZONE -2 FULL','ENG-SEWAGE'],['','','','','LOCATION'],['','Do not import','AE/JE','6666612345','1','']],'AE/JE');
igc_test(count($ae)===4&&$ae[1]['department']===''&&str_contains(implode(' ',$ae[1]['notes']),'Earlier department')&&$ae[3]['name']==='','AE grouped notes and missing officer');
$bc=igc_parse([['BILL COLLECTOR NUMBER'],['S.NO','ZONE','NAME','WARD','PHONE NUMBER'],['1','ZONE 4 (SRI)','C Person','36.37','7777712345']],'BILL COLLECTORS');
igc_test($bc[0]['role']==='SRI'&&igc_wards($bc[0]['scope'])===[36,37],'Collector role and dot-separated wards');
$people=[['id'=>1,'officer_name'=>'A Person','designation'=>'AE/JE','mobile_no'=>'9999912345','is_active'=>1],['id'=>2,'officer_name'=>'B Person','designation'=>'AE/JE','mobile_no'=>'8888812345','is_active'=>0]];
$master=[['ward_no'=>'WARD-(01)','zone_no'=>'ZONE - 01'],['ward_no'=>'WARD-(09)','zone_no'=>'ZONE - 01'],['ward_no'=>'WARD-(36)','zone_no'=>'ZONE - 04']];
$get=static fn(int $id)=>['wards'=>[['ward_no'=>'WARD-(01)','zone_no'=>'ZONE - 01']],'departments'=>['Engineering - Works'],'categories'=>['Example']];
$rows=igc_compare_rows($ae,$people,$master,$get);
igc_test($rows[0]['missing']===[9]&&$rows[0]['scope_valid']&&!$rows[0]['department_difference'],'Ward and department alias comparison');
igc_test($rows[1]['status']==='Inactive phone match — review'&&$rows[1]['officer_id']===null&&!$rows[1]['scope_valid'],'Inactive identity and special scope');
igc_test($rows[3]['status']==='Missing officer','Missing name never matched');
$bad=$ae[0];$bad['zone']=4;$bad['phones']=['9999912345','8888812345'];$r=igc_compare_rows([$bad],$people,$master,$get)[0];igc_test(!$r['scope_valid']&&$r['officer_id']===null,'Invalid zone and multiple phone guard');
$s=igc_summary($rows);igc_test($s['rows']===4&&$s['active_ids']===1&&$s['ward_diff']===1,'Summary');
try{igc_parse([['wrong'],['1','2','3']],'SI');throw new LogicException('Bad format accepted');}catch(RuntimeException $e){}
try{igc_parse([['S.NO','ZONE','NAME','WARD','PHONE NUMBER'],['1','1','A Person','1','9999912345']],'SI');throw new LogicException('Wrong tab accepted');}catch(RuntimeException $e){}
$common=[igc_reference_headers(),['1','A Person','AE/JE','9999912345','1,9','Engineering - Works']];
$rr=igc_parse($common,'OFFICER RESPONSIBILITIES');
igc_test(count($rr)===1&&$rr[0]['zone']===1&&$rr[0]['name']==='A Person','New common template parser');
$f=tempnam(sys_get_temp_dir(),'igc');
try{$fp=fopen($f,'wb');foreach($common as $line)fputcsv($fp,$line,',','"','');fclose($fp);igc_test(igc_parse(igc_csv($f),'OFFICER RESPONSIBILITIES')===$rr,'Common CSV roundtrip');}finally{unlink($f);}
igc_test(igc_detect_csv($common)===$rr,'Common CSV auto detection');
$matrices=[
 [['SANITARY INSPECTOR WARD DETAILS'],['S.No','Zone','SI Details','Ward','Contact Number'],['1','1','A Person','1,9','9999912345']],
 [['AE/JE DETAILS'],['ZONE 1','A Person','AE/JE','9999912345','1,9','ENG-WORKS']],
 [['BILL COLLECTOR NUMBER'],['S.NO','ZONE','NAME','WARD','PHONE NUMBER'],['1','ZONE 4 (SRI)','C Person','36.37','7777712345']],
 $common
];
$files=[];
try{
 foreach($matrices as $i=>$matrix){
  $f=tempnam(sys_get_temp_dir(),'igc-batch');$files[]=['path'=>$f,'name'=>'arbitrary-'.($i+1).'.csv','ext'=>'csv'];
  $fp=fopen($f,'wb');foreach($matrix as $line)fputcsv($fp,$line,',','"','');fclose($fp);
 }
 $batch=igc_batch_rows($files);
 igc_test(count($batch)===4&&array_column($batch,'tab')===['SI','AE/JE','BILL COLLECTORS','OFFICER RESPONSIBILITIES'],'Mixed CSV batch detected by contents');
 igc_test($batch[0]['source_file']==='arbitrary-1.csv','Source provenance');
 $bad=false;try{igc_batch_rows(array_merge($files,[$files[0]]));}catch(RuntimeException $e){$bad=str_contains($e->getMessage(),'Duplicate file content');}igc_test($bad,'Duplicate batch rejected');
 $bad=false;try{igc_detect_csv([['unrelated','complaint','report'],['1','2','3']]);}catch(RuntimeException $e){$bad=true;}igc_test($bad,'Unsupported CSV rejected');
}finally{foreach($files as $file)unlink($file['path']);}
$meta=['name'=>array_fill(0,5,'a.csv'),'tmp_name'=>array_fill(0,5,'fixture'),'size'=>array_fill(0,5,10),'error'=>array_fill(0,5,UPLOAD_ERR_OK)];
igc_test(count(igc_upload_entries($meta))===5,'Five files accepted');
foreach($meta as &$column)$column[]=$column[0];unset($column);
$bad=false;try{igc_upload_entries($meta);}catch(RuntimeException $e){$bad=true;}igc_test($bad,'Six files rejected');
function e($s):string{return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
function csrf_field():string{return '<input type="hidden" name="csrf" value="fixture">';}
$canEdit=true;$comparison=null;$comparisonSummary=[];ob_start();include __DIR__.'/../includes/iccc-configuration-comparison-view.php';$html=ob_get_clean();
igc_test(str_contains($html,'Analyse &amp; Compare Configuration')&&str_contains($html,'name="igc_files[]"')&&str_contains($html,'multiple required')&&!str_contains($html,'name="igc_si"'),'Initial page shows a single multi-file input');
igc_test(str_contains($html,'new DataTransfer()')&&str_contains($html,'queue.slice()')&&str_contains($html,'igc-clear-files')&&str_contains($html,'queue.splice(i,1)'),'Cumulative picker and removal controls rendered');
$canEdit=false;ob_start();include __DIR__.'/../includes/iccc-configuration-comparison-view.php';igc_test(ob_get_clean()==='','Unauthorized view hidden');
if(class_exists('ZipArchive')&&class_exists('DOMDocument')){
 $reference=igc_reference_xlsx();try{$wb=igc_workbook($reference);igc_test($wb['OFFICER RESPONSIBILITIES']===[igc_reference_headers()],'Default Excel headers identical to CSV');}finally{unlink($reference);}

 $path=rcd_template_xlsx();
 try{
  $zip=new ZipArchive();igc_test($zip->open($path)===true,'Open synthetic workbook');
  $book=$zip->getFromName('xl/workbook.xml');
  igc_test($zip->addFromString('xl/workbook.xml',str_replace('Routing Changes','SI',$book)),'Name responsibility worksheet');
  $matrix=[['SANITARY INSPECTOR WARD DETAILS'],['S.No','Zone','SI Details','Ward','Contact Number'],['1','1','A Person','1,9','9999912345']];
  $xml='<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
  foreach($matrix as $i=>$row){$n=$i+1;$xml.='<row r="'.$n.'">';foreach($row as $j=>$v)$xml.='<c r="'.chr(65+$j).$n.'" t="inlineStr"><is><t>'.htmlspecialchars($v,ENT_XML1,'UTF-8').'</t></is></c>';$xml.='</row>';}
  $xml.='</sheetData></worksheet>';
  igc_test($zip->addFromString('xl/worksheets/sheet1.xml',$xml)&&$zip->close(),'Save fixture workbook');
  $wb=igc_workbook($path);igc_test(isset($wb['SI'])&&count(igc_parse($wb['SI'],'SI'))===1,'XLSX worksheet read');
 }finally{unlink($path);}
 echo "PASS: ICCC XLSX fixture.\n";
}else echo "SKIP: PHP zip/DOM unavailable; CSV supported.\n";
echo "PASS: ICCC parsing, matching, ward/zone, department aliases, incomplete rows and comparison summary.\n";
