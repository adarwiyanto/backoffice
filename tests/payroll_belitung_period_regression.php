<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../core/payroll/engines/BelitungPayrollEngine.php';
function check($condition,$label){if(!$condition)throw new RuntimeException($label);echo "PASS $label\n";}
function reject(callable $fn,$label){try{$fn();}catch(DomainException $e){check(true,$label);return;}throw new RuntimeException($label);}
$d=['month'=>'2026-12','status'=>'draft','people'=>[1=>['name'=>'A','assignment_id'=>1,'base_salary'=>'9600000','components'=>['overtime'=>500000]]],'excluded'=>[],'catalog'=>[1=>'Reguler',2=>'Kemasan',3=>'Jajanan'],'rules'=>['kemasan'=>0,'jajanan'=>1,'sepiak'=>5],'budget_rate'=>5,'admin_rate'=>0.5,'admin_shares'=>[1=>1],'master'=>[['id'=>1,'weight'=>100,'max_score'=>100]],'scores'=>[1=>[1=>90]]];
$s=['month'=>'2026-12','catalog'=>[['external_id'=>128,'category'=>'Sepiak']],'daily'=>[['date'=>'2026-12-01','net_sales'=>249843440]],'product_sales'=>[['product_id'=>1,'omzet'=>248073693.43],['product_id'=>128,'omzet'=>875000],['product_id'=>2,'omzet'=>739746.57],['product_id'=>3,'omzet'=>155000]],'omset'=>249843440,'finance'=>249843440,'leave'=>[],'attendance'=>['rows'=>[1=>1]]];
$e=new BelitungPayrollEngine();
reject(fn()=>$e->calculate(['draft'=>$d,'sources'=>$s]),'unknown product blocks calculation');
check(pf_merge_catalog($d,$s),'new product joins December snapshot');
check(!pf_merge_catalog($d,$s),'catalog synchronization idempotent');
$r=$e->calculate(['draft'=>$d,'sources'=>$s]);
check($r['budget']===12403685&&$r['pool']===2303685&&$r['admin_budget']===1240368&&$r['special']===45300,'December totals with overtime and separate admin');
check($r['deficit']===0&&$r['gross_cost']==13689353,'gross cost reconciliation');
$partial=$s;
$partial['daily_through']='2026-12-01';
$partial['leave']['effective_dates']['assignment:1']=['2026-12-31'=>true];
$provisional=$e->calculate(['draft'=>$d,'sources'=>$partial]);
check($provisional===$r,'future leave does not consume current-month sales');
reject(fn()=>pf_assert_ready($d,$partial,$provisional),'provisional payroll cannot be validated or locked');
$partial['leave']['effective_dates']['assignment:1']['2026-11-30']=true;
reject(fn()=>$e->calculate(['draft'=>$d,'sources'=>$partial]),'partial payroll still rejects out-of-period leave');
$low=$d;$low['budget_rate']=0;$low['scores']=[];
$r=$e->calculate(['draft'=>$low,'sources'=>$s]);
check($r['pool']===0&&$r['rows'][1]['incentive']===0&&$r['deficit']===10100000,'deficit and absent KPI produce numeric zero');
$locked=$d;$locked['status']='locked';unset($locked['catalog'][128]);$copy=$locked;
check(!pf_merge_catalog($locked,$s)&&$locked===$copy,'locked catalog unchanged');
$jan=['month'=>'2027-01','catalog'=>$d['catalog'],'rules'=>[],'scores'=>[],'people'=>[]];
pf_seed_settings($jan,$d);
check($jan['budget_rate']===5.0&&$jan['admin_rate']===0.5&&$jan['rules']['sepiak']===5.0&&$jan['scores']===[],'cross-year configuration only');
$jan['rules']['sepiak']=8;
check($d['rules']['sepiak']===5,'January edits independent');
check(!pf_merge_catalog($jan,$s),'cross-period catalog rejected');
reject(fn()=>$e->calculate(['draft'=>$jan,'sources'=>$s]),'cross-period sales rejected');
$zero=$d;$zero['month']='2027-01';$zero['scores']=[];$zero['people'][1]['components']['overtime']=0;
$z=['month'=>'2027-01','omset'=>0,'daily'=>[['date'=>'2027-01-01','net_sales'=>0]],'product_sales'=>[],'leave'=>[],'attendance'=>['rows'=>[]]];
$r=$e->calculate(['draft'=>$zero,'sources'=>$z]);
check($r['budget']===0&&$r['pool']===0&&$r['rows'][1]['incentive']===0&&$r['deficit']===9600000,'January zero sales');
$old=$d;$old['excluded']=[2=>['name'=>'B']];$old['people'][1]['assignment_id']=1;
pf_reconcile_master_people($old,['people'=>[['employee_id'=>1,'name'=>'A'],['employee_id'=>2,'name'=>'B']],'assignments'=>[1=>['assignment_id'=>1],2=>['assignment_id'=>2]],'salaries'=>[]]);
check(isset($old['excluded'][2])&&!isset($old['people'][2]),'excluded employee stays excluded');
