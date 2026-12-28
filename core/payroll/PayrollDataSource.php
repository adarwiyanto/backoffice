<?php
require_once __DIR__.'/../ProductCatalog.php';
require_once __DIR__.'/../AdenaPgkSalesReader.php';
require_once __DIR__.'/../Payroll.php';
require_once __DIR__.'/EmployeeSalary.php';
function pf_assert_api_revenue_status(array $data, string $field = 'status'): void {
 if (array_key_exists($field, $data) && $data[$field] !== 'ok') {
  throw new DomainException('Status sumber omset belum lengkap.');
 }
}

function pf_revenue_number($value): bool {
 return is_numeric($value) && is_finite((float)$value);
}

function pf_daily_rows_complete(array $data, string $month, ?string $through = null): bool {
 $rows = $data['rows'] ?? null;
 $through ??= date('Y-m-t', strtotime($month.'-01'));
 if (!is_array($rows) || count($rows) !== (int)substr($through, 8, 2)) return false;
 $dates = [];
 foreach ($rows as $row) {
  if (!is_array($row)) return false;
  $date = $row['date'] ?? null;
  if (!is_string($date) || !preg_match('/^'.preg_quote($month,'/').'-([0-2][0-9]|3[01])$/D', $date)
      || !checkdate((int)substr($month,5,2), (int)substr($date,8,2), (int)substr($month,0,4))
      || $date > $through || isset($dates[$date]) || !pf_revenue_number($row['net_sales'] ?? null)
      || (array_key_exists('status', $row) && $row['status'] !== 'ok')) return false;
  $dates[$date] = true;
 }
 return true;
}

function pf_belitung_daily_through(array $data, string $month, DateTimeImmutable $now): ?string {
 $wib = new DateTimeZone('Asia/Jakarta');
 $today = $now->setTimezone($wib)->format('Y-m-d');
 $currentMonth = substr($today, 0, 7);
 $partial = ($data['status'] ?? null) === 'partial';
 if (!$partial) pf_assert_api_revenue_status($data);
 if ($partial ? $month !== $currentMonth : $month >= $currentMonth) {
  throw new DomainException('Status omset harian tidak sesuai periode WIB.');
 }
 if ($partial || array_key_exists('version_status', $data)) {
  $asOf = $data['as_of'] ?? null;
  $timestamp = is_string($asOf) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $asOf) : false;
  if (!$timestamp || $timestamp->format(DATE_ATOM) !== $asOf || ($data['timezone'] ?? null) !== $wib->getName()) {
   throw new DomainException('Waktu sumber omset harian tidak valid.');
  }
  if ($timestamp->setTimezone($wib)->format('Y-m-d') !== $today) {
   throw new DomainException('Sumber omset harian kedaluwarsa atau tanggal WIB tidak sesuai.');
  }
  if ($partial && ($data['version_status'] ?? null) !== 'ok') {
   throw new DomainException('Versi sumber omset harian sementara belum tersedia.');
  }
 }
 return $partial ? $today : null;
}

function pf_sales_versions_match(array $sources): bool {
 $versions = array_filter($sources, static fn(array $source): bool => array_key_exists('version_status', $source));
 if (!$versions) return true;
 if (count($versions) !== count($sources)) return false;
 $expected = reset($versions)['data_version'] ?? null;
 if (!is_string($expected) || $expected === '') return false;
 foreach ($versions as $source) {
  if (($source['version_status'] ?? null) !== 'ok' || ($source['version_scope'] ?? null) !== 'sales'
      || ($source['data_version'] ?? null) !== $expected || ($source['formula_version'] ?? null) !== 'main_total_v1'
      || ($source['scope']['type'] ?? null) !== 'store' || isset($source['scope']['branch_id'])) return false;
 }
 return true;
}

