<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../core/UnitPayrollEngine.php';
$checks=0;
function same($actual,$expected,string $label): void {
    global $checks;
    if($actual!==$expected) throw new RuntimeException($label.': '.json_encode($actual).' vs '.json_encode($expected));
    $checks++;
}
function fails(callable $f): void {try{$f();}catch(DomainException $e){same(true,true,'ditolak');return;}throw new RuntimeException('Input invalid diterima.');}
$cfg=['rate'=>5,'admin'=>.5,'casual'=>0,'deduction'=>0,'ded_belitung'=>0,'ded_bangka'=>0];
$people=[];
foreach([90,85,80,75,70] as $i=>$points) $people['e'.$i]=['name'=>'Pegawai '.($i+1),'base'=>1935000,'overtime'=>100000,'points'=>$points];
$days=[
 ['date'=>'2026-11-01','regular'=>10000000,'products'=>['sepiak'=>500000,'jajan'=>100000]],
 ['date'=>'2026-11-02','regular'=>290000000,'products'=>['sepiak'=>4500000,'jajan'=>2900000,'kemasan'=>2000000]]];
$input=['month'=>'2026-11','unit'=>'belitung','people'=>$people,'days'=>$days,'gross'=>310000000,'rules'=>['sepiak'=>['rate'=>5],'jajan'=>['rate'=>1],'kemasan'=>['rate'=>0]],'issues'=>[]];
foreach($people as $id=>$p) foreach($days as $d) $input['status'][$id][$d['date']]='hadir';
$c=$cfg+['admin_split'=>['mode'=>'equal','rows'=>['e0'=>0,'e1'=>0]]];
$s=pu_calculate($input,$c);
foreach(['basis'=>300000000,'budget'=>15000000,'pool'=>4825000,'special'=>280000,'admin'=>1500000,'thp'=>16780000,'left_pool'=>0] as $key=>$n) same($s['totals'][$key],$n,$key);
same($s['rows']['e0']['special'],56000,'khusus rata');same($s['rows']['e0']['admin'],300000,'admin sama rata semua pegawai');same($s['errors'],[],'valid');
$input['status']['e0']['2026-11-01']='absen';$s=pu_calculate($input,$c);
same($s['rows']['e0']['special'],50800,'khusus absen'); same($s['rows']['e1']['special'],57300,'khusus redistribusi');
same($s['rows']['e0']['effective_sales'],290000000,'omset efektif');same($s['totals']['thp'],16780000,'konservasi');
$input['status']['e2']['2026-11-01']='libur';$s=pu_calculate($input,$c);same($s['rows']['e2']['special'],56000,'libur');
foreach($people as $id=>$p) $input['status'][$id]['2026-11-01']='cuti';
$s=pu_calculate($input,$c);same($s['totals']['left_special'],26000,'tanpa penerima');same($s['daily_pools']['2026-11-01']['special_left'],26000,'sisa harian');
unset($input['status']['e3']['2026-11-01']);same((bool)pu_calculate($input,$c)['errors'],true,'kehadiran hilang');
$b=['unit'=>'bangka','gross'=>100000000,'people'=>['a'=>['base'=>2625000,'overtime'=>250000,'name'=>'A']]];
$cb=array_replace($cfg,['rate'=>8,'admin'=>.3]);$s=pu_calculate($b,$cb);same($s['rows']['a']['regular'],5125000,'bangka');same($s['totals']['admin'],300000,'admin bangka');
$b['people']['b']=['name'=>'B'];$s=pu_calculate($b,$cb);same($s['rows']['b']['regular'],2562500,'bangka rata');
$manual=['mode'=>'manual','rows'=>['a'=>1500000,'b'=>2500500]];$s=pu_calculate($b,$cb+['incentive_split'=>$manual]);same($s['totals']['left_pool'],1124500,'sisa manual');
$b['gross']=1000000;$s=pu_calculate($b,$cb+['incentive_split'=>$manual]);same((bool)$s['errors'],true,'pool berubah');same($s['rows']['a']['regular'],1500000,'manual dipertahankan');same($s['totals']['deficit'],2795000,'defisit');
$d=['unit'=>'dapur','gross'=>250000000,'people'=>['a'=>['name'=>'A','points'=>3,'base'=>6500000,'overtime'=>1000000],'b'=>['name'=>'B','points'=>1]]];
$cd=array_replace($cfg,['rate'=>7,'admin'=>.3,'casual'=>2500000]);$s=pu_calculate($d,$cd);
same($s['totals']['pool'],7500000,'dapur');same($s['totals']['admin'],750000,'admin dapur');same($s['rows']['b']['regular'],1875000,'poin API');
unset($d['people']['b']['points']);same((bool)pu_calculate($d,$cd)['errors'],true,'KPI hilang');$d['people']['a']['points']=$d['people']['b']['points']=0;same((bool)pu_calculate($d,$cd)['errors'],true,'KPI nol');
$bo=['unit'=>'bo','gross'=>150000000,'branches'=>['belitung'=>100000000,'bangka'=>50000000],'people'=>['a'=>['name'=>'A','base'=>500000,'bonus'=>200,'loan'=>100]]];
$s=pu_calculate($bo,$cfg+['belitung'=>1,'bangka'=>2]);same($s['totals']['budget'],2000000,'dua cabang');same($s['rows']['a']['thp'],2000100,'bonus dan kasbon');
same((bool)pu_calculate($bo,$cfg)['errors'],true,'tarif belum diset');
same(pu_split(2,['c'=>1,'a'=>1,'b'=>1]),['a'=>1,'b'=>1,'c'=>0],'tie stabil');same(pu_split(10,['a'=>0]),['a'=>0],'penyebut nol');
fails(fn()=>pu_integer(-1));fails(fn()=>pu_integer(.5));fails(fn()=>pu_rate(101));
$tiny=$input; $tiny['days']=[]; $tiny['gross']=10; $tiny['rules']=['p'=>['rate'=>100]];
foreach($tiny['people'] as &$person){$person['base']=$person['overtime']=0;$person['points']=1;} unset($person);
for($i=1;$i<=5;$i++){
    $date=sprintf('2026-11-%02d',$i);
    $tiny['days'][]=['date'=>$date,'regular'=>1,'products'=>['p'=>1]];
    foreach($tiny['people'] as $id=>$p) $tiny['status'][$id][$date]='hadir';
}
$balanced=pu_calculate($tiny,array_replace($cfg,['rate'=>100]));
same(array_column($balanced['rows'],'special'),[1,1,1,1,1],'pembulatan khusus lintas tanggal');
same(array_column($balanced['rows'],'regular'),[1,1,1,1,1],'pembulatan reguler lintas tanggal');
$example=$tiny; $example['days']=[['date'=>'2026-11-01','regular'=>1000000,'products'=>['p'=>23710]]]; $example['gross']=1023710;
foreach($example['people'] as $id=>$p) $example['status'][$id]['2026-11-01']='hadir';
$x=pu_calculate($example,array_replace($cfg,['rate'=>10,'admin'=>.5]));
same(array_column($x['rows'],'special'),array_fill(0,5,4742),'Rp23710 rata');
same(array_column($x['rows'],'admin'),array_fill(0,5,1000),'admin default');
$example['status']['e0']['2026-11-01']='cuti';
$x=pu_calculate($example,array_replace($cfg,['rate'=>10,'admin'=>.5]));
same($x['rows']['e0']['admin'],1000,'cuti admin penuh');
same($x['totals']['left_special'],0,'khusus terdistribusi');
same($x['totals']['thp'],128710,'THP rekonsiliasi');
echo "PASS $checks pemeriksaan mesin payroll\n";

