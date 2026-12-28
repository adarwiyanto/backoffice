<?php
require_once __DIR__.'/ApiClient.php';

function bo_ops_payload(array $res): array {
  foreach(['data','summary','payload','result'] as $key){ if(isset($res[$key])&&is_array($res[$key])) return $res[$key]; }
  return $res;
}
function bo_ops_num($v): float { return is_numeric($v)?(float)$v:0.0; }
function bo_ops_get(array $data,array $path,$default=null){ $cur=$data;foreach($path as $key){if(!is_array($cur)||!array_key_exists($key,$cur))return $default;$cur=$cur[$key];}return $cur; }
function bo_ops_first(array $data,array $paths,$default=0){foreach($paths as $path){$v=bo_ops_get($data,is_array($path)?$path:[$path],null);if($v!==null&&$v!=='')return $v;}return $default;}
function bo_ops_unit_name(array $conn,array $data): string {
  $name=(string)bo_ops_first($data,[['system','name'],['store','name'],'store_name','system_name','connection_label'],'');
  return trim($name)!==''?$name:(string)($conn['system_name']??$conn['system_key']??'Koneksi');
}
function bo_ops_fetch_summaries(string $type,string $month,array $extra=[]): array {
  return bo_ops_read_summaries($type, bo_connections_by_type($type), array_merge(['month'=>$month], $extra), 'bo_api_request_connection');
}
function bo_ops_read_summaries(string $type,array $connections,array $query,callable $read): array {
  $rows=[];
  foreach($connections as $conn){
    $res=$read($conn,'api/backoffice/dashboard_summary.php',$query);
    $ok = !empty($res['ok']) && (int)($res['status_code'] ?? 0) >= 200 && (int)$res['status_code'] < 300;
    $data = $ok ? bo_ops_payload($res) : [];
    if($type==='adena' && $ok){
      $hasEmployees=bo_ops_first($data,['employees_count','employee_count','active_employees'],null);
      if($hasEmployees===null){
        $er=$read($conn,'api/backoffice/employees.php');
        if(!empty($er['ok'])&&is_array($er['data']??null)){
          $count=0;foreach($er['data'] as $emp){if(!is_array($emp))continue;$role=strtolower((string)($emp['role_key']??$emp['role']??''));if(in_array($role,['owner','superadmin'],true))continue;if(array_key_exists('is_active',$emp)&&(int)$emp['is_active']!==1)continue;$count++;}$data['employees_count']=$count;
        }
      }
    }
    $rows[]=['connection'=>$conn,'ok'=>$ok,'message'=>(string)($res['message']??'HTTP '.($res['status_code']??0)),'data'=>$data,'name'=>bo_ops_unit_name($conn,$data)];
  }
  return $rows;
}
function bo_ops_fetch_financials(string $type,string $month,bool $includeRows=true): array {
  $rows=[];
  foreach(bo_connections_by_type($type) as $conn){
    $res=bo_api_request_connection($conn,'api/backoffice/financial_summary.php',['month'=>$month,'include_rows'=>$includeRows?1:0]);
    $data=!empty($res['ok'])?bo_ops_payload($res):[];
    $rows[]=['connection'=>$conn,'ok'=>!empty($res['ok']),'message'=>(string)($res['message']??''),'data'=>$data,'name'=>bo_ops_unit_name($conn,$data)];
  }
  return $rows;
}
function bo_ops_sum(array $rows,callable $fn): float { $n=0.0;foreach($rows as $r){if($r['ok'])$n+=(float)$fn($r['data'],$r);}return $n; }

