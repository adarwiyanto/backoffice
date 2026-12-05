<?php
require_once __DIR__.'/../core/payroll/PayrollRouter.php';
function check($ok,$message){if(!$ok)throw new RuntimeException($message);}
$engine=PayrollRouter::engine('belitung');check($engine instanceof BelitungPayrollEngine,'Router Belitung');
foreach(['bangka','dapur','bo','invalid'] as $unit){$rejected=false;try{PayrollRouter::engine($unit);}catch(DomainException $e){$rejected=true;}check($rejected,'Inactive unit '.$unit);}
$rejected=false;try{$engine->calculate([]);}catch(LogicException $e){$rejected=true;}check($rejected,'Engine must reject calculation');
foreach(['UnitPayrollEngine.php','UnitPayrollSource.php','PayrollValidation.php'] as $file){$s=file_get_contents(__DIR__.'/../core/'.$file);check(!preg_match('/\bfunction\s+\w+\s*\(/',$s),'Legacy code present '.$file);}
check(!preg_match('/function\s+bo_payroll_(compute|save_run|finalize_saved_run|mark_paid|seed_period)\s*\(/',file_get_contents(__DIR__.'/../core/Payroll.php')),'Legacy engine present');
echo "PASS: independent engine, inactive units, no legacy calculations\n";
