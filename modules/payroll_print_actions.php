<?php if($slipReady): $slipEndpoint=$slipUnit==='belitung'?'payroll_belitung_slip.php':'payroll_bangka_slip.php'; ?>
<form class="pf-slip-actions" method="post" action="<?=e($slipEndpoint)?>" target="_blank">
<input type="hidden" name="month" value="<?=e($month)?>"><input type="hidden" name="version" value="<?=e($slipVersion)?>"><input type="hidden" name="csrf" value="<?=e($_SESSION['pf_csrf'])?>">
<p><strong>Cetak slip gaji</strong> · <?=($slipDraft['status']??'')==='locked'?'FINAL':'DRAFT'?></p>
<?php foreach($slipDraft['people'] as $sid=>$sp):?><label><input type="checkbox" name="employees[]" value="<?=e($sid)?>"><?=e($sp['name'])?></label> <button class="btn" name="single" value="<?=e($sid)?>">Cetak Slip</button><?php endforeach;?>
<div><button class="btn" name="mode" value="selected">Cetak Slip Terpilih</button> <button class="btn" name="mode" value="all">Cetak Semua Slip</button></div></form>
<script>(()=>{const f=document.getElementById(<?=json_encode($slipUnit==='belitung'?'monthly-salary-form':'pb-salary-form')?>);const p=document.currentScript.previousElementSibling;if(f)f.addEventListener('input',()=>{p.querySelectorAll('button').forEach(b=>b.disabled=true);if(<?=json_encode($slipUnit==='belitung')?>)document.querySelectorAll('form input[name="pf_action"][value="lock"]').forEach(i=>i.form.querySelector('button').disabled=true);});})();</script>
<?php else:?><p class="muted">Simpan dan Hitung Ulang sebelum mencetak slip.</p><?php endif;?>
