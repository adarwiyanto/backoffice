<?php
/** Read-only, historic payroll version viewer. No recalculation or mutations. */
require_once __DIR__.'/core/Auth.php';
bo_require_login();
require_once __DIR__.'/core/Payroll.php';
$role=strtolower((string)(bo_user()['role_key']??''));
if(!in_array($role,['owner','admin'],true)){
 http_response_code(403);exit('Akses arsip payroll hanya untuk Owner atau Admin.');
}
$month=(string)($_GET['month']??'');$version=(int)($_GET['version']??0);
if(!bo_payroll_valid_month($month)||$version<1){http_response_code(400);exit('Parameter arsip tidak valid.');}
$st=bo_exec('SELECT v.* FROM bo_payroll_versions v JOIN bo_payroll_runs r ON r.id=v.run_id WHERE r.payroll_month=? AND v.version_no=? LIMIT 1',[$month,$version]);
$v=$st->fetch();if(!$v){http_response_code(404);exit('Arsip payroll tidak ditemukan.');}
$header=json_decode((string)$v['header_json'],true);
$items=json_decode((string)$v['items_json'],true);
if(!is_array($header)||!is_array($items)){http_response_code(500);exit('Data arsip tidak dapat dibaca.');}
$goodHash=hash_equals((string)$v['snapshot_sha256'],hash('sha256',$v['header_json']."\n".$v['items_json']));
$sum=(float)($header['total_take_home']??0);
$base=(float)($header['total_base_salary']??0);
$inc=(float)($header['total_incentive']??0);
$units=[];
foreach($items as $item){
 $uk=(string)($item['unit_type']??'').':'.(string)($item['system_key']??'');
 if(!isset($units[$uk]))$units[$uk]=['name'=>(string)($item['unit_name_snapshot']??$uk),'count'=>0,'sum'=>0.0];
 $units[$uk]['count']++;
 $units[$uk]['sum']+=(float)($item['take_home']??0);
}
function bo_version_money($v): string {return 'Rp '.number_format((float)$v,2,',','.');}
?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Arsip Payroll <?=e($month)?> v<?=e($version)?></title>
<style>
*{box-sizing:border-box}body{background:#f3f6fa;color:#1d2939;font:14px Arial,sans-serif;margin:0}.wrapper{max-width:1160px;margin:24px auto;background:white;padding:28px;border-radius:14px;box-shadow:0 6px 24px #00000010}h1{font-size:23px;margin:0 0 8px}.muted{color:#667085}.actions{display:flex;gap:10px;margin:0 0 24px}.btn{display:inline-block;padding:9px 14px;background:#edf3fb;border:1px solid #ced9e8;border-radius:9px;text-decoration:none;color:#234}.metric-wrap{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin:20px 0}.metric{background:#eff6ff;padding:16px;border-radius:10px}.metric b{font-size:18px}table{width:100%;border-collapse:collapse}th,td{padding:10px;border-bottom:1px solid #e5e9ef;text-align:left}th{background:#f6f8fc}td.right,th.right{text-align:right;white-space:nowrap}.tablewrap{overflow:auto}.ok{color:#16794b}.bad{color:#b42318}h2{margin-top:28px;font-size:18px}@media(max-width:650px){.metric-wrap{grid-template-columns:1fr}.wrapper{margin:0;padding:16px;border-radius:0}}@media print{body{background:#fff}.wrapper{box-shadow:none;padding:0;margin:0}.actions{display:none}@page{size:A4 landscape;margin:11mm}body{font-size:10px}}
</style></head><body><main class="wrapper"><div class="actions"><a class="btn" href="index.php?p=finance&amp;view=payroll&amp;month=<?=e($month)?>">← Kembali ke Payroll</a><button class="btn" type="button" onclick="window.print()">Cetak Arsip</button></div>
<h1>Arsip Penggajian <?=e($month)?> — Versi <?=e($version)?></h1>
<div class="muted">Status: <b><?=e(strtoupper((string)$v['status']))?></b> · Aksi: <?=e(str_replace('_',' ',(string)$v['event_key']))?> · Waktu arsip: <?=e((string)$v['recorded_at'])?> · Pengguna ID: <?=e((string)($v['recorded_by']??'-'))?></div>
<p class="<?= $goodHash?'ok':'bad' ?>"><b><?= $goodHash?'Checksum arsip valid':'PERINGATAN: checksum arsip tidak cocok' ?></b>. Halaman ini bersifat baca saja dan tidak menghitung ulang payroll.</p>
<div class="metric-wrap"><div class="metric">Total THP<br><b><?=e(bo_version_money($sum))?></b></div><div class="metric">Gaji Pokok<br><b><?=e(bo_version_money($base))?></b></div><div class="metric">Insentif<br><b><?=e(bo_version_money($inc))?></b></div></div>
<h2>Ringkasan per Unit</h2><div class="tablewrap"><table><thead><tr><th>Unit</th><th>Jumlah Pegawai</th><th class="right">Total THP</th></tr></thead><tbody><?php foreach($units as $u): ?><tr><td><?=e($u['name'])?></td><td><?=e($u['count'])?></td><td class="right"><?=e(bo_version_money($u['sum']))?></td></tr><?php endforeach; ?></tbody></table></div>
<h2>Rincian Pegawai pada Snapshot</h2><div class="tablewrap"><table><thead><tr><th>Nama</th><th>Unit</th><th class="right">Gaji Pokok</th><th class="right">Lembur</th><th class="right">Bagian Admin</th><th class="right">Insentif</th><th class="right">Potongan Lain</th><th class="right">THP</th></tr></thead><tbody>
<?php foreach($items as $it): $ded=(float)($it['bpjs_kesehatan']??0)+(float)($it['bpjs_ketenagakerjaan']??0)+(float)($it['pph21']??0)+(float)($it['punishment']??0)+(float)($it['kasbon']??0); ?>
<tr><td><?=e($it['employee_name_snapshot']??'-')?></td><td><?=e($it['unit_name_snapshot']??'-')?></td><td class="right"><?=e(bo_version_money($it['base_salary']??0))?></td><td class="right"><?=e(bo_version_money($it['overtime']??0))?></td><td class="right"><?=e(bo_version_money($it['admin_share']??0))?></td><td class="right"><?=e(bo_version_money($it['incentive_amount']??0))?></td><td class="right"><?=e(bo_version_money($ded))?></td><td class="right"><b><?=e(bo_version_money($it['take_home']??0))?></b></td></tr>
<?php endforeach; ?></tbody></table></div>
<p class="muted">Data ini adalah arsip yang tersimpan pada saat aksi dilakukan. Jika komponen payroll kemudian diubah, isi versi ini tidak diganti.</p></main></body></html>
