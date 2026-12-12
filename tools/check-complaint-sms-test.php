<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/complaint-sms.php';
try{
    if(!scsms_local_target())throw new RuntimeException('LOCAL test target guard failed.');
    if(PHP_VERSION_ID<80000)throw new RuntimeException('PHP 8 or later required.');
    $pdo=db();
    if((string)$pdo->query('SELECT DATABASE()')->fetchColumn()!=='smartcitytiruppur'||strtoupper((string)$pdo->query('SELECT @@hostname')->fetchColumn())==='ICCCSERVER1')throw new RuntimeException('Wrong database target.');
    echo "LOCAL database guard: OK\n";
    $cfg=scsms_config();
    echo "SMS mode: ".$cfg['mode']."\n";
    echo "PHP cURL: ".(function_exists('curl_init')?'OK':'MISSING')."\n";
    $rows=$pdo->query('SELECT status,COUNT(*) AS total FROM complaint_sms_test_queue GROUP BY status ORDER BY status')->fetchAll(PDO::FETCH_ASSOC);
    echo "Queue table: OK\n";
    foreach($rows as $row)echo $row['status'].': '.$row['total']."\n";
    $category=scsms_tamil_category('New Road',scsms_dictionary());
    if($category!=='புதிய சாலை')throw new RuntimeException('New Road Tamil translation check failed.');
    $ready=true;
    echo "Provider endpoint: ".scsms_api_endpoint()."\n";
    foreach(['public','allocation','escalation'] as $kind){
        $message=scsms_message($kind,'41743',$category);
        if($message===null)throw new RuntimeException('Message generation failed.');
        $issues=scsms_configuration_issues($cfg,$kind);
        echo $kind." configuration: ".($issues?implode(', ',$issues):'LOCALLY COMPLETE (provider approval unverified)')."\n";
        if($issues)$ready=false;
        if($cfg['mode']==='test'&&!$issues){
            scsms_api_parameters($cfg,['destination'=>scsms_test_number(),'event_type'=>$kind,'message'=>$message]);
        }
        echo $kind.": ".$message."\n";
    }
    if($cfg['mode']==='off')throw new RuntimeException('Create the external test.json in simulate mode first.');
    if(!$ready)echo "Real sending blocked for any event with incomplete configuration.\n";
    if($cfg['mode']==='test'&&(!$ready||!function_exists('curl_init')))throw new RuntimeException('Complete test configuration and enable cURL before sending.');
    echo "Preflight passed locally; provider approval and handset delivery are not verified. No SMS sent.\n";
}catch(Throwable $e){
    fwrite(STDERR,"Preflight failed. Check local target, database migration, PHP cURL, and private test configuration. No SMS sent.\n");
    exit(1);
}
