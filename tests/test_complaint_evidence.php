<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/complaint-evidence.php';
function evidence_expect(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
evidence_expect(complaint_evidence_type('evil.php','image/jpeg','')===null,'Executable extension');
evidence_expect(complaint_evidence_type('fake.pdf','text/html','')===null,'MIME mismatch');
evidence_expect(complaint_evidence_type('fake.docx','application/zip','/not/a/file')===null,'Invalid office archive');
evidence_expect(complaint_evidence_type('photo.svg','image/svg+xml','')===null,'SVG rejected');
evidence_expect(complaint_evidence_type('movie.mp4','video/mp4','')['extension']==='mp4','MP4 allowed');
evidence_expect(complaint_evidence_is_new('storage/uploads/complaints/1/officer-evidence/abc.jpg'),'Evidence path');
evidence_expect(!complaint_evidence_is_new('storage/uploads/complaints/1/abc.jpg'),'Historical path');
evidence_expect(complaint_evidence_validate(null)===[],'Optional evidence');

// Regression: public status updates must not depend on removed UI checkboxes.
$updateSource=file_get_contents(__DIR__.'/../employee/complaint-view.php');
$formSource=file_get_contents(__DIR__.'/../includes/complaint-evidence-form.php');
evidence_expect(strpos($updateSource,'name="publish_remark"')===false,'Remark checkbox removed');
evidence_expect(strpos($formSource,'name="publish_evidence"')===false,'Evidence checkbox removed');
evidence_expect(substr_count($updateSource,'citizen_remark_record_visibility($pdo,$historyId,(int)$user[\'id\'],true);')===2,'Both status update handlers publish remarks');
evidence_expect(substr_count($updateSource,',true,$evidenceWritten);')===2,'Both status update handlers publish supporting files');

echo "Evidence validation passed.\n";
