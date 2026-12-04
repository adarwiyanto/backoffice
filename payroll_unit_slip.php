<?php
require_once __DIR__.'/core/Auth.php';bo_require_login();
require_once __DIR__.'/core/UnitPayrollStore.php';
require_once __DIR__.'/core/Company.php';
if(!in_array(strtolower(bo_user()['role_key']??''),['owner','admin'],true)){http_response_code(403);exit('Akses ditolak.');}
$m=(string)($_GET['month']??'');$u=(string)($_GET['unit']??'');$rev=(int)($_GET['rev']??0);$id=(string)($_GET['id']??'');
if(!bo_payroll_valid_month($m)||!isset(PU_UNITS[$u])||$rev<1){http_response_code(400);exit('Periode tidak valid.');}
$s=pu_snapshot($m,$u,$rev);$r=$s['rows'][$id]??null;
if(!$r){http_response_code(404);exit('Slip tidak tersedia.');}
$logo=bo_company_logo_data_uri();$st=pu_state($m,$u);$status=$st['locked'] && (int)$st['revision']===$rev?'Final':'Draft / arsip';
?><!doctype html><html lang="id"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Slip gaji <?=e($m)?></title><style>@page{size:A4;margin:18mm}body{font:15px Arial;color:#16314c;max-width:730px;margin:30px auto;padding:16px}header{display:flex;align-items:center;gap:18px;border-bottom:2px solid #1674b8}img{max-width:110px;max-height:65px}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:9px;border-bottom:1px solid #dde5ed}td:last-child{text-align:right}tfoot{background:#e4f5fe;font-size:18px}@media print{button{display:none}body{margin:0;max-width:none}}</style><header><?php if($logo):?><img src="<?=e($logo)?>" alt="Logo"><?php endif;?><div><b><?=e(bo_company_name())?></b><h1>Slip gaji</h1></div></header>
<p><?=e(PU_UNITS[$u].' · '.$m.' · '.$status.' · Revisi '.$rev)?></p><h2><?=e($r['name'])?></h2><p><?=e($r['role'])?></p>
<table><thead><tr><th>Komponen</th><th>Rupiah</th></tr></thead><tbody><?php $fields=['base'=>'Gaji pokok','overtime'=>'Lembur','regular'=>'Insentif reguler'];if($u==='belitung')$fields['special']='Insentif produk khusus';if($u!=='bo')$fields['admin']='Bagian admin';$fields+=array_diff_key(PU_FIELDS,['base'=>1,'overtime'=>1]);foreach($fields as $f=>$label):$sign=in_array($f,['health','labor','tax','penalty','loan','late','other'],true)?-1:1;?><tr><td><?=e($label)?></td><td><?=number_format($r[$f]*$sign,0,',','.')?></td></tr><?php endforeach;?></tbody><tfoot><tr><th>Take home pay</th><td>Rp <?=number_format($r['thp'],0,',','.')?></td></tr></tfoot></table><p><button onclick="window.print()">Cetak / Simpan PDF</button></p></html>
