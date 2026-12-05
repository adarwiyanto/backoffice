<?php
require_once __DIR__.'/OperationalSummary.php';
require_once __DIR__.'/Sync.php';
// Legacy computation removed; archive and source readers only.

function bo_payroll_column_exists(string $table,string $column): bool {
 try{$st=bo_exec('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?',[$table,$column]);return (int)$st->fetchColumn()>0;}catch(Throwable $e){return false;}
}
function bo_payroll_schema_ready(): bool {
  return function_exists('bo_table_exists')
    && bo_table_exists('bo_payroll_unit_settings')
    && bo_table_exists('bo_payroll_employee_settings')
    && bo_table_exists('bo_payroll_runs')
    && bo_table_exists('bo_payroll_items')
    && bo_table_exists('bo_payroll_versions')
    && bo_table_exists('bo_payroll_product_rules')
    && bo_table_exists('bo_payroll_product_period')
    && bo_payroll_column_exists('bo_payroll_unit_period_settings','product_deduction_mode')
    && bo_payroll_column_exists('bo_payroll_employee_period_settings','incentive_payout_pct')
    && bo_payroll_column_exists('bo_payroll_employee_period_settings','store_kpi_override')
    && bo_table_exists('bo_payroll_unit_period_settings')
    && bo_table_exists('bo_payroll_employee_period_settings')
    && bo_table_exists('bo_payroll_kpi_target_period_settings')
    && bo_table_exists('bo_kpi_assessments')
    && bo_table_exists('bo_attendance_period_settings')
    && bo_table_exists('bo_attendance_entries')
    && bo_payroll_column_exists('bo_payroll_unit_settings','incentive_method')
    && bo_payroll_column_exists('bo_payroll_unit_period_settings','incentive_method')
    && bo_payroll_column_exists('bo_payroll_items','incentive_method')
    && bo_payroll_column_exists('bo_payroll_unit_period_settings','bo_belitung_percentage')
    && bo_payroll_column_exists('bo_payroll_unit_period_settings','bo_bangka_percentage')
    && bo_payroll_column_exists('bo_payroll_employee_period_settings','leave_deduction_mode')
    && bo_table_exists('bo_employee_schedule_days')
    && bo_table_exists('bo_employee_leave_periods')
    && bo_payroll_column_exists('bo_payroll_items','incentive_gross')
    && bo_payroll_column_exists('bo_payroll_items','leave_effective_days')
    && bo_payroll_column_exists('bo_payroll_items','leave_revenue')
    && bo_payroll_column_exists('bo_payroll_items','eligible_revenue');
}
function bo_payroll_valid_month(string $month): bool {return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/',$month);}
function bo_payroll_assignment_rows(?string $month=null): array {return bo_exec("SELECT a.id assignment_id,a.person_id,a.source_system,a.system_key,a.system_name,a.external_employee_id,a.username,a.role_key,a.role_label,a.location,a.is_active assignment_active,p.canonical_name,p.email,p.phone,p.is_active person_active,p.manually_disabled FROM bo_employee_assignments a JOIN bo_employee_people p ON p.id=a.person_id WHERE a.is_active=1 AND p.is_active=1 AND p.manually_disabled=0 AND LOWER(TRIM(COALESCE(a.role_key,''))) NOT IN ('owner','superadmin')".bo_employee_assignment_filter_sql('a','p',$month)." ORDER BY a.source_system,a.system_name,p.canonical_name")->fetchAll()?:[];}
function bo_payroll_attendance_map(string $month,string $scope='dapur'): array {
 $out=['target_workdays'=>0.0,'rows'=>[]];
 if(!bo_table_exists('bo_attendance_period_settings')||!bo_table_exists('bo_attendance_entries'))return $out;
 $v=bo_exec('SELECT target_workdays FROM bo_attendance_period_settings WHERE attendance_month=? AND scope_key=? LIMIT 1',[$month,$scope])->fetchColumn();if($v!==false)$out['target_workdays']=(float)$v;
 foreach(bo_exec('SELECT assignment_id,attended_days FROM bo_attendance_entries WHERE attendance_month=? AND scope_key=?',[$month,$scope])->fetchAll()?:[] as $r)$out['rows'][(int)$r['assignment_id']]=(float)$r['attended_days'];
 return $out;
}

function bo_payroll_schedule_leave_map(string $month,bool $explicitLeave=false): array {
 $out=['schedule'=>[],'leave_periods'=>[],'effective_dates'=>[],'missing_schedule_dates'=>[]];
 if(!bo_table_exists('bo_employee_schedule_days')||!bo_table_exists('bo_employee_leave_periods')){if($explicitLeave)throw new DomainException('Tabel jadwal/cuti belum tersedia.');return $out;}
 foreach(bo_exec('SELECT employee_key,work_date,final_status FROM bo_employee_schedule_days WHERE schedule_month=?',[$month])->fetchAll()?:[] as $r){
  $out['schedule'][(string)$r['employee_key']][(string)$r['work_date']]=(string)$r['final_status'];
 }
 $periods=bo_exec('SELECT id,employee_key,start_date,end_date,notes FROM bo_employee_leave_periods WHERE start_date<=? AND end_date>=? ORDER BY employee_key,start_date',[date('Y-m-t',strtotime($month.'-01')),$month.'-01'])->fetchAll()?:[];
 foreach($periods as $r){
  $key=(string)$r['employee_key'];$out['leave_periods'][$key][]=$r;
  $start=max($month.'-01',(string)$r['start_date']);$last=date('Y-m-t',strtotime($month.'-01'));$end=min($last,(string)$r['end_date']);
  if($end<$start)continue;
  for($d=$start;$d<=$end;$d=date('Y-m-d',strtotime($d.' +1 day'))){
   if(!array_key_exists($d,$out['schedule'][$key]??[])){$out['missing_schedule_dates'][$key][$d]=true;if($explicitLeave)$out['effective_dates'][$key][$d]=true;continue;}
   if(($out['schedule'][$key][$d]??'')==='work')$out['effective_dates'][$key][$d]=true;
  }
 }
 return $out;
}
function bo_payroll_saved_item(array $row): array {
 $extra=json_decode((string)($row['snapshot_json']??''),true);
 $item=array_merge(is_array($extra)?$extra:[], $row);
 $item['employee_name']=(string)($row['employee_name_snapshot']??'');
 $item['role_key']=(string)($row['role_key_snapshot']??'');
 $item['unit_name']=(string)($row['unit_name_snapshot']??'');
 $item['incentive']=(float)($row['incentive_amount']??0);
 return $item;
}

function bo_payroll_saved_calc(array $run): array {
 $saved=json_decode((string)($run['snapshot_json']??''),true);
 if(!is_array($saved))$saved=[];
 $totals=['base_salary'=>(float)$run['total_base_salary'],
  'incentive'=>(float)$run['total_incentive'],
  'overtime'=>(float)$run['total_overtime'],
  'admin_share'=>(float)($run['total_admin_share']??0),
  'bpjs_kesehatan'=>(float)($run['total_bpjs_kesehatan']??0),
  'bpjs_ketenagakerjaan'=>(float)($run['total_bpjs_ketenagakerjaan']??0),
  'pph21'=>(float)($run['total_pph21']??0),
  'punishment'=>(float)($run['total_punishment']??0),
  'kasbon'=>(float)($run['total_kasbon']??0),
  'take_home'=>(float)$run['total_take_home'],
  'budget'=>0.0,'admin_budget'=>0.0];
 foreach((array)($saved['unit_summary']??[]) as $u){
  if(!is_array($u))continue;
  $totals['budget']+=(float)($u['budget']??0);
  $totals['admin_budget']+=(float)($u['admin_budget']??0);
 }
 return ['month'=>(string)$run['payroll_month'],
  'items'=>array_map('bo_payroll_saved_item',(array)($run['items']??[])),
  'totals'=>$totals,
  'unit_summary'=>(array)($saved['unit_summary']??[]),
  'financial'=>(array)($saved['financial']??[]),
  'financial_errors'=>(array)($saved['financial_errors']??[]),
  'kpi_errors'=>(array)($saved['kpi_errors']??[]),
  'payroll_errors'=>(array)($saved['payroll_errors']??[])];
}

function bo_payroll_run(string $month): ?array {
 if(!bo_payroll_valid_month($month))return null;
 $r=bo_exec('SELECT * FROM bo_payroll_runs WHERE payroll_month=? LIMIT 1',[$month])->fetch();
 if(!$r)return null;
 $r['items']=bo_exec("SELECT * FROM bo_payroll_items WHERE run_id=? ORDER BY FIELD(unit_type,'store','dapur','backoffice'),unit_name_snapshot,employee_name_snapshot",[(int)$r['id']])->fetchAll()?:[];
 return $r;
}
