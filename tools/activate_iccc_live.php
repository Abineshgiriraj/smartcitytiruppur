<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only.');}
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/officer-authority.php';
require_once __DIR__.'/../includes/iccc-configuration-activation.php';
try{
 $o=getopt('', ['file:','apply','sha256:','order:','maintenance-confirmed','backup-confirmed','integration-confirmed']);
 if(!is_string($o['file']??null))throw new RuntimeException('Usage: php tools/activate_iccc_live.php --file=FULL_PATH [--apply --sha256=HASH --order=OFFICIAL_REFERENCE --maintenance-confirmed --backup-confirmed --integration-confirmed]');
 $file=realpath($o['file']);$root=realpath(__DIR__.'/..');
 if(!$file||!is_file($file)||!$root||str_starts_with(strtolower(str_replace('\\','/',$file)),rtrim(strtolower(str_replace('\\','/',$root)),'/').'/')||filesize($file)>12000000)throw new RuntimeException('Use a reviewed JSON file stored outside the web root (maximum 12 MB).');
 $raw=file_get_contents($file);if($raw===false)throw new RuntimeException('Could not read reviewed file.');
 $hash=hash('sha256',$raw);$decoded=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
 if(!is_array($decoded))throw new RuntimeException('Invalid reviewed file.');
 $package=igc_read_preview_package($decoded);
 $pdo=db();if(!igc_live_target($pdo))throw new RuntimeException('Wrong live server, project path or database.');
 $pdo->exec('START TRANSACTION READ ONLY');
 try{
  $actor=handover_query($pdo,"SELECT id FROM users WHERE id=? AND role='Super Admin' AND is_active=1",[$package['actor']]);
  if(count($actor)!==1)throw new RuntimeException('Preview actor is not an active Super Admin.');
  $plan=igc_activation_plan($pdo,$package['slots']);
  $ready=igc_apply_ready($pdo);
 }finally{$pdo->exec('ROLLBACK');}
 echo "Target: ICCCSERVER1 / smartcitytiruppur\nPreview actor: #".$package['actor']."\nReviewed file SHA256: ".$hash."\n";
 printf("Exact rules: %d; pending transfers: %d; higher-stage unchanged: %d; blocks: %d\n",count($plan['rules']),count($plan['items']),count($plan['higher']),count($plan['blocked']));
 echo "Schema readiness: ".($ready?'PASS':'MISSING REQUIREMENTS')."\n";
 if($plan['blocked']||!$plan['rules']||!hash_equals($package['fingerprint'],igc_activation_fingerprint($plan)))throw new RuntimeException('Live plan changed or is blocked. Re-upload, validate and review again. No writes.');
 echo "PLAN MATCH: exact fingerprint verified.\n";
 if(!isset($o['apply'])){echo "READ-ONLY PREVIEW COMPLETE. No changes applied.\n";exit(0);}
 if(!isset($o['maintenance-confirmed'],$o['backup-confirmed'],$o['integration-confirmed'])||!is_string($o['sha256']??null)||!hash_equals($hash,strtolower($o['sha256']))||!is_string($o['order']??null)||mb_strlen(trim($o['order']))<8||mb_strlen(trim($o['order']))>255||!$ready)throw new RuntimeException('Apply requires a verified backup, integration test, actual writer isolation, schema readiness, file hash and official order reference.');
 igc_live_cli_guard($pdo);
 echo "Applying the reviewed transaction. All application and external database writers must remain paused.\n";
 $batch=igc_activation_apply($pdo,$package['slots'],$package['fingerprint'],trim($o['order']),$package['actor'],true);
 echo "COMMITTED ACTIVATION #".$batch."\n";
}catch(Throwable $e){fwrite(STDERR,"STOP: ".$e->getMessage()."\n");exit(1);}
