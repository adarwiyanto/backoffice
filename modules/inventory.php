<?php
require_once __DIR__.'/../core/OperationalSummary.php';
$month=date('Y-m');$units=array_merge(bo_ops_fetch_summaries('adena',$month),bo_ops_fetch_summaries('dapur',$month));
?>
<div class="page-title"><div><h1>Inventory</h1><div class="muted">Ringkasan stok terkini dari sistem sumber · read-only</div></div></div>
<div class="table-wrap section"><table><thead><tr><th>Unit</th><th>Produk aktif</th><th>Jumlah stok</th><th>Status</th></tr></thead><tbody><?php foreach($units as $u):$d=$u['data'];$products=bo_ops_first($d,['active_products','active_finished_products'],null);$stock=bo_ops_first($d,[['inventory','stock_qty'],['inventory','total_qty']],null);?><tr><td><?=e($u['name'])?></td><td><?= $u['ok']&&is_numeric($products)?e($products):'—' ?></td><td><?= $u['ok']&&is_numeric($stock)?e($stock):'—' ?></td><td><?=e($u['ok']?(is_numeric($stock)?'Terhubung':'API belum menyediakan jumlah stok'):$u['message'])?></td></tr><?php endforeach;if(!$units):?><tr><td colspan="4">Belum ada koneksi aktif.</td></tr><?php endif;?></tbody></table></div><p class="muted">Tidak melakukan mutasi stok, valuasi, HPP atau perhitungan profit.</p>
