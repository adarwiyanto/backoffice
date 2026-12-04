<?php
require_once __DIR__.'/../core/UnitPayrollStore.php';
require_once __DIR__.'/../core/Company.php';
if(!$canWrite){http_response_code(403);echo 'Akses penggajian memerlukan akun Owner atau Admin.';return;}
$unit=(string)($_GET['unit']??'belitung');
$month=pu_selected_period($_GET,$month);
if(!isset(PU_UNITS[$unit]) || !bo_payroll_valid_month($month)){http_response_code(400);echo 'Unit atau bulan tidak valid.';return;}
if(!bo_fin_table_exists('bo_pay_unit_state')){echo '<p>Impor migrasi db/20261204_payroll_unit.sql untuk mengaktifkan Penggajian.</p>';return;}
function pu_url($month,$unit): string {return '?'.http_build_query(['p'=>'finance','view'=>'payroll','month'=>$month,'unit'=>$unit]);}
function pu_rp($n): string {return $n===null?'—':'Rp '.number_format((float)$n,0,',','.');}
function pu_notice(Throwable $e): string {if($e instanceof DomainException)return $e->getMessage(); $ref=substr(hash('sha256',$e->getMessage().$e->getFile().$e->getLine()),0,10); error_log('Payroll '.$ref.' '.get_class($e).' '.$e->getMessage().' '.$e->getFile().':'.$e->getLine()); return 'Proses payroll gagal ('.get_class($e).', referensi '.$ref.'). Periksa PHP error log untuk rincian teknis.';}
function pu_period_picker(string $month,string $unit): void {
    $months=[1=>'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
    ?><form id="pu-period" method="get"><input type="hidden" name="p" value="finance"><input type="hidden" name="view" value="payroll"><input type="hidden" name="unit" value="<?=e($unit)?>">
<label>Bulan<select id="pu-month" name="payroll_month_part"><?php foreach($months as $i=>$label):?><option value="<?=sprintf('%02d',$i)?>" <?=$i===(int)substr($month,5)?'selected':''?>><?=e($label)?></option><?php endforeach;?></select></label>
<label>Tahun<select id="pu-year" name="payroll_year"><?php for($y=min(2020,(int)substr($month,0,4));$y<=max((int)date('Y')+5,(int)substr($month,0,4));$y++):?><option <?=$y===(int)substr($month,0,4)?'selected':''?>><?=$y?></option><?php endfor;?></select></label><button class="primary">Terapkan</button>
</form><?php
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    try {
        bo_fin_check_token();
        if(($_POST['action']??'')==='legacy_paid') {bo_payroll_mark_paid($month,$userId);$flash='Pembayaran payroll lama tercatat.';}
        else $flash=pu_mutate($month,$unit,$_POST,$userId);
    }
    catch(Throwable $e){$flash=pu_notice($e);}
    $_SESSION['pu_flash']=$flash;header('Location: '.pu_url($month,$unit),true,303);exit;
}
$flash=$_SESSION['pu_flash']??'';unset($_SESSION['pu_flash']);
$csrf=bo_fin_token();
try {
    $state=pu_state($month,$unit); $current=(int)($state['revision']??0);
    $version=isset($_GET['rev'])?(int)$_GET['rev']:$current;
    if($version<0 || $version>$current || (!$version && $current)) throw new DomainException('Revisi tidak tersedia.');
    $snap=pu_snapshot($month,$unit,$version);
    $legacy=bo_payroll_run($month);
    $legacyLocked=in_array($legacy['status']??'',['final','paid'],true);
    $locked=$legacyLocked || !empty($state['locked']) || $version!==$current;
    $cfg=$version!==$current?$snap['config']:($state?json_decode($state['config_json'],true,512,JSON_THROW_ON_ERROR):($legacyLocked?[]:pu_default_config($month,$unit)));
    if($unit==='belitung' && !$legacyLocked) {
        if(!$locked) $cfg=pu_normalize_belitung_config($cfg);
        else {
            // View the actual immutable revision, not repaired live defaults.
            $cfg=$snap['config']??$cfg;
            foreach(['rules','special_sales','presence','components'] as $field) if(!is_array($cfg[$field]??null)) $cfg[$field]=[];
        }
    }
    $rows=$snap['rows']??[]; $t=$snap['totals']??[]; $all=[];
    if(!$locked) try { [$all,$rosterIssues]=pu_roster($month,$unit,$cfg,true); } catch(Throwable $e) { $rosterIssues=[pu_notice($e)]; }
    $events=$state?bo_exec('SELECT revision,action_key,details,actor,created_at FROM bo_pay_unit_event WHERE payroll_month=? AND unit_key=? ORDER BY id DESC',[$month,$unit])->fetchAll():[];
} catch(Throwable $e){
    echo '<link rel="stylesheet" href="assets/css/unit-payroll.css"><section class="pu"><div class="pu-top"><h1>Penggajian</h1>';
    pu_period_picker($month,$unit);
    echo '</div><nav class="tabs">';
    foreach(PU_UNITS as $key=>$label) echo '<a href="'.e(pu_url($month,$key)).'">'.e($label).'</a>';
    echo '</nav><div class="notice warning">'.e(pu_notice($e)).'</div></section>';return;
}
// Read-only live preview: never calculate or persist THP on GET.
$live=null; $financial=null; $catalogPreview=[]; $catalogNotice=''; $catalogFresh=false; $sourceErrors=$rosterIssues??[]; $sourceChanged=false; $livePeople=[]; $attendancePreview=[]; $leavePreview=[];
if(!$locked) {
    if($unit==='belitung') {
        try {
            $conn=pu_connections($unit)[$unit]??null;
            if(!$conn) throw new DomainException('Koneksi master produk Belitung belum tersedia.');
            $cacheKey=hash('sha256',$conn['system_key'].'|'.$conn['base_url']);
            $catalogPreview=pu_catalog($conn); $catalogFresh=true;
            $_SESSION['pu_catalog_cache'][$cacheKey]=['rows'=>$catalogPreview,'time'=>time()];
            $catalogNotice='Master produk otomatis dari API toko · '.count($catalogPreview).' produk.';
        } catch(Throwable $e) {
            $cached=isset($cacheKey)?($_SESSION['pu_catalog_cache'][$cacheKey]??null):null;
            $backupCatalog=$cached['rows']??$cfg['catalog']??$snap['input']['catalog']??[];
            $catalogPreview=[];
            if(is_array($backupCatalog) && $backupCatalog) try { $catalogPreview=pu_normalize_catalog(array_values($backupCatalog)); } catch(Throwable $ignored) {}
            $catalogNotice=pu_notice($e).($catalogPreview?' Katalog cadangan hanya untuk melihat, bukan menambah/mengubah item.':'');
        }
    }
    try { $financial=pu_financial_source($month,$unit); } catch(Throwable $e) { $sourceErrors[]=pu_notice($e); }
    try {
        if($unit!=='bo') $attendancePreview=bo_payroll_attendance_map($month,$unit==='dapur'?'dapur':'store');
        $leavePreview=bo_payroll_schedule_leave_map($month);
        $local=$unit==='belitung'?pu_belitung_kpi($month):[];
        $dapur=$unit==='dapur'?bo_payroll_dapur_kpi_map($month):[];
        if(!empty($dapur['errors'])) $sourceErrors=array_merge($sourceErrors,$dapur['errors']);
        foreach($all as $id=>$r) {
            $r['points']=$unit==='belitung'?($local[(int)substr($id,11)]['final_score']??null):($dapur['rows'][$r['source_key']][$r['external_id']]['total_points']??null);
            if($unit==='belitung' && $r['eligible']) {
                $assessment=$local[(int)substr($id,11)]??null;
                if(!$assessment) $sourceErrors[]='KPI '.$r['name'].' belum tersedia atau bobot snapshot belum 100% pada periode '.$month.'. Periksa menu KPI Toko.';
            }
            $r['attendance_days']=$attendancePreview['rows'][(int)substr($id,11)]??null;
            $livePeople[$id]=$r;
        }
    } catch(Throwable $e) { $sourceErrors[]=pu_notice($e); }
    if($financial!==null) try {
        $live=pu_collect($month,$unit,$cfg,$financial);
        $sourceErrors=array_merge($sourceErrors,$live['issues']??[]);
        $sourceChanged=$snap && pu_json($live)!==pu_json($snap['input']);
    } catch(Throwable $e) { $sourceErrors[]=pu_notice($e); }
}
$sourceBlocked=!$locked && ($sourceChanged || $sourceErrors || !$live);
$displayRows=$rows;
if(!$locked) {
    $displayRows=[];
    foreach($all as $id=>$r) {
        if(!$r['eligible']) continue;
        $displayRows[$id]=array_merge($rows[$id]??[], $livePeople[$id]??$r, $live['people'][$id]??[]);
    }
}
$sourceInput=$locked?($snap['input']??[]):($live??[]);
$sourceGross=$locked?($snap['input']['gross']??null):($financial['gross']??null);
$sourceBranches=$locked?($snap['input']['branches']??[]):($financial['branches']??[]);
$budgetPreview=$t;
if(!$locked) {
    try { $budgetPreview=pu_live_budget($unit,$cfg,$sourceGross,$sourceBranches,$displayRows); }
    catch(Throwable $e) { $budgetPreview=[]; $sourceErrors[]=pu_notice($e); $sourceBlocked=true; }
}
$sourceBasis=$budgetPreview['basis']??null;
$unitName=PU_UNITS[$unit];$kpi=in_array($unit,['belitung','dapur'],true);$hasAdmin=$unit!=='bo';
$months=[1=>'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
$period=$months[(int)substr($month,5)].' '.substr($month,0,4);
$status=(!empty($state['paid']) && $version===$current)?'Dibayar':($legacyLocked?'Final lama':($version!==$current?'Arsip':(!empty($state['locked'])?'Final & Lock':(!empty($state['dirty'])?'Perlu hitung ulang':(!empty($state['validated_revision'])?'Tervalidasi':'Draft')))));
function pu_fields(string $action): void {
    global $csrf,$state;
    echo '<input type="hidden" name="csrf" value="'.e($csrf).'"><input type="hidden" name="action" value="'.e($action).'"><input type="hidden" name="generation" value="'.(int)($state['generation']??0).'">';
}
function pu_button(string $target,string $title,bool $disabled=false): void {echo '<button type="button" data-open="'.e($target).'"'.($disabled?' disabled':'').'>'.e($title).'</button>';}
function pu_head(string $title): void {global $unitName,$period; echo '<header><div><h2>'.e($title).'</h2><small>'.e($unitName.' · '.$period).'</small></div><button type="button" data-close aria-label="Tutup">×</button></header>';}
function pu_num(string $field,string $label,$value,string $step='1',bool $pct=false): void {
    echo '<label>'.e($label).'<input type="number" min="0" '.($pct?'max="100" ':'').'step="'.e($step).'" name="'.e($field).'" value="'.e((string)$value).'" required></label>';
}
function pu_footer(bool $locked): void {echo '<footer><button type="button" data-close>Batal</button><button class="primary" '.($locked?'disabled':'').'>Simpan</button></footer>';}
function pu_metrics(array $list, string $key=""): void {foreach($list as $label=>$value) echo '<div class="metric"><small>'.e($label).'</small><strong data-live-key="'.e($key).'">'.e(pu_rp($value)).'</strong></div>';}
?>
<link rel="stylesheet" href="assets/css/unit-payroll.css">
<section class="pu" id="pu" data-month="<?=e($month)?>" data-unit="<?=e($unit)?>">
<div class="pu-top"><div><h1>Penggajian</h1><small>Perhitungan dan pengelolaan gaji pegawai</small></div>
<?php pu_period_picker($month,$unit);?></div>
<div class="period">Periode aktif <b><?=e($period)?></b><span class="pill"><?=e($status)?></span><?php if($version):?>Revisi <?=$version?><?php endif;?></div>
<nav class="tabs"><?php foreach(PU_UNITS as $key=>$label):?><a <?=$key===$unit?'aria-current="page"':''?> href="<?=e(pu_url($month,$key))?>"><?=e($label)?></a><?php endforeach;?></nav>
<?php if($flash):?><div class="notice" role="status"><?=e($flash)?></div><?php endif;?>
<?php if($legacy):?><details class="panel" <?=$legacyLocked?'open':''?>><summary>Arsip payroll lama · <?=e($legacy['status'])?></summary><div class="inside">
<?php if($legacy['status']==='final'):?><form method="post"><?php pu_fields('legacy_paid');?><button data-confirm="Tandai payroll lama sudah dibayar?">Tandai dibayar</button></form><?php endif;?>
<?php foreach(bo_payroll_versions($month) as $v):?><a href="payroll_version.php?month=<?=e($month)?>&amp;version=<?=(int)$v['version_no']?>">Arsip v<?=(int)$v['version_no']?></a> <?php endforeach;?>
<?php foreach($legacy['items'] as $it):?><p><?=e($it['employee_name_snapshot'])?> · <?=e(pu_rp($it['take_home']))?> <a href="payroll_slip.php?<?=e(http_build_query(['month'=>$month,'assignment_id'=>$it['assignment_id'],'bo_user_id'=>$it['bo_user_id']]))?>">Slip lama</a></p><?php endforeach;?></div></details><?php endif;?>
<?php if(!$legacyLocked):?>
<?php if(!$locked):?><div class="notice">Data sumber aktual · <?=e(date('d/m/Y H:i'))?>. Anggaran aktual; THP tetap mengikuti revisi tersimpan.<?php if($sourceChanged):?> Data sumber berubah; Hitung Ulang dan validasi kembali.<?php endif;?></div>
<?php if($unit==='belitung' && !$catalogFresh && $catalogNotice):?><div class="notice"> <?=e($catalogNotice)?> Kegagalan katalog tidak menghalangi perhitungan berdasarkan aturan dan omzet manual tersimpan.</div><?php endif;?>
<?php if(($live['sources']['belitung_daily_method']??null)==='proportional_manual'):?><div class="notice">Rincian produk harian tidak tersedia atau katalog belum dapat dibaca. Omzet produk khusus manual dialokasikan proporsional terhadap omzet harian terverifikasi.</div><?php endif;?>
<?php foreach(array_unique($sourceErrors) as $error):?><div class="notice warning"><?=e($error)?> · Data tidak dianggap nol.</div><?php endforeach;?><?php endif;?>
<div class="metrics"><?php
$metrics=match($unit){
 'belitung'=>['Omset total'=>'gross','Omset reguler'=>'basis','Anggaran gaji'=>'budget','Insentif KPI'=>'pool','Insentif produk khusus'=>'special','Anggaran admin'=>'admin'],
 'bangka'=>['Omset total'=>'gross','Anggaran gaji'=>'budget','Sisa insentif'=>'pool','Anggaran admin'=>'admin'],
 'dapur'=>['Omset Dapur'=>'gross','Basis omset Dapur'=>'basis','Anggaran gaji'=>'budget','Tenaga harian'=>'casual','Insentif KPI'=>'pool','Anggaran admin'=>'admin'],
 'bo'=>['Anggaran BO'=>'budget','Sisa insentif'=>'pool']};
if($unit==='bo')pu_metrics(['Omset Belitung'=>$sourceBranches['belitung']??null,'Omset Bangka'=>$sourceBranches['bangka']??null]);
foreach($metrics as $label=>$key) pu_metrics([$label=>match($key){'gross'=>$sourceGross,'basis'=>$sourceBasis,default=>$budgetPreview[$key]??null}],$key);?></div>
<?php if(!$snap):?><p class="notice">Periode ini belum dihitung. Periksa pengaturan lalu pilih Hitung Ulang.</p><?php endif;?>
<?php if($snap && $snap['errors']):?><details class="panel warning"><summary><?=count($snap['errors'])?> hal perlu diperiksa sebelum finalisasi</summary><ul><?php foreach($snap['errors'] as $error):?><li><?=e($error)?></li><?php endforeach;?></ul></details><?php endif;?>
<div class="panels">
<details open class="panel responsive"><summary>Pengaturan Anggaran Gaji</summary><div class="inside">
<?php pu_button('budget','Edit anggaran',$locked);?><dl>
<?php if($unit==='bo'):foreach(['belitung','bangka'] as $region):?><dt>BO <?=ucfirst($region)?></dt><dd><?=e((string)($cfg[$region]??'Belum diatur'))?> %</dd><?php endforeach;else:?><dt>Persentase gaji</dt><dd><?=e((string)$cfg['rate'])?> %</dd><dt>Persentase admin</dt><dd><?=e((string)$cfg['admin'])?> %</dd><?php endif;?>
<?php foreach(['base'=>'Total gaji pokok','overtime'=>'Total lembur','pool'=>'Sisa insentif','deficit'=>'Defisit anggaran','left_pool'=>'Insentif belum dialokasikan'] as $key=>$label):?><dt><?=e($label)?></dt><dd data-live-key="<?=e($key)?>"><?=pu_rp($key==='left_pool'?($t[$key]??null):($budgetPreview[$key]??null))?></dd><?php endforeach;?></dl></div></details>
<?php if($unit==='belitung'):?><details open class="panel responsive"><summary>Insentif Produk Khusus</summary><div class="inside"><div class="actions">
<?php pu_button('rules','Edit Item / Tambah',$locked);?></div>
<?php if(!$locked):?><form method="post" id="pu-sales"><?php pu_fields('special_sales');?><p><small>Masukkan omzet bulanan manual, termasuk Kemasan. Isi 0 bila tidak ada. Preview anggaran berubah langsung; simpan sebelum Hitung Ulang.</small></p><?php endif;?>
<div class="scroll"><table class="special-table"><thead><tr><th>Produk / kategori</th><th>Omzet (Rp)</th><th>%</th><th>Insentif aktual</th></tr></thead><tbody>
<?php foreach($cfg['rules'] as $key=>$r): $amount=$cfg['special_sales'][$key]??null;?><tr><td><?=e($r['name'])?></td><td><?php if($locked):?><?=pu_rp($snap['products'][$key]['sales']??null)?><?php else:?><input class="sales-amount" data-rate="<?=e((string)$r['rate'])?>" inputmode="numeric" pattern="[0-9.]*" name="sales[<?=e($key)?>]" aria-label="<?=e('Omset '.$r['name'])?>" value="<?=$amount===null?'':number_format($amount,0,',','.')?>"><?php endif;?></td><td><?=e((string)$r['rate'])?></td><td data-line-incentive><?=pu_rp($locked?($snap['products'][$key]['incentive']??null):($amount===null?null:pu_percent($amount,$r['rate'])))?></td></tr><?php endforeach;?></tbody><tfoot><tr><th>Total</th><td data-sales-total><?=pu_rp($locked?array_sum(array_column($snap['products']??[],'sales')):(count(array_intersect_key($cfg['special_sales'],$cfg['rules']))===count($cfg['rules'])?array_sum(array_intersect_key($cfg['special_sales'],$cfg['rules'])):null))?></td><td></td><td data-live-key="special"><?=pu_rp($budgetPreview['special']??null)?></td></tr></tfoot></table></div>
<?php if(!$locked):?><div class="actions sales-footer"><button class="primary">Simpan Perubahan</button></div></form><?php endif;?></div></details><?php endif;?></div>
<details class="panel" open><summary>Rincian Gaji Pegawai</summary><div class="inside"><div class="actions">
<?php pu_button('components','Komponen Gaji',$locked);if($hasAdmin)pu_button('admin_split','Pembagian Admin',$locked);if(!$kpi)pu_button('incentive_split','Pembagian Insentif',$locked);
if($kpi)pu_button('kpi','Lihat KPI', $locked && !$snap);if($unit==='belitung')pu_button('presence','Kehadiran harian',$locked); if(!$locked && $unit!=='bo')pu_button('attendance_live','Absensi SDM');?></div>
<?php if(!$locked && !$snap):?><div class="notice">Belum ada revisi perhitungan. Periksa data sumber, simpan perubahan, lalu tekan Hitung Ulang. Jika gagal, lihat pesan di atas.</div><?php endif;?><?php if(!$locked):?><p>Nama, komponen gaji dan KPI: data aktual. Insentif dan THP: revisi terakhir, belum dihitung jika kosong.</p><?php endif;?><div class="scroll"><table class="employees"><thead><tr><th class="wide">No</th><th>Nama pegawai</th><th class="wide">Jabatan</th>
<?php $cols=['base'=>'Gaji pokok']; if($kpi)$cols['points']='KPI';$cols+=array_diff_key(PU_FIELDS,['base'=>true]);$cols['regular']=$kpi?'Insentif KPI':'Insentif reguler';if($unit==='belitung')$cols+=['special'=>'Produk khusus','incentive'=>'Total insentif'];if($hasAdmin)$cols['admin']='Admin';$cols['thp']='THP';
foreach($cols as $key=>$label):?><th class="<?=in_array($key,['admin','thp'],true)?'':'wide'?>"><?=e($label)?></th><?php endforeach;?></tr></thead>
<tbody><?php $i=0;foreach($displayRows as $id=>$r):?><tr><td class="wide"><?=++$i?></td><td><button type="button" class="name" data-detail="<?=e($id)?>"><?=e($r['name'])?></button></td><td class="wide"><?=e($r['role'])?></td><?php foreach($cols as $key=>$label):?><td class="<?=in_array($key,['admin','thp'],true)?'':'wide'?>"><?=$key==='points'?e((string)($r[$key]??'—')):pu_rp($r[$key]??null)?></td><?php endforeach;?></tr><?php endforeach;?></tbody><tfoot><tr><td class="wide"></td><th>Total</th><td class="wide"></td><?php foreach($cols as $key=>$label):?><td class="<?=in_array($key,['admin','thp'],true)?'':'wide'?>"><?=$displayRows && count(array_filter($displayRows,fn($r)=>isset($r[$key])))===count($displayRows)?($key==='points'?array_sum(array_column($displayRows,$key)):pu_rp(array_sum(array_column($displayRows,$key)))):'—'?></td><?php endforeach;?></tr></tfoot></table></div></div></details>
<div class="bar"><form method="post"><?php pu_fields('calculate');?><button <?=$locked?'disabled':''?>>Hitung Ulang</button></form><?php pu_button('validate','Validasi',$locked);?>
<form method="post"><?php pu_fields('lock');?><button class="lock" <?=($locked || $sourceBlocked || !empty($state['dirty']) || !$version || (int)$state['validated_revision']!==$version)?'disabled':''?> data-confirm="Kunci permanen revisi penggajian ini?">Final &amp; Lock</button></form><?php pu_button('slips','Cetak Slip Gaji',!$snap);if(!empty($state['locked']) && empty($state['paid']) && $version===$current):?><form method="post"><?php pu_fields('paid');?><button data-confirm="Catat pembayaran unit untuk periode ini?">Tandai dibayar</button></form><?php endif;?></div>
<?php if($events):?><details class="panel"><summary>Riwayat revisi dan validasi</summary><div class="inside"><?php foreach($events as $ev):?><p><?=e($ev['created_at'].' · '.$ev['action_key'].' · pengguna #'.$ev['actor'])?> <?php if($ev['revision']):?><a href="<?=e(pu_url($month,$unit).'&rev='.$ev['revision'])?>">Revisi <?=(int)$ev['revision']?></a><?php endif;?>
<?php if($ev['action_key']==='validate'): $check=json_decode($ev['details'],true);?><details><summary><?=!empty($check['ok'])?'Lulus':'Belum lulus'?></summary><p><?=e($check['note']??$check['reason']??'')?></p><?php foreach($check['people']??[] as $id=>$c):?><p><?=e(($rows[$id]['name']??$id).' · THP '.pu_rp($c['thp']).' · Excel '.pu_rp($c['excel']).' · Selisih '.pu_rp($c['difference']).' · '.($c['ok']?'Lulus':implode(' ',$c['checks'])))?></p><?php endforeach;?></details><?php endif;?></p><?php endforeach;?></div></details><?php endif;?>
<?php require __DIR__.'/payroll_unit_dialogs.php';?>
<?php endif;?></section>
<script src="assets/js/unit-payroll.js?v=20261204-stability" defer></script>

