<?php
$tab=(string)($_GET['tab']??(isset($_GET['scope'])?'manual':'recap'));
if(!in_array($tab,['recap','daily','manual','location'],true))$tab='recap';
$month=(string)($_GET['month']??date('Y-m'));if(!preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/',$month))$month=date('Y-m');
$canLive=in_array(strtolower(bo_user()['role_key']??''),['owner','admin'],true);
if(!$canLive)$tab='manual';
?>
<link rel="stylesheet" href="assets/css/attendance-v3.css?v=3">
<div class="al-v3"><div class="al-head"><div><h1>Absensi</h1><p>Kelola kehadiran pegawai Adena.</p></div></div>
<nav class="al-tabs" aria-label="Menu absensi"><?php foreach(['recap'=>'Rekapitulasi','daily'=>'Data Absensi','manual'=>'Absensi Manual','location'=>'Lokasi & Pengaturan'] as $t=>$label):if(!$canLive&&$t!=='manual')continue;?><a class="<?=$tab===$t?'al-active':''?>" href="?<?=e(http_build_query(['p'=>'attendance','tab'=>$t,'month'=>$month]))?>"><?=e($label)?></a><?php endforeach;?></nav>
<?php if($tab==='manual')require __DIR__.'/attendance_manual.php';else require __DIR__.'/attendance_live_view.php'; ?>
</div>