function bo_ops_revenue_period(array $row, string $key, array $bounds, ?int $branchId = null, bool $dapur = false): array {
  $empty = ['revenue'=>0.0, 'transactions'=>0, 'status'=>'missing'];
  if (!$bounds) return $empty;
  if (!$row['ok']) return array_replace($empty, ['status'=>'error']);
  $data = $row['data'];
  if (array_key_exists('revenue_periods', $data)) {
    $period = bo_ops_get($data, ['revenue_periods', $key]);
    if (!is_array($period)) return $empty;
    $scope = is_array($period['scope'] ?? null) ? $period['scope'] : [];
    if (($scope['type'] ?? null) !== ($branchId === null ? 'store' : 'branch')
        || ($scope['branch_id'] ?? null) !== $branchId
        || ($period['timezone'] ?? null) !== 'Asia/Jakarta'
        || ($period['currency'] ?? null) !== 'IDR'
        || ($period['start_date'] ?? null) !== $bounds[0]
        || ($period['end_date_exclusive'] ?? null) !== $bounds[1]) {
      return array_replace($empty, ['status'=>'error']);
    }
    $status = $period['status'] ?? 'missing';
    if (in_array($status, ['error','missing'], true)) return array_replace($empty, ['status'=>$status]);
    if (!in_array($status, ['ok','partial'], true)) return array_replace($empty, ['status'=>'error']);
    $revenue = $period['revenue'] ?? null;
    $transactions = $period['transactions'] ?? null;
  } else {
    if ($branchId !== null) return $empty;
    [$revenue, $transactions, $status] = bo_ops_legacy_revenue($row, $key, $bounds, $dapur);
  }
  if (!is_numeric($revenue)) return array_replace($empty, ['status'=>$status === 'error' ? 'error' : 'missing']);
  $hasTransactions = filter_var($transactions, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]) !== false;
  return [
    'revenue'=>(float)$revenue,
    'transactions'=>$hasTransactions ? (int)$transactions : 0,
    'status'=>$status === 'partial' || (!$hasTransactions && !$dapur) ? 'partial' : 'ok',
  ];
}

function bo_ops_legacy_revenue(array $row, string $key, array $bounds, bool $dapur): array {
  $data = $row['data'];
  $alias = match ($key) {
    'current_month' => 'month',
    'previous_month' => 'previous_month',
    default => $key,
  };
  if ($key === 'current_month') {
    $reportedMonth = bo_ops_get($data, ['month','period'], $row['requested_month'] ?? null);
    if ($reportedMonth !== substr($bounds[0], 0, 7)) return [null, null, 'missing'];
  }
  $status = bo_ops_get($data, [$alias,'status'], 'ok');
  $errors = $data['errors'] ?? [];
  if (!empty($errors[$alias.'_sales']) || $status === 'error') return [null, null, 'error'];
  if ($status === 'missing') return [null, null, 'missing'];
  if ($dapur) {
    return [
      bo_ops_first($data, ['kitchen_revenue_'.$alias, ['sales_'.$alias,'revenue'], $alias === 'month' ? 'dapur_omset_month' : ''], null),
      bo_ops_first($data, [['sales_'.$alias,'transactions']], null),
      $status,
    ];
  }
  return [
    bo_ops_first($data, ['revenue_'.$alias, 'omset_'.$alias, [$alias,'revenue'], $alias === 'month' ? 'omset_bulan_ini' : ''], null),
    bo_ops_first($data, ['transactions_'.$alias, [$alias,'transactions']], null),
    $status,
  ];
}

function bo_ops_combine_revenue(array $periods): array {
  $total = ['revenue'=>0.0, 'transactions'=>0, 'status'=>'missing'];
  $available = 0;
  $complete = 0;
  $failed = false;
  foreach ($periods as $period) {
    $complete += (int)($period['status'] === 'ok');
    $failed = $failed || $period['status'] === 'error';
    if (!in_array($period['status'], ['ok','partial'], true)) continue;
    $available++;
    $total['revenue'] += $period['revenue'];
    $total['transactions'] += $period['transactions'];
  }
  if ($available) $total['status'] = $complete === count($periods) ? 'ok' : 'partial';
  elseif ($failed) $total['status'] = 'error';
  return $total;
}