function pf_sources(string $month, string $branch = 'belitung'): array {
 if(!in_array($branch,['belitung','bangka'],true))throw new DomainException('Cabang tidak valid.');
 $out=['errors'=>[],'month'=>$month];$conn=null;
 $read=function(string $key,callable $fn)use(&$out){try{$out[$key]=$fn();}catch(Throwable $e){error_log('Payroll foundation '.$key.': '.$e->getMessage());$out['errors'][$key]=$e instanceof DomainException?$e->getMessage():'Data belum tersedia; periksa log server.';}};
 $read('catalog',function()use($branch){pc_schema();if(!bo_exec('SELECT 1 FROM bo_product_sync_state WHERE branch=?',[$branch])->fetchColumn())throw new DomainException('Master produk belum disinkronkan.');return pc_rows($branch);});
 $read('catalog_state',function()use($branch){pc_schema();return bo_exec('SELECT * FROM bo_product_sync_state WHERE branch=?',[$branch])->fetch()?:null;});
 $read('connection',fn()=>pc_connection($branch));
 $conn=$out['connection']??null;
 if($conn){
  $versions = [];
  $read('omset', function () use ($conn, $month, &$versions) {
   $data = pc_api($conn, 'dashboard_summary', ['month'=>$month])['data'];
   $monthData = $data['month'] ?? [];
   pf_assert_api_revenue_status($data);
   if (!is_array($monthData) || ($monthData['period'] ?? null) !== $month
       || (array_key_exists('revenue_periods', $data) && !isset($monthData['status']))
       || !empty($data['errors']['month_sales']) || !pf_revenue_number($data['revenue_month'] ?? null)) {
    throw new DomainException('Omset dashboard tidak valid.');
   }
   pf_assert_api_revenue_status($monthData);
   $versions['omset'] = $data;
   return $data['revenue_month'];
  });
  $read('finance', function () use ($conn, $month, &$versions) {
   $data = pc_api($conn, 'financial_summary', ['month'=>$month,'include_rows'=>0])['data'];
   pf_assert_api_revenue_status($data);
   pf_assert_api_revenue_status($data, 'sales_status');
   if (($data['month'] ?? null) !== $month || !pf_revenue_number($data['sales_revenue'] ?? null)) {
    throw new DomainException('Omset keuangan tidak valid.');
   }
   $versions['finance'] = $data;
   return $data['sales_revenue'];
  });
  $read('daily', function () use ($conn, $month, $branch, &$versions, &$out) {
   $data = $branch === 'bangka' && AdenaPgkSalesReader::supports($conn)
    ? AdenaPgkSalesReader::daily($conn, $month)
    : pc_api($conn, 'payroll_daily', ['month'=>$month])['data'];
   if (($data['month'] ?? null) !== $month || !is_array($data['products'] ?? null)) {
    throw new DomainException('Periode atau data produk omset harian tidak valid.');
   }
   $through = null;
   if ($branch === 'belitung') {
    $through = pf_belitung_daily_through($data, $month, new DateTimeImmutable());
    foreach ($data['products'] as $product) {
     if (!is_array($product) || !pf_revenue_number($product['product_id'] ?? null) || !pf_revenue_number($product['omzet'] ?? null)) {
      throw new DomainException('Omset per produk tidak valid.');
     }
    }
   } else {
    pf_assert_api_revenue_status($data);
   }
   if (!pf_daily_rows_complete($data, $month, $through)) {
    throw new DomainException('Omset harian belum lengkap.');
   }
   if ($branch === 'belitung' && array_key_exists('version_status', $data)
       && (!pf_revenue_number($data['net_sales'] ?? null)
           || abs($data['net_sales'] - array_sum(array_column($data['rows'], 'net_sales'))) > .01)) {
    throw new DomainException('Total omset pada respons harian tidak valid.');
   }
   if ($through !== null) $out['daily_through'] = $through;
   $versions['daily'] = $data;
   return $data;
  });
  if (count($versions) === 3) {
   if (!pf_sales_versions_match($versions)) {
    $out['errors']['daily_reconciliation'] = 'Versi sumber penjualan berbeda atau belum tersedia.';
   } elseif (($versions['daily']['version_status'] ?? null) === 'ok') {
    $out['sales_version'] = $versions['daily']['data_version'];
   }
  } elseif ($branch === 'belitung' && isset($versions['daily'])) {
   $out['errors']['daily_reconciliation'] = 'Omset harian belum dapat direkonsiliasi dengan Dashboard dan Keuangan.';
  }
  if (isset($_GET['transactions'])) $read('transactions', function () use ($conn, $month, $branch, $versions) {
   $query = ['start_date'=>$month.'-01','end_date'=>date('Y-m-t',strtotime($month.'-01')),
    'paged'=>1,'limit'=>100,'offset'=>max(0,(int)($_GET['offset']??0))];
   if (isset($_GET['sales_version']) && is_string($_GET['sales_version'])) {
    $query['data_version'] = $_GET['sales_version'];
   }
   $data = $branch === 'bangka' && AdenaPgkSalesReader::supports($conn)
    ? AdenaPgkSalesReader::transactions($conn, $query['start_date'], $query['end_date'], $query['offset'], $query['limit'])
    : pc_api($conn,'sales_list',$query)['data'];
   if (!isset($data['pagination'])) throw new DomainException('API transaksi belum mendukung pagination.');
   if (isset($versions['omset']) && !pf_sales_versions_match([$versions['omset'],$data])) {
    throw new DomainException('Versi transaksi berbeda dari Dashboard. Muat ulang transaksi.');
   }
   return $data;
  });
  $read('assignments',function()use($conn,$month){$a=[];foreach(bo_exec("SELECT a.id assignment_id,a.person_id,a.external_employee_id,a.role_key,p.canonical_name FROM bo_employee_assignments a JOIN bo_employee_people p ON p.id=a.person_id WHERE a.system_key=? AND a.is_active=1 AND p.is_active=1 AND p.manually_disabled=0 AND LOWER(TRIM(COALESCE(a.role_key,''))) NOT IN ('owner','superadmin')".bo_employee_assignment_filter_sql('a','p',$month)." ORDER BY a.external_employee_id",[$conn['system_key']])->fetchAll() as $r)$a[(string)$r['external_employee_id']]=$r;return $a;});
  if(isset($out['assignments']))$read('people',function()use(&$out){return array_values(array_map(fn($a)=>['employee_id'=>$a['external_employee_id'],'name'=>$a['canonical_name'],'role_key'=>$a['role_key'],'is_active'=>1],$out['assignments']));});
 }
 $read('salaries',function(){pf_salary_schema();return pf_salary_map();});
 if(isset($out['people'],$out['assignments']))$out['people']=array_values(array_filter($out['people'],fn($p)=>isset($out['assignments'][(string)$p['employee_id']])));
 if($branch==='belitung') $read('attendance',fn()=>bo_payroll_attendance_map($month,'store'));
 if($branch==='belitung') $read('leave',fn()=>bo_payroll_schedule_leave_map($month,true));
 if(isset($out['omset'],$out['finance'])&&abs($out['omset']-$out['finance'])>.01)$out['errors']['reconciliation']='Omset Dashboard dan Keuangan berbeda.';
 if(isset($out['daily'])){$out['product_sales']=$out['daily']['products']??[];$out['daily']=$out['daily']['rows'];}
 if(isset($out['omset'],$out['daily'])&&abs($out['omset']-array_sum(array_column($out['daily'],'net_sales')))>.01)$out['errors']['daily_reconciliation']='Jumlah omset harian berbeda dari Dashboard.';
 return $out;
}
