<?php
require_once __DIR__.'/../core/payroll/DapurDraft.php';

if (!bo_payroll_valid_month($month)) $month = date('Y-m');
$record = null;
$source = [];
$error = '';
$preview = null;
$legacy = false;
$url = '?p=finance&view=payroll&unit=dapur&month='.rawurlencode($month);
$csrf = bo_fin_token();

try {
 pf_draft_schema();
 pf_revision_schema();
 $record = pd_read($month);
 $legacy = pd_legacy_locked($month);
 $locked = $legacy || ($record['data']['status'] ?? '') === 'locked';
 if (!$locked) $source = pd_sources($month);
 if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!$canWrite) throw new DomainException('Perubahan payroll hanya untuk Owner dan Admin.');
  bo_fin_check_token();
  pd_apply($month, $source, $_POST);
  header('Location: '.$url, true, 303);
  exit;
 }
 if (!$locked && ($record || isset($source['sales']))) {
  $preview = PayrollRouter::engine('dapur')->calculate($record['data'] ?? ['month'=>$month, 'people'=>[]], $source);
 }
} catch (Throwable $exception) {
 error_log($exception->getMessage());
 $error = $exception instanceof DomainException ? $exception->getMessage() : 'Payroll Dapur belum tersedia. Periksa log server.';
}

$draft = $record['data'] ?? [];
$status = $draft['status'] ?? 'draft';
$locked = $legacy || $status === 'locked';
$editable = $canWrite && !$locked;
$calculation = $locked ? ($draft['calculation'] ?? null) : $preview;
$fresh = $preview && isset($source['sales'], $source['kpi'], $source['assignments'], $source['leave'], $draft['calculation']) &&
 json_encode($preview) === json_encode($draft['calculation']);
$sales = $calculation['sales'] ?? $source['sales'] ?? [];
$deductions = ['penalty'=>'Punishment','loan'=>'Kasbon','bpjs'=>'BPJS','bpjs_tk'=>'BPJS TK','tax'=>'PPh21'];
$metrics = ['total'=>$sales['net']??null] + ($calculation ?? []) + ($calculation['totals'] ?? []);
$budget = $calculation['budget'] ?? null;
$legacyDaily = array_sum($draft['legacy_daily_amounts'] ?? []);
foreach ($draft['people'] ?? [] as $person) {
 $legacyDaily += (float)($person['components']['daily_worker'] ?? 0);
}
$categoryOptions = array_diff_key($sales['groups'] ?? [], [pf_key('Kemasan')=>true]);

