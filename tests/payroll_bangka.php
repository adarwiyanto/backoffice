<?php
require_once __DIR__.'/../core/payroll/PayrollRouter.php';
$e=PayrollRouter::engine('bangka');
$d=['month'=>'2026-12','people'=>[1=>['name'=>'A','assignment_id'=>11,'base_salary'=>2500000],2=>['name'=>'B','assignment_id'=>12,'base_salary'=>2000000]],'rules'=>[],'budget_rate'=>8,'admin_rate'=>1,'shares'=>[1=>60,2=>40],'admin_shares'=>[1=>1]];
$s=['month'=>'2026-12','omset'=>150000000,'assignments'=>[1=>['assignment_id'=>11],2=>['assignment_id'=>12]]];
$c=$e->calculate(['draft'=>$d,'sources'=>$s]);
if($c['budget']!==12000000||$c['pool']!==6000000||$c['rows'][1]['incentive']!==3600000||$c['regular']!==0||array_sum(array_column($c['rows'],'thp'))!=12000000)throw new RuntimeException('Budget mismatch');
$d['people'][1]['components']=['bpjs_tk'=>100000,'overtime'=>200000];$c=$e->calculate(['draft'=>$d,'sources'=>$s]);if($c['pool']!==5800000||array_sum(array_column($c['rows'],'thp'))!=11900000)throw new RuntimeException('Components mismatch');
foreach(['missing_omset','invalid_share','over_budget'] as $case){$x=$d;$y=$s;if($case==='missing_omset')unset($y['omset']);if($case==='invalid_share')$x['shares'][1]=99;if($case==='over_budget')$x['budget_rate']=1;try{$e->calculate(['draft'=>$x,'sources'=>$y]);throw new RuntimeException('Accepted '.$case);}catch(DomainException $ex){}}
if(BangkaPayrollEngine::shares([1=>[],2=>[],3=>[]])!==[1=>33.33,2=>33.33,3=>33.34])throw new RuntimeException('Default shares');
echo "PASS Bangka payroll\n";
