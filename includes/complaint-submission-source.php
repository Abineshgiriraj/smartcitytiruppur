<?php
declare(strict_types=1);

function complaint_submission_sources(): array {
    return ['By Commissioner','By Post','Call Centre','CM Cell Petition','Collector Office',
        'Collectorate Paper News','Collectorate Whatsapp','Email','Facebook','Honble Mayor',
        'Instagram','Mobile App','News Paper','Twitter','Website','Whatsapp'];
}
function complaint_submission_detail_fields():array {
    return [
        'Instagram'=>['label'=>'Instagram Username / ID','placeholder'=>'e.g. @username'],
        'Facebook'=>['label'=>'Facebook Username / Profile URL','placeholder'=>'e.g. username or facebook.com/username'],
        'Twitter'=>['label'=>'Twitter Username / Handle','placeholder'=>'e.g. @username'],
        'Whatsapp'=>['label'=>'WhatsApp Number','placeholder'=>'e.g. +91 98765 XXXXX'],
        'Collectorate Whatsapp'=>['label'=>'WhatsApp Number','placeholder'=>'e.g. +91 98765 XXXXX'],
    ];
}
function complaint_submission_input(array $post,bool $staff):array {
    // Anonymous or unauthorized submissions cannot spoof intake metadata.
    if(!$staff)return ['source'=>'Website','detail'=>null];
    $source=$post['submission_source']??'';
    if(!is_string($source))throw new InvalidArgumentException('Invalid submission source.');
    $source=trim($source);
    if($source==='')$source='Website';
    if(!in_array($source,complaint_submission_sources(),true))
        throw new InvalidArgumentException('Invalid submission source. Please select a listed option.');
    if(!isset(complaint_submission_detail_fields()[$source]))return ['source'=>$source,'detail'=>null];
    $detail=$post['submission_source_detail']??'';
    if(!is_string($detail)||!mb_check_encoding($detail,'UTF-8')||preg_match('/[\x00-\x1F\x7F]/u',$detail))
        throw new InvalidArgumentException('Invalid social media username or contact detail.');
    $detail=trim($detail);
    if(mb_strlen($detail,'UTF-8')>255)throw new InvalidArgumentException('Social media username or contact detail must be 255 characters or fewer.');
    return ['source'=>$source,'detail'=>$detail===''?null:$detail];
}
function complaint_submission_detail_label(string $source):string {
    return complaint_submission_detail_fields()[$source]['label']??'Submission source detail';
}
function complaint_submission_detail_column_ready(PDO $pdo):bool {
    $q=$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='complaints' AND COLUMN_NAME='submission_source_detail'");
    return (int)$q->fetchColumn()===1;
}
