<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../core/UnitPayrollEngine.php';
function check($v,$msg){if(!$v)throw new RuntimeException($msg);}
$d=['2026-11-01'=>['date'=>'2026-11-01','regular'=>100,'products'=>['c:sepiak'=>30,'c:kemasan'=>10]],'2026-11-02'=>['date'=>'2026-11-02','regular'=>50,'products'=>['c:jajanan'=>20,'c:kemasan'=>5]]];
$r=['c:sepiak'=>['rate'=>5],'c:jajanan'=>['rate'=>1],'c:kemasan'=>['rate'=>0]];
foreach([['c:sepiak'=>40,'c:jajanan'=>60,'c:kemasan'=>25],['c:sepiak'=>0,'c:jajanan'=>0,'c:kemasan'=>0],['c:sepiak'=>200,'c:jajanan'=>0,'c:kemasan'=>15],['c:sepiak'=>30,'c:jajanan'=>20,'c:kemasan'=>5]] as $m){
 $o=pu_manual_sales_days($d,$r,$m);
 foreach($d as $k=>$row){check($row['regular']+array_sum($row['products'])===$o[$k]['regular']+array_sum($o[$k]['products']),'Daily gross');check($o[$k]['regular']>=0,'Negative');}
 foreach($m as $k=>$v)check(array_sum(array_map(fn($x)=>$x['products'][$k],$o))===$v,'Manual total');
 check(array_sum(array_column($o,'regular'))===215-array_sum($m),'Regular base');
}
try{pu_manual_sales_days($d,$r,['c:sepiak'=>216]);throw new RuntimeException('Accepted excess');}catch(DomainException $e){}
echo "PASS manual sales conservation, packaging, zero, excess and daily capacity\n";

$cfg=['rules'=>$r,'special_sales'=>['c:sepiak'=>20000000,'c:jajanan'=>10000000,'c:kemasan'=>5000000],'rate'=>5,'admin'=>.5];
$p=[['base'=>10000000,'overtime'=>750000]];
$b=pu_live_budget('belitung',$cfg,350000000,[],$p);
check($b['basis']===315000000 && $b['budget']===15750000 && $b['pool']===5000000 && $b['admin']===1575000 && $b['special']===1100000,'Live Belitung');
unset($cfg['special_sales']['c:kemasan']);check(pu_live_budget('belitung',$cfg,350000000,[],$p)['budget']===null,'Missing manual');
check(pu_live_budget('bangka',['rate'=>8,'admin'=>0],100000000,[],[['base'=>1000000,'overtime'=>0]])['pool']===7000000,'Bangka');
check(pu_live_budget('dapur',['rate'=>7,'admin'=>.3,'deduction'=>10000000,'casual'=>500000],100000000,[],[['base'=>1000000,'overtime'=>0]])['pool']===4800000,'Dapur');
check(pu_live_budget('bo',['belitung'=>2,'bangka'=>1,'ded_belitung'=>0,'ded_bangka'=>0],300000000,['belitung'=>200000000,'bangka'=>100000000],[['base'=>1000000,'overtime'=>0]])['pool']===4000000,'BO');
echo "PASS live budget four units and missing manual inputs\n";
