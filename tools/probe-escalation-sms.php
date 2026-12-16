<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit(2);}
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/complaint-sms.php';
try {
    if(!scsms_live_test_target()||!scsms_database_target(db()))throw new RuntimeException('Wrong LIVE test target.');
    $cfg=scsms_config();
    if(($cfg['mode']??'')!=='test'||($cfg['allow_live_test']??false)!==true||($cfg['sender_id']??'')!=='PGTSCL'||
        ($cfg['entity_id']??'')!==scsms_known_entity_id()||!is_string($cfg['api_key']??null)||trim($cfg['api_key'])==='')
        throw new RuntimeException('Invalid LIVE test configuration.');
    $mode=$argv[1]??'--preview';
    if(!in_array($mode,['--preview','--send-once'],true)||count($argv)>2)throw new RuntimeException('Invalid arguments.');
    $id='1007318363221524065';
    $approved='A new complaint with refno {#var#} has been assigned to you regarding {#var#}. Contact number {#var#} - Tiruppur City Municipal Corporation TCMC';
    if(($cfg['template_ids']['allocation']??null)!==$id||($cfg['approved_texts']['allocation']??null)!==$approved)
        throw new RuntimeException('Existing allocation template configuration does not match.');
    // Fixed temporary officer recipient; never use a citizen or actual assigned officer.
    $mobile='9003617625';
    $category='Garbage - Escalated to you';
    $msg=vsprintf(str_replace('{#var#}','%s',$approved),['TEST-ESC-003',$category,'9123567846']);
    echo "Category variable length: ".strlen($category)." characters\n";
    echo "Destination: {$mobile}\nMessage: {$msg}\nTemplate: {$id} (existing approved allocation template)\n";
    if($mode==='--preview'){echo "READ ONLY. No SMS sent.\n";exit(0);}
    if(!function_exists('curl_init'))throw new RuntimeException('PHP cURL missing.');
    $params=['APIKey'=>trim($cfg['api_key']),'senderid'=>$cfg['sender_id'],'channel'=>'Trans','DCS'=>0,'flashsms'=>0,'number'=>'91'.$mobile,'text'=>$msg,'PEId'=>$cfg['entity_id']];
    $params['DLTTemplateId']=$id;
    $ch=curl_init(scsms_api_endpoint().'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986));
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    $raw=curl_exec($ch);$http=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    $res=is_string($raw)?json_decode($raw,true):null;
    $code=is_array($res)?(string)($res['ErrorCode']??''):'';
    echo "HTTP: {$http}\nErrorCode: ".(preg_match('/^[0-9]{1,8}$/D',$code)?$code:'UNKNOWN')."\n";
    // Print only safe delivery correlation identifiers, never the API key, URL or raw response.
    if(is_array($res)){
        $printId=static function(string $label,$value):void{
            if(is_scalar($value)&&preg_match('/^[A-Za-z0-9_-]{1,150}$/D',(string)$value))echo $label.': '.$value.PHP_EOL;
        };
        $printId('JobId',$res['JobId']??null);
        $printId('MessageId',$res['MessageId']??$res['MessageID']??null);
        foreach(($res['MessageData']??[]) as $data){
            if(!is_array($data))continue;
            $printId('MessageId',$data['MessageId']??null);
            foreach(($data['MessageParts']??[]) as $part){
                if(is_array($part))$printId('MessageId',$part['MessageId']??null);
            }
        }
    }
    if($http>=200&&$http<300&&$code==='000'){echo "Accepted. Confirm handset delivery. No queue or configuration changed.\n";exit(0);}
    if($code==='006'&&stripos((string)($res['ErrorMessage']??''),'Invalid template text')!==false)echo "Provider rejected the template text.\n";
    echo "Not confirmed accepted. Do not retry automatically. No queue or configuration changed.\n";exit(1);
}catch(Throwable $e){fwrite(STDERR,"Escalation probe stopped. Check target, configuration and arguments. No automatic retry.\n");exit(2);}
