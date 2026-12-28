<?php
require_once __DIR__.'/../core/OperationalSummary.php';
require_once __DIR__.'/../core/DashboardReads.php';
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
$today = new DateTimeImmutable('today', new DateTimeZone('Asia/Jakarta'));
$currentMonth = $today->modify('first day of this month');
$previousMonth = $currentMonth->modify('-1 month');
$month = $_GET['month'] ?? $currentMonth->format('Y-m');
if (!is_string($month) || !preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $month)) $month = $currentMonth->format('Y-m');

function bo_dash_date($value, DateTimeZone $timezone): ?DateTimeImmutable {
 if (!is_string($value) || !preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $value)) return null;
 $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
 return $date && $date->format('Y-m-d') === $value ? $date : null;
}

$customRequested = ($_GET['start_date'] ?? '') !== '' || ($_GET['end_date'] ?? '') !== '';
$customFrom = bo_dash_date($_GET['start_date'] ?? null, $today->getTimezone());
$customTo = bo_dash_date($_GET['end_date'] ?? null, $today->getTimezone());
$customValid = $customFrom && $customTo && $customFrom <= $customTo && strlen($customTo->modify('+1 day')->format('Y-m-d')) === 10;
$customStart = $customFrom ? $customFrom->format('Y-m-d') : $today->format('Y-m-d');
$customEnd = $customTo ? $customTo->format('Y-m-d') : $today->format('Y-m-d');
$query = $customValid ? ['start_date'=>$customStart, 'end_date'=>$customEnd] : [];
$reads = new DashboardReads();
$storeConnections = bo_connections_by_type('adena');
$kitchenConnections = bo_connections_by_type('dapur');
$summaryQuery = ['month'=>$month] + $query;
$reads->fetch(array_map(
 fn($conn) => [$conn, 'api/backoffice/dashboard_summary.php', $summaryQuery],
 array_merge($storeConnections, $kitchenConnections)
));
$stores = bo_ops_read_summaries('adena', $storeConnections, $summaryQuery, [$reads, 'get']);
$kitchens = bo_ops_read_summaries('dapur', $kitchenConnections, $summaryQuery, [$reads, 'get']);
$storeFilter = is_string($_GET['store'] ?? null) ? $_GET['store'] : '';
$branchInput = is_string($_GET['branch_id'] ?? null) ? $_GET['branch_id'] : '';
$branchId = $branchInput === '' ? null : filter_var($branchInput, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$selectedStores = array_values(array_filter($stores, fn($row)=>$storeFilter === '' || (string)$row['connection']['system_key'] === $storeFilter));
$invalidScope = (isset($_GET['store']) && !is_string($_GET['store']))
 || (isset($_GET['branch_id']) && !is_string($_GET['branch_id']))
 || $branchId === false || ($branchId !== null && ($storeFilter === '' || count($selectedStores) !== 1))
 || ($storeFilter !== '' && count($selectedStores) !== 1);

$labels = [
 'today'=>'Hari Ini', 'yesterday'=>'Kemarin', 'two_days_ago'=>'Dua Hari Lalu',
 'current_month'=>'Bulan Ini', 'previous_month'=>'Bulan Lalu', 'custom'=>'Custom',
];
$windows = [
 'today'=>[$today, $today->modify('+1 day')],
 'yesterday'=>[$today->modify('-1 day'), $today],
 'two_days_ago'=>[$today->modify('-2 days'), $today->modify('-1 day')],
 'current_month'=>[$currentMonth, $currentMonth->modify('+1 month')],
 'previous_month'=>[$previousMonth, $currentMonth],
 'custom'=>$customValid ? [$customFrom, $customTo->modify('+1 day')] : [],
];
foreach ($windows as &$window) $window = array_map(fn($date)=>$date->format('Y-m-d'), $window);
unset($window);

function bo_dash_revenue_request(DashboardReads $reads, array $row, array $query): array {
 $response = $reads->get($row['connection'], 'api/backoffice/dashboard_summary.php', $query + ['view'=>'revenue']);
 $code = (int)($response['status_code'] ?? 0);
 $ok = !empty($response['ok']) && $code >= 200 && $code < 300;
 return array_replace($row, ['ok'=>$ok, 'data'=>$ok ? bo_ops_payload($response) : [],
  'message'=>(string)($response['message'] ?? 'HTTP '.$code), 'requested_month'=>$query['month']]);
}

$revenueRows = [];
$revenueErrors = [];
foreach ($invalidScope ? [] : $selectedStores as $row) {
 $row['requested_month'] = $month;
 if ($branchId !== null && $row['ok']) $row = bo_dash_revenue_request($reads, $row, ['month'=>$month, 'branch_id'=>$branchId] + $query);
 if (!$row['ok'] && $branchId !== null) $revenueErrors[] = $row['name'].': '.$row['message'];
 $metrics = [];
 foreach ($windows as $key=>$bounds) {
  $metric = bo_ops_revenue_period($row, $key, $bounds, $branchId);
  if ($branchId === null && $row['ok'] && !array_key_exists('revenue_periods', $row['data'])
      && $metric['status'] === 'missing' && in_array($key, ['current_month','previous_month'], true)) {
   $target = substr($bounds[0], 0, 7);
   $source = $target === $month ? $row : bo_dash_revenue_request($reads, $row, ['month'=>$target]);
   $metric = bo_ops_revenue_period($source, 'current_month', $bounds);
  }
  $metrics[$key] = $metric;
 }
 $revenueRows[] = ['name'=>$row['name'], 'periods'=>$metrics];
}
$revenueTotals = [];
foreach ($windows as $key=>$bounds) {
 $revenueTotals[$key] = bo_ops_combine_revenue(array_map(fn($row)=>$row['periods'][$key], $revenueRows));
}
$boExpenseTotal=0.0;$boPaymentPending=0.0;$monthStart=$month.'-01';$monthEnd=date('Y-m-d',strtotime($monthStart.' +1 month'));
try{$st=bo_exec('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=\'bo_expenses\'');if((int)$st->fetchColumn()>0){$st=bo_exec("SELECT COALESCE(SUM(amount),0) FROM bo_expenses WHERE expense_date>=? AND expense_date<? AND status IN ('approved','paid') AND deleted_at IS NULL",[$monthStart,$monthEnd]);$boExpenseTotal=(float)$st->fetchColumn();}}catch(Throwable $e){}
try{$st=bo_exec('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=\'bo_payment_requests\'');if((int)$st->fetchColumn()>0){$st=bo_exec("SELECT COALESCE(SUM(amount),0) FROM bo_payment_requests WHERE request_date>=? AND request_date<? AND status IN ('draft','submitted','approved') AND deleted_at IS NULL",[$monthStart,$monthEnd]);$boPaymentPending=(float)$st->fetchColumn();}}catch(Throwable $e){}

function bo_dash_metric(array $data,array $paths,$default=0): float { return bo_ops_num(bo_ops_first($data,$paths,$default)); }
function bo_dash_card(string $title,string $value,string $sub=''): string { return '<div class="card metric"><div class="label">'.e($title).'</div><div class="value">'.$value.'</div>'.($sub!==''?'<div class="sub">'.e($sub).'</div>':'').'</div>'; }
function bo_dash_store_metrics(array $u): array {
 $d=$u['data'];
 [$sales, , $salesStatus] = bo_ops_legacy_revenue($u, 'current_month', [$u['requested_month'].'-01'], false);
 return [
  'sales_month'=>is_numeric($sales) ? (float)$sales : 0.0,
  'sales_month_complete'=>$salesStatus === 'ok' && is_numeric($sales),
  'products'=>bo_dash_metric($d,['active_products','products']),
  'employees'=>bo_dash_metric($d,['employees_count','employee_count']),
  'prod_batches'=>bo_dash_metric($d,[['production','batches_today'],'productions_today']),
  'prod_qty'=>bo_dash_metric($d,[['production','qty_today'],'production_qty_today']),
  'dist_pending'=>bo_dash_metric($d,[['distribution','pending'],'pending_distributions']),
  'dist_received'=>bo_dash_metric($d,[['distribution','received'],'distribution_received']),
  'dist_returned'=>bo_dash_metric($d,[['distribution','returned'],'distribution_returned']),
  'dist_failed'=>bo_dash_metric($d,[['distribution','failed'],'distribution_failed']),
  'kpi_avg'=>bo_dash_metric($d,[['kpi','average_score']]),
  'kpi_assessed'=>bo_dash_metric($d,[['kpi','assessed_count']]),
  'kpi_unassessed'=>bo_dash_metric($d,[['kpi','unassessed_count']]),
  'purchases'=>bo_dash_metric($d,[['finance','purchase_external'],'purchase_total_month']),
  'expenses'=>bo_dash_metric($d,[['finance','expense_total'],'expense_total_month']),
  'profit'=>bo_dash_metric($d,[['finance','estimated_cash_profit'],'estimated_profit_month']),
 ];
}
function bo_dash_kitchen_metrics(array $u): array {
 $d=$u['data'];return [
  'prod_batches'=>bo_dash_metric($d,['productions_today',['production','batches_today']]),
  'prod_qty'=>bo_dash_metric($d,['production_qty_today',['production','qty_today']]),
  'products'=>bo_dash_metric($d,['active_finished_products','finished_products']),
  'employees'=>bo_dash_metric($d,['employees_count']),
  'dist_pending'=>bo_dash_metric($d,['pending_distributions',['distribution','sent']]),
  'dist_received'=>bo_dash_metric($d,[['distribution','received']]),
  'dist_returned'=>bo_dash_metric($d,[['distribution','cancelled']]),
  'dist_failed'=>bo_dash_metric($d,[['distribution','failed']]),
  'direct_month'=>bo_dash_metric($d,[['sales_month','direct_revenue']]),
  'distribution_value'=>bo_dash_metric($d,['kitchen_revenue_month','dapur_omset_month']),
  'kpi_points'=>bo_dash_metric($d,[['kpi','total_points']]),
  'kpi_avg'=>bo_dash_metric($d,[['kpi','average_points']]),
  'purchases'=>bo_dash_metric($d,[['finance','purchase_total'],'purchase_total_month']),
  'expenses'=>bo_dash_metric($d,[['finance','expense_total'],'expense_total_month']),
 ];
}
$storeRows=[];$kitchenRows=[];$errors=[];
foreach($stores as $u){$u['requested_month']=$month;if(!$u['ok']){$errors[]=$u['name'].': '.$u['message'];continue;}$storeRows[]=['name'=>$u['name'],'m'=>bo_dash_store_metrics($u)];}
foreach($kitchens as $u){if(!$u['ok']){$errors[]=$u['name'].': '.$u['message'];continue;}$kitchenRows[]=['name'=>$u['name'],'m'=>bo_dash_kitchen_metrics($u)];}
$tot=['sales_month'=>0,'store_employees'=>0,'kitchen_employees'=>0,'store_prod_batches'=>0,'store_prod_qty'=>0,'kitchen_prod_batches'=>0,'kitchen_prod_qty'=>0,'dist_pending'=>0,'dist_received'=>0,'dist_returned'=>0,'dist_failed'=>0,'store_purchases'=>0,'store_expenses'=>0,'kitchen_purchases'=>0,'kitchen_expenses'=>0,'store_profit'=>0,'store_kpi_assessed'=>0,'store_kpi_unassessed'=>0,'store_kpi_weighted'=>0,'kpi_store_employee_base'=>0,'kitchen_points'=>0];
foreach($storeRows as $r){$m=$r['m'];$tot['sales_month']+=$m['sales_month'];$tot['store_employees']+=$m['employees'];$tot['store_prod_batches']+=$m['prod_batches'];$tot['store_prod_qty']+=$m['prod_qty'];$tot['dist_pending']+=$m['dist_pending'];$tot['dist_received']+=$m['dist_received'];$tot['dist_returned']+=$m['dist_returned'];$tot['dist_failed']+=$m['dist_failed'];$tot['store_purchases']+=$m['purchases'];$tot['store_expenses']+=$m['expenses'];$tot['store_profit']+=$m['profit'];$tot['store_kpi_assessed']+=$m['kpi_assessed'];$tot['store_kpi_unassessed']+=$m['kpi_unassessed'];$tot['store_kpi_weighted']+=$m['kpi_avg']*$m['kpi_assessed'];$tot['kpi_store_employee_base']+=$m['kpi_assessed'];}
foreach($kitchenRows as $r){$m=$r['m'];$tot['kitchen_employees']+=$m['employees'];$tot['kitchen_prod_batches']+=$m['prod_batches'];$tot['kitchen_prod_qty']+=$m['prod_qty'];$tot['dist_pending']+=$m['dist_pending'];$tot['dist_received']+=$m['dist_received'];$tot['dist_returned']+=$m['dist_returned'];$tot['dist_failed']+=$m['dist_failed'];$tot['kitchen_purchases']+=$m['purchases'];$tot['kitchen_expenses']+=$m['expenses'];$tot['kitchen_points']+=$m['kpi_points'];}
$kitchenSales = [];
$kitchenRevenueRows = [];
foreach (['today','yesterday','two_days_ago','current_month','custom'] as $key) {
 $bounds = $key === 'current_month' ? [$month.'-01', $monthEnd] : $windows[$key];
 $metrics = [];
 foreach ($kitchens as $row) {
  $metric = bo_ops_revenue_period($row + ['requested_month'=>$month], $key, $bounds, null, true);
  $metrics[] = $metric;
  $connectionKey = (string)$row['connection']['system_key'];
  $kitchenRevenueRows[$connectionKey]['name'] = $row['name'];
  $kitchenRevenueRows[$connectionKey]['periods'][$key] = $metric;
 }
 $kitchenSales[$key] = bo_ops_combine_revenue($metrics);
}

function bo_dash_revenue_note(array $metric, bool $showTransactions = true): string {
 return match ($metric['status']) {
  'missing' => 'Data belum tersedia',
  'error' => 'Gagal membaca sumber',
  'partial' => 'Subtotal data tersedia'.($showTransactions ? ' · '.$metric['transactions'].' transaksi tersedia' : ''),
  default => $showTransactions ? $metric['transactions'].' transaksi' : '',
 };
}
function bo_dash_revenue_money(float $amount): string {
 return 'Rp'.number_format($amount, floor($amount) === $amount ? 0 : 2, ',', '.');
}

$storeDistPending=array_sum(array_map(static fn($r)=>(float)$r['m']['dist_pending'],$storeRows));
$storeDistReceived=array_sum(array_map(static fn($r)=>(float)$r['m']['dist_received'],$storeRows));
$storeDistReturned=array_sum(array_map(static fn($r)=>(float)$r['m']['dist_returned'],$storeRows));
$storeDistFailed=array_sum(array_map(static fn($r)=>(float)$r['m']['dist_failed'],$storeRows));
$kitchenDistPending=array_sum(array_map(static fn($r)=>(float)$r['m']['dist_pending'],$kitchenRows));
$kitchenDistReceived=array_sum(array_map(static fn($r)=>(float)$r['m']['dist_received'],$kitchenRows));
$kitchenDistFailed=array_sum(array_map(static fn($r)=>(float)$r['m']['dist_failed'],$kitchenRows));
$avgStoreKpi=$tot['kpi_store_employee_base']>0?$tot['store_kpi_weighted']/$tot['kpi_store_employee_base']:0;
$estimatedGroupIncomplete = count($storeRows) !== count($stores) || count($kitchenRows) !== count($kitchens) || !$storeRows;
foreach ($storeRows as $row) $estimatedGroupIncomplete = $estimatedGroupIncomplete || !$row['m']['sales_month_complete'];
$estimatedGroupProfit=$tot['sales_month']-$tot['store_purchases']-$tot['kitchen_purchases']-$tot['store_expenses']-$tot['kitchen_expenses']-$boExpenseTotal;
?>
<style>
.dashboard-section{margin-top:22px}.dashboard-section h2{margin:0 0 10px}.unit-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px}.unit-card h3{margin:0 0 10px}.unit-stat{display:flex;justify-content:space-between;gap:14px;padding:7px 0;border-bottom:1px solid #eef2f7}.unit-stat:last-child{border-bottom:0}.unit-stat span{color:#64748b}.unit-stat strong{text-align:right}.dashboard-note{font-size:12px;color:#64748b;margin-top:8px}.metric .value{font-size:1.55rem}.section-head{display:flex;justify-content:space-between;align-items:end;gap:12px;flex-wrap:wrap}
</style>
<div class="page-title"><div><h1>Dashboard</h1><div class="muted">Ringkasan per cabang toko, dapur, KPI, produksi, distribusi, dan keuangan.</div></div><form class="filters" method="get"><input type="hidden" name="p" value="dashboard"><?php if ($storeFilter !== ''): ?><input type="hidden" name="store" value="<?=e($storeFilter)?>"><?php endif; ?>
<?php if ($branchInput !== ''): ?><input type="hidden" name="branch_id" value="<?=e($branchInput)?>"><?php endif; ?>
<?php if ($customValid): ?><input type="hidden" name="start_date" value="<?=e($customStart)?>"><input type="hidden" name="end_date" value="<?=e($customEnd)?>"><?php endif; ?>
<div><label>Periode</label><input type="month" name="month" value="<?=e($month)?>"></div><div><button class="btn primary">Tampilkan</button></div></form></div>

<section class="dashboard-section">
 <div class="section-head"><h2>Omset Toko</h2><a class="btn" href="?p=sales&amp;start_date=<?=e($customStart)?>&amp;end_date=<?=e($customEnd)?>">Lihat Penjualan</a></div>
 <form class="filters card" method="get">
  <input type="hidden" name="p" value="dashboard">
  <input type="hidden" name="month" value="<?=e($month)?>">
  <div><label for="revenue-store">Toko</label><select id="revenue-store" name="store">
   <option value="">Semua toko</option>
   <?php foreach ($stores as $row): $key = (string)$row['connection']['system_key']; ?>
    <option value="<?=e($key)?>" <?=$key === $storeFilter ? 'selected' : ''?>><?=e($row['name'])?></option>
   <?php endforeach; ?>
  </select></div>
  <div><label for="revenue-branch">ID Cabang</label><input id="revenue-branch" type="number" min="1" name="branch_id" value="<?=e($branchInput)?>"></div>
  <div><label for="revenue-start">Custom dari</label><input id="revenue-start" type="date" name="start_date" value="<?=e($customRequested ? $customStart : '')?>"></div>
  <div><label for="revenue-end">Sampai</label><input id="revenue-end" type="date" name="end_date" value="<?=e($customRequested ? $customEnd : '')?>"></div>
  <div><button class="btn primary">Terapkan</button></div>
 </form>
 <?php if ($customRequested && !$customValid): ?><div class="alert danger">Isi kedua tanggal custom dengan rentang yang valid.</div><?php endif; ?>
 <?php if ($invalidScope): ?><div class="alert danger">Pilih satu toko aktif untuk filter ID cabang.</div><?php endif; ?>
 <?php foreach ($revenueErrors as $message): ?><div class="alert danger"><?=e($message)?></div><?php endforeach; ?>
 <div class="grid section">
  <?php foreach ($revenueTotals as $key=>$metric): ?>
   <?=bo_dash_card('Omset '.$labels[$key], bo_dash_revenue_money($metric['revenue']), bo_dash_revenue_note($metric).($key === 'custom' && $customValid ? ' · '.$customStart.' s.d. '.$customEnd : ''))?>
  <?php endforeach; ?>
 </div>
 <div class="unit-grid section">
  <?php foreach ($revenueRows as $row): ?>
   <div class="card unit-card">
    <h3><?=e($row['name'])?><?=$branchId === null ? '' : ' · Cabang '.e((string)$branchId)?></h3>
    <?php foreach ($row['periods'] as $key=>$metric): ?>
     <div class="unit-stat"><span><?=e($labels[$key])?></span><strong><?=bo_dash_revenue_money($metric['revenue'])?><br><small><?=e(bo_dash_revenue_note($metric))?></small></strong></div>
    <?php endforeach; ?>
   </div>
  <?php endforeach; ?>
 </div>
</section>
<section class="dashboard-section"><div class="section-head"><h2>Omset Dapur</h2><a class="btn" href="?p=sales&source=dapur&start_date=<?=e($customStart)?>&end_date=<?=e($customEnd)?>">Lihat Penjualan Dapur</a></div><div class="grid">
<?php foreach ($kitchenSales as $key=>$metric): ?>
 <?=bo_dash_card('Omset Dapur '.($key === 'current_month' ? $month : $labels[$key]), bo_dash_revenue_money($metric['revenue']), bo_dash_revenue_note($metric, false))?>
<?php endforeach; ?>
</div>
<div class="unit-grid section">
 <?php foreach ($kitchenRevenueRows as $row): ?>
  <div class="card unit-card">
   <h3><?=e($row['name'])?></h3>
   <?php foreach ($row['periods'] as $key=>$metric): ?>
    <div class="unit-stat"><span><?=e($key === 'current_month' ? $month : $labels[$key])?></span>
     <strong><?=bo_dash_revenue_money($metric['revenue'])?>
      <?php if ($metric['status'] !== 'ok'): ?><br><small><?=e(bo_dash_revenue_note($metric, false))?></small><?php endif; ?>
     </strong>
    </div>
   <?php endforeach; ?>
  </div>
 <?php endforeach; ?>
</div>
</section>

<section class="dashboard-section"><div class="section-head"><h2>Produksi</h2><a class="btn" href="?p=production">Detail Produksi</a></div><div class="grid">
<?=bo_dash_card('Batch Produksi Toko Hari Ini',e((int)$tot['store_prod_batches']),number_format($tot['store_prod_qty'],2,',','.').' qty')?>
<?=bo_dash_card('Batch Produksi Dapur Hari Ini',e((int)$tot['kitchen_prod_batches']),number_format($tot['kitchen_prod_qty'],2,',','.').' qty')?>
<?=bo_dash_card('Total Batch Hari Ini',e((int)($tot['store_prod_batches']+$tot['kitchen_prod_batches'])),'Toko + Dapur')?>
</div><div class="unit-grid section"><?php foreach($storeRows as $r): ?><div class="card unit-card"><h3><?=e($r['name'])?> · Produksi Toko</h3><div class="unit-stat"><span>Batch hari ini</span><strong><?=e((int)$r['m']['prod_batches'])?></strong></div><div class="unit-stat"><span>Total qty</span><strong><?=e(number_format($r['m']['prod_qty'],2,',','.'))?></strong></div><div class="unit-stat"><span>Produk/SKU</span><strong><?=e((int)$r['m']['products'])?></strong></div></div><?php endforeach; foreach($kitchenRows as $r): ?><div class="card unit-card"><h3><?=e($r['name'])?> · Produksi Dapur</h3><div class="unit-stat"><span>Batch hari ini</span><strong><?=e((int)$r['m']['prod_batches'])?></strong></div><div class="unit-stat"><span>Total qty</span><strong><?=e(number_format($r['m']['prod_qty'],2,',','.'))?></strong></div><div class="unit-stat"><span>Produk jadi aktif</span><strong><?=e((int)$r['m']['products'])?></strong></div></div><?php endforeach; ?></div></section>

<section class="dashboard-section"><div class="section-head"><h2>Distribusi</h2><a class="btn" href="?p=distribution">Detail Distribusi</a></div><div class="grid">
<?=bo_dash_card('Menunggu Konfirmasi di Toko',e((int)$storeDistPending),'Toko penerima sebagai sumber konfirmasi')?>
<?=bo_dash_card('Terkirim dari Dapur',e((int)$kitchenDistPending),'Belum berstatus diterima di dapur')?>
<?=bo_dash_card('Sudah Diterima Toko',e((int)$storeDistReceived),'Status dari host toko penerima')?>
<?=bo_dash_card('Dikembalikan oleh Toko',e((int)$storeDistReturned),'Perlu evaluasi bila berulang')?>
<?=bo_dash_card('Gagal Sinkron Dapur',e((int)$kitchenDistFailed),'Perlu ditindaklanjuti')?>
</div><div class="unit-grid section"><?php foreach($storeRows as $r): ?><div class="card unit-card"><h3><?=e($r['name'])?> · Penerimaan</h3><div class="unit-stat"><span>Menunggu konfirmasi</span><strong><?=e((int)$r['m']['dist_pending'])?></strong></div><div class="unit-stat"><span>Sudah diterima</span><strong><?=e((int)$r['m']['dist_received'])?></strong></div><div class="unit-stat"><span>Dikembalikan</span><strong><?=e((int)$r['m']['dist_returned'])?></strong></div><div class="unit-stat"><span>Gagal</span><strong><?=e((int)$r['m']['dist_failed'])?></strong></div></div><?php endforeach; foreach($kitchenRows as $r): ?><div class="card unit-card"><h3><?=e($r['name'])?> · Pengiriman</h3><div class="unit-stat"><span>Terkirim / pending</span><strong><?=e((int)$r['m']['dist_pending'])?></strong></div><div class="unit-stat"><span>Diterima toko</span><strong><?=e((int)$r['m']['dist_received'])?></strong></div><div class="unit-stat"><span>Dibatalkan</span><strong><?=e((int)$r['m']['dist_returned'])?></strong></div><div class="unit-stat"><span>Gagal sinkron</span><strong><?=e((int)$r['m']['dist_failed'])?></strong></div></div><?php endforeach; ?></div></section>

<section class="dashboard-section"><div class="section-head"><h2>Pegawai dan KPI</h2><a class="btn" href="?p=kpi&section=store_recap&month=<?=e($month)?>">Detail KPI</a></div><div class="grid">
<?=bo_dash_card('Pegawai Toko',e((int)$tot['store_employees']),'Owner tidak dihitung')?>
<?=bo_dash_card('Pegawai Dapur',e((int)$tot['kitchen_employees']),'Owner tidak dihitung')?>
<?=bo_dash_card('Rata-rata KPI Toko',e(number_format($avgStoreKpi,2,',','.')),$tot['store_kpi_assessed'].' dinilai · '.$tot['store_kpi_unassessed'].' belum')?>
<?=bo_dash_card('Total Poin KPI Dapur',e(number_format($tot['kitchen_points'],2,',','.')),'Berbasis kegiatan')?>
</div><div class="unit-grid section"><?php foreach($storeRows as $r): ?><div class="card unit-card"><h3><?=e($r['name'])?></h3><div class="unit-stat"><span>Jumlah pegawai</span><strong><?=e((int)$r['m']['employees'])?></strong></div><div class="unit-stat"><span>Rata-rata KPI</span><strong><?=e(number_format($r['m']['kpi_avg'],2,',','.'))?></strong></div><div class="unit-stat"><span>Sudah / belum dinilai</span><strong><?=e((int)$r['m']['kpi_assessed'])?> / <?=e((int)$r['m']['kpi_unassessed'])?></strong></div></div><?php endforeach; foreach($kitchenRows as $r): ?><div class="card unit-card"><h3><?=e($r['name'])?></h3><div class="unit-stat"><span>Jumlah pegawai</span><strong><?=e((int)$r['m']['employees'])?></strong></div><div class="unit-stat"><span>Total poin KPI</span><strong><?=e(number_format($r['m']['kpi_points'],2,',','.'))?></strong></div><div class="unit-stat"><span>Rata-rata poin</span><strong><?=e(number_format($r['m']['kpi_avg'],2,',','.'))?></strong></div></div><?php endforeach; ?></div></section>

<section class="dashboard-section"><div class="section-head"><h2>Keuangan dan Estimasi Profit</h2><a class="btn" href="?p=finance&view=summary&month=<?=e($month)?>">Ringkasan Keuangan</a></div><div class="grid">
<?=bo_dash_card('Total Pembelian Eksternal',money_id($tot['store_purchases']+$tot['kitchen_purchases']),'Toko + pembelian bahan baku dapur')?>
<?=bo_dash_card('Pengeluaran Toko + Dapur',money_id($tot['store_expenses']+$tot['kitchen_expenses']),'Biaya nonstok unit operasional')?>
<?=bo_dash_card('Pengeluaran Back Office',money_id($boExpenseTotal),'Pajak, konsultan, dan biaya pusat')?>
<?=bo_dash_card('Permintaan Pembayaran Pending',money_id($boPaymentPending),'Permintaan lokal Back Office; belum menjadi biaya aktual')?>
<?=bo_dash_card('Estimasi Profit Operasional',money_id($estimatedGroupProfit),$estimatedGroupIncomplete ? 'Estimasi dari data yang tersedia · sumber belum lengkap' : 'Termasuk pengeluaran pusat · payroll/HPP final belum tersedia')?>
</div><div class="unit-grid section"><?php foreach($storeRows as $r): ?><div class="card unit-card"><h3><?=e($r['name'])?> · Keuangan</h3><div class="unit-stat"><span>Omset bulan</span><strong><?=money_id($r['m']['sales_month'])?></strong></div><div class="unit-stat"><span>Pembelian eksternal</span><strong><?=money_id($r['m']['purchases'])?></strong></div><div class="unit-stat"><span>Pengeluaran</span><strong><?=money_id($r['m']['expenses'])?></strong></div><div class="unit-stat"><span>Estimasi surplus</span><strong><?=money_id($r['m']['profit'])?></strong></div></div><?php endforeach; foreach($kitchenRows as $r): ?><div class="card unit-card"><h3><?=e($r['name'])?> · Keuangan</h3><div class="unit-stat"><span>Pembelian bahan</span><strong><?=money_id($r['m']['purchases'])?></strong></div><div class="unit-stat"><span>Pengeluaran</span><strong><?=money_id($r['m']['expenses'])?></strong></div><div class="unit-stat"><span>Nilai distribusi internal</span><strong><?=money_id($r['m']['distribution_value'])?></strong></div></div><?php endforeach; ?><div class="card unit-card"><h3>Back Office · Biaya Pusat</h3><div class="unit-stat"><span>Pengeluaran aktual</span><strong><?=money_id($boExpenseTotal)?></strong></div><div class="unit-stat"><span>Permintaan pending</span><strong><?=money_id($boPaymentPending)?></strong></div></div></div><div class="dashboard-note">Profit saat ini merupakan estimasi operasional. Transfer dapur–toko diperlakukan sebagai transaksi internal. Laporan final nantinya menambahkan payroll, HPP berdasarkan persediaan, depresiasi, dan penyesuaian akrual.</div></section>

<?php if($errors): ?><div class="card section"><h3>Catatan Sinkronisasi</h3><?php foreach($errors as $err): ?><div class="alert danger"><?=e($err)?></div><?php endforeach; ?></div><?php endif; ?>
