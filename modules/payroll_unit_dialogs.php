<?php
$ui=['rows'=>$rows,'all'=>$all,'fields'=>PU_FIELDS,'presence'=>$cfg['presence']??[],
     'locked'=>$locked,'totals'=>$t,'alloc'=>['admin_split'=>$cfg['admin_split'],'incentive_split'=>$cfg['incentive_split']]];
?>
<script type="application/json" id="pu-data"><?=json_encode($ui,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR)?></script>
<dialog id="budget"><?php pu_head('Pengaturan Anggaran Gaji');?><form method="post"><?php pu_fields('budget');?><div class="formgrid">
<?php if($unit==='bo'):foreach(['belitung','bangka'] as $reg){pu_num($reg,'Persentase BO '.ucfirst($reg),$cfg[$reg],'.01',true);pu_num('ded_'.$reg,'Pengurangan omset '.ucfirst($reg),$cfg['ded_'.$reg]);}
else:pu_num('rate','Persentase gaji',$cfg['rate'],'.01',true);pu_num('admin','Persentase admin',$cfg['admin'],'.01',true);
if($unit==='dapur'){pu_num('casual','Gaji tenaga harian',$cfg['casual']);pu_num('deduction','Omset non-gaji Dapur',$cfg['deduction']);}endif;?></div><?php pu_footer($locked);?></form></dialog>
<?php if($unit==='belitung'):?>
<dialog id="rules"><?php pu_head('Aturan produk / kategori');?><div class="inside"><form method="post"><?php pu_fields('rule');?>
<?php $options=array_map(fn($r)=>$r['name'],$cfg['rules']);foreach(($cfg['catalog']??$snap['input']['catalog']??[]) as $p){if(!pu_pack($p['category'])) $options['c:'.strtolower($p['category'])]=$p['category'].' · kategori';$options['p:'.$p['id']]=$p['name'].' · produk #'.$p['id'];}?>
<label>Cari produk atau kategori<input type="search" id="product-search"></label><label>Produk / kategori<select name="rule" id="product-rule" required><?php foreach($options as $key=>$label):?><option value="<?=e($key)?>" data-rate="<?=e((string)($cfg['rules'][$key]['rate']??0))?>"><?=e($label)?></option><?php endforeach;?></select></label><?php pu_num('rate','Persentase insentif',reset($cfg['rules'])['rate']??0,'.01',true);pu_footer($locked);?></form>
<form method="post"><?php pu_fields('remove_rule');?><label>Hapus aturan<select name="rule"><?php foreach($cfg['rules'] as $key=>$r):if($r['kind']==='category' && pu_pack($r['value']))continue;?><option value="<?=e($key)?>"><?=e($r['name'])?></option><?php endforeach;?></select></label><button <?=$locked?'disabled':''?>>Hapus aturan terpilih</button></form></div></dialog>
<?php endif;?>
<dialog id="components"><?php pu_head('Komponen Gaji');?><form method="post"><?php pu_fields('components');?><div class="inside">
<label>Pegawai<select name="employee" required><?php foreach($all as $id=>$r):?><option value="<?=e($id)?>"><?=e($r['name'])?></option><?php endforeach;?></select></label>
<label><input type="checkbox" name="eligible"> Berhak menerima payroll</label><div class="formgrid"><?php foreach(PU_FIELDS as $key=>$label)pu_num($key,$label,0);?></div></div><?php pu_footer($locked||!$all);?></form></dialog>
<?php if($unit==='belitung'):?>
<dialog id="presence"><?php pu_head('Konfirmasi kehadiran harian');?><form method="post"><?php pu_fields('presence');?><div class="inside">
<label>Pegawai<select name="employee" required><?php foreach($all as $id=>$r):?><option value="<?=e($id)?>"><?=e($r['name'])?></option><?php endforeach;?></select></label>
<p>Konfirmasikan kehadiran aktual. Jadwal libur dan rentang cuti mengikuti menu Pegawai. Pegawai yang masuk pada hari liburnya dapat menerima redistribusi.</p><div class="formgrid">
<?php for($i=1;$i<=(int)date('t',strtotime($month.'-01'));$i++):$date=$month.'-'.sprintf('%02d',$i);?><label><?=e($date)?><select name="day[<?=e($date)?>]" data-day="<?=e($date)?>"><option value="">Belum dikonfirmasi</option><option value="hadir">Masuk</option><option value="absen">Absen sehari penuh</option></select></label><?php endfor;?></div></div><?php pu_footer($locked||!$all);?></form></dialog><?php endif;?>
<?php foreach(['admin_split'=>'Pembagian Admin','incentive_split'=>'Pembagian Insentif'] as $key=>$label):if(($key==='admin_split'&&!$hasAdmin)||($key==='incentive_split'&&$kpi))continue;?>
<dialog id="<?=e($key)?>" class="allocation"><?php pu_head($label);?><form method="post"><?php pu_fields($key);?><input type="hidden" name="allocation"><div class="inside"><div class="metrics"><div class="metric"><small>Anggaran</small><strong data-cap></strong></div><div class="metric"><small>Total dialokasikan</small><strong data-used></strong></div><div class="metric"><small>Sisa anggaran</small><strong data-left></strong></div></div>
<p>Pilih penerima dan sesuaikan persentase atau nominalnya.</p><div class="split-head"><b><?=count($rows)?> pegawai</b><button type="button" data-equal <?=$locked?'disabled':''?>>Bagi Rata</button></div>
<div class="scroll"><table><thead><tr><th><input type="checkbox" data-all aria-label="Pilih semua" <?=$locked?'disabled':''?>></th><th>Nama pegawai</th><th>Jabatan</th><th>Persentase</th><th>Nominal</th></tr></thead><tbody>
<?php foreach($rows as $id=>$r):?><tr data-id="<?=e($id)?>"><td><input type="checkbox" data-pick aria-label="<?=e('Pilih '.$r['name'])?>"></td><td><?=e($r['name'])?></td><td><?=e($r['role'])?></td><td><input type="number" data-pct step="any" min="0" max="100" aria-label="Persentase"></td><td><input type="number" data-amt step="1" min="0" aria-label="Nominal rupiah"></td></tr><?php endforeach;?></tbody>
<tfoot><tr><th colspan="3">Total</th><td data-total-pct></td><td data-total-amt></td></tr></tfoot></table></div></div><?php pu_footer($locked);?></form></dialog><?php endforeach;?>
<dialog id="kpi"><?php pu_head('Nilai KPI pada snapshot');?><div class="inside"><?php foreach($rows as $r):?><p><?=e($r['name'])?> <b><?=e((string)($r['points']??'Belum tersedia'))?></b></p><?php endforeach;?></div></dialog>
<dialog id="validate"><?php pu_head('Validasi payroll');?><form method="post"><?php pu_fields('validate');?><div class="inside"><p>Revisi <?=$version?> · THP unit <?=pu_rp($t['thp']??null)?></p>
<?php if($month==='2026-11'):?><table><thead><tr><th>Pegawai</th><th>THP</th><th>Acuan Excel lama</th><th>Selisih</th></tr></thead><tbody><?php foreach($rows as $id=>$r):$ref=bo_pv_excel_reference($month,'employee',$id)['take_home']??null;?><tr><td><?=e($r['name'])?></td><td><?=pu_rp($r['thp'])?></td><td><?=pu_rp($ref)?></td><td><?=pu_rp($ref===null?null:$r['thp']-round($ref))?></td></tr><?php endforeach;?></tbody></table><?php endif;?>
<label>Catatan validator dan alasan selisih<textarea name="note" rows="3" maxlength="3000"></textarea></label></div><footer><button type="button" data-close>Batal</button><button class="primary">Validasi revisi</button></footer></form></dialog>
<dialog id="slips"><?php pu_head('Pilih slip gaji');?><div class="inside"><?php foreach($rows as $id=>$r):?><p><a target="_blank" rel="noopener" href="payroll_unit_slip.php?<?=e(http_build_query(['month'=>$month,'unit'=>$unit,'rev'=>$version,'id'=>$id]))?>"><?=e($r['name'])?> · <?=pu_rp($r['thp'])?></a></p><?php endforeach;?></div></dialog>
<dialog id="detail"><?php pu_head('Rincian pegawai');?><div class="inside" data-content></div></dialog>

