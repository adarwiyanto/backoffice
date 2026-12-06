<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../core/payroll/engines/BelitungPayrollEngine.php';
function eq($a,$b,$label){if(abs($a-$b)>0.00001)throw new RuntimeException($label.': '.$a.' != '.$b);echo "PASS $label\n";}
$d=['month'=>'2026-11','people'=>[1=>['name'=>'A','assignment_id'=>1,'base_salary'=>'10000000'],2=>['name'=>'B','assignment_id'=>2,'base_salary'=>'10000000','absence_dates'=>['2026-11-01','2026-11-01']]],'catalog'=>[1=>'Reguler',2=>'Kemasan'],'rules'=>['kemasan'=>10],'master'=>[['id'=>1,'weight'=>100,'max_score'=>100]],'scores'=>[1=>[1=>90],2=>[1=>90]],'budget_rate'=>15,'admin_rate'=>2,'admin_shares'=>[1=>60,2=>40]];
$s=['month'=>'2026-11','daily'=>[['date'=>'2026-11-01','net_sales'=>12000000],['date'=>'2026-11-02','net_sales'=>298000000]],'product_sales'=>[['date'=>'2026-11-01','product_id'=>1,'omzet'=>10000000],['date'=>'2026-11-01','product_id'=>2,'omzet'=>2000000],['date'=>'2026-11-02','product_id'=>1,'omzet'=>290000000],['date'=>'2026-11-02','product_id'=>2,'omzet'=>8000000]],'leave'=>['schedule'=>['assignment:1'=>['2026-11-01'=>'off']]],'attendance'=>['rows'=>[]]];
$engine=new BelitungPayrollEngine();$r=$engine->calculate(['draft'=>$d,'sources'=>$s]);eq($r['rows'][1]['coefficient'],1,'full / scheduled off');eq($r['rows'][2]['coefficient'],298/310,'deduction actual total and deduplicated');eq($r['pool'],25000000,'KPI budget');eq(array_sum(array_column($r['rows'],'incentive')),25000000,'KPI allocation exact');eq($r['rows'][1]['special'],500000,'special equal');eq($r['rows'][2]['special'],500000,'special unaffected');eq($r['rows'][1]['admin'],3000000,'admin independent');eq($r['rows'][2]['admin'],3000000,'admin equal');eq($r['rows'][1]['thp'],10000000+$r['rows'][1]['incentive']+500000+3000000,'THP');
$old=$r;$edited=$d;
pf_save_components($edited,['base_salary'=>[1=>'10000000',2=>'10000000'],'components'=>[1=>['bpjs'=>'100000','bpjs_tk'=>'150000','tax'=>'50000'],2=>[]]]);
$deducted=$engine->calculate(['draft'=>$edited,'sources'=>$s]);
eq($edited['people'][1]['components']['bpjs_tk'],150000,'BPJS TK saved separately');
eq($deducted['rows'][1]['thp'],$old['rows'][1]['thp']-300000,'BPJS and BPJS TK both reduce THP');
eq($deducted['rows'][2]['thp'],$old['rows'][2]['thp'],'missing BPJS TK defaults to zero');
eq($deducted['pool'],$old['pool'],'BPJS TK does not affect KPI pool');
$roundtrip=json_decode(json_encode($edited),true);eq($roundtrip['people'][1]['components']['bpjs_tk'],150000,'monthly JSON roundtrip');
try{pf_save_components($edited,['base_salary'=>[1=>'10000000',2=>'10000000'],'components'=>[1=>['bpjs_tk'=>'-1']]]);throw new RuntimeException('negative BPJS TK accepted');}catch(DomainException $e){echo "PASS negative BPJS TK rejected\n";}
foreach($s['product_sales'] as &$p)unset($p['date']);unset($p);$r=$engine->calculate(['draft'=>$d,'sources'=>$s]);eq($r['rows'][2]['deduction'],12000000,'monthly category source sufficient');$d['scores'][2]=[];$r=$engine->calculate(['draft'=>$d,'sources'=>$s],true);eq($r['admin_budget'],6000000,'admin budget without KPI');eq($r['rows'][2]['admin'],3000000,'admin without KPI');if($r['complete']||$r['rows'][1]['incentive']!==null)throw new RuntimeException('Incomplete KPI must not allocate');echo "PASS incomplete KPI withheld\n";
$d['scores']=[1=>[1=>0],2=>[1=>0]];$r=$engine->calculate(['draft'=>$d,'sources'=>$s]);eq($r['unallocated_kpi'],25000000,'zero weights');
