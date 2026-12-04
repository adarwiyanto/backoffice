<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../core/UnitPayrollEngine.php';
function check($v,$msg){if(!$v)throw new RuntimeException($msg);}
$d=['2026-11-01'=>['date'=>'2026-11-01','regular'=>100,'products'=>['c:sepiak'=>30,'c:kemasan'=>10]],'2026-11-02'=>['date'=>'2026-11-02','regular'=>50,'products'=>['c:jajanan'=>20,'c:kemasan'=>5]]];
$r=['c:sepiak'=>['rate'=>5],'c:jajanan'=>['rate'=>1],'c:kemasan'=>['rate'=>0]];
foreach([['c:sepiak'=>40,'c:jajanan'=>60],['c:sepiak'=>0,'c:jajanan'=>0],['c:sepiak'=>200,'c:jajanan'=>0],['c:sepiak'=>30,'c:jajanan'=>20]] as $m){
 $o=pu_manual_sales_days($d,$r,$m);
 foreach($d as $k=>$row){check($row['regular']+array_sum($row['products'])===$o[$k]['regular']+array_sum($o[$k]['products']),'Daily gross');check($o[$k]['regular']>=0,'Negative');check($o[$k]['products']['c:kemasan']===$row['products']['c:kemasan'],'Packaging');}
 foreach($m as $k=>$v)check(array_sum(array_map(fn($x)=>$x['products'][$k],$o))===$v,'Manual total');
 check(array_sum(array_column($o,'regular'))===200-array_sum($m),'Regular base');
}
try{pu_manual_sales_days($d,$r,['c:sepiak'=>201]);throw new RuntimeException('Accepted excess');}catch(DomainException $e){}
echo "PASS manual sales conservation, packaging, zero, excess and daily capacity\n";
