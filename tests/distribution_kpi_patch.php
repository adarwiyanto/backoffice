<?php
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../core/DistributionSummary.php';
require_once __DIR__.'/../core/payroll/MonthlyDraft.php';
function patch_check($v,$name){if(!$v)throw new RuntimeException($name);echo "PASS: $name\n";}
patch_check(bo_distribution_period(['month'=>['period'=>'2026-12']],'2026-12'),'correct period');
patch_check(!bo_distribution_period(['month'=>'2026-11'],'2026-12')&&!bo_distribution_period([],'2026-12'),'reject mismatched or absent period');
patch_check(bo_distribution_value(['distribution'=>['received_value'=>0]])===0.0&&bo_distribution_value(['kitchen_revenue_month'=>100])===null,'zero distinct from missing; no revenue fallback');
patch_check(!bo_distribution_can_delete([]),'delete disabled by default');
$d=['people'=>[1=>['employee_id'=>1,'assignment_id'=>11,'name'=>'Old'],2=>['employee_id'=>2,'assignment_id'=>22,'name'=>'Inactive']],'scores'=>[1=>[1=>90],2=>[1=>80]],'excluded'=>[3=>['name'=>'Previously excluded']],'admin_shares'=>[1=>50,2=>50]];
$s=['people'=>[['employee_id'=>1,'name'=>'Master'],['employee_id'=>3,'name'=>'Active']],'assignments'=>[1=>['assignment_id'=>11,'person_id'=>1],3=>['assignment_id'=>33,'person_id'=>3]],'salaries'=>[3=>1000]];
pf_reconcile_master_people($d,$s);patch_check(isset($d['people'][3])&&!isset($d['people'][2])&&$d['scores'][1][1]===90&&$d['people'][1]['name']==='Master'&&$d['admin_shares'][1]===100,'master reconcile preserves active scores');
