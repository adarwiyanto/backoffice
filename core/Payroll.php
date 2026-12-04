<?php
require_once __DIR__.'/OperationalSummary.php';
require_once __DIR__.'/Sync.php';
require_once __DIR__.'/PayrollValidation.php';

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
function bo_payroll_unit_key(string $type,string $systemKey): string {return strtolower(trim($type)).':'.trim($systemKey);}
function bo_payroll_money($v): float {return round(max(0,(float)$v),2);}
function bo_payroll_upsert_default_units(): void {
 if(!bo_payroll_schema_ready())return;$units=[];
 foreach(bo_connections_by_type('adena') as $c)$units[]=['store',(string)($c['system_key']??''),(string)($c['system_name']??$c['system_key']??'Toko')];
 foreach(bo_connections_by_type('dapur') as $c)$units[]=['dapur',(string)($c['system_key']??''),(string)($c['system_name']??$c['system_key']??'Dapur')];
 $units[]=['backoffice','backoffice','Back Office'];
 foreach($units as [$type,$key,$name]){if($key==='')continue;bo_exec("INSERT INTO bo_payroll_unit_settings(unit_type,system_key,unit_name,pool_percentage,admin_percentage,incentive_method,is_active,created_at) VALUES(?,?,?,0,0,?,1,NOW()) ON DUPLICATE KEY UPDATE unit_name=VALUES(unit_name),updated_at=NOW()",[$type,$key,$name,$type==='backoffice'?'equal':'kpi']);}
}
function bo_payroll_valid_month(string $month): bool {return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/',$month);}
function bo_payroll_previous_period_month(string $table,string $month): ?string {
 if(!bo_payroll_valid_month($month))return null;
 $allowed=['bo_payroll_unit_period_settings','bo_payroll_employee_period_settings','bo_payroll_kpi_target_period_settings'];if(!in_array($table,$allowed,true))return null;
 $st=bo_exec("SELECT MAX(payroll_month) FROM {$table} WHERE payroll_month<?",[$month]);$v=$st->fetchColumn();return $v!==false&&$v!==null?(string)$v:null;
}
function bo_payroll_seed_period(string $month): void {
 if(!bo_payroll_schema_ready()||!bo_payroll_valid_month($month))return;
 // Even automatic inheritance/seeding must not mutate the stored source inputs
 // of a payroll month that has already been finalized.
 $locked=bo_exec('SELECT status FROM bo_payroll_runs WHERE payroll_month=? LIMIT 1',[$month])->fetch();
 if($locked&&in_array((string)$locked['status'],['final','paid'],true))return;
 bo_payroll_upsert_default_units();
 $cnt=(int)bo_exec('SELECT COUNT(*) FROM bo_payroll_unit_period_settings WHERE payroll_month=?',[$month])->fetchColumn();
 if($cnt===0){$prev=bo_payroll_previous_period_month('bo_payroll_unit_period_settings',$month);if($prev){bo_exec("INSERT INTO bo_payroll_unit_period_settings(payroll_month,unit_type,system_key,unit_name,pool_percentage,bo_belitung_percentage,bo_bangka_percentage,admin_percentage,incentive_method,non_salary_revenue_deduction,product_deduction_mode,bo_belitung_non_salary_deduction,bo_bangka_non_salary_deduction,daily_worker_salary,is_active,seeded_from_month,created_at) SELECT ?,unit_type,system_key,unit_name,pool_percentage,bo_belitung_percentage,bo_bangka_percentage,admin_percentage,incentive_method,0,'manual',0,0,0,is_active,?,NOW() FROM bo_payroll_unit_period_settings WHERE payroll_month=?",[$month,$prev,$prev]);}else{bo_exec("INSERT INTO bo_payroll_unit_period_settings(payroll_month,unit_type,system_key,unit_name,pool_percentage,bo_belitung_percentage,bo_bangka_percentage,admin_percentage,incentive_method,non_salary_revenue_deduction,product_deduction_mode,bo_belitung_non_salary_deduction,bo_bangka_non_salary_deduction,daily_worker_salary,is_active,seeded_from_month,created_at) SELECT ?,unit_type,system_key,unit_name,pool_percentage,bo_belitung_percentage,bo_bangka_percentage,admin_percentage,incentive_method,0,'manual',0,0,0,is_active,NULL,NOW() FROM bo_payroll_unit_settings",[$month]);}}
 $cnt=(int)bo_exec('SELECT COUNT(*) FROM bo_payroll_employee_period_settings WHERE payroll_month=?',[$month])->fetchColumn();
 if($cnt===0){$prev=bo_payroll_previous_period_month('bo_payroll_employee_period_settings',$month);if($prev){bo_exec("INSERT INTO bo_payroll_employee_period_settings(payroll_month,assignment_id,bo_user_id,base_salary,overtime,admin_share,bpjs_kesehatan,bpjs_ketenagakerjaan,pph21,punishment,kasbon,leave_deduction_mode,leave_days,leave_target_workdays,leave_manual_deduction,late_early_deduction,late_early_notes,incentive_payout_pct,store_kpi_override,is_eligible,notes,seeded_from_month,created_at) SELECT ?,assignment_id,bo_user_id,base_salary,overtime,admin_share,bpjs_kesehatan,bpjs_ketenagakerjaan,pph21,0,0,'auto',0,leave_target_workdays,0,0,NULL,100,NULL,is_eligible,notes,?,NOW() FROM bo_payroll_employee_period_settings WHERE payroll_month=?",[$month,$prev,$prev]);}else{bo_exec("INSERT INTO bo_payroll_employee_period_settings(payroll_month,assignment_id,bo_user_id,base_salary,overtime,admin_share,bpjs_kesehatan,bpjs_ketenagakerjaan,pph21,punishment,kasbon,leave_deduction_mode,leave_days,leave_target_workdays,leave_manual_deduction,late_early_deduction,late_early_notes,incentive_payout_pct,store_kpi_override,is_eligible,notes,seeded_from_month,created_at) SELECT ?,assignment_id,bo_user_id,base_salary,overtime,COALESCE(admin_share,0),COALESCE(bpjs_kesehatan,0),COALESCE(bpjs_ketenagakerjaan,0),COALESCE(pph21,0),0,0,'auto',0,COALESCE(leave_target_workdays,0),0,0,NULL,100,NULL,is_eligible,notes,NULL,NOW() FROM bo_payroll_employee_settings",[$month]);}}
 $cnt=(int)bo_exec('SELECT COUNT(*) FROM bo_payroll_kpi_target_period_settings WHERE payroll_month=?',[$month])->fetchColumn();
 if($cnt===0){$prev=bo_payroll_previous_period_month('bo_payroll_kpi_target_period_settings',$month);if($prev){bo_exec("INSERT INTO bo_payroll_kpi_target_period_settings(payroll_month,unit_type,system_key,role_key,target_value,seeded_from_month,created_at) SELECT ?,unit_type,system_key,role_key,target_value,?,NOW() FROM bo_payroll_kpi_target_period_settings WHERE payroll_month=?",[$month,$prev,$prev]);}else{bo_exec("INSERT INTO bo_payroll_kpi_target_period_settings(payroll_month,unit_type,system_key,role_key,target_value,seeded_from_month,created_at) SELECT ?,unit_type,system_key,role_key,target_value,NULL,NOW() FROM bo_payroll_kpi_targets",[$month]);}}
 bo_exec("INSERT IGNORE INTO bo_payroll_unit_period_settings(payroll_month,unit_type,system_key,unit_name,pool_percentage,bo_belitung_percentage,bo_bangka_percentage,admin_percentage,incentive_method,non_salary_revenue_deduction,product_deduction_mode,bo_belitung_non_salary_deduction,bo_bangka_non_salary_deduction,daily_worker_salary,is_active,created_at) SELECT ?,unit_type,system_key,unit_name,pool_percentage,bo_belitung_percentage,bo_bangka_percentage,admin_percentage,incentive_method,0,'manual',0,0,0,is_active,NOW() FROM bo_payroll_unit_settings",[$month]);
}
function bo_payroll_unit_settings(string $month): array {bo_payroll_seed_period($month);$rows=bo_exec("SELECT * FROM bo_payroll_unit_period_settings WHERE payroll_month=? ORDER BY FIELD(unit_type,'store','dapur','backoffice'),unit_name",[$month])->fetchAll()?:[];$out=[];foreach($rows as $r)$out[bo_payroll_unit_key((string)$r['unit_type'],(string)$r['system_key'])]=$r;return $out;}
function bo_payroll_employee_settings(string $month): array {bo_payroll_seed_period($month);$rows=bo_exec('SELECT * FROM bo_payroll_employee_period_settings WHERE payroll_month=?',[$month])->fetchAll()?:[];$out=[];foreach($rows as $r){if((int)($r['assignment_id']??0)>0)$out['assignment:'.(int)$r['assignment_id']]=$r;elseif((int)($r['bo_user_id']??0)>0)$out['admin:'.(int)$r['bo_user_id']]=$r;}return $out;}
function bo_payroll_assignment_rows(?string $month=null): array {return bo_exec("SELECT a.id assignment_id,a.person_id,a.source_system,a.system_key,a.system_name,a.external_employee_id,a.username,a.role_key,a.role_label,a.location,a.is_active assignment_active,p.canonical_name,p.email,p.phone,p.is_active person_active,p.manually_disabled FROM bo_employee_assignments a JOIN bo_employee_people p ON p.id=a.person_id WHERE a.is_active=1 AND p.is_active=1 AND p.manually_disabled=0 AND LOWER(TRIM(COALESCE(a.role_key,''))) NOT IN ('owner','superadmin')".bo_employee_assignment_filter_sql('a','p',$month)." ORDER BY a.source_system,a.system_name,p.canonical_name")->fetchAll()?:[];}
function bo_payroll_admin_rows(?string $month=null): array {if(!bo_table_exists('bo_users'))return [];return bo_exec("SELECT u.id,u.name,u.username,u.email,u.role_key,u.is_active FROM bo_users u WHERE u.is_active=1 AND LOWER(TRIM(u.role_key))='admin'".bo_employee_admin_filter_sql('u',$month)." ORDER BY u.name")->fetchAll()?:[];}

function bo_payroll_local_kpi_maps(string $month): array {
 $maps=['store'=>[],'backoffice'=>[],'errors'=>[]];
 $rows=bo_exec("SELECT id,scope_key,assignment_id,bo_user_id,final_score,status FROM bo_kpi_assessments WHERE assessment_month=?",[$month])->fetchAll()?:[];
 foreach($rows as $r){if(($r['status']??'')!=='final')continue;if($r['scope_key']==='store'&&(int)$r['assignment_id']>0)$maps['store'][(int)$r['assignment_id']]=$r;if($r['scope_key']==='backoffice'&&(int)$r['bo_user_id']>0)$maps['backoffice'][(int)$r['bo_user_id']]=$r;}
 return $maps;
}
function bo_payroll_dapur_kpi_map(string $month): array {
 $map=['rows'=>[],'errors'=>[]];
 foreach(bo_connections_by_type('dapur') as $conn){$key=(string)($conn['system_key']??'');$res=bo_api_request_connection($conn,'api/backoffice/kpi_dapur.php',['month'=>$month]);if(empty($res['ok'])){$map['errors'][]=(string)($conn['system_name']??$key).': '.($res['message']??'KPI Dapur gagal');continue;}$p=bo_ops_payload($res);foreach((array)($p['employees']??[]) as $r){if(!is_array($r))continue;$eid=(string)($r['employee_id']??'');if($eid!=='')$map['rows'][$key][$eid]=$r;}}
 return $map;
}
function bo_payroll_attendance_map(string $month,string $scope='dapur'): array {
 $out=['target_workdays'=>0.0,'rows'=>[]];
 if(!bo_table_exists('bo_attendance_period_settings')||!bo_table_exists('bo_attendance_entries'))return $out;
 $v=bo_exec('SELECT target_workdays FROM bo_attendance_period_settings WHERE attendance_month=? AND scope_key=? LIMIT 1',[$month,$scope])->fetchColumn();if($v!==false)$out['target_workdays']=(float)$v;
 foreach(bo_exec('SELECT assignment_id,attended_days FROM bo_attendance_entries WHERE attendance_month=? AND scope_key=?',[$month,$scope])->fetchAll()?:[] as $r)$out['rows'][(int)$r['assignment_id']]=(float)$r['attended_days'];
 return $out;
}

function bo_payroll_employee_key(?int $assignmentId,?int $boUserId): string {
 if((int)$assignmentId>0)return 'assignment:'.(int)$assignmentId;
 if((int)$boUserId>0)return 'admin:'.(int)$boUserId;
 return '';
}
function bo_payroll_schedule_leave_map(string $month): array {
 $out=['schedule'=>[],'leave_periods'=>[],'effective_dates'=>[],'missing_schedule_dates'=>[]];
 if(!bo_table_exists('bo_employee_schedule_days')||!bo_table_exists('bo_employee_leave_periods'))return $out;
 foreach(bo_exec('SELECT employee_key,work_date,final_status FROM bo_employee_schedule_days WHERE schedule_month=?',[$month])->fetchAll()?:[] as $r){
  $out['schedule'][(string)$r['employee_key']][(string)$r['work_date']]=(string)$r['final_status'];
 }
 $periods=bo_exec('SELECT id,employee_key,start_date,end_date,notes FROM bo_employee_leave_periods WHERE leave_month=? ORDER BY employee_key,start_date',[$month])->fetchAll()?:[];
 foreach($periods as $r){
  $key=(string)$r['employee_key'];$out['leave_periods'][$key][]=$r;
  $start=max($month.'-01',(string)$r['start_date']);$last=date('Y-m-t',strtotime($month.'-01'));$end=min($last,(string)$r['end_date']);
  if($end<$start)continue;
  for($d=$start;$d<=$end;$d=date('Y-m-d',strtotime($d.' +1 day'))){
   if(!array_key_exists($d,$out['schedule'][$key]??[])){$out['missing_schedule_dates'][$key][$d]=true;continue;}
   if(($out['schedule'][$key][$d]??'')==='work')$out['effective_dates'][$key][$d]=true;
  }
 }
 return $out;
}
function bo_payroll_sales_date($v): string {
 $v=trim((string)$v);if($v==='')return '';$d=substr($v,0,10);return preg_match('/^\d{4}-\d{2}-\d{2}$/',$d)?$d:'';
}
/**
 * A sales_list response can stop at 200 rows while returning ok=true.
 * Bisect the requested range until each response is demonstrably below that cap.
 * A successfully queried date without rows is a VERIFIED zero, not missing data.
 */
function bo_payroll_fetch_sales_interval(array $conn,string $start,string $end,array &$days,array &$verified,array &$errors): void {
 $res=bo_api_request_connection($conn,'api/backoffice/sales_list.php',['start_date'=>$start,'end_date'=>$end]);
 $name=(string)($conn['system_name']??$conn['system_key']??'Unit');
 if(empty($res['ok'])){$errors[]=$name.': gagal mengambil omset '.$start.' s.d. '.$end.' ('.(string)($res['message']??'API gagal').')';return;}
 $payload=bo_ops_payload($res);
 if(!isset($payload['rows'])||!is_array($payload['rows'])){$errors[]=$name.': respons transaksi tanpa rows pada '.$start.' s.d. '.$end;return;}
 $rows=$payload['rows'];
 // Do not rely on an undocumented page parameter. Split by calendar date to
 // prevent silent truncation by the upstream default query limit.
 $reportedTotal=(int)($payload['total_rows']??$payload['total_count']??$payload['pagination']['total']??0);
 if(count($rows)>=200||$reportedTotal>count($rows)){
  if($start===$end){$errors[]=$name.': transaksi '.$start.' mencapai batas respons API ('.count($rows).' baris); omset tidak dapat diverifikasi.';return;}
  $mid=date('Y-m-d',strtotime($start.' +'.intdiv((int)((strtotime($end)-strtotime($start))/86400),2).' days'));
  $next=date('Y-m-d',strtotime($mid.' +1 day'));
  bo_payroll_fetch_sales_interval($conn,$start,$mid,$days,$verified,$errors);
  bo_payroll_fetch_sales_interval($conn,$next,$end,$days,$verified,$errors);
  return;
 }
 $sub=[];
 foreach($rows as $r){if(!is_array($r))continue;$d=bo_payroll_sales_date($r['date']??'');if($d===''||$d<$start||$d>$end){$errors[]=$name.': tanggal transaksi tidak valid pada respons '.$start.' s.d. '.$end;return;}$sub[$d]=($sub[$d]??0.0)+max(0,(float)($r['total']??0));}
 for($d=$start;$d<=$end;$d=date('Y-m-d',strtotime($d.' +1 day'))){$verified[$d]=true;$days[$d]=round((float)($sub[$d]??0.0),2);}
}
function bo_payroll_daily_sales_weights(string $month,string $unitType,string $systemKey): array {
 static $cache=[];$ck=$month.'|'.$unitType.'|'.$systemKey;if(isset($cache[$ck]))return $cache[$ck];
 $start=$month.'-01';$end=date('Y-m-t',strtotime($start));$days=[];$errors=[];$verified=[];$connections=[];
 if($unitType==='store')foreach(bo_connections_by_type('adena') as $c){if((string)($c['system_key']??'')===$systemKey)$connections[]=$c;}
 elseif($unitType==='dapur')foreach(bo_connections_by_type('dapur') as $c){if((string)($c['system_key']??'')===$systemKey)$connections[]=$c;}
 elseif($unitType==='backoffice')$connections=bo_connections_by_type('adena');
 if(!$connections)$errors[]='Koneksi penjualan untuk '.$unitType.' / '.$systemKey.' tidak tersedia.';
 foreach($connections as $conn){
  $unitDays=[];$unitVerified=[];$unitErrors=[];
  bo_payroll_fetch_sales_interval($conn,$start,$end,$unitDays,$unitVerified,$unitErrors);
  foreach($unitErrors as $error)$errors[]=$error;
  foreach($unitDays as $d=>$amount)$days[$d]=round(($days[$d]??0.0)+$amount,2);
  foreach($unitVerified as $d=>$ok)$verified[$d]=($verified[$d]??true)&&$ok;
 }
 ksort($days);return $cache[$ck]=['days'=>$days,'total'=>array_sum($days),'verified'=>$verified,'errors'=>array_values(array_unique($errors))];
}

function bo_payroll_financial_map(string $month,array $unitSettings,array $productMap=[]): array {
 $out=['store'=>[],'dapur'=>[],'store_total'=>0.0,'store_gross_total'=>0.0,'store_gross_by_region'=>['belitung'=>0.0,'bangka'=>0.0],'store_base_by_region'=>['belitung'=>0.0,'bangka'=>0.0],'dapur_external_total'=>0.0,'errors'=>[]];
 foreach(bo_ops_fetch_financials('adena',$month,true) as $u){
  $key=(string)($u['connection']['system_key']??'');
  if(!$u['ok']){$out['errors'][]=$u['name'].': '.$u['message'];continue;}
  $gross=bo_payroll_money($u['data']['sales_revenue']??0);
  $uk=bo_payroll_unit_key('store',$key);$unitConfig=$unitSettings[$uk]??[];
  $deduction=((string)($unitConfig['product_deduction_mode']??'manual')==='products')?bo_payroll_product_excluded_total($productMap[$uk]??[]):bo_payroll_money($unitConfig['non_salary_revenue_deduction']??0);
  $rev=max(0,round($gross-$deduction,2));
  $name=(string)($u['name']??$key);
  $region=(preg_match('/bangka|pangkal|pgk/i',$key.' '.$name))?'bangka':'belitung';
  $out['store'][$key]=['name'=>$name,'region'=>$region,'revenue'=>$rev,'gross_revenue'=>$gross,'non_salary_revenue_deduction'=>$deduction,'data'=>$u['data']];
  $out['store_total']+=$rev;$out['store_gross_total']+=$gross;$out['store_gross_by_region'][$region]+=$gross;$out['store_base_by_region'][$region]+=$rev;
 }
 foreach(bo_ops_fetch_financials('dapur',$month,false) as $u){
  $key=(string)($u['connection']['system_key']??'');
  if(!$u['ok']){$out['errors'][]=$u['name'].': '.$u['message'];continue;}
  $external=bo_payroll_money($u['data']['sales_revenue']??0);$internal=bo_payroll_money($u['data']['internal_distribution_value']??0);$gross=$external+$internal;
  $deduction=bo_payroll_money($unitSettings[bo_payroll_unit_key('dapur',$key)]['non_salary_revenue_deduction']??0);$basis=max(0,round($gross-$deduction,2));
  $out['dapur'][$key]=['name'=>$u['name'],'revenue'=>$basis,'gross_revenue'=>$gross,'non_salary_revenue_deduction'=>$deduction,'external_revenue'=>$external,'internal_distribution'=>$internal,'data'=>$u['data']];
  $out['dapur_external_total']+=$external;
 }
 // Back Office memakai basis omset Adena Belitung dan Adena Bangka secara terpisah.
 $boSetting=$unitSettings[bo_payroll_unit_key('backoffice','backoffice')]??[];
 $grossBel=bo_payroll_money($out['store_gross_by_region']['belitung']??0);$grossBang=bo_payroll_money($out['store_gross_by_region']['bangka']??0);
 $dedBel=bo_payroll_money($boSetting['bo_belitung_non_salary_deduction']??0);$dedBang=bo_payroll_money($boSetting['bo_bangka_non_salary_deduction']??0);
 $baseBel=max(0,round($grossBel-$dedBel,2));$baseBang=max(0,round($grossBang-$dedBang,2));
 $out['backoffice_gross_belitung']=$grossBel;$out['backoffice_gross_bangka']=$grossBang;$out['backoffice_gross_dapur_external']=bo_payroll_money($out['dapur_external_total']??0);
 $out['backoffice_base_belitung']=$baseBel;$out['backoffice_base_bangka']=$baseBang;
 $out['backoffice_gross_revenue']=round($grossBel+$grossBang,2);$out['backoffice_non_salary_revenue_deduction']=round($dedBel+$dedBang,2);$out['backoffice_revenue']=round($baseBel+$baseBang,2);
 return $out;
}
function bo_payroll_default_target(string $month,string $role): float {bo_payroll_seed_period($month);$role=strtolower(trim($role));$st=bo_exec("SELECT target_value FROM bo_payroll_kpi_target_period_settings WHERE payroll_month=? AND unit_type='dapur' AND system_key='*' AND role_key=? LIMIT 1",[$month,$role]);$v=$st->fetchColumn();return $v!==false?(float)$v:100.0;}
function bo_payroll_target(string $month,string $unitType,string $systemKey,string $role): float {if($unitType!=='dapur')return 100.0;bo_payroll_seed_period($month);$role=strtolower(trim($role));$st=bo_exec("SELECT target_value FROM bo_payroll_kpi_target_period_settings WHERE payroll_month=? AND unit_type='dapur' AND system_key=? AND role_key=? LIMIT 1",[$month,$systemKey,$role]);$v=$st->fetchColumn();if($v!==false)return max(.01,(float)$v);return max(.01,bo_payroll_default_target($month,$role));}

/** Product rates live in editable master rules; each month's rule is independent.\n * Two bases are intentional: Excel Nov 2026 shows Sepiak 425k excluded from\n * ordinary pool but a separate 585k basis for the 5% special commission.\n * Values are entered explicitly; no unsupported POS product mapping is guessed. */
function bo_payroll_product_seed_period(string $month): void {
 if(!bo_payroll_valid_month($month)||!bo_table_exists('bo_payroll_product_rules')||!bo_table_exists('bo_payroll_product_period'))return;
 $run=bo_exec('SELECT status FROM bo_payroll_runs WHERE payroll_month=? LIMIT 1',[$month])->fetch();
 if($run&&in_array((string)($run['status']??''),['final','paid'],true))return;
 // Existing month percentages do not change when a master changes later.
 bo_exec("INSERT IGNORE INTO bo_payroll_product_period(payroll_month,rule_id,unit_type,system_key,product_name,mode,incentive_percentage,excluded_revenue,special_revenue,is_active,created_at) SELECT ?,r.id,r.unit_type,r.system_key,r.product_name,r.mode,r.incentive_percentage,0,0,r.is_active,NOW() FROM bo_payroll_product_rules r WHERE r.is_active=1",[$month]);
}
function bo_payroll_product_period_rows(string $month): array {
 bo_payroll_product_seed_period($month);
 return bo_exec('SELECT p.*,r.product_name AS master_name FROM bo_payroll_product_period p LEFT JOIN bo_payroll_product_rules r ON r.id=p.rule_id WHERE p.payroll_month=? ORDER BY p.unit_type,p.system_key,p.product_name,p.id',[$month])->fetchAll()?:[];
}
function bo_payroll_product_map(string $month): array {
 $out=[];
 foreach(bo_payroll_product_period_rows($month) as $r){if(!(int)$r['is_active'])continue;$out[bo_payroll_unit_key((string)$r['unit_type'],(string)$r['system_key'])][]=$r;}
 return $out;
}
function bo_payroll_product_excluded_total(array $rows): float {
 return round(array_sum(array_map(static fn($r)=>(float)($r['excluded_revenue']??0),$rows)),2);
}
function bo_payroll_product_special_total(array $rows): float {
 $total=0.0;foreach($rows as $r)if((string)$r['mode']==='special')$total+=round((float)$r['special_revenue']*(float)$r['incentive_percentage']/100,2);
 return round($total,2);
}
function bo_payroll_compute(string $month): array {
 bo_payroll_seed_period($month);
 $unitSettings=bo_payroll_unit_settings($month);$employeeSettings=bo_payroll_employee_settings($month);$productMap=bo_payroll_product_map($month);$financial=bo_payroll_financial_map($month,$unitSettings,$productMap);$localKpi=bo_payroll_local_kpi_maps($month);$dapurKpi=bo_payroll_dapur_kpi_map($month);$attendanceDapur=bo_payroll_attendance_map($month,'dapur');$attendanceStore=bo_payroll_attendance_map($month,'store');
 $scheduleLeave=bo_payroll_schedule_leave_map($month);$items=[];$groups=[];$kpiErrors=$dapurKpi['errors'];$payrollErrors=[];
 foreach($financial['store']??[] as $sys=>$fm){$gross=(float)($fm['gross_revenue']??0);$ded=(float)($fm['non_salary_revenue_deduction']??0);if($ded>$gross+0.01)$payrollErrors[]=$sys.': pengurangan omset melebihi omset bruto; periksa input produk/kemasan.';}

 foreach(bo_payroll_assignment_rows($month) as $a){
  $unitType=((string)$a['source_system']==='dapur')?'dapur':'store';$systemKey=(string)$a['system_key'];$unitKey=bo_payroll_unit_key($unitType,$systemKey);
  $us=$unitSettings[$unitKey]??['pool_percentage'=>0,'admin_percentage'=>0,'incentive_method'=>'kpi','non_salary_revenue_deduction'=>0,'daily_worker_salary'=>0,'is_active'=>1,'unit_name'=>$a['system_name']];if(empty($us['is_active']))continue;
  $es=$employeeSettings['assignment:'.(int)$a['assignment_id']]??[];if(isset($es['is_eligible'])&&(int)$es['is_eligible']!==1)continue;
  $fin=$financial[$unitType][$systemKey]??[];$rev=(float)($fin['revenue']??0);$gross=(float)($fin['gross_revenue']??$rev);$revDed=(float)($fin['non_salary_revenue_deduction']??0);$pct=(float)($us['pool_percentage']??0);$adminPct=(float)($us['admin_percentage']??0);
  $incentiveMethod=$unitType==='dapur'?'kpi':(((string)($us['incentive_method']??'kpi'))==='equal'?'equal':'kpi');$budget=round($rev*$pct/100,2);$adminBudget=round($rev*$adminPct/100,2);
  $kpiRaw=0.0;$target=100.0;$score=0.0;$source=$incentiveMethod==='equal'?'Tanpa KPI · dibagi rata':'Belum Final';
  if($unitType==='store'&&$incentiveMethod==='kpi'){$kr=$localKpi['store'][(int)$a['assignment_id']]??null;if($kr){$kpiRaw=(float)$kr['final_score'];$score=max(0,$kpiRaw);$source='KPI Toko Back Office · Final';} if(($es['store_kpi_override']??null)!==null&&$es['store_kpi_override']!==''){$kpiRaw=(float)$es['store_kpi_override'];$score=max(0,$kpiRaw);$source='KPI Toko · Override bulanan (audit)';}}
  elseif($unitType==='dapur'){$kr=$dapurKpi['rows'][$systemKey][(string)$a['external_employee_id']]??null;$target=bo_payroll_target($month,'dapur',$systemKey,(string)$a['role_key']);if($kr){$kpiRaw=max(0,(float)($kr['total_points']??0));$score=$kpiRaw;$source='KPI Dapur · Sinkron';}}
  $attendanceDays=(float)(($unitType==='dapur'?$attendanceDapur['rows']:$attendanceStore['rows'])[(int)$a['assignment_id']]??0);if($unitType==='store'&&$incentiveMethod==='kpi'&&$score>0)$score=round($attendanceDays/10+$score/10,6);$attendanceTarget=$unitType==='dapur'?max(0,(float)($attendanceDapur['target_workdays']??0)):max(0,(float)($attendanceStore['target_workdays']??0));$leaveTarget=max(0,(float)($es['leave_target_workdays']??0));if($leaveTarget<=0)$leaveTarget=$attendanceTarget;
  $row=['source_type'=>'assignment','assignment_id'=>(int)$a['assignment_id'],'bo_user_id'=>null,'employee_key'=>'assignment:'.(int)$a['assignment_id'],'person_id'=>(int)$a['person_id'],'employee_name'=>(string)$a['canonical_name'],'role_key'=>(string)$a['role_key'],'unit_type'=>$unitType,'system_key'=>$systemKey,'unit_name'=>(string)($us['unit_name']??$a['system_name']),'revenue_gross'=>$gross,'revenue_non_salary_deduction'=>$revDed,'revenue_base'=>$rev,'payroll_percentage'=>$pct,'payroll_budget'=>$budget,'admin_percentage'=>$adminPct,'admin_budget'=>$adminBudget,'daily_worker_salary'=>bo_payroll_money($us['daily_worker_salary']??0),'incentive_method'=>$incentiveMethod,'pool_percentage'=>$pct,'pool_amount'=>$budget,'incentive_pool'=>0.0,'kpi_raw'=>$kpiRaw,'kpi_target'=>$target,'kpi_score'=>$score,'kpi_weight'=>0.0,'kpi_source'=>$source,'attendance_days'=>$attendanceDays,'attendance_target'=>$attendanceTarget,'attendance_weight'=>0.0,'attendance_incentive'=>0.0,'incentive_payout_pct'=>(float)($es['incentive_payout_pct']??100), 'special_incentive'=>0.0,'special_incentive_details'=>[],'performance_incentive'=>0.0,'leave_deduction_mode'=>'auto','leave_days'=>0.0,'leave_target_workdays'=>$leaveTarget,'leave_manual_deduction'=>0.0,'leave_effective_days'=>0.0,'leave_revenue'=>0.0,'eligible_revenue'=>$rev,'leave_dates'=>[],'late_early_deduction'=>bo_payroll_money($es['late_early_deduction']??0),'late_early_notes'=>(string)($es['late_early_notes']??''),'base_salary'=>bo_payroll_money($es['base_salary']??0),'overtime'=>bo_payroll_money($es['overtime']??0),'admin_share'=>bo_payroll_money($es['admin_share']??0),'bpjs_kesehatan'=>bo_payroll_money($es['bpjs_kesehatan']??0),'bpjs_ketenagakerjaan'=>bo_payroll_money($es['bpjs_ketenagakerjaan']??0),'pph21'=>bo_payroll_money($es['pph21']??0),'punishment'=>bo_payroll_money($es['punishment']??$es['deduction']??0),'kasbon'=>bo_payroll_money($es['kasbon']??0),'notes'=>(string)($es['notes']??'')];
  $idx=count($items);$items[]=$row;$groups[$unitKey][]=$idx;
 }
 // Back Office: basis omset dan % penggajian dipisah Adena Belitung dan Adena Bangka.
 $boSetting=$unitSettings[bo_payroll_unit_key('backoffice','backoffice')]??['pool_percentage'=>0,'bo_belitung_percentage'=>0,'bo_bangka_percentage'=>0,'admin_percentage'=>0,'incentive_method'=>'equal','daily_worker_salary'=>0,'is_active'=>1,'unit_name'=>'Back Office'];
 if(!empty($boSetting['is_active']))foreach(bo_payroll_admin_rows($month) as $a){
  $es=$employeeSettings['admin:'.(int)$a['id']]??[];if(isset($es['is_eligible'])&&(int)$es['is_eligible']!==1)continue;
  $belBase=(float)($financial['backoffice_base_belitung']??0);$bangBase=(float)($financial['backoffice_base_bangka']??0);$belPct=(float)($boSetting['bo_belitung_percentage']??0);$bangPct=(float)($boSetting['bo_bangka_percentage']??0);$rev=$belBase+$bangBase;$budget=round($belBase*$belPct/100+$bangBase*$bangPct/100,2);$adminPct=(float)($boSetting['admin_percentage']??0);$adminBudget=round($rev*$adminPct/100,2);
  $row=['source_type'=>'backoffice_user','assignment_id'=>null,'bo_user_id'=>(int)$a['id'],'employee_key'=>'admin:'.(int)$a['id'],'person_id'=>null,'employee_name'=>(string)$a['name'],'role_key'=>(string)$a['role_key'],'unit_type'=>'backoffice','system_key'=>'backoffice','unit_name'=>(string)($boSetting['unit_name']??'Back Office'),'revenue_gross'=>(float)($financial['backoffice_gross_revenue']??$rev),'revenue_non_salary_deduction'=>(float)($financial['backoffice_non_salary_revenue_deduction']??0),'revenue_base'=>$rev,'bo_belitung_base'=>$belBase,'bo_bangka_base'=>$bangBase,'bo_belitung_percentage'=>$belPct,'bo_bangka_percentage'=>$bangPct,'payroll_percentage'=>0.0,'payroll_budget'=>$budget,'admin_percentage'=>$adminPct,'admin_budget'=>$adminBudget,'daily_worker_salary'=>0.0,'incentive_method'=>'equal','pool_percentage'=>0.0,'pool_amount'=>$budget,'incentive_pool'=>0.0,'kpi_raw'=>0.0,'kpi_target'=>100.0,'kpi_score'=>0.0,'kpi_weight'=>0.0,'kpi_source'=>'Tanpa KPI · dibagi rata','attendance_days'=>0.0,'attendance_target'=>0.0,'attendance_weight'=>0.0,'attendance_incentive'=>0.0,'incentive_payout_pct'=>(float)($es['incentive_payout_pct']??100),'special_incentive'=>0.0,'special_incentive_details'=>[],'performance_incentive'=>0.0,'leave_deduction_mode'=>'auto','leave_days'=>0.0,'leave_target_workdays'=>max(0,(float)($es['leave_target_workdays']??0)),'leave_manual_deduction'=>0.0,'leave_effective_days'=>0.0,'leave_revenue'=>0.0,'eligible_revenue'=>$rev,'leave_dates'=>[],'late_early_deduction'=>bo_payroll_money($es['late_early_deduction']??0),'late_early_notes'=>(string)($es['late_early_notes']??''),'base_salary'=>bo_payroll_money($es['base_salary']??0),'overtime'=>bo_payroll_money($es['overtime']??0),'admin_share'=>bo_payroll_money($es['admin_share']??0),'bpjs_kesehatan'=>bo_payroll_money($es['bpjs_kesehatan']??0),'bpjs_ketenagakerjaan'=>bo_payroll_money($es['bpjs_ketenagakerjaan']??0),'pph21'=>bo_payroll_money($es['pph21']??0),'punishment'=>bo_payroll_money($es['punishment']??$es['deduction']??0),'kasbon'=>bo_payroll_money($es['kasbon']??0),'notes'=>(string)($es['notes']??'')];
  $idx=count($items);$items[]=$row;$groups['backoffice:backoffice'][]=$idx;
 }
 $unitSummary=[];
 foreach($groups as $unitKey=>$indexes){
  $first=$items[$indexes[0]];$budget=(float)($first['payroll_budget']??0);$adminBudget=(float)($first['admin_budget']??0);$unitType=(string)($first['unit_type']??'');$dailyWorkerSalary=$unitType==='dapur'?(float)($first['daily_worker_salary']??0):0.0;$incentiveMethod=(string)($first['incentive_method']??'kpi');
  $fixed=0.0;$adminShareTotal=0.0;$weightTotal=0.0;foreach($indexes as $i){$fixed+=(float)$items[$i]['base_salary']+(float)$items[$i]['overtime'];$adminShareTotal+=(float)($items[$i]['admin_share']??0);if($incentiveMethod==='kpi')$weightTotal+=max(0,(float)$items[$i]['kpi_score']);}
  $incentivePool=max(0,round($budget-$fixed-$dailyWorkerSalary,2));$equalCount=count($indexes);
  foreach($indexes as $i){$key=(string)($items[$i]['employee_key']??'');$dates=array_keys($scheduleLeave['effective_dates'][$key]??[]);sort($dates);$items[$i]['leave_dates']=$dates;$items[$i]['leave_effective_days']=count($dates);$items[$i]['leave_days']=count($dates);$items[$i]['incentive_gross']=0.0;$items[$i]['performance_incentive']=0.0;$items[$i]['attendance_incentive']=0.0;$items[$i]['incentive_pool']=$incentivePool;$items[$i]['leave_deduction']=0.0;$items[$i]['incentive_redistributed']=0.0;}
  $hasEffectiveLeave=false;foreach($indexes as $i)if((float)$items[$i]['leave_effective_days']>0){$hasEffectiveLeave=true;break;}
  $daily=$hasEffectiveLeave?bo_payroll_daily_sales_weights($month,$unitType,(string)$first['system_key']):['days'=>[],'total'=>0.0,'errors'=>[]];foreach($daily['errors'] as $er)$payrollErrors[]=$first['unit_name'].': '.$er;
  $dailyTotal=max(0,(float)($daily['total']??0));
  if($hasEffectiveLeave&&!empty($daily['errors']))$payrollErrors[]=$first['unit_name'].': perhitungan berbasis tanggal tidak lengkap karena sumber penjualan harian gagal dibaca.';
  // Omset cuti adalah nominal penjualan AKTUAL pada setiap tanggal cuti efektif.
  // Jangan menormalkan omset cuti terhadap total bulanan: normalisasi hanya dipakai
  // untuk membagi pool insentif per hari, bukan untuk menampilkan omset cuti.
  foreach($indexes as $i){
   $leaveRaw=0.0;$leaveBreakdown=[];
   foreach((array)$items[$i]['leave_dates'] as $d){
    $amount=round(max(0,(float)($daily['days'][$d]??0)),2);
    $leaveRaw+=$amount;$leaveBreakdown[$d]=$amount;
   }
   $leaveRevenue=round($leaveRaw,2);
   $items[$i]['leave_revenue']=$leaveRevenue;
   $items[$i]['leave_revenue_daily']=$leaveBreakdown;
   $items[$i]['eligible_revenue']=round(max(0,(float)$first['revenue_base']-$leaveRevenue),2);
   $key=(string)$items[$i]['employee_key'];
   if(!empty($scheduleLeave['missing_schedule_dates'][$key]))$payrollErrors[]=$items[$i]['employee_name'].': ada tanggal periode cuti yang belum memiliki jadwal Kerja/Libur final.';
   if($dailyTotal>0&&$leaveRevenue>(float)$first['revenue_base']+0.01)$payrollErrors[]=$items[$i]['employee_name'].': total omset aktual selama cuti melebihi basis omset payroll; periksa konsistensi sumber omset dan pengurangan non-gaji.';
  }
  // Excel toko KPI: setiap pegawai memakai budget masing-masing, tanpa redistribusi.
  // Omset cuti adalah omset aktual tanggal cuti (tidak diprorata/ditimbang).
  $storeExcelKpi=($unitType==='store'&&$incentiveMethod==='kpi');
  if($storeExcelKpi&&$hasEffectiveLeave){
   if($dailyTotal<=0&&!empty($daily['errors']))$payrollErrors[]=$first['unit_name'].': data omset harian cuti belum terverifikasi.';
   foreach($indexes as $i){
    if((float)$items[$i]['leave_effective_days']<=0)continue;
    foreach($items[$i]['leave_dates'] as $leaveDate){
     if(empty($daily['verified'][$leaveDate])){
      $payrollErrors[]=$items[$i]['employee_name'].': omset tanggal cuti '.$leaveDate.' belum berhasil diverifikasi (bukan dianggap nol).';
     }
    }
   }
  }
  $allocatedGross=0.0;$attTotal=0.0;
  if($unitType==='dapur'&&!$hasEffectiveLeave){
   $attTotal=0.0;foreach($indexes as $i)$attTotal+=max(0,(float)$items[$i]['attendance_days']);
   $attPool=round($incentivePool*.20,2);$perfPool=round($incentivePool-$attPool,2);
   $aAllocated=0.0;$pAllocated=0.0;$lastAtt=null;$lastPerf=null;
   foreach($indexes as $i){
    $days=max(0,(float)$items[$i]['attendance_days']);$kp=max(0,(float)$items[$i]['kpi_score']);
    $aPart=$attTotal>0?round($attPool*$days/$attTotal,2):0.0;
    $pPart=$weightTotal>0?round($perfPool*$kp/$weightTotal,2):0.0;
    $items[$i]['attendance_incentive']=$aPart;$items[$i]['performance_incentive']=$pPart;
    $items[$i]['incentive_gross']=round($aPart+$pPart,2);$aAllocated+=$aPart;$pAllocated+=$pPart;
    if($days>0)$lastAtt=$i;if($kp>0)$lastPerf=$i;
   }
   if($lastAtt!==null&&abs($attPool-$aAllocated)>=.01){$diff=round($attPool-$aAllocated,2);$items[$lastAtt]['attendance_incentive']+=$diff;$items[$lastAtt]['incentive_gross']+=$diff;}
   if($lastPerf!==null&&abs($perfPool-$pAllocated)>=.01){$diff=round($perfPool-$pAllocated,2);$items[$lastPerf]['performance_incentive']+=$diff;$items[$lastPerf]['incentive_gross']+=$diff;}
   $allocatedGross=round(array_sum(array_map(fn($i)=>(float)$items[$i]['incentive_gross'],$indexes)),2);
   if($incentivePool>0&&($attTotal<=0||$weightTotal<=0))$payrollErrors[]=$first['unit_name'].': kehadiran atau poin kerja Dapur kosong (Excel 20%/80%).';
  } elseif($storeExcelKpi){
   $regularAllocated=0.0;$lastRegular=null;
   foreach($indexes as $i){
    $isLeave=(float)$items[$i]['leave_effective_days']>0;
    $effectiveBudget=$isLeave?round((float)$items[$i]['eligible_revenue']*(float)$first['payroll_percentage']/100,2):$budget;
    $effectivePool=max(0,round($effectiveBudget-$fixed,2));
    $items[$i]['effective_payroll_budget']=$effectiveBudget;
    $items[$i]['effective_incentive_pool']=$effectivePool;
    $w=max(0,(float)$items[$i]['kpi_score']);
    $gross=$weightTotal>0?round($effectivePool*$w/$weightTotal,2):0.0;
    $items[$i]['incentive_gross']=$gross;
    $items[$i]['performance_incentive']=$gross;
    $items[$i]['leave_deduction']=$isLeave&&$weightTotal>0?max(0,round($incentivePool*$w/$weightTotal-$gross,2)):0.0;
    $allocatedGross+=$gross;
    // Pembulatan selisih satuan hanya pada penerima non-cuti, bukan redistribusi cuti.
    if(!$isLeave&&$w>0){$regularAllocated+=$gross;$lastRegular=$i;}
   }
   // Tidak melakukan balancing agar angka per karyawan mengikuti ROUND Excel.
  } elseif($hasEffectiveLeave&&$dailyTotal>0&&$incentivePool>0){
   if($unitType==='dapur')$payrollErrors[]=$first['unit_name'].': cuti Dapur belum memiliki rekonsiliasi Excel 20%/80%; finalisasi diblokir.';
   $dayRows=$daily['days'];$dayAllocated=0.0;$dayKeys=array_keys($dayRows);$lastDay=end($dayKeys);
   foreach($dayRows as $date=>$raw){$dayPool=($date===$lastDay)?round($incentivePool-$dayAllocated,2):round($incentivePool*((float)$raw/$dailyTotal),2);$dayAllocated+=$dayPool;if($dayPool<=0)continue;
    $recipients=[];$den=0.0;foreach($indexes as $i){if(!empty($scheduleLeave['effective_dates'][(string)$items[$i]['employee_key']][$date]))continue;$w=$incentiveMethod==='equal'?1.0:max(0,(float)$items[$i]['kpi_score']);if($w>0){$recipients[$i]=$w;$den+=$w;}}
    if($den<=0)continue;$alloc=0.0;$lastRecipient=array_key_last($recipients);foreach($recipients as $i=>$w){$add=$i===$lastRecipient?round($dayPool-$alloc,2):round($dayPool*$w/$den,2);$items[$i]['incentive_gross']=round((float)$items[$i]['incentive_gross']+$add,2);$items[$i]['performance_incentive']=$items[$i]['incentive_gross'];$alloc+=$add;$allocatedGross+=$add;}
   }
  } else {
   if($hasEffectiveLeave)$payrollErrors[]=$first['unit_name'].': omset transaksi harian tidak tersedia; penyesuaian cuti berbasis tanggal belum dapat dihitung.';
   $baseAllocated=0.0;$last=null;foreach($indexes as $i){$w=$incentiveMethod==='equal'?1.0:max(0,(float)$items[$i]['kpi_score']);$den=$incentiveMethod==='equal'?$equalCount:$weightTotal;$gross=$den>0?round($incentivePool*$w/$den,2):0.0;$items[$i]['incentive_gross']=$gross;$items[$i]['performance_incentive']=$gross;$baseAllocated+=$gross;if($w>0)$last=$i;}if($last!==null){$r=round($incentivePool-$baseAllocated,2);if(abs($r)>=0.01){$items[$last]['incentive_gross']=round((float)$items[$last]['incentive_gross']+$r,2);$items[$last]['performance_incentive']=$items[$last]['incentive_gross'];}}$allocatedGross=array_sum(array_map(fn($i)=>(float)$items[$i]['incentive_gross'],$indexes));
  }
  // Product commissions are separate from regular KPI pools; packaging stays 0%.
  $productRules=$unitType==='store'?($productMap[$unitKey]??[]):[];
  $specialTotal=bo_payroll_product_special_total($productRules);
  $specialPerEmployee=$equalCount>0?round($specialTotal/$equalCount,2):0.0;
  $specialAllocated=0.0;$lastSpecial=$equalCount>0?$indexes[$equalCount-1]:null;
  foreach($indexes as $i){
   $items[$i]['special_incentive']=($i===$lastSpecial)?round($specialTotal-$specialAllocated,2):$specialPerEmployee;
   $specialAllocated+=$items[$i]['special_incentive'];
   $items[$i]['special_incentive_details']=[];
   foreach($productRules as $rule)if((string)$rule['mode']==='special'&& (float)$rule['special_revenue']>0){
    $items[$i]['special_incentive_details'][]=['product'=>$rule['product_name'],'percentage'=>(float)$rule['incentive_percentage'],'revenue'=>(float)$rule['special_revenue'],'pool'=>round((float)$rule['special_revenue']*(float)$rule['incentive_percentage']/100,2),'eligible_employees'=>$equalCount];
   }
   $gross=(float)$items[$i]['incentive_gross'];$items[$i]['kpi_weight']=$incentivePool>0?$gross/$incentivePool:0.0;
   $late=min($gross,bo_payroll_money($items[$i]['late_early_deduction']??0));$items[$i]['late_early_deduction']=$late;
   $factor=max(0,min(100,(float)($items[$i]['incentive_payout_pct']??100)))/100;
   // The payout factor is explicit for cases like the Nov 2026 Dapur slip
   // (50% for certain employees), never hard-coded to employee names.
   $items[$i]['regular_incentive']=round(max(0,$gross*$factor-$late),2);
   $items[$i]['incentive']=round($items[$i]['regular_incentive']+$items[$i]['special_incentive'],2);
   $items[$i]['take_home']=round(max(0,$items[$i]['base_salary']+$items[$i]['overtime']+$items[$i]['admin_share']+$items[$i]['incentive']-$items[$i]['bpjs_kesehatan']-$items[$i]['bpjs_ketenagakerjaan']-$items[$i]['pph21']-$items[$i]['punishment']-$items[$i]['kasbon']),2);
  }
  $canDistribute=$incentiveMethod==='equal'?$equalCount>0:$weightTotal>0;$real=0.0;foreach($indexes as $i)$real+=(float)$items[$i]['take_home'];
  $unitSummary[$unitKey]=['unit_name'=>$first['unit_name'],'unit_type'=>$unitType,'system_key'=>$first['system_key'],'incentive_method'=>$incentiveMethod,'revenue_gross'=>$first['revenue_gross'],'revenue_non_salary_deduction'=>$first['revenue_non_salary_deduction'],'revenue'=>$first['revenue_base'],'percentage'=>$first['payroll_percentage'],'bo_belitung_base'=>$first['bo_belitung_base']??0,'bo_bangka_base'=>$first['bo_bangka_base']??0,'bo_belitung_percentage'=>$first['bo_belitung_percentage']??0,'bo_bangka_percentage'=>$first['bo_bangka_percentage']??0,'budget'=>$budget,'admin_percentage'=>$first['admin_percentage']??0,'admin_budget'=>$adminBudget,'admin_share_total'=>$adminShareTotal,'admin_variance'=>$adminBudget-$adminShareTotal,'daily_worker_salary'=>$dailyWorkerSalary,'fixed_gross'=>$fixed,'incentive_pool'=>$incentivePool,'attendance_pool'=>$unitType==='dapur'&& !$hasEffectiveLeave?round($incentivePool*.20,2):0.0,'performance_pool'=>$unitType==='dapur'&& !$hasEffectiveLeave?round($incentivePool*.80,2):$incentivePool,'attendance_total'=>($attTotal??0.0),'attendance_target'=>0.0,'incentive_redistributed'=>0.0,'incentive_distributed'=>$allocatedGross,'incentive_regular_paid'=>round(array_sum(array_map(fn($i)=>(float)($items[$i]['regular_incentive']??0),$indexes)),2),'special_incentive_pool'=>$specialTotal,'special_incentive_distributed'=>$specialAllocated,'incentive_pending'=>max(0,round($incentivePool-array_sum(array_map(fn($i)=>(float)($items[$i]['regular_incentive']??0),$indexes)),2)),'realization'=>$real,'variance'=>$budget-$real,'over_budget'=>($fixed+$dailyWorkerSalary)>$budget,'admin_over_budget'=>$adminShareTotal>$adminBudget];
 }
 $tot=['special_incentive'=>0.0,'base_salary'=>0.0,'overtime'=>0.0,'admin_share'=>0.0,'incentive'=>0.0,'incentive_gross'=>0.0,'leave_deduction'=>0.0,'late_early_deduction'=>0.0,'admin_budget'=>0.0,'daily_worker_salary'=>0.0,'bpjs_kesehatan'=>0.0,'bpjs_ketenagakerjaan'=>0.0,'pph21'=>0.0,'punishment'=>0.0,'kasbon'=>0.0,'take_home'=>0.0,'budget'=>0.0];foreach($items as $it)foreach(['special_incentive','base_salary','overtime','admin_share','incentive','incentive_gross','leave_deduction','late_early_deduction','bpjs_kesehatan','bpjs_ketenagakerjaan','pph21','punishment','kasbon','take_home'] as $k)$tot[$k]+=(float)($it[$k]??0);foreach($unitSummary as $u){$tot['budget']+=(float)$u['budget'];$tot['admin_budget']+=(float)($u['admin_budget']??0);$tot['daily_worker_salary']+=(float)($u['daily_worker_salary']??0);}
 return ['month'=>$month,'items'=>$items,'totals'=>$tot,'unit_summary'=>$unitSummary,'financial'=>$financial,'kpi_errors'=>$kpiErrors,'financial_errors'=>$financial['errors'],'payroll_errors'=>array_values(array_unique($payrollErrors))];
}

/**
 * Payroll runs are immutable after Final & Lock.  A saved Draft is also a
 * persisted snapshot, and GET requests must not recalculate it.
 * All versions are recorded inside the same transaction as their mutations.
 */
function bo_payroll_assert_editable_month(string $month): void {
 if(!bo_payroll_valid_month($month))throw new RuntimeException('Periode payroll tidak valid.');
 $r=bo_exec('SELECT status FROM bo_payroll_runs WHERE payroll_month=? LIMIT 1 FOR UPDATE',[$month])->fetch();
 if($r&&in_array((string)$r['status'],['final','paid'],true)){
  throw new RuntimeException('Payroll '.$month.' sudah Final & Lock atau Paid. Komponen periode ini tidak dapat diedit.');
 }
}

function bo_payroll_validate_final_calc(array $calc): void {
 if(!empty($calc['financial_errors'])||!empty($calc['kpi_errors'])||!empty($calc['payroll_errors'])){
  throw new RuntimeException('Finalisasi dibatalkan karena ada sumber omset/KPI/jadwal cuti yang belum valid. Periksa peringatan pada halaman payroll.');
 }
 if(empty($calc['items']))throw new RuntimeException('Belum ada pegawai eligible.');
 foreach($calc['items'] as $it){
  $method=(string)($it['incentive_method']??'kpi');
  if($method==='kpi'&&((float)($it['kpi_score']??0)<=0||str_contains((string)($it['kpi_source']??''),'Belum Final'))){
   throw new RuntimeException('Finalisasi dibatalkan karena KPI unit belum Final atau KPI Dapur belum tersedia.');
  }
 }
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

function bo_payroll_record_version(int $runId,string $eventKey,int $userId,?string $reason=null): void {
 // Must be called under a transaction with the parent run locked.
 if(!bo_table_exists('bo_payroll_versions'))throw new RuntimeException('Migrasi tabel histori payroll belum tersedia.');
 $head=bo_exec('SELECT * FROM bo_payroll_runs WHERE id=?',[$runId])->fetch();
 if(!$head)throw new RuntimeException('Payroll tidak ditemukan ketika menyimpan histori.');
 $items=bo_exec('SELECT * FROM bo_payroll_items WHERE run_id=? ORDER BY id',[$runId])->fetchAll()?:[];
 $headerJson=json_encode($head,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
 $itemsJson=json_encode($items,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
 $hash=hash('sha256',$headerJson."\n".$itemsJson);
 $version=(int)bo_exec('SELECT COALESCE(MAX(version_no),0)+1 FROM bo_payroll_versions WHERE run_id=?',[$runId])->fetchColumn();
 bo_exec('INSERT INTO bo_payroll_versions(run_id,payroll_month,version_no,event_key,status,header_json,items_json,snapshot_sha256,reason,recorded_by,recorded_at) VALUES(?,?,?,?,?,?,?,?,?,?,NOW())',
  [$runId,$head['payroll_month'],$version,$eventKey,$head['status'],$headerJson,$itemsJson,$hash,$reason,$userId]);
}

function bo_payroll_versions(string $month): array {
 if(!bo_table_exists('bo_payroll_versions'))return [];
 return bo_exec('SELECT version_no,event_key,status,reason,recorded_by,recorded_at,snapshot_sha256 FROM bo_payroll_versions WHERE payroll_month=? ORDER BY version_no DESC',[$month])->fetchAll()?:[];
}

/** Null = no audit baseline yet (pre-patch), true/false = integrity result. */
function bo_payroll_verify_locked_snapshot(int $runId): ?bool {
 $latest=bo_exec('SELECT snapshot_sha256 FROM bo_payroll_versions WHERE run_id=? ORDER BY version_no DESC LIMIT 1',[$runId])->fetchColumn();
 if($latest===false)return null;
 $head=bo_exec('SELECT * FROM bo_payroll_runs WHERE id=?',[$runId])->fetch();
 if(!$head)return false;
 $items=bo_exec('SELECT * FROM bo_payroll_items WHERE run_id=? ORDER BY id',[$runId])->fetchAll()?:[];
 $headerJson=json_encode($head,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
 $itemsJson=json_encode($items,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
 return hash_equals((string)$latest,hash('sha256',$headerJson."\n".$itemsJson));
}

/** Save a new Draft or deliberately RE-CALCULATE an existing Draft. */
function bo_payroll_save_run(string $month,int $userId,bool $finalize=false): int {
 if(!bo_payroll_valid_month($month))throw new RuntimeException('Periode payroll tidak valid.');
 if($finalize)return bo_payroll_finalize_saved_run($month,$userId);
 bo_payroll_assert_editable_month($month);
 if(bo_employee_choice_ready()){
   $unresolved=bo_employee_unresolved_conflicts($month);
   if($unresolved){
     $names=implode(', ',array_map(static fn($p)=>(string)$p['canonical_name'],$unresolved));
     throw new RuntimeException('Ada pegawai dengan email sama di beberapa cabang belum dipilih penempatan aktifnya: '.$names.'. Buka menu Pegawai untuk menentukan satu penempatan sebelum menghitung ulang payroll.');
   }
 }
 $calc=bo_payroll_compute($month);
 if(empty($calc['items']))throw new RuntimeException('Tidak ada pegawai untuk disimpan sebagai Draft.');
 bo_db()->beginTransaction();
 try{
  $existing=bo_exec('SELECT * FROM bo_payroll_runs WHERE payroll_month=? LIMIT 1 FOR UPDATE',[$month])->fetch();
  if($existing&&in_array((string)$existing['status'],['final','paid'],true))throw new RuntimeException('Payroll bulan ini sudah dikunci.');
  $snap=json_encode(['financial'=>$calc['financial'],'unit_summary'=>$calc['unit_summary'],'kpi_errors'=>$calc['kpi_errors'],'financial_errors'=>$calc['financial_errors'],'payroll_errors'=>$calc['payroll_errors'],'snapshot_schema'=>2],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
  $totalDeduction=$calc['totals']['bpjs_kesehatan']+$calc['totals']['bpjs_ketenagakerjaan']+$calc['totals']['pph21']+$calc['totals']['punishment']+$calc['totals']['kasbon'];
  if($existing){
   $runId=(int)$existing['id'];
   // Preserve the original legacy Draft as well as subsequent versions.
   bo_payroll_record_version($runId,'before_draft_recalc',$userId,'Arsip sebelum hitung ulang eksplisit');
   bo_exec("UPDATE bo_payroll_runs SET status='draft',total_base_salary=?,total_incentive=?,total_allowance=0,total_overtime=?,total_admin_share=?,total_bpjs_kesehatan=?,total_bpjs_ketenagakerjaan=?,total_pph21=?,total_punishment=?,total_kasbon=?,total_deduction=?,total_adjustment=0,total_take_home=?,snapshot_json=?,updated_by=?,updated_at=NOW() WHERE id=? AND status='draft'",[$calc['totals']['base_salary'],$calc['totals']['incentive'],$calc['totals']['overtime'],$calc['totals']['admin_share'],$calc['totals']['bpjs_kesehatan'],$calc['totals']['bpjs_ketenagakerjaan'],$calc['totals']['pph21'],$calc['totals']['punishment'],$calc['totals']['kasbon'],$totalDeduction,$calc['totals']['take_home'],$snap,$userId,$runId]);
   bo_exec('DELETE FROM bo_payroll_items WHERE run_id=?',[$runId]);
  } else {
   bo_exec("INSERT INTO bo_payroll_runs(payroll_month,status,total_base_salary,total_incentive,total_allowance,total_overtime,total_admin_share,total_bpjs_kesehatan,total_bpjs_ketenagakerjaan,total_pph21,total_punishment,total_kasbon,total_deduction,total_adjustment,total_take_home,snapshot_json,created_by,updated_by,created_at) VALUES(?,'draft',?,?,0,?,?,?,?,?,?,?,?,0,?,?,?,?,NOW())",[$month,$calc['totals']['base_salary'],$calc['totals']['incentive'],$calc['totals']['overtime'],$calc['totals']['admin_share'],$calc['totals']['bpjs_kesehatan'],$calc['totals']['bpjs_ketenagakerjaan'],$calc['totals']['pph21'],$calc['totals']['punishment'],$calc['totals']['kasbon'],$totalDeduction,$calc['totals']['take_home'],$snap,$userId,$userId]);
   $runId=(int)bo_db()->lastInsertId();
  }
  foreach($calc['items'] as $it){
   $ded=$it['bpjs_kesehatan']+$it['bpjs_ketenagakerjaan']+$it['pph21']+$it['punishment']+$it['kasbon'];
   bo_exec("INSERT INTO bo_payroll_items(run_id,source_type,assignment_id,bo_user_id,person_id,employee_name_snapshot,role_key_snapshot,unit_type,system_key,unit_name_snapshot,revenue_gross,revenue_non_salary_deduction,revenue_base,payroll_budget,admin_percentage,admin_budget,daily_worker_salary,incentive_method,pool_percentage,pool_amount,incentive_pool,kpi_raw,kpi_target,kpi_score,kpi_weight,kpi_source,incentive_gross,leave_deduction,leave_effective_days,leave_revenue,eligible_revenue,late_early_deduction,incentive_redistributed,incentive_amount,base_salary,allowance,overtime,admin_share,bpjs_kesehatan,bpjs_ketenagakerjaan,pph21,punishment,kasbon,deduction,adjustment,take_home,notes,snapshot_json,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,?,?,?,?,?,?,?,?,0,?,?,?,NOW())",[$runId,$it['source_type'],$it['assignment_id'],$it['bo_user_id'],$it['person_id'],$it['employee_name'],$it['role_key'],$it['unit_type'],$it['system_key'],$it['unit_name'],$it['revenue_gross'],$it['revenue_non_salary_deduction'],$it['revenue_base'],$it['payroll_budget'],$it['admin_percentage'],$it['admin_budget'],$it['daily_worker_salary'],$it['incentive_method'],$it['pool_percentage'],$it['pool_amount'],$it['incentive_pool'],$it['kpi_raw'],$it['kpi_target'],$it['kpi_score'],$it['kpi_weight'],$it['kpi_source'],$it['incentive_gross'],$it['leave_deduction'],$it['leave_effective_days'],$it['leave_revenue'],$it['eligible_revenue'],$it['late_early_deduction'],$it['incentive_redistributed'],$it['incentive'],$it['base_salary'],$it['overtime'],$it['admin_share'],$it['bpjs_kesehatan'],$it['bpjs_ketenagakerjaan'],$it['pph21'],$it['punishment'],$it['kasbon'],$ded,$it['take_home'],$it['notes'],json_encode($it,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
  }
  bo_payroll_record_version($runId,'draft_saved',$userId);
  bo_db()->commit();
  return $runId;
 }catch(Throwable $e){if(bo_db()->inTransaction())bo_db()->rollBack();throw $e;}
}

/** Final & Lock NEVER calls bo_payroll_compute(). It locks precisely the saved Draft. */
function bo_payroll_finalize_saved_run(string $month,int $userId): int {
 if(!bo_payroll_valid_month($month))throw new RuntimeException('Periode payroll tidak valid.');
 bo_db()->beginTransaction();
 try{
  $r=bo_exec('SELECT * FROM bo_payroll_runs WHERE payroll_month=? LIMIT 1 FOR UPDATE',[$month])->fetch();
  if(!$r)throw new RuntimeException('Simpan Draft dan periksa nominalnya sebelum Final & Kunci.');
  if((string)$r['status']!=='draft')throw new RuntimeException('Payroll sudah terkunci.');
  if(bo_employee_choice_ready()){
    $conflicts=bo_employee_assignment_conflicts($month);
    foreach($conflicts as $person){
      if(!$person['resolved'])throw new RuntimeException('Pilih penempatan pegawai email ganda '.(string)$person['canonical_name'].' sebelum Final & Kunci.');
    }
  }
  $r['items']=bo_exec('SELECT * FROM bo_payroll_items WHERE run_id=? ORDER BY id',[(int)$r['id']])->fetchAll()?:[];
  if(!$r['items'])throw new RuntimeException('Draft tidak memiliki rincian pegawai.');
  // Draft lama mungkin menyimpan beberapa penempatan orang yang sama.
  // Setelah pilihan cabang diubah, wajib Hitung Ulang Draft secara eksplisit
  // sebelum final, agar slip historis tidak dikunci dengan pegawai ganda.
  if(bo_employee_choice_ready()){
    foreach($conflicts as $person){
      $ids=array_map(static fn($a)=>(int)$a['id'],$person['assignments']);
      $adminIds=array_map(static fn($a)=>(int)$a['id'],$person['bo_users']);
      foreach($r['items'] as $item){
        $assignment=(int)($item['assignment_id']??0);
        $boUser=(int)($item['bo_user_id']??0);
        if(($assignment>0 && in_array($assignment,$ids,true) && $assignment!==(int)$person['selected_assignment_id'])
            ||($boUser>0 && in_array($boUser,$adminIds,true) && $boUser!==(int)$person['selected_bo_user_id'])){
          throw new RuntimeException('Draft masih memiliki penempatan lama untuk '.(string)$person['canonical_name'].'. Pilih cabang/BO yang benar, Hitung Ulang & Simpan Draft, lalu baru Final & Kunci.');
        }
      }
    }
  }
  $snapshot=json_decode((string)($r['snapshot_json']??''),true);
  if(!is_array($snapshot)||!isset($snapshot['financial'],$snapshot['unit_summary'])){
   throw new RuntimeException('Snapshot Draft tidak lengkap. Simpan Draft setelah verifikasi sebelum Final & Kunci.');
  }
  foreach($r['items'] as $savedItem){
   if(!is_array(json_decode((string)($savedItem['snapshot_json']??''),true))){
    throw new RuntimeException('Ada rincian snapshot pegawai yang tidak lengkap. Verifikasi dan simpan Draft terlebih dahulu.');
   }
  }
  $calc=bo_payroll_saved_calc($r);
  bo_payroll_validate_final_calc($calc);
  // Only the currently saved, fully reconciled Excel reference can be locked.
  bo_pv_assert_all_matched($r,true);
  $sum=round(array_sum(array_map(static fn($item)=>(float)($item['take_home']??0),$r['items'])),2);
  if(abs($sum-(float)$r['total_take_home'])>0.02)throw new RuntimeException('Total THP Draft berbeda dari rincian pegawai. Verifikasi Draft sebelum dikunci.');
  bo_payroll_record_version((int)$r['id'],'before_final_lock',$userId);
  bo_exec("UPDATE bo_payroll_runs SET status='final',finalized_by=?,finalized_at=NOW(),updated_by=?,updated_at=NOW() WHERE id=? AND status='draft'",[$userId,$userId,(int)$r['id']]);
  bo_payroll_record_version((int)$r['id'],'final_locked',$userId);
  bo_db()->commit();return (int)$r['id'];
 }catch(Throwable $e){if(bo_db()->inTransaction())bo_db()->rollBack();throw $e;}
}

function bo_payroll_mark_paid(string $month,int $userId): void {
 bo_db()->beginTransaction();
 try{
  $r=bo_exec('SELECT * FROM bo_payroll_runs WHERE payroll_month=? LIMIT 1 FOR UPDATE',[$month])->fetch();
  if(!$r||(string)$r['status']!=='final')throw new RuntimeException('Payroll harus berstatus Final sebelum ditandai Dibayar.');
  if(bo_payroll_verify_locked_snapshot((int)$r['id'])===false){
   throw new RuntimeException('Integritas data Final tidak cocok dengan histori. Pembayaran diblokir sampai diperiksa.');
  }
  bo_payroll_record_version((int)$r['id'],'before_paid',$userId);
  bo_exec("UPDATE bo_payroll_runs SET status='paid',paid_by=?,paid_at=NOW(),updated_by=?,updated_at=NOW() WHERE id=? AND status='final'",[$userId,$userId,(int)$r['id']]);
  bo_payroll_record_version((int)$r['id'],'paid',$userId);
  bo_db()->commit();
 }catch(Throwable $e){if(bo_db()->inTransaction())bo_db()->rollBack();throw $e;}
}

function bo_payroll_run(string $month): ?array {
 if(!bo_payroll_valid_month($month))return null;
 $r=bo_exec('SELECT * FROM bo_payroll_runs WHERE payroll_month=? LIMIT 1',[$month])->fetch();
 if(!$r)return null;
 $r['items']=bo_exec("SELECT * FROM bo_payroll_items WHERE run_id=? ORDER BY FIELD(unit_type,'store','dapur','backoffice'),unit_name_snapshot,employee_name_snapshot",[(int)$r['id']])->fetchAll()?:[];
 return $r;
}