function pd_display($cents): string { return $cents === null ? '—' : 'Rp '.number_format($cents / 100, 2, ',', '.'); }
function pd_input($value): string { return $value === null ? '' : number_format((float)$value, 2, ',', '.'); }
function pd_fields(string $action): void {
 global $record, $month, $csrf;
 foreach (['action'=>$action,'unit_key'=>'dapur','rule_month'=>$month,'version'=>$record['version']??-1,'csrf'=>$csrf] as $key=>$value) {
  echo '<input type="hidden" name="'.e($key).'" value="'.e($value).'">';
 }
}
?>
<link rel="stylesheet" href="assets/css/unit-payroll.css?v=20261206-ui2">
<link rel="stylesheet" href="assets/css/dapur-payroll.css?v=2">
<section class="pf dapur-payroll">
 <div class="page-title"><div><h1>Penggajian</h1><div class="muted">Perhitungan dan pengelolaan gaji pegawai</div></div>
  <form method="get" class="filters">
   <input type="hidden" name="p" value="finance"><input type="hidden" name="view" value="payroll"><input type="hidden" name="unit" value="dapur">
   <div><label for="pd-period">Periode</label><input id="pd-period" name="month" type="month" value="<?=e($month)?>" required></div><button class="btn primary">Terapkan</button>
  </form>
 </div>
 <div class="pf-period"><span>Periode aktif: <strong><?=e(date('m/Y',strtotime($month.'-01')))?></strong></span>
  <span class="badge warn"><?=e($legacy?'Arsip lama terkunci':(['draft'=>'Draft bulanan · Perhitungan THP','calculated'=>'Dihitung','validated'=>'Tervalidasi','locked'=>'Terkunci'][$status]))?></span>
 </div>
 <nav class="pf-tabs">
  <a class="btn" href="?p=finance&view=payroll&month=<?=e($month)?>">Adena Belitung</a>
  <a class="btn" href="?p=finance&view=payroll&unit=bangka&month=<?=e($month)?>">Adena Pangkal Pinang</a>
  <a class="btn primary" aria-current="page" href="<?=e($url)?>">Dapur</a>
  <button class="btn" disabled>Back Office</button>
 </nav>
 <?php if ($error): ?><p class="alert warn"><?=e($error)?></p><?php endif; ?>
 <?php foreach ($source['errors'] ?? [] as $message): ?><p class="alert warn"><?=e($message)?></p><?php endforeach; ?>
 <div class="pf-metrics">
  <?php foreach (['total'=>'Omset Total','regular'=>'Omset Reguler','budget'=>'Anggaran Gaji','pool'=>'Insentif KPI','special'=>'Insentif Khusus','admin'=>'Anggaran Admin'] as $key=>$label):
   $value = $key === 'pool' && isset($metrics['remaining']) ? max(0, $metrics['remaining']) : ($metrics[$key] ?? null); ?>
   <div class="card metric"><span class="pf-metric-mark" aria-hidden="true"></span><div class="label"><?=e($label)?></div><div class="value" data-pd-total="<?=e($key)?>"><?=pd_display($value)?></div></div>
  <?php endforeach; ?>
 </div>
 <div class="pf-budget-grid">
  <div class="card section">
   <h3>Pengaturan Anggaran Gaji</h3>
   <p>Omset reguler: <strong><?=pd_display($metrics['regular']??null)?></strong></p>
   <?php if ($record && $editable): ?>
    <form method="post"><?php pd_fields('budget'); ?>
     <label>Persentase anggaran gaji (%) <input name="budget_rate" inputmode="decimal" data-pd-money value="<?=e(pd_input($draft['budget_rate']??0))?>"></label>
     <label>Persentase admin (%) <input name="admin_rate" inputmode="decimal" data-pd-money value="<?=e(pd_input($draft['admin_rate']??0))?>"></label>
     <button class="btn primary">Terapkan</button>
    </form>
   <?php endif; ?>
   <p>Anggaran gaji: <strong><?=pd_display($budget)?></strong></p>
   <p>Total gaji pokok: <strong data-pd-total="base"><?=pd_display($metrics['base']??null)?></strong></p>
   <p>Lembur: <strong data-pd-total="overtime"><?=pd_display($metrics['overtime']??null)?></strong></p>
   <p>Sisa untuk insentif KPI: <strong data-pd-total="remaining"><?=pd_display($budget===null?null:max(0,$metrics['remaining']))?></strong></p>
   <p>Anggaran admin: <strong><?=pd_display($metrics['admin']??null)?></strong></p>
   <?php if ($sales): ?><button class="btn" type="button" data-pd-dialog="pd-sales">Rincian Omset</button><?php endif; ?>
  </div>
   <div class="card section">
    <h3>Insentif Kategori Khusus</h3>
    <p class="muted">Periode <?=e($month)?></p>
    <?php if ($record && $editable && $categoryOptions): ?>
     <form method="post"><?php pd_fields('category_save'); ?>
      <label for="pd-category-search">Cari kategori</label>
      <input type="search" id="pd-category-search" placeholder="Cari kategori">
      <select name="category" id="pd-category" aria-label="Kategori insentif" required>
       <option value="">Pilih kategori</option>
       <?php foreach ($categoryOptions as $key=>$group): ?><option value="<?=e($key)?>"><?=e($group['name'])?></option><?php endforeach; ?>
      </select>
      <input name="rate" data-pd-money inputmode="decimal" aria-label="Persentase kategori" placeholder="Persentase">
      <button class="btn primary">Simpan kategori (+ tambah / ubah)</button>
     </form>
    <?php endif; ?>
    <div class="table-wrap"><table>
     <thead><tr><th>Kategori</th><th>Omset</th><th>Persentase</th><th>Insentif</th><th>Aksi</th></tr></thead>
     <tbody><?php foreach ($draft['special_rates'] ?? [] as $key=>$rate): $group = $sales['groups'][$key] ?? []; ?>
      <tr><th scope="row"><?=e($group['name']??$key)?></th><td><?=pd_display($group['sales']??null)?></td>
       <td><?=e(pd_input($rate))?>%</td><td><?=pd_display($group['incentive']??null)?></td>
       <td><?php if ($editable): ?><form method="post"><?php pd_fields('category_remove'); ?>
        <input type="hidden" name="category" value="<?=e($key)?>"><button class="btn">Hapus &amp; simpan</button>
       </form><?php endif; ?></td></tr>
     <?php endforeach; ?></tbody>
    </table></div>
   </div>
 </div>
 <?php if (!$record && $editable): ?><form method="post"><?php pd_fields('init'); ?><button class="btn primary">Buat Draft Bulanan</button></form><?php endif; ?>
 <?php if ($record): ?>
  <div class="card section">
   <h3>Uang Anak Harian</h3>
   <?php if ($editable && $legacyDaily > 0): ?>
    <p class="alert warn">Catatan lama <?=pd_display((int)round($legacyDaily*100))?> tersimpan di draft. Periksa penerima dan masukkan nominal yang benar ke daftar harian.</p>
   <?php endif; ?>
   <?php if ($editable): ?><form method="post"><?php pd_fields('daily_workers'); ?><?php endif; ?>
   <div class="table-wrap"><table><thead><tr><th>Nama</th><th>Nominal</th><?php if ($editable && !empty($draft['daily_workers'])): ?><th>Hapus</th><?php endif; ?></tr></thead><tbody id="pd-worker-rows">
    <?php foreach ($draft['daily_workers'] ?? [] as $index=>$worker): ?>
     <tr><?php if ($editable): ?>
      <td><input name="worker_name[<?=$index?>]" aria-label="Nama pekerja harian" maxlength="160" value="<?=e($worker['name'])?>"></td>
      <td><input name="worker_amount[<?=$index?>]" aria-label="Nominal pekerja harian" inputmode="decimal" data-pd-money value="<?=e(pd_input($worker['amount']))?>"></td>
      <td><input type="checkbox" name="remove_worker[<?=$index?>]" aria-label="Hapus <?=e($worker['name'])?>"></td>
     <?php else: ?><th scope="row"><?=e($worker['name'])?></th><td><?=pd_display((int)round($worker['amount']*100))?></td><?php endif; ?></tr>
    <?php endforeach; ?>
    <?php if ($editable): ?>
     <tr id="pd-worker-blank"><td><input name="worker_name[]" aria-label="Nama pekerja harian" maxlength="160"></td>
      <td><input name="worker_amount[]" aria-label="Nominal pekerja harian" inputmode="decimal" data-pd-money></td><?php if (!empty($draft['daily_workers'])): ?><td></td><?php endif; ?></tr>
    <?php endif; ?>
   </tbody></table></div>
   <div class="pf-payroll-toolbar">
    <?php if ($editable): ?><button class="btn" id="pd-add-worker" type="button">+ Tambah Baris</button><?php endif; ?>
    <strong>Total <output id="pd-worker-total"><?=pd_display($metrics['daily_worker']??0)?></output></strong>
    <?php if ($editable): ?><button class="btn primary">Simpan Uang Anak Harian</button><?php endif; ?>
   </div>
   <?php if ($editable): ?></form><?php endif; ?>
  </div>
  <div class="card section">
   <h3>Rincian Gaji Pegawai</h3>
   <?php if ($editable): ?>
    <div class="pd-actions"><form method="post"><?php pd_fields('sync'); ?><button class="btn">Sinkron Pegawai</button></form></div>
    <form method="post" id="pd-salaries" data-budget="<?=e($budget??'')?>" data-daily="<?=e($metrics['daily_worker']??0)?>"><?php pd_fields('save'); ?>
   <?php endif; ?>
   <div class="table-wrap"><table>
    <thead><tr><?php foreach (['Nama','Gaji Pokok','Lembur','KPI Dapur','Koefisien Absensi','KPI Efektif','Insentif KPI','Insentif Khusus','Admin',...array_values($deductions),'THP'] as $label): ?><th scope="col"><?=e($label)?></th><?php endforeach; ?></tr></thead>
    <tbody>
     <?php foreach ($draft['people'] as $id=>$person):
      $row = $calculation['rows'][$id] ?? [];
      $moneyCell = function (string $key, ?float $value, string $field) use ($editable, $person): void { ?>
       <td><?php if ($editable): ?><input data-pd-money data-pd-component="<?=e($key)?>" name="<?=e($field)?>" aria-label="<?=e($key.' '.$person['name'])?>" inputmode="decimal" value="<?=e(pd_input($value??0))?>"><?php else: ?><?=pd_display($value===null?null:(int)round(100*$value))?><?php endif; ?></td>
      <?php }; ?>
      <tr data-pd-row data-score="<?=e($row['kpi']??'')?>" data-effective="<?=e($row['effective']??'')?>" data-fixed="<?=e(($row['special']??0)+($row['admin']??0))?>">
       <th scope="row"><?=e($person['name'])?></th>
       <?php $moneyCell('base', isset($person['base_salary'])?(float)$person['base_salary']:null, "base_salary[$id]");
       $moneyCell('overtime', $person['components']['overtime']??0, "components[$id][overtime]"); ?>
       <td><?=isset($row['kpi'])?pd_input($row['kpi']):e(isset($source['kpi'][$id])?pd_input($source['kpi'][$id]):'—')?></td>
       <td><?=isset($row['coefficient'])?pd_input(100*$row['coefficient']).'%':'—'?></td>
       <td><?=isset($row['effective'])?pd_input($row['effective']):'—'?></td>
       <td data-pd-incentive><?=pd_display($row['incentive']??null)?></td>
       <td><?=pd_display($row['special']??null)?></td><td><?=pd_display($row['admin']??null)?></td>
       <?php foreach (array_keys($deductions) as $key) $moneyCell($key, $person['components'][$key]??0, "components[$id][$key]"); ?>
       <td data-pd-thp><?=pd_display($row['thp']??null)?></td>
      </tr>
     <?php endforeach; ?>
    </tbody></table></div>
    <p>Sisa insentif belum dibagikan <strong data-pd-total="unallocated"><?=pd_display($calculation['unallocated']??null)?></strong></p>
    <?php if ($editable): ?>
     <div class="pf-payroll-toolbar">
      <button class="btn" type="button" data-pd-dialog="pd-admin">Pembagian Admin</button>
      <button class="btn primary" type="submit" name="submit_action" value="save">Simpan Semua</button>
      <button class="btn" type="submit" name="submit_action" value="calculate">Hitung Ulang</button>
     </div><p id="pd-preview-note" role="status" hidden>Pratinjau diperbarui. Perubahan belum disimpan.</p>
     </form>
     <div class="pf-payroll-toolbar">
      <?php foreach (['validate'=>'Validasi','lock'=>'Final & Lock'] as $action=>$label): ?>
       <form method="post"><?php pd_fields($action); ?><button class="btn primary" data-pd-final <?=(!$fresh||$status!==($action==='lock'?'validated':'calculated'))?'disabled':''?>><?=e($label)?></button></form>
      <?php endforeach; ?>
     </div>
    <?php elseif ($locked && !$legacy && pf_is_owner()): ?>
     <form method="post"><?php pd_fields('unlock'); ?><label>Alasan Unlock <input name="reason" required maxlength="500"></label><button class="btn">Unlock</button></form>
    <?php endif; ?>
  </div>
  <?php if ($editable): ?>
   <dialog class="payroll-dialog" id="pd-admin" data-budget="<?=e($calculation['admin']??0)?>">
    <h3>Pembagian Admin</h3>
    <p>Anggaran Admin <strong><?=pd_display($calculation['admin']??0)?></strong></p>
    <form method="post"><?php pd_fields('admin'); ?>
     <div class="table-wrap"><table><thead><tr><th>Pegawai</th><th>Pilih</th><th>Persentase</th><th>Nominal</th></tr></thead><tbody>
      <?php foreach ($draft['people'] as $id=>$person): ?>
       <tr><th scope="row"><?=e($person['name'])?></th><td><input type="checkbox" name="recipient[]" value="<?=e($id)?>" aria-label="Pilih <?=e($person['name'])?>" <?=isset($draft['admin_shares'][$id])?'checked':''?>></td><td data-admin-share></td><td data-admin-amount></td></tr>
      <?php endforeach; ?>
     </tbody></table></div><button class="btn primary">Simpan Pembagian</button>
    </form><form method="dialog"><button class="btn">Tutup</button></form>
   </dialog>
  <?php endif; ?>
 <?php endif; ?>
 <?php if ($sales): ?>
  <dialog id="pd-sales">
   <h3>Omset Harian dan Koefisien Omset</h3>
   <div class="table-wrap"><table><thead><tr><th>Tanggal</th><th>Omset Neto</th><th>Koefisien</th></tr></thead><tbody>
    <?php foreach ($sales['daily'] as $date=>$amount): ?><tr><td><?=e($date)?></td><td><?=pd_display($amount)?></td><td><?=pd_input($sales['net']>0?100*$amount/$sales['net']:0)?>%</td></tr><?php endforeach; ?>
   </tbody></table></div><form method="dialog"><button class="btn">Tutup</button></form>
  </dialog>
 <?php endif; ?>
 <?php if ($calculation): ?>
  <div class="card section"><details><summary>KPI Dapur dan tanggal yang mengurangi koefisien</summary>
   <ul><?php foreach ($calculation['rows'] as $id=>$row): ?><li><?=e($draft['people'][$id]['name'])?> · <?=e($row['absence_dates']?implode(', ',$row['absence_dates']):'Tidak ada tanggal pengurangan')?></li><?php endforeach; ?></ul>
  </details></div>
 <?php endif; ?>
</section>
<script src="assets/js/dapur-payroll.js?v=3" defer></script>
