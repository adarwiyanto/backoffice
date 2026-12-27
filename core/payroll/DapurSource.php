<?php
require_once __DIR__.'/../ProductCatalog.php';
require_once __DIR__.'/../Payroll.php';
require_once __DIR__.'/EmployeeSalary.php';

function pd_api(array $connection, string $endpoint, array $query): array {
 $response = bo_api_request_connection($connection, 'api/backoffice/'.$endpoint.'.php', $query);
 if (empty($response['ok']) || !is_array($response['data'] ?? null)
     || (array_key_exists('status', $response) && $response['status'] !== 'ok')) {
  throw new DomainException('API Dapur belum tersedia: '.$endpoint.'.');
 }
 return $response;
}

function pd_resource_rows(array $connection, string $resource, array $filters): Generator {
 $offset = 0;
 do {
  $response = pd_api($connection, 'resources', $filters + [
   'resource' => $resource, 'limit' => 500, 'offset' => $offset, 'order_dir' => 'ASC',
  ]);
  $rows = $response['data'];
  $total = $response['pagination']['total'] ?? null;
  if (!is_int($total) || (!$rows && $offset < $total)) {
   throw new DomainException('Rekap transaksi Dapur tidak lengkap.');
  }
  yield from $rows;
  $offset += count($rows);
 } while ($offset < $total);
}

function pd_sales(array $connection, string $month): array {
 $start = $month.'-01';
 $end = date('Y-m-t', strtotime($start));
 $finance = pd_api($connection, 'financial_summary', ['month'=>$month,'include_rows'=>0])['data'];
 if ((array_key_exists('status', $finance) && $finance['status'] !== 'ok')
     || ($finance['month'] ?? null) !== $month || !is_numeric($finance['internal_distribution_value'] ?? null)) {
  throw new DomainException('Ringkasan keuangan Dapur tidak valid.');
 }
 // Read the paginated resources to include discounts and avoid the sales-list 500-row cap.
 $daily = [];
 $products = [];
 foreach (pd_resource_rows($connection, 'products', []) as $product) {
  $products[$product['id']] = trim((string)($product['category'] ?? '')) ?: 'Tanpa Kategori';
 }
 $groups = [];
 foreach ($products as $category) {
  $groups[pf_key($category)] ??= ['name'=>$category, 'sales'=>0];
 }
 for ($date = $start; $date <= $end; $date = date('Y-m-d', strtotime($date.' +1 day'))) {
  $daily[$date] = 0;
  foreach (pd_resource_rows($connection, 'stock_transfers', ['sale_date'=>$date]) as $sale) {
   if ($sale['status'] === 'cancelled') continue;
   $amount = (int)round(100 * (float)$sale['total_amount']);
   $daily[$date] += $amount;
   $itemNet = 0;
   foreach (pd_resource_rows($connection, 'stock_transfer_items', ['sale_id'=>$sale['id']]) as $item) {
    $subtotal = (int)round(100 * (float)$item['subtotal']);
    $itemNet += $subtotal;
    $category = $products[$item['finished_product_id']] ?? 'Tanpa Kategori';
    $key = pf_key($category);
    $groups[$key] ??= ['name'=>$category, 'sales'=>0];
    $groups[$key]['sales'] += $subtotal;
   }
   if ($itemNet !== $amount) throw new DomainException('Rincian transaksi Dapur tidak cocok pada '.$date.'.');
  }
 }
 $net = array_sum($daily);
 if ($net !== (int)round(100 * (float)$finance['internal_distribution_value'])) {
  throw new DomainException('Omset harian dan keuangan Dapur berbeda. Muat ulang setelah transaksi selesai.');
 }
 return ['net'=>$net, 'daily'=>$daily, 'groups'=>$groups];
}

function pd_sources(string $month): array {
 $source = ['month'=>$month, 'errors'=>[]];
 $read = function (string $key, callable $load) use (&$source): void {
  try {
   $source[$key] = $load();
  } catch (Throwable $error) {
   error_log('Payroll Dapur '.$key.': '.$error->getMessage());
   $source['errors'][$key] = $error instanceof DomainException ? $error->getMessage() : 'Sumber '.$key.' belum tersedia.';
  }
 };
 $read('connection', fn()=>pc_connection('dapur'));
 $connection = $source['connection'] ?? null;
 if ($connection) {
  $read('sales', fn()=>pd_sales($connection, $month));
  $read('kpi', function () use ($connection, $month): array {
   $data = pd_api($connection, 'kpi_dapur', ['month'=>$month])['data'];
   if (($data['month'] ?? null) !== $month || !is_array($data['employees'] ?? null)) {
    throw new DomainException('Periode KPI Dapur berbeda.');
   }
   $scores = [];
   foreach ($data['employees'] as $employee) {
    $value = $employee['total_points'] ?? 0;
    if (!is_numeric($value) || !is_finite((float)$value) || (float)$value < 0) {
     throw new DomainException('Poin KPI Dapur tidak valid.');
    }
    $scores[(string)$employee['employee_id']] = (float)$value;
   }
   return $scores;
  });
  $read('assignments', function () use ($connection, $month): array {
   $rows = array_filter(bo_payroll_assignment_rows($month), fn($row)=>$row['system_key'] === $connection['system_key']);
   return array_column($rows, null, 'external_employee_id');
  });
 }
 if (isset($source['assignments'])) {
  $source['people'] = array_values(array_map(fn($row)=>[
   'employee_id'=>$row['external_employee_id'], 'name'=>$row['canonical_name'],
  ], $source['assignments']));
 }
 $read('salaries', function (): array {pf_salary_schema(); return pf_salary_map();});
 $read('leave', fn()=>bo_payroll_schedule_leave_map($month, true));
 return $source;
}
