<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../core/UnitPayrollSource.php';
$checks=0;
function eq_stable($actual,$expected,string $msg):void {
    global $checks;
    if($actual!==$expected) throw new RuntimeException($msg.': '.json_encode($actual).' != '.json_encode($expected));
    $checks++;
}
function reject_stable(callable $fn,string $expected):void {
    try {$fn();} catch(DomainException $e) {eq_stable(str_contains($e->getMessage(),$expected),true,$expected);return;}
    throw new RuntimeException('Expected rejection: '.$expected);
}
$legacy=['rate'=>5,'admin'=>.5,'rules'=>pu_rules(),'components'=>['assignment:7'=>['base'=>200000]]];
$old=$legacy;
$normalized=pu_normalize_belitung_config($legacy);
eq_stable($legacy,$old,'read-only config');
eq_stable($normalized['special_sales'],[],'missing key normalized');
eq_stable($normalized['components'],$old['components'],'existing components preserved');
eq_stable(pu_live_budget('belitung',$legacy,33444700,[],[['base'=>200000,'overtime'=>0]])['pool'],null,'missing sales not zero');
$legacy['special_sales']=null;
eq_stable(pu_live_budget('belitung',$legacy,33444700,[],[])['basis'],null,'null config no TypeError');
$cfg=$normalized;
$cfg['special_sales']=['c:sepiak'=>474200,'c:jajanan'=>0,'c:kemasan'=>100000];
eq_stable(pu_normalize_belitung_config($cfg)['special_sales'],$cfg['special_sales'],'manual values unchanged');
eq_stable(pu_missing_manual_sales($cfg),[],'explicit zero accepted');
$incomplete=$cfg; unset($incomplete['special_sales']['c:kemasan']);
eq_stable(pu_missing_manual_sales($incomplete),['Kemasan / Plastik'],'missing detected');
eq_stable(pu_selected_period(['payroll_year'=>'2026','payroll_month_part'=>'11'],'2026-12'),'2026-11','GET without JavaScript');
eq_stable(pu_selected_period(['month'=>'2026-11'],'2026-11'),'2026-11','canonical URL');
eq_stable(pu_selected_period(['payroll_year'=>['2026'],'payroll_month_part'=>'11'],'2026-12'),'2026-12','invalid input');
eq_stable(pu_actual_period_end('2026-12','2026-12-04'),'2026-12-04','current period cutoff');
eq_stable(pu_actual_period_end('2026-11','2026-12-04'),'2026-11-30','complete prior period');
$prod=['id'=>1,'name'=>'Sepiak','category'=>2,'category_name'=>'Sepiak'];
eq_stable(pu_normalize_catalog(['ok'=>true,'data'=>['products'=>[$prod]]])[1]['category'],'Sepiak','nested export response');
reject_stable(fn()=>pu_normalize_catalog(['ok'=>true,'data'=>[$prod],'total_count'=>2]),'terpotong');
reject_stable(fn()=>pu_normalize_catalog(['ok'=>true,'data'=>['rows'=>[$prod]],'has_more'=>true]),'terpotong');
$gross=33444700;
$noCatalog=fn($conn)=>throw new DomainException('Invalid catalog');
$noItems=fn()=>throw new RuntimeException('Item path must not be called');
$loadDaily=function($conn,$start,$end,&$daily,&$verified,&$errors) use($gross){
    eq_stable($start,'2026-12-01','daily start');eq_stable($end,'2026-12-04','daily end');
    for($d=$start;$d<=$end;$d=date('Y-m-d',strtotime($d.' +1 day'))){$daily[$d]=$d===$start?$gross:0;$verified[$d]=true;}
};
$s=pu_belitung_sales_source('2026-12',[],$gross,$cfg,'2026-12-04',$noCatalog,$noItems,$loadDaily);
eq_stable($s['sources']['belitung_daily_method'],'proportional_manual','catalog outage does not block source');
eq_stable(count($s['days']),4,'no future attendance dates');
eq_stable(array_sum(array_column($s['days'],'regular')),$gross-574200,'regular excludes manual items');
$people=[];$status=[];
foreach([90,85,80,75,70] as $i=>$kpi){$id='assignment:'.($i+1);$people[$id]=['name'=>'Uji '.$i,'points'=>$kpi,'base'=>200000,'overtime'=>0];$status[$id]=array_fill_keys(array_keys($s['days']),'hadir');}
$result=pu_calculate(['unit'=>'belitung','gross'=>$gross,'people'=>$people,'status'=>$status]+$s,$cfg);
$preview=pu_live_budget('belitung',$cfg,$gross,[],$people);
eq_stable($result['totals']['pool'],$preview['pool'],'KPI matches live pool');
eq_stable($result['totals']['special'],23710,'manual incentive actual');
eq_stable(array_column($result['rows'],'special'),array_fill(0,5,4742),'manual incentive equal');
eq_stable($result['totals']['admin'],$preview['admin'],'admin matches live');
eq_stable($result['totals']['thp'],1000000+$preview['pool']+23710+$preview['admin'],'THP reconciliation');
eq_stable($result['errors'],[],'complete source no payroll errors');
$status['assignment:1']['2026-12-01']='cuti';
$cuti=pu_calculate(['unit'=>'belitung','gross'=>$gross,'people'=>$people,'status'=>$status]+$s,$cfg);
eq_stable($cuti['rows']['assignment:1']['admin'],$result['rows']['assignment:1']['admin'],'admin unaffected by leave');
eq_stable($cuti['rows']['assignment:1']['regular'],0,'leave deduction');
eq_stable($cuti['totals']['left_special'],0,'special redistributed');
reject_stable(fn()=>pu_belitung_sales_source('2026-12',[],$gross,$incomplete,'2026-12-04',$noCatalog,$noItems,$loadDaily),'Isi dan simpan');
reject_stable(fn()=>pu_belitung_sales_source('2026-12',[],$gross+1,$cfg,'2026-12-04',$noCatalog,$noItems,$loadDaily),'berbeda dengan omset bulanan');
$missingDay=function($conn,$start,$end,&$daily,&$verified,&$errors){$daily[$start]=33444700;$verified[$start]=true;};
reject_stable(fn()=>pu_belitung_sales_source('2026-12',[],$gross,$cfg,'2026-12-04',$noCatalog,$noItems,$missingDay),'belum terverifikasi');
$catalog=fn($conn)=>[1=>['id'=>1,'name'=>'Sepiak','category'=>'Sepiak']];
$missingItems=fn()=>throw new DomainException('API sales_list: rincian item transaksi belum tersedia');
$contradiction=fn()=>throw new DomainException('Subtotal item berbeda dari transaksi');
$fallback=pu_belitung_sales_source('2026-12',[],$gross,$cfg,'2026-12-04',$catalog,$missingItems,$loadDaily);
eq_stable($fallback,$s,'unsupported item response falls back');
reject_stable(fn()=>pu_belitung_sales_source('2026-12',[],$gross,$cfg,'2026-12-04',$catalog,$contradiction,$loadDaily),'Subtotal item berbeda');
reject_stable(fn()=>pu_belitung_sales_source('2027-01',[],$gross,$cfg,'2026-12-04',$catalog,$missingItems,$loadDaily),'belum dimulai');
echo "PASS $checks pemeriksaan stabilitas payroll Belitung\n";
