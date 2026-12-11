<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/allocation-workspace.php';
foreach(['retain'=>'Correctly assigned','candidate'=>'Suggested officer','review'=>'Needs attention','no_candidate'=>'No suitable officer found','terminal'=>'No reassignment needed'] as $state=>$expected){
    $p=allocation_review_presentation($state);
    if($p[0]!==$expected||!$p[2])throw new RuntimeException('Invalid review presentation '.$state);
}
echo "PASS: plain-language review labels and next steps. Database routing parity requires local integration tests.\n";
