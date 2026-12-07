<?php
require_once __DIR__.'/../ProductCatalog.php';
require_once __DIR__.'/../Payroll.php';
require_once __DIR__.'/EmployeeSalary.php';
function pf_sources(string $month, string $branch = 'belitung'): array {
 if(!in_array($branch,['belitung','bangka'],true))throw new DomainException('Cabang tidak valid.');
 $out=['errors'=>[],'month'=>$month];$conn=null;
 $read=function(string $key,callable $fn)use(&$out){try{$out[$key]=$fn();}catch(Throwable $e){error_log('Payroll foundation '.$key.': '.$e->getMessage());$out['errors'][$key]=$e instanceof DomainException?$e->getMessage():'Data belum tersedia; periksa log server.';}};
 $read('catalog',function()use($branch){pc_schema();if(!bo_exec('SELECT 1 FROM bo_product_sync_state WHERE branch=?',[$branch])->fetchColumn())throw new DomainException('Master produk belum disinkronkan.');return pc_rows($branch);});
 $read('catalog_state',function()use($branch){pc_schema();return bo_exec('SELECT * FROM bo_product_sync_state WHERE branch=?',[$branch])->fetch()?:null;});
 $read('connection',fn()=>pc_connection($branch));
 $conn=$out['connection']??null;
 if($conn){
  $read('omset',function()use($conn,$month){$d=pc_api($conn,'dashboard_summary',['month'=>$month])['data'];if(!empty($d['errors']['month_sales'])||($d['month']['period']??null)!==$month||!is_numeric($d['revenue_month']??null))throw new DomainException('Omset dashboard tidak valid.');return $d['revenue_month'];});
  $read('finance',function()use($conn,$month){$d=pc_api($conn,'financial_summary',['month'=>$month,'include_rows'=>0])['data'];if(($d['month']??null)!==$month||!is_numeric($d['sales_revenue']??null))throw new DomainException('Omset keuangan tidak valid.');return $d['sales_revenue'];});
  $read('daily',function()use($conn,$month){$d=pc_api($conn,'payroll_daily',['month'=>$month])['data'];if(($d['month']??null)!==$month||!is_array($d['products']??null)||count($d['rows']??[])!==(int)date('t',strtotime($month.'-01')))throw new DomainException('Omset harian belum lengkap.');return $d;});
  if(isset($_GET['transactions']))$read('transactions',function()use($conn,$month){$offset=max(0,(int)($_GET['offset']??0));$d=pc_api($conn,'sales_list',['start_date'=>$month.'-01','end_date'=>date('Y-m-t',strtotime($month.'-01')),'paged'=>1,'limit'=>100,'offset'=>$offset])['data'];if(!isset($d['pagination']))throw new DomainException('API transaksi belum mendukung pagination.');return $d;});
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
