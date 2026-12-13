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
 if ($record && !$locked) $preview = PayrollRouter::engine('dapur')->calculate($record['data'], $source);
} catch (Throwable $exception) {
 error_log($exception->getMessage());
 $error = $exception instanceof DomainException ? $exception->getMessage() : 'Payroll Dapur belum tersedia. Periksa log server.';
}

$draft = $record['data'] ?? [];
$status = $draft['status'] ?? 'draft';
$locked = $legacy || $status === 'locked';
$editable = $canWrite && !$locked;
$calculation = $locked ? ($draft['calculation'] ?? null) : $preview;
$fresh = $preview && isset($draft['calculation']) && json_encode($preview) === json_encode($draft['calculation']);
$sales = $calculation['sales'] ?? $source['sales'] ?? [];
$components = ['daily_worker'=>'Uang Anak Harian','overtime'=>'Lembur','penalty'=>'Punishment','loan'=>'Kasbon','bpjs'=>'BPJS','bpjs_tk'=>'BPJS TK','tax'=>'PPh21'];
$totals = ['base'=>0,'daily_worker'=>0,'overtime'=>0];
foreach ($draft['people'] ?? [] as $person) {
 $totals['base'] += (int)round(100*(float)($person['base_salary'] ?? 0));
 foreach (['daily_worker','overtime'] as $key) $totals[$key] += (int)round(100*($person['components'][$key] ?? 0));
}
$budget = isset($sales['net'],$draft['budget_rate']) ? (int)round($sales['net']*$draft['budget_rate']/100) : null;
$remaining = $budget === null ? null : $budget - array_sum($totals);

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
<link rel="stylesheet" href="assets/css/dapur-payroll.css?v=1">
<section class="pf dapur-payroll">
 <div class="page-title"><h1>Penggajian Dapur</h1>
  <form method="get" class="filters">
   <input type="hidden" name="p" value="finance"><input type="hidden" name="view" value="payroll"><input type="hidden" name="unit" value="dapur">
   <label>Periode <input name="month" type="month" value="<?=e($month)?>" required></label><button class="btn primary">Tampilkan</button>
  </form>
 </div>
 <nav class="pf-tabs">
  <a class="btn" href="?p=finance&view=payroll&month=<?=e($month)?>">Adena Belitung</a>
  <a class="btn" href="?p=finance&view=payroll&unit=bangka&month=<?=e($month)?>">Adena Pangkal Pinang</a>
  <a class="btn primary" aria-current="page" href="<?=e($url)?>">Dapur</a>
  <button class="btn" disabled>Back Office</button>
 </nav>
 <p>Status <strong><?=e($legacy?'Arsip lama terkunci':(['draft'=>'Draft','calculated'=>'Dihitung','validated'=>'Tervalidasi','locked'=>'Terkunci'][$status]))?></strong></p>
 <?php if ($error): ?><p class="alert warn"><?=e($error)?></p><?php endif; ?>
 <?php foreach ($source['errors'] ?? [] as $message): ?><p class="alert warn"><?=e($message)?></p><?php endforeach; ?>
 <div class="pf-metrics">
  <?php foreach (['gross'=>'Omset Total','discount'=>'Pemotongan Omset','net'=>'Omset Setelah Pemotongan','budget'=>'Anggaran Gaji','base'=>'Gaji Pokok','daily_worker'=>'Uang Anak Harian','overtime'=>'Lembur','remaining'=>'Sisa Anggaran Insentif KPI'] as $key=>$label):
   $value = ($sales+$totals+['budget'=>$budget,'remaining'=>$remaining])[$key] ?? null; ?>
   <div class="card metric"><div class="label"><?=e($label)?></div><div class="value" data-pd-total="<?=e($key)?>"><?=pd_display($value)?></div></div>
  <?php endforeach; ?>
 </div>
 <?php if ($record || $sales): ?>
  <div class="card section pd-actions">
   <?php if ($record && $editable): ?>
    <form method="post"><?php pd_fields('budget'); ?>
     <label>Persentase anggaran gaji (%) <input name="budget_rate" inputmode="decimal" data-pd-money required value="<?=e(pd_input($draft['budget_rate']??null))?>"></label>
     <button class="btn primary">Terapkan</button>
    </form>
   <?php endif; ?>
   <?php if ($sales): ?><button class="btn" type="button" data-pd-dialog="pd-sales">Rincian Omset</button><?php endif; ?>
  </div>
 <?php endif; ?>
 <?php if (!$record && $editable): ?><form method="post"><?php pd_fields('init'); ?><button class="btn primary">Buat Draft Bulanan</button></form><?php endif; ?>
 <?php if ($record): ?>
  <div class="card section">
   <h3>Rincian Gaji Pegawai</h3>
   <?php if ($editable): ?>
    <div class="pd-actions"><form method="post"><?php pd_fields('sync'); ?><button class="btn">Sinkron Pegawai</button></form></div>
    <form method="post" id="pd-salaries" data-budget="<?=e($budget??'')?>"><?php pd_fields('save'); ?>
   <?php endif; ?>
   <div class="table-wrap"><table>
    <thead><tr><?php foreach (['Nama','Gaji Pokok',$components['daily_worker'],$components['overtime'],'KPI Dapur','Koefisien Omset','KPI Efektif','Insentif KPI',...array_values(array_slice($components,2)),'THP'] as $label): ?><th scope="col"><?=e($label)?></th><?php endforeach; ?></tr></thead>
    <tbody>
     <?php foreach ($draft['people'] as $id=>$person):
      $row = $calculation['rows'][$id] ?? [];
      $moneyCell = function (string $key, ?float $value, string $field) use ($editable, $person): void { ?>
       <td><?php if ($editable): ?><input required data-pd-money data-pd-component="<?=e($key)?>" name="<?=e($field)?>" aria-label="<?=e($key.' '.$person['name'])?>" inputmode="decimal" value="<?=e(pd_input($value))?>"><?php else: ?><?=pd_display($value===null?null:(int)round(100*$value))?><?php endif; ?></td>
      <?php }; ?>
      <tr data-pd-row data-score="<?=e($row['kpi']??'')?>" data-effective="<?=e($row['effective']??'')?>">
       <th scope="row"><?=e($person['name'])?></th>
       <?php $moneyCell('base', isset($person['base_salary'])?(float)$person['base_salary']:null, "base_salary[$id]");
       foreach (['daily_worker','overtime'] as $key) $moneyCell($key, $person['components'][$key]??0, "components[$id][$key]"); ?>
       <td><?=isset($row['kpi'])?pd_input($row['kpi']):e(isset($source['kpi'][$id])?pd_input($source['kpi'][$id]):'—')?></td>
       <td><?=isset($row['coefficient'])?pd_input(100*$row['coefficient']).'%':'—'?></td>
       <td><?=isset($row['effective'])?pd_input($row['effective']):'—'?></td>
       <td data-pd-incentive><?=pd_display($row['incentive']??null)?></td>
       <?php foreach (array_slice(array_keys($components),2) as $key) $moneyCell($key, $person['components'][$key]??0, "components[$id][$key]"); ?>
       <td data-pd-thp><?=pd_display($row['thp']??null)?></td>
      </tr>
     <?php endforeach; ?>
    </tbody></table></div>
    <p>Sisa insentif belum dibagikan <strong data-pd-total="unallocated"><?=pd_display($calculation['unallocated']??null)?></strong></p>
    <?php if ($editable): ?>
     <div class="pf-payroll-toolbar">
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
 <?php endif; ?>
 <?php if ($sales): ?>
  <dialog id="pd-sales">
   <h3>Omset Harian dan Koefisien Omset</h3>
   <p>Pemotongan omset <?=pd_display($sales['discount'])?></p>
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
<script src="assets/js/dapur-payroll.js?v=1" defer></script>
