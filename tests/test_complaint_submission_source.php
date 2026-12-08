<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/complaint-submission-source.php';
function source_check(bool $ok,string $name):void {if(!$ok)throw new RuntimeException($name);}
source_check(count(complaint_submission_sources())===16,'Exact source count');
source_check(complaint_submission_input(['submission_source'=>'Instagram','submission_source_detail'=>'@name'],false)===['source'=>'Website','detail'=>null],'Public spoof blocked');
source_check(complaint_submission_input([],true)===['source'=>'Website','detail'=>null],'Optional default');
foreach(array_keys(complaint_submission_detail_fields()) as $source){
    source_check(complaint_submission_input(['submission_source'=>$source],true)['detail']===null,'Optional detail');
    source_check(complaint_submission_input(['submission_source'=>$source,'submission_source_detail'=>' @name '],true)['detail']==='@name','Detail saved');
}
source_check(complaint_submission_input(['submission_source'=>'Email','submission_source_detail'=>'@stale'],true)['detail']===null,'Irrelevant detail discarded');
foreach([['submission_source'=>'Social Media'],['submission_source'=>[]],['submission_source'=>'Instagram','submission_source_detail'=>str_repeat('a',256)],['submission_source'=>'Instagram','submission_source_detail'=>[]]] as $bad){
    try{complaint_submission_input($bad,true);throw new RuntimeException('Invalid input accepted');}catch(InvalidArgumentException $expected){}
}
echo "Submission source validation checks passed.\n";
