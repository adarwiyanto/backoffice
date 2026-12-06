<?php
require_once __DIR__.'/../core/payroll/MonthlyDraft.php';
require_once __DIR__.'/../core/payroll/BangkaDraft.php';
$d=['month'=>'2026-12','people'=>[1=>['name'=>'Budi','assignment_id'=>11,'base_salary'=>'2625000.00']],'rules'=>[],'budget_rate'=>8,'admin_rate'=>0,'shares'=>[1=>100],'admin_shares'=>[]];
$s=['month'=>'2026-12','omset'=>100000000,'assignments'=>[1=>['assignment_id'=>11]]];
$post=['base_salary'=>[1=>'2625000'],'shares'=>[1=>'100'],'recipient'=>[1=>'on'],'components'=>[1=>['bpjs_tk'=>'100000']]];
pb_save_rows($d,$post);$c=(new BangkaPayrollEngine())->calculate(['draft'=>$d,'sources'=>$s]);
if($c['rows'][1]['incentive']!==5375000||$c['rows'][1]['thp']!=7900000||$c['rows'][1]['special']!==0||$c['rows'][1]['admin']!==0)throw new RuntimeException('Incorrect calculation');
$post['shares'][1]='90';try{pb_save_rows($d,$post);throw new RuntimeException('Invalid shares accepted');}catch(DomainException $e){}
echo "PASS Bangka submitted rows\n";
