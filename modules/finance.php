<?php
require_once __DIR__.'/../core/OperationalSummary.php';
require_once __DIR__.'/../core/Payroll.php';

$view=(string)($_GET['view']??'summary');
$allowedViews=['summary','purchases','expenses','store_expenses','payments','settings','payroll','profit','cashflow'];
if(!in_array($view,$allowedViews,true)) $view='summary';
$month=(string)($_GET['month']??date('Y-m'));
if(!preg_match('/^\d{4}-\d{2}$/',$month)) $month=date('Y-m');
$start=$month.'-01';
$end=date('Y-m-d',strtotime($start.' +1 month'));
$user=bo_user()??[];
$userId=(int)($user['id']??0);
$canWrite=in_array(strtolower((string)($user['role_key']??'')),['owner','admin'],true);

function bo_fin_table_exists(string $table): bool {
  static $cache=[];
  if(array_key_exists($table,$cache)) return $cache[$table];
  try{
    $st=bo_exec('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',[$table]);
    return $cache[$table]=((int)$st->fetchColumn()>0);
  }catch(Throwable $e){ return $cache[$table]=false; }
}
function bo_fin_uuid(): string {
  $d=random_bytes(16);$d[6]=chr((ord($d[6])&0x0f)|0x40);$d[8]=chr((ord($d[8])&0x3f)|0x80);
  return vsprintf('%s%s-%s-%s-%s-%s%s%s',[...str_split(bin2hex($d),4)]);
}
function bo_fin_token(): string {
  bo_session_start();
  if(empty($_SESSION['bo_fin_csrf'])) $_SESSION['bo_fin_csrf']=bin2hex(random_bytes(24));
  return (string)$_SESSION['bo_fin_csrf'];
}
function bo_fin_check_token(): void {
  bo_session_start();
  $sent=(string)($_POST['csrf']??'');
  if($sent==='' || empty($_SESSION['bo_fin_csrf']) || !hash_equals((string)$_SESSION['bo_fin_csrf'],$sent)) throw new RuntimeException('Sesi formulir tidak valid. Muat ulang halaman dan coba kembali.');
}
function bo_fin_status_label(string $s): string { return match($s){'draft'=>'Draft','submitted'=>'Diajukan','approved'=>'Disetujui','paid'=>'Dibayar','rejected'=>'Ditolak','cancelled'=>'Dibatalkan',default=>$s}; }
function bo_fin_number(string $prefix): string { return $prefix.'-'.date('Ymd-His').'-'.random_int(100,999); }
function bo_fin_audit(string $entity,int $id,string $action,array $payload,int $uid): void {
  if(!bo_fin_table_exists('bo_finance_audit_logs')) return;
  bo_exec('INSERT INTO bo_finance_audit_logs(entity_type,entity_id,action_key,payload_json,acted_by) VALUES(?,?,?,?,?)',[$entity,$id,$action,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$uid]);
}
function bo_fin_redirect(string $view,string $month,string $notice='',string $type='ok'): never {
  $q=['p'=>'finance','view'=>$view,'month'=>$month];
  if($notice!==''){$q['notice']=$notice;$q['notice_type']=$type;}
  header('Location: ?'.http_build_query($q));exit;
}
function bo_fin_post(string $key,string $default=''): string { return trim((string)($_POST[$key]??$default)); }
function bo_fin_rows(array $units,string $key): array {
  $out=[];
  foreach($units as $unit){ if(!$unit['ok']) continue; foreach((array)($unit['data'][$key]??[]) as $r){ if(!is_array($r))continue;$r['_unit']=$unit['name'];$out[]=$r; } }
  usort($out,fn($a,$b)=>strcmp((string)($b['date']??''),(string)($a['date']??'')));
  return $out;
}
function bo_fin_local_totals(string $start,string $end): array {
  $out=['expenses'=>0.0,'requests_pending'=>0.0,'requests_paid'=>0.0];
  if(bo_fin_table_exists('bo_expenses')){
    $st=bo_exec("SELECT COALESCE(SUM(amount),0) FROM bo_expenses WHERE expense_date>=? AND expense_date<? AND status IN ('approved','paid') AND deleted_at IS NULL",[$start,$end]);$out['expenses']=(float)$st->fetchColumn();
  }
  if(bo_fin_table_exists('bo_payment_requests')){
    $st=bo_exec("SELECT COALESCE(SUM(CASE WHEN status IN ('draft','submitted','approved') THEN amount ELSE 0 END),0) pending,COALESCE(SUM(CASE WHEN status='paid' THEN amount ELSE 0 END),0) paid FROM bo_payment_requests WHERE request_date>=? AND request_date<? AND deleted_at IS NULL",[$start,$end]);
    $r=$st->fetch()?:[];$out['requests_pending']=(float)($r['pending']??0);$out['requests_paid']=(float)($r['paid']??0);
  }
  return $out;
}

$schemaReady=bo_fin_table_exists('bo_expense_categories')&&bo_fin_table_exists('bo_expenses')&&bo_fin_table_exists('bo_payment_requests');
$notice=(string)($_GET['notice']??'');$noticeType=(string)($_GET['notice_type']??'ok');

if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!$canWrite) bo_fin_redirect($view,$month,'Akses tulis hanya untuk Owner atau Admin.','err');
  if(!$schemaReady) bo_fin_redirect($view,$month,'SQL Back Office belum diimpor.','err');
  try{
    bo_fin_check_token();$action=bo_fin_post('action');
    if($action==='save_payroll_unit'){
      bo_db()->beginTransaction();
      bo_payroll_assert_editable_month($month);
      $unitType=bo_fin_post('unit_type');$systemKey=bo_fin_post('system_key');$unitName=bo_fin_post('unit_name');$pct=(float)str_replace(',','.',bo_fin_post('pool_percentage','0'));$adminPct=(float)str_replace(',','.',bo_fin_post('admin_percentage','0'));$incentiveMethod=bo_fin_post('incentive_method','kpi');$nonSalaryDeduction=(float)str_replace(',','.',bo_fin_post('non_salary_revenue_deduction','0'));$dailyWorkerSalary=(float)str_replace(',','.',bo_fin_post('daily_worker_salary','0'));$dedMode=bo_fin_post('product_deduction_mode','manual');if(!in_array($dedMode,['manual','products'],true)||$unitType!=='store')$dedMode='manual';
      if(!in_array($unitType,['store','dapur','backoffice'],true)||$systemKey==='') throw new RuntimeException('Unit payroll tidak valid.');
      if($pct<0||$pct>100||$adminPct<0||$adminPct>100) throw new RuntimeException('Persentase Penggajian dan Admin harus 0–100%.');if(!in_array($incentiveMethod,['kpi','equal'],true))$incentiveMethod='kpi';if($unitType==='dapur')$incentiveMethod='kpi';if($unitType==='backoffice')$incentiveMethod='equal';if($nonSalaryDeduction<0||floor($nonSalaryDeduction)!=$nonSalaryDeduction) throw new RuntimeException('Pengurangan Omset Non-Gaji harus berupa rupiah bulat dan tidak boleh negatif.');if($dailyWorkerSalary<0||floor($dailyWorkerSalary)!=$dailyWorkerSalary) throw new RuntimeException('Gaji Tenaga Harian harus berupa rupiah bulat dan tidak boleh negatif.');if($unitType!=='dapur')$dailyWorkerSalary=0;
      bo_payroll_seed_period($month);
      bo_exec("INSERT INTO bo_payroll_unit_period_settings(payroll_month,unit_type,system_key,unit_name,pool_percentage,admin_percentage,incentive_method,non_salary_revenue_deduction,product_deduction_mode,daily_worker_salary,is_active,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE unit_name=VALUES(unit_name),pool_percentage=VALUES(pool_percentage),admin_percentage=VALUES(admin_percentage),incentive_method=VALUES(incentive_method),non_salary_revenue_deduction=VALUES(non_salary_revenue_deduction),product_deduction_mode=VALUES(product_deduction_mode),daily_worker_salary=VALUES(daily_worker_salary),is_active=VALUES(is_active),seeded_from_month=NULL,updated_at=NOW()",[$month,$unitType,$systemKey,$unitName!==''?$unitName:$systemKey,$pct,$adminPct,$incentiveMethod,$nonSalaryDeduction,$dedMode,$dailyWorkerSalary,isset($_POST['is_active'])?1:0]);
      bo_db()->commit();
      bo_fin_redirect('payroll',$month,'Persentase, metode insentif, dan komponen unit disimpan.');
    }
    if($action==='save_backoffice_region'){
      bo_db()->beginTransaction();
      bo_payroll_assert_editable_month($month);
      $belPct=(float)str_replace(',','.',bo_fin_post('bo_belitung_percentage','0'));$bangPct=(float)str_replace(',','.',bo_fin_post('bo_bangka_percentage','0'));$belDed=(float)str_replace(',','.',bo_fin_post('bo_belitung_non_salary_deduction','0'));$bangDed=(float)str_replace(',','.',bo_fin_post('bo_bangka_non_salary_deduction','0'));
      if($belPct<0||$belPct>100||$bangPct<0||$bangPct>100)throw new RuntimeException('Persentase penggajian Back Office Belitung/Bangka harus 0–100%.');if(min($belDed,$bangDed)<0||floor($belDed)!=$belDed||floor($bangDed)!=$bangDed)throw new RuntimeException('Pengurangan omset Back Office harus rupiah bulat dan tidak boleh negatif.');
      bo_payroll_seed_period($month);bo_exec("UPDATE bo_payroll_unit_period_settings SET bo_belitung_percentage=?,bo_bangka_percentage=?,bo_belitung_non_salary_deduction=?,bo_bangka_non_salary_deduction=?,updated_at=NOW(),seeded_from_month=NULL WHERE payroll_month=? AND unit_type='backoffice' AND system_key='backoffice'",[$belPct,$bangPct,$belDed,$bangDed,$month]);
      bo_db()->commit();
      bo_fin_redirect('payroll',$month,'Basis omset dan % penggajian Back Office Belitung/Bangka disimpan.');
    }
    if($action==='save_payroll_employee'){
      bo_db()->beginTransaction();
      bo_payroll_assert_editable_month($month);
      $assignmentId=(int)($_POST['assignment_id']??0);$boUserId=(int)($_POST['bo_user_id']??0);
      if($assignmentId<=0&&$boUserId<=0) throw new RuntimeException('Pegawai payroll tidak valid.');
      $base=(float)str_replace(',','.',bo_fin_post('base_salary','0'));
      $overtime=(float)str_replace(',','.',bo_fin_post('overtime','0'));
      $adminShare=(float)str_replace(',','.',bo_fin_post('admin_share','0'));
      $bpjsKesehatan=(float)str_replace(',','.',bo_fin_post('bpjs_kesehatan','0'));
      $bpjsKetenagakerjaan=(float)str_replace(',','.',bo_fin_post('bpjs_ketenagakerjaan','0'));$pph21=(float)str_replace(',','.',bo_fin_post('pph21','0'));
      $punishment=(float)str_replace(',','.',bo_fin_post('punishment','0'));
      $kasbon=(float)str_replace(',','.',bo_fin_post('kasbon','0'));
      $lateEarly=(float)str_replace(',','.',bo_fin_post('late_early_deduction','0'));$lateNotes=bo_fin_post('late_early_notes');
      $payoutPct=(float)str_replace(',','.',bo_fin_post('incentive_payout_pct','100'));
      $overrideText=bo_fin_post('store_kpi_override');$kpiOverride=$overrideText===''?null:(float)str_replace(',','.',$overrideText);
      if($payoutPct<0||$payoutPct>100||($kpiOverride!==null&&($kpiOverride<0||$kpiOverride>1000)))throw new RuntimeException('Faktor insentif 0-100% dan override KPI 0-1000.');
      if(min($base,$overtime,$adminShare,$bpjsKesehatan,$bpjsKetenagakerjaan,$pph21,$punishment,$kasbon,$lateEarly)<0) throw new RuntimeException('Komponen payroll tidak boleh negatif.');
      foreach(['Gaji pokok'=>$base,'Lembur'=>$overtime,'Bagian Admin'=>$adminShare,'BPJS Kesehatan'=>$bpjsKesehatan,'BPJS Ketenagakerjaan'=>$bpjsKetenagakerjaan,'PPh 21'=>$pph21,'Punishment'=>$punishment,'Kasbon'=>$kasbon,'Terlambat/pulang cepat'=>$lateEarly] as $label=>$nominal){
        if(floor($nominal)!=$nominal) throw new RuntimeException($label.' harus berupa rupiah bulat tanpa pecahan desimal.');
      }
      bo_payroll_seed_period($month);
      bo_exec("INSERT INTO bo_payroll_employee_period_settings(payroll_month,assignment_id,bo_user_id,base_salary,overtime,admin_share,bpjs_kesehatan,bpjs_ketenagakerjaan,pph21,punishment,kasbon,leave_deduction_mode,leave_days,leave_target_workdays,leave_manual_deduction,late_early_deduction,late_early_notes,incentive_payout_pct,store_kpi_override,is_eligible,notes,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE base_salary=VALUES(base_salary),overtime=VALUES(overtime),admin_share=VALUES(admin_share),bpjs_kesehatan=VALUES(bpjs_kesehatan),bpjs_ketenagakerjaan=VALUES(bpjs_ketenagakerjaan),pph21=VALUES(pph21),punishment=VALUES(punishment),kasbon=VALUES(kasbon),leave_deduction_mode=VALUES(leave_deduction_mode),leave_days=VALUES(leave_days),leave_target_workdays=VALUES(leave_target_workdays),leave_manual_deduction=VALUES(leave_manual_deduction),late_early_deduction=VALUES(late_early_deduction),late_early_notes=VALUES(late_early_notes),incentive_payout_pct=VALUES(incentive_payout_pct),store_kpi_override=VALUES(store_kpi_override),is_eligible=VALUES(is_eligible),notes=VALUES(notes),seeded_from_month=NULL,updated_at=NOW()",[$month,$assignmentId>0?$assignmentId:null,$boUserId>0?$boUserId:null,$base,$overtime,$adminShare,$bpjsKesehatan,$bpjsKetenagakerjaan,$pph21,$punishment,$kasbon,'auto',0,0,0,$lateEarly,$lateNotes,$payoutPct,$kpiOverride,isset($_POST['is_eligible'])?1:0,bo_fin_post('notes')]);
      bo_db()->commit();
      bo_fin_redirect('payroll',$month,'Komponen payroll pegawai disimpan.');
    }
    if($action==='add_payroll_special_product'){
      bo_db()->beginTransaction();bo_payroll_assert_editable_month($month);
      $unitKey=bo_fin_post('product_system_key');$name=bo_fin_post('product_name');$mode=bo_fin_post('product_mode','special');
      $pct=(float)str_replace(',','.',bo_fin_post('incentive_percentage','0'));
      $validUnits=bo_payroll_unit_settings($month);$unit=$validUnits[bo_payroll_unit_key('store',$unitKey)]??null;
      if(!$unit||$name===''||strlen($name)>480||!in_array($mode,['special','exclude'],true)||$pct<0||$pct>100)throw new RuntimeException('Unit, nama, jenis atau persen insentif produk tidak valid.');
      if($mode==='exclude')$pct=0;
      $existingRule=bo_exec("SELECT id,is_active FROM bo_payroll_product_rules WHERE unit_type='store' AND system_key=? AND product_name=? FOR UPDATE",[$unitKey,$name])->fetch();
      if($existingRule){
        if((int)$existingRule['is_active']===1)throw new RuntimeException('Produk sudah ada untuk unit ini; ubah persentase melalui tabel periode.');
        bo_exec('UPDATE bo_payroll_product_rules SET mode=?,incentive_percentage=?,is_active=1,updated_by=?,updated_at=NOW() WHERE id=?',[$mode,$pct,$userId,(int)$existingRule['id']]);
      }else{
        bo_exec('INSERT INTO bo_payroll_product_rules(unit_type,system_key,product_name,mode,incentive_percentage,is_active,created_by,created_at) VALUES(\'store\',?,?,?,?,1,?,NOW())',[$unitKey,$name,$mode,$pct,$userId]);
      }
      bo_payroll_product_seed_period($month);
      bo_db()->commit();bo_fin_redirect('payroll',$month,'Produk '.$name.' ditambahkan. Isi nominal periode ini pada tabel Insentif Produk Khusus.');
    }
    if($action==='save_payroll_product_month'){
      bo_db()->beginTransaction();bo_payroll_assert_editable_month($month);
      $id=(int)($_POST['product_month_id']??0);
      $row=bo_exec('SELECT * FROM bo_payroll_product_period WHERE id=? AND payroll_month=? FOR UPDATE',[$id,$month])->fetch();
      if(!$row)throw new RuntimeException('Aturan produk untuk periode ini tidak ditemukan.');
      $pct=(float)str_replace(',','.',bo_fin_post('incentive_percentage','0'));
      $excluded=(float)str_replace(',','.',bo_fin_post('excluded_revenue','0'));
      $special=(float)str_replace(',','.',bo_fin_post('special_revenue','0'));
      $mode=bo_fin_post('product_mode');if(!in_array($mode,['special','exclude'],true)||$pct<0||$pct>100||$excluded<0||$special<0)throw new RuntimeException('Persentase/nominal produk tidak valid.');
      if($mode==='exclude'){$pct=0;$special=0;}
      $active=isset($_POST['is_active'])?1:0;
      bo_exec('UPDATE bo_payroll_product_period SET mode=?,incentive_percentage=?,excluded_revenue=?,special_revenue=?,is_active=?,updated_by=?,updated_at=NOW() WHERE id=? AND payroll_month=?',[$mode,$pct,$excluded,$special,$active,$userId,$id,$month]);
      if(isset($_POST['future_default']))bo_exec('UPDATE bo_payroll_product_rules SET mode=?,incentive_percentage=?,is_active=?,updated_by=?,updated_at=NOW() WHERE id=?',[$mode,$pct,$active,$userId,(int)$row['rule_id']]);
      bo_db()->commit();bo_fin_redirect('payroll',$month,'Produk '.$row['product_name'].' disimpan untuk periode '.$month.'.');
    }
    if($action==='import_payroll_nov_excel_inputs'){
      if(strtolower((string)($user['role_key']??''))!=='owner')throw new RuntimeException('Hanya Owner yang boleh memulihkan input acuan Excel.');
      if($view!=='payroll'||$month!=='2026-11')throw new RuntimeException('Pemulihan input acuan hanya berlaku untuk payroll November 2026.');
      $changed=bo_pv_import_nov_inputs($userId);
      bo_fin_redirect('payroll',$month,'Input acuan Excel November dipulihkan dan diarsipkan: '.$changed['employees'].' pegawai, '.$changed['units'].' unit, '.$changed['products'].' produk. Draft lama belum berubah; pengurangan omset produk dan dasar komisi telah dipulihkan terpisah. Klik Hitung Ulang & Simpan Draft, periksa PPh21/Bagian Admin, lalu Validasi Akhir.');
    }
    if($action==='validate_payroll_target'){
      $type=bo_fin_post('target_type');$key=bo_fin_post('target_key');$source=bo_fin_post('source_label');
      $ref=(array)($_POST['reference']??[]);
      $result=bo_pv_validate_target($month,$userId,$type,$key,$source,$ref);
      bo_fin_redirect('payroll',$month,$result['matched']?'Acuan sudah sesuai snapshot dan tercatat di DB.':'Ada perbedaan terhadap Excel: lihat rincian validasi. Perbaiki input, hitung ulang Draft, lalu validasi lagi.',$result['matched']?'ok':'err');
    }
    if($action==='signoff_payroll_validation'){
      bo_pv_signoff($month,$userId);
      bo_fin_redirect('payroll',$month,'Seluruh validasi cocok. Bukti validasi dan pengesahan tercatat permanen di DB.');
    }
    if($action==='recalculate_payroll'){
      bo_payroll_save_run($month,$userId,false);bo_fin_redirect('payroll',$month,'Draft tersimpan di database (snapshot). Riwayat sebelumnya tetap tercatat.');
    }
    if($action==='finalize_payroll'){
      bo_payroll_finalize_saved_run($month,$userId);bo_fin_redirect('payroll',$month,'Snapshot Draft tersimpan dikunci permanen sebagai Final.');
    }
    if($action==='mark_payroll_paid'){
      bo_payroll_mark_paid($month,$userId);bo_fin_redirect('payroll',$month,'Payroll telah ditandai Paid dan tetap terkunci.');
    }
    if($action==='save_category'){
      $id=(int)($_POST['id']??0);$code=strtoupper(preg_replace('/[^A-Z0-9\-_]/','-',bo_fin_post('category_code')));$name=bo_fin_post('category_name');
      if($name==='') throw new RuntimeException('Nama jenis pengeluaran wajib diisi.');
      if($code==='') $code='CUSTOM-'.date('YmdHis');
      $p=[$code,$name,bo_fin_post('group_name'),bo_fin_post('description'),isset($_POST['requires_approval'])?1:0,isset($_POST['requires_evidence'])?1:0,(int)($_POST['sort_order']??0)];
      if($id>0){$p[]=$id;bo_exec('UPDATE bo_expense_categories SET category_code=?,category_name=?,group_name=?,description=?,requires_approval=?,requires_evidence=?,sort_order=?,updated_at=NOW() WHERE id=?',$p);}else{bo_exec('INSERT INTO bo_expense_categories(record_uuid,category_code,category_name,group_name,description,requires_approval,requires_evidence,sort_order,is_active,created_by) VALUES(?,?,?,?,?,?,?,?,1,?)',array_merge([bo_fin_uuid()],$p,[$userId]));}
      bo_fin_redirect('settings',$month,'Jenis pengeluaran disimpan.');
    }
    if($action==='toggle_category'){
      $id=(int)($_POST['id']??0);$active=(int)($_POST['active']??0)===1?1:0;bo_exec('UPDATE bo_expense_categories SET is_active=?,updated_at=NOW() WHERE id=?',[$active,$id]);bo_fin_redirect('settings',$month,'Status jenis pengeluaran diperbarui.');
    }
    if($action==='save_expense'){
      $categoryId=(int)($_POST['category_id']??0);$cat=bo_exec('SELECT * FROM bo_expense_categories WHERE id=? AND is_active=1 LIMIT 1',[$categoryId])->fetch();
      if(!$cat) throw new RuntimeException('Jenis pengeluaran wajib dipilih.');
      $title=bo_fin_post('title');$amount=(float)str_replace(',','.',bo_fin_post('amount','0'));$status=bo_fin_post('status','paid');
      if($title===''||$amount<=0) throw new RuntimeException('Judul dan nominal wajib diisi.');
      if(($cat['category_code']??'')==='OTHER'&&bo_fin_post('description')==='') throw new RuntimeException('Kategori Lain-lain memerlukan uraian rinci.');
      if(!in_array($status,['draft','submitted','approved','paid'],true)) $status='paid';
      $now=date('Y-m-d H:i:s');$expenseNo=bo_fin_number('BOEXP');
      bo_exec("INSERT INTO bo_expenses(record_uuid,expense_no,expense_date,category_id,category_name_snapshot,title,description,amount,vendor_name,payment_method,reference_no,evidence_reference,status,due_date,cost_center_type,cost_center_key,approved_by,approved_at,paid_by,paid_at,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",[
        bo_fin_uuid(),$expenseNo,bo_fin_post('expense_date',date('Y-m-d')),$categoryId,$cat['category_name'],$title,bo_fin_post('description'),$amount,bo_fin_post('vendor_name'),bo_fin_post('payment_method'),bo_fin_post('reference_no'),bo_fin_post('evidence_reference'),$status,bo_fin_post('due_date')?:null,bo_fin_post('cost_center_type','backoffice'),bo_fin_post('cost_center_key')?:null,in_array($status,['approved','paid'],true)?$userId:null,in_array($status,['approved','paid'],true)?$now:null,$status==='paid'?$userId:null,$status==='paid'?$now:null,$userId
      ]);
      $id=(int)bo_db()->lastInsertId();bo_fin_audit('expense',$id,'created',['expense_no'=>$expenseNo,'amount'=>$amount,'status'=>$status],$userId);bo_fin_redirect('expenses',$month,'Pengeluaran Back Office disimpan.');
    }
    if($action==='save_payment_request'){
      $categoryId=(int)($_POST['category_id']??0);$cat=bo_exec('SELECT * FROM bo_expense_categories WHERE id=? AND is_active=1 LIMIT 1',[$categoryId])->fetch();
      if(!$cat) throw new RuntimeException('Jenis pengeluaran wajib dipilih.');
      $title=bo_fin_post('title');$amount=(float)str_replace(',','.',bo_fin_post('amount','0'));if($title===''||$amount<=0)throw new RuntimeException('Judul dan nominal wajib diisi.');if(($cat['category_code']??'')==='OTHER'&&bo_fin_post('description')==='')throw new RuntimeException('Kategori Lain-lain memerlukan uraian rinci.');
      $requestNo=bo_fin_number('BOPAY');
      bo_exec("INSERT INTO bo_payment_requests(record_uuid,request_no,request_date,source_type,source_key,category_id,category_name_snapshot,title,description,amount,vendor_name,due_date,reference_no,evidence_reference,status,requested_by) VALUES(?,?,?,'backoffice','backoffice',?,?,?,?,?,?,?,?,?,'submitted',?)",[
        bo_fin_uuid(),$requestNo,bo_fin_post('request_date',date('Y-m-d')),$categoryId,$cat['category_name'],$title,bo_fin_post('description'),$amount,bo_fin_post('vendor_name'),bo_fin_post('due_date')?:null,bo_fin_post('reference_no'),bo_fin_post('evidence_reference'),$userId
      ]);
      $id=(int)bo_db()->lastInsertId();bo_fin_audit('payment_request',$id,'submitted',['request_no'=>$requestNo,'amount'=>$amount],$userId);bo_fin_redirect('payments',$month,'Permintaan pembayaran diajukan.');
    }
    if($action==='payment_status'){
      $id=(int)($_POST['id']??0);$new=bo_fin_post('new_status');if(!in_array($new,['approved','paid','rejected','cancelled'],true))throw new RuntimeException('Status tidak valid.');
      bo_db()->beginTransaction();$r=bo_exec('SELECT * FROM bo_payment_requests WHERE id=? FOR UPDATE',[$id])->fetch();if(!$r)throw new RuntimeException('Permintaan tidak ditemukan.');
      $linked=(int)($r['linked_expense_id']??0);$now=date('Y-m-d H:i:s');
      if($new==='paid'&&$linked<=0){$eno=bo_fin_number('BOEXP');bo_exec("INSERT INTO bo_expenses(record_uuid,expense_no,expense_date,category_id,category_name_snapshot,title,description,amount,vendor_name,reference_no,evidence_reference,status,cost_center_type,cost_center_key,approved_by,approved_at,paid_by,paid_at,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,'paid','backoffice','backoffice',?,?,?,?,?)",[bo_fin_uuid(),$eno,date('Y-m-d'),$r['category_id'],$r['category_name_snapshot'],$r['title'],$r['description'],$r['amount'],$r['vendor_name'],$r['reference_no'],$r['evidence_reference'],$userId,$now,$userId,$now,$userId]);$linked=(int)bo_db()->lastInsertId();}
      bo_exec("UPDATE bo_payment_requests SET status=?,approved_by=IF(? IN ('approved','paid'),?,approved_by),approved_at=IF(? IN ('approved','paid'),?,approved_at),paid_by=IF(?='paid',?,paid_by),paid_at=IF(?='paid',?,paid_at),linked_expense_id=IF(? > 0,?,linked_expense_id),rejection_reason=?,version_no=version_no+1,updated_at=NOW() WHERE id=?",[$new,$new,$userId,$new,$now,$new,$userId,$new,$now,$linked,$linked,bo_fin_post('reason'),$id]);
      bo_fin_audit('payment_request',$id,'status_'.$new,['old_status'=>$r['status'],'new_status'=>$new,'linked_expense_id'=>$linked],$userId);bo_db()->commit();bo_fin_redirect('payments',$month,'Status permintaan diperbarui.');
    }
    throw new RuntimeException('Aksi tidak dikenal.');
  }catch(Throwable $e){if(bo_db()->inTransaction())bo_db()->rollBack();bo_fin_redirect($view,$month,$e->getMessage(),'err');}
}

$stores=bo_ops_fetch_financials('adena',$month,true);
$kitchens=bo_ops_fetch_financials('dapur',$month,true);
$local=bo_fin_local_totals($start,$end);
$storeSales=bo_ops_sum($stores,fn($d)=>bo_ops_num($d['sales_revenue']??0));
$storePurchases=bo_ops_sum($stores,fn($d)=>bo_ops_num($d['purchase_external']??$d['purchase_total']??0));
$storeInternal=bo_ops_sum($stores,fn($d)=>bo_ops_num($d['purchase_internal']??0));
$storeExpenses=bo_ops_sum($stores,fn($d)=>bo_ops_num($d['expense_total']??0));
$kitchenPurchases=bo_ops_sum($kitchens,fn($d)=>bo_ops_num($d['purchase_total']??0));
$kitchenExpenses=bo_ops_sum($kitchens,fn($d)=>bo_ops_num($d['expense_total']??0));
$internalDistribution=bo_ops_sum($kitchens,fn($d)=>bo_ops_num($d['internal_distribution_value']??0));
$pendingRequests=bo_ops_sum($stores,fn($d)=>bo_ops_num($d['payment_request_pending']??0))+bo_ops_sum($kitchens,fn($d)=>bo_ops_num($d['payment_request_pending']??0))+$local['requests_pending'];
$consolidatedCosts=$storePurchases+$kitchenPurchases+$storeExpenses+$kitchenExpenses+$local['expenses'];
$payrollAccounting=0.0;$payrollPaidCash=0.0;if(bo_payroll_schema_ready()){try{$pr=bo_exec("SELECT status,total_take_home FROM bo_payroll_runs WHERE payroll_month=? LIMIT 1",[$month])->fetch();if($pr&&in_array((string)$pr['status'],['final','paid'],true))$payrollAccounting=(float)$pr['total_take_home'];if($pr&&$pr['status']==='paid')$payrollPaidCash=(float)$pr['total_take_home'];}catch(Throwable $e){}}
$estimatedProfit=$storeSales-$consolidatedCosts-$payrollAccounting;
$purchaseRows=array_merge(bo_fin_rows($stores,'purchases'),bo_fin_rows($kitchens,'purchases'));
$expenseRows=array_merge(bo_fin_rows($stores,'expenses'),bo_fin_rows($kitchens,'expenses'));
$requestRows=array_merge(bo_fin_rows($stores,'payment_requests'),bo_fin_rows($kitchens,'payment_requests'));
$storeExpenseRows=[];$storeExpenseErrors=[];foreach(bo_connections_by_type('adena') as $conn){$res=bo_api_request_connection($conn,'api/backoffice/expenses_list.php',['start_date'=>$start,'end_date'=>date('Y-m-d',strtotime($end.' -1 day'))]);if(empty($res['ok'])){$storeExpenseErrors[]=(string)($conn['system_name']??$conn['system_key']).': '.($res['message']??'gagal');continue;}$d=bo_ops_payload($res);foreach((array)($d['rows']??[]) as $r){$r['_unit']=bo_ops_unit_name($conn,$d);$storeExpenseRows[]=$r;}}usort($storeExpenseRows,fn($a,$b)=>strcmp((string)($b['date']??''),(string)($a['date']??'')));
$categories=$schemaReady?bo_exec('SELECT * FROM bo_expense_categories ORDER BY is_active DESC,sort_order,category_name')->fetchAll():[];
$localExpenses=$schemaReady?bo_exec('SELECT * FROM bo_expenses WHERE expense_date>=? AND expense_date<? AND deleted_at IS NULL ORDER BY id DESC',[$start,$end])->fetchAll():[];
$localRequests=$schemaReady?bo_exec('SELECT * FROM bo_payment_requests WHERE request_date>=? AND request_date<? AND deleted_at IS NULL ORDER BY id DESC',[$start,$end])->fetchAll():[];
$editCategory=null;if($schemaReady&&(int)($_GET['edit']??0)>0)$editCategory=bo_exec('SELECT * FROM bo_expense_categories WHERE id=?',[(int)$_GET['edit']])->fetch()?:null;
$csrf=bo_fin_token();
?>
<style>
.finance-tabs{display:flex;gap:7px;flex-wrap:wrap;margin:12px 0}.finance-tabs a{padding:8px 10px;border:1px solid var(--border);background:#fff;border-radius:10px}.finance-tabs a.active{background:#eaf4ff;border-color:#cfe8ff;color:#0a5ea7;font-weight:800}.finance-unit{display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:12px}.finance-pair{display:flex;justify-content:space-between;gap:12px;border-bottom:1px solid #edf2f7;padding:7px 0}.finance-pair:last-child{border-bottom:0}.finance-pair span{color:var(--muted)}.finance-actions{display:flex;gap:5px;flex-wrap:wrap}.finance-form-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}@media(max-width:960px){.finance-form-grid{grid-template-columns:1fr}}
</style>
<div class="page-title"><div><h1>Keuangan</h1><div class="muted">Rekap toko, dapur, dan pengeluaran lokal Back Office.</div></div><form class="filters" method="get"><input type="hidden" name="p" value="finance"><input type="hidden" name="view" value="<?=e($view)?>"><div><label><?= $view==='payroll' ? 'Periode Penggajian' : 'Periode' ?></label><input type="month" name="month" value="<?=e($month)?>"></div><div><button class="btn primary">Tampilkan</button></div></form></div>
<div class="finance-tabs">
<?php foreach(['summary'=>'Ringkasan','purchases'=>'Pembelian','expenses'=>'Pengeluaran','store_expenses'=>'Pengeluaran Toko','payments'=>'Permintaan Pembayaran','settings'=>'Setting Jenis','payroll'=>'Penggajian','profit'=>'Laba Rugi','cashflow'=>'Arus Kas'] as $k=>$label): ?><a class="<?=$view===$k?'active':''?>" href="?p=finance&view=<?=$k?>&month=<?=e($month)?>"><?=e($label)?></a><?php endforeach; ?>
</div>
<?php if($notice!==''): ?><div class="alert <?=$noticeType==='err'?'danger':''?>"><?=e($notice)?></div><?php endif; ?>
<?php if(!$schemaReady): ?><div class="alert danger"><b>Struktur database Back Office belum siap.</b><br>Import <code>db/20260711_001_finance_sync_foundation.sql</code> melalui phpMyAdmin, lalu muat ulang halaman. Data lama tidak diubah oleh SQL tersebut.</div><?php endif; ?>

<?php if($view==='summary'): ?>
<div class="grid">
  <div class="card metric"><div class="label">Omset Seluruh Toko</div><div class="value"><?=money_id($storeSales)?></div><div class="sub">Pendapatan eksternal bulan <?=e($month)?></div></div>
  <div class="card metric"><div class="label">Total Pembelian Eksternal</div><div class="value"><?=money_id($storePurchases+$kitchenPurchases)?></div><div class="sub">Toko + bahan baku dapur</div></div>
  <div class="card metric"><div class="label">Total Pengeluaran</div><div class="value"><?=money_id($storeExpenses+$kitchenExpenses+$local['expenses'])?></div><div class="sub">Toko + dapur + Back Office</div></div>
  <div class="card metric"><div class="label">Estimasi Profit Operasional</div><div class="value"><?=money_id($estimatedProfit)?></div><div class="sub">Payroll Final/Paid sudah diperhitungkan; HPP persediaan final belum lengkap</div></div>
</div>
<div class="grid section">
  <div class="card metric"><div class="label">Transfer Internal Terdeteksi</div><div class="value"><?=money_id(max($storeInternal,$internalDistribution))?></div><div class="sub">Tidak dikurangkan lagi pada konsolidasi</div></div>
  <div class="card metric"><div class="label">Permintaan Pembayaran Pending</div><div class="value"><?=money_id($pendingRequests)?></div><div class="sub">Belum dianggap pengeluaran aktual</div></div>
  <div class="card metric"><div class="label">Pengeluaran Back Office</div><div class="value"><?=money_id($local['expenses'])?></div><div class="sub">Pajak, konsultan, biaya pusat, dan lainnya</div></div>
</div>
<div class="finance-unit section">
<?php foreach(array_merge($stores,$kitchens) as $u): ?><div class="card"><h3><?=e($u['name'])?></h3><?php if(!$u['ok']): ?><div class="alert danger"><?=e($u['message'])?></div><?php else: $d=$u['data']; ?><div class="finance-pair"><span>Penjualan</span><strong><?=money_id($d['sales_revenue']??0)?></strong></div><div class="finance-pair"><span>Pembelian eksternal</span><strong><?=money_id($d['purchase_external']??$d['purchase_total']??0)?></strong></div><div class="finance-pair"><span>Pengeluaran</span><strong><?=money_id($d['expense_total']??0)?></strong></div><div class="finance-pair"><span>Permintaan pending</span><strong><?=money_id($d['payment_request_pending']??0)?></strong></div><?php endif; ?></div><?php endforeach; ?>
</div>

<?php elseif($view==='purchases'): ?>
<div class="grid"><div class="card metric"><div class="label">Pembelian Toko Eksternal</div><div class="value"><?=money_id($storePurchases)?></div></div><div class="card metric"><div class="label">Pembelian Bahan Dapur</div><div class="value"><?=money_id($kitchenPurchases)?></div></div><div class="card metric"><div class="label">Pembelian Internal Toko</div><div class="value"><?=money_id($storeInternal)?></div><div class="sub">Dieliminasi dalam profit konsolidasi</div></div></div>
<div class="table-wrap section"><table><thead><tr><th>Tanggal/No</th><th>Unit</th><th>Supplier</th><th>Tipe</th><th>Status</th><th>Nominal</th><th>Internal</th></tr></thead><tbody><?php foreach($purchaseRows as $r): ?><tr><td><?=e($r['date']??'-')?><br><small><?=e($r['transaction_no']??$r['external_id']??'')?></small></td><td><?=e($r['_unit'])?></td><td><?=e($r['supplier']??'-')?></td><td><?=e($r['purchase_type']??'Pembelian')?></td><td><?=e($r['status']??'-')?></td><td><?=money_id($r['amount']??0)?></td><td><?=!empty($r['is_internal'])?'<span class="badge warn">Ya</span>':'Tidak'?></td></tr><?php endforeach; if(!$purchaseRows): ?><tr><td colspan="7">Belum ada data pembelian pada periode ini atau endpoint sumber belum tersedia.</td></tr><?php endif; ?></tbody></table></div>

<?php elseif($view==='expenses'): ?>
<?php if($canWrite&&$schemaReady): ?><div class="card"><h3>Tambah Pengeluaran Back Office</h3><form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="save_expense"><div class="finance-form-grid"><label>Tanggal<input type="date" name="expense_date" value="<?=date('Y-m-d')?>" required></label><label>Jenis<select name="category_id" required><option value="">- pilih -</option><?php foreach($categories as $c)if((int)$c['is_active']===1): ?><option value="<?=$c['id']?>"><?=e($c['category_name'])?></option><?php endif; ?></select></label><label>Judul/Uraian Singkat<input name="title" required></label><label>Nominal<input type="number" step="0.01" min="0" name="amount" required></label><label>Vendor/Penerima<input name="vendor_name"></label><label>Metode Pembayaran<input name="payment_method"></label><label>No Referensi<input name="reference_no"></label><label>Referensi Bukti<input name="evidence_reference" placeholder="Nama file/no nota"></label><label>Jatuh Tempo<input type="date" name="due_date"></label><label>Status<select name="status"><option value="paid">Dibayar</option><option value="approved">Disetujui</option><option value="submitted">Diajukan</option><option value="draft">Draft</option></select></label><label>Beban Biaya<select name="cost_center_type"><option value="backoffice">Back Office/Perusahaan</option><option value="store">Toko tertentu</option><option value="kitchen">Dapur</option><option value="all_units">Seluruh unit</option></select></label><label>Kode Unit/Host (opsional)<input name="cost_center_key"></label></div><label>Uraian Rinci<textarea name="description"></textarea></label><button class="btn primary">Simpan Pengeluaran</button></form></div><?php endif; ?>
<div class="table-wrap section"><table><thead><tr><th>Tanggal/No</th><th>Sumber</th><th>Jenis</th><th>Uraian</th><th>Vendor</th><th>Status</th><th>Nominal</th></tr></thead><tbody><?php foreach($localExpenses as $r): ?><tr><td><?=e($r['expense_date'])?><br><small><?=e($r['expense_no'])?></small></td><td>Back Office</td><td><?=e($r['category_name_snapshot'])?></td><td><b><?=e($r['title'])?></b><br><small><?=e($r['description']??'')?></small></td><td><?=e($r['vendor_name']??'-')?></td><td><?=e(bo_fin_status_label($r['status']))?></td><td><?=money_id($r['amount'])?></td></tr><?php endforeach; foreach($expenseRows as $r): ?><tr><td><?=e($r['date']??'-')?><br><small><?=e($r['transaction_no']??'')?></small></td><td><?=e($r['_unit'])?></td><td><?=e($r['category']??'-')?></td><td><?=e($r['description']??'-')?></td><td><?=e($r['vendor']??'-')?></td><td><?=e(bo_fin_status_label((string)($r['status']??'')))?></td><td><?=money_id($r['amount']??0)?></td></tr><?php endforeach; if(!$localExpenses&&!$expenseRows): ?><tr><td colspan="7">Belum ada pengeluaran pada periode ini.</td></tr><?php endif; ?></tbody></table></div>

<?php elseif($view==='payments'): ?>
<?php if($canWrite&&$schemaReady): ?><div class="card"><h3>Permintaan Pembayaran Back Office</h3><form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="save_payment_request"><div class="finance-form-grid"><label>Tanggal<input type="date" name="request_date" value="<?=date('Y-m-d')?>" required></label><label>Jenis<select name="category_id" required><option value="">- pilih -</option><?php foreach($categories as $c)if((int)$c['is_active']===1): ?><option value="<?=$c['id']?>"><?=e($c['category_name'])?></option><?php endif; ?></select></label><label>Judul Tagihan<input name="title" required></label><label>Nominal<input type="number" step="0.01" min="0" name="amount" required></label><label>Vendor/Penerima<input name="vendor_name"></label><label>Jatuh Tempo<input type="date" name="due_date"></label><label>No Referensi<input name="reference_no"></label><label>Referensi Bukti<input name="evidence_reference"></label></div><label>Uraian<textarea name="description"></textarea></label><button class="btn primary">Ajukan Pembayaran</button></form></div><?php endif; ?>
<div class="table-wrap section"><table><thead><tr><th>Tanggal/No</th><th>Sumber</th><th>Tagihan</th><th>Vendor</th><th>Jatuh Tempo</th><th>Status</th><th>Nominal</th><th>Aksi</th></tr></thead><tbody><?php foreach($localRequests as $r): ?><tr><td><?=e($r['request_date'])?><br><small><?=e($r['request_no'])?></small></td><td>Back Office</td><td><b><?=e($r['title'])?></b><br><small><?=e($r['category_name_snapshot'])?></small></td><td><?=e($r['vendor_name']??'-')?></td><td><?=e($r['due_date']??'-')?></td><td><?=e(bo_fin_status_label($r['status']))?></td><td><?=money_id($r['amount'])?></td><td><?php if($canWrite&&!in_array($r['status'],['paid','rejected','cancelled'],true)): ?><form method="post" class="finance-actions"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="payment_status"><input type="hidden" name="id" value="<?=$r['id']?>"><button class="btn" name="new_status" value="approved">Setujui</button><button class="btn primary" name="new_status" value="paid">Dibayar</button><button class="btn" name="new_status" value="rejected">Tolak</button></form><?php else: ?>-<?php endif; ?></td></tr><?php endforeach; foreach($requestRows as $r): ?><tr><td><?=e($r['date']??'-')?><br><small><?=e($r['transaction_no']??'')?></small></td><td><?=e($r['_unit'])?></td><td><b><?=e($r['description']??'-')?></b><br><small><?=e($r['category']??'')?></small></td><td><?=e($r['vendor']??'-')?></td><td><?=e($r['due_date']??'-')?></td><td><?=e(bo_fin_status_label((string)($r['status']??'')))?></td><td><?=money_id($r['amount']??0)?></td><td><span class="muted">Kelola dari unit sumber</span></td></tr><?php endforeach; if(!$localRequests&&!$requestRows): ?><tr><td colspan="8">Belum ada permintaan pembayaran.</td></tr><?php endif; ?></tbody></table></div>

<?php elseif($view==='store_expenses'): ?>
<style>.pay-modal{position:fixed;inset:0;background:rgba(15,23,42,.55);display:none;align-items:center;justify-content:center;z-index:1000;padding:20px}.pay-modal.open{display:flex}.pay-box{background:#fff;border-radius:14px;max-width:680px;width:100%;max-height:85vh;overflow:auto;padding:20px}.pay-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px 18px}.pay-grid div{padding:8px 0;border-bottom:1px solid #eef2f7}@media(max-width:650px){.pay-grid{grid-template-columns:1fr}}</style>
<div class="grid"><div class="card metric"><div class="label">Total Pengeluaran Toko</div><div class="value"><?=money_id(array_sum(array_column($storeExpenseRows,'amount')))?></div></div><div class="card metric"><div class="label">Pembayaran Guide</div><div class="value"><?=money_id(array_sum(array_map(fn($r)=>($r['type']??'')==='guide'?(float)$r['amount']:0,$storeExpenseRows)))?></div></div></div>
<div class="table-wrap section"><table><thead><tr><th>Tanggal</th><th>Toko</th><th>Jenis</th><th>Penerima/Guide</th><th>Nominal</th><th>Status</th><th></th></tr></thead><tbody><?php foreach($storeExpenseRows as $r): $payload=htmlspecialchars(json_encode($r,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),ENT_QUOTES,'UTF-8'); ?><tr><td><?=e($r['date']??'-')?><br><small><?=e($r['transaction_no']??'')?></small></td><td><?=e($r['_unit'])?></td><td><?=e(($r['type']??'')==='guide'?'Pembayaran Guide':ucwords(str_replace('_',' ',(string)($r['type']??'Pengeluaran'))))?></td><td><?=e($r['recipient']??'-')?></td><td><?=money_id($r['amount']??0)?></td><td><?=e(bo_fin_status_label((string)($r['status']??'')))?></td><td><button type="button" class="btn js-pay-detail" data-row="<?=$payload?>">Detail</button></td></tr><?php endforeach;if(!$storeExpenseRows):?><tr><td colspan="7">Belum ada pengeluaran toko pada periode ini.</td></tr><?php endif;?></tbody></table></div>
<?php foreach($storeExpenseErrors as $err):?><div class="alert danger section"><?=e($err)?></div><?php endforeach;?>
<div class="pay-modal" id="payModal"><div class="pay-box"><div class="section-head"><h3>Detail Pembayaran</h3><button type="button" class="btn" id="payClose">Tutup</button></div><div id="payDetail"></div></div></div>
<script>(function(){const m=document.getElementById('payModal'),d=document.getElementById('payDetail');function esc(v){return String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));}document.querySelectorAll('.js-pay-detail').forEach(b=>b.addEventListener('click',()=>{const r=JSON.parse(b.dataset.row);d.innerHTML=`<div class="pay-grid"><div><b>Toko</b><br>${esc(r._unit)}</div><div><b>No transaksi</b><br>${esc(r.transaction_no)}</div><div><b>Tanggal</b><br>${esc(r.date)}</div><div><b>Jenis</b><br>${esc(r.type)}</div><div><b>Penerima/Guide</b><br>${esc(r.recipient||'-')}</div><div><b>Nominal</b><br>${esc(r.amount||0)}</div><div><b>Metode pembayaran</b><br>${esc(r.payment_method||'-')}</div><div><b>Referensi</b><br>${esc(r.reference_no||'-')}</div><div><b>Status</b><br>${esc(r.status||'-')}</div><div><b>Qty × biaya</b><br>${esc(r.qty||0)} × ${esc(r.unit_cost||0)}</div></div><div class="section"><b>Keterangan</b><p>${esc(r.description||'-')}</p><small>${esc(r.notes||'')}</small></div>`;m.classList.add('open');}));document.getElementById('payClose').onclick=()=>m.classList.remove('open');m.addEventListener('click',e=>{if(e.target===m)m.classList.remove('open')});})();</script>

<?php elseif($view==='settings'): ?>
<?php if(!$canWrite): ?><div class="alert">Setting hanya dapat diubah Owner atau Admin.</div><?php elseif($schemaReady): ?><div class="grid-2"><div class="card"><h3><?=!empty($editCategory)?'Edit':'Tambah'?> Jenis Pengeluaran</h3><form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="save_category"><input type="hidden" name="id" value="<?=e($editCategory['id']??0)?>"><label>Kode<input name="category_code" value="<?=e($editCategory['category_code']??'')?>"></label><label>Nama Jenis<input name="category_name" value="<?=e($editCategory['category_name']??'')?>" required></label><label>Kelompok<input name="group_name" value="<?=e($editCategory['group_name']??'')?>"></label><label>Urutan<input type="number" name="sort_order" value="<?=e($editCategory['sort_order']??0)?>"></label><label>Deskripsi<textarea name="description"><?=e($editCategory['description']??'')?></textarea></label><label><input style="width:auto" type="checkbox" name="requires_approval" <?=!empty($editCategory['requires_approval'])?'checked':''?>> Memerlukan approval</label><label><input style="width:auto" type="checkbox" name="requires_evidence" <?=!empty($editCategory['requires_evidence'])?'checked':''?>> Memerlukan bukti</label><button class="btn primary">Simpan</button></form></div><div class="card"><h3>Prinsip Kategori</h3><p>Kategori tetap digunakan untuk rekap, sedangkan uraian transaksi tetap dapat diketik manual.</p><p>Kategori <b>Lain-lain</b> tetap tersedia, tetapi uraian transaksi wajib dibuat spesifik.</p></div></div><div class="table-wrap section"><table><thead><tr><th>Kode</th><th>Jenis</th><th>Kelompok</th><th>Status</th><th>Aksi</th></tr></thead><tbody><?php foreach($categories as $r): ?><tr><td><?=e($r['category_code'])?></td><td><?=e($r['category_name'])?></td><td><?=e($r['group_name']??'-')?></td><td><?=$r['is_active']?'<span class="badge ok">Aktif</span>':'<span class="badge">Nonaktif</span>'?></td><td><div class="finance-actions"><a class="btn" href="?p=finance&view=settings&month=<?=e($month)?>&edit=<?=$r['id']?>">Edit</a><form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="toggle_category"><input type="hidden" name="id" value="<?=$r['id']?>"><input type="hidden" name="active" value="<?=$r['is_active']?0:1?>"><button class="btn"><?=$r['is_active']?'Nonaktifkan':'Aktifkan'?></button></form></div></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>

<?php elseif($view==='payroll'): ?>
<?php
$payrollPrimaryUnresolved=bo_employee_choice_ready()?bo_employee_unresolved_conflicts($month):[];
$payrollReady=bo_payroll_schema_ready();$payrollUnits=$payrollReady?bo_payroll_unit_settings($month):[];$payrollEmpSettings=$payrollReady?bo_payroll_employee_settings($month):[];
$payrollProductRows=$payrollReady?bo_payroll_product_period_rows($month):[];
$payrollAssignments=$payrollReady?bo_payroll_assignment_rows($month):[];$payrollAdmins=$payrollReady?bo_payroll_admin_rows($month):[];$payrollRun=$payrollReady?bo_payroll_run($month):null;
$payrollLocked=$payrollRun&&in_array((string)$payrollRun['status'],['final','paid'],true);
$payrollDraftSaved=$payrollRun&&((string)$payrollRun['status']==='draft');
$payrollSnapshotSaved=(bool)$payrollRun;
$payrollCalc=null;$payrollItems=[];$lockedBudget=0.0;$lockedAdminBudget=0.0;
$payrollVersions=[];$payrollIntegrity=null;$payrollValidation=null;
if($payrollReady){
 if($payrollRun){
  // ALL saved periods, including Draft, load strictly from persisted DB snapshots.
  $payrollCalc=bo_payroll_saved_calc($payrollRun);
  $payrollItems=$payrollCalc['items'];
  $lockedBudget=(float)($payrollCalc['totals']['budget']??0);
  $lockedAdminBudget=(float)($payrollCalc['totals']['admin_budget']??0);
  $payrollVersions=bo_payroll_versions($month);
  if($payrollLocked)$payrollIntegrity=bo_payroll_verify_locked_snapshot((int)$payrollRun['id']);
  if(bo_pv_ready())$payrollValidation=bo_pv_signoff_state($payrollRun);
 }else{
  // Before first Save Draft: this is ONLY a temporary, unsaved preview.
  $payrollCalc=bo_payroll_compute($month);
  $payrollItems=$payrollCalc['items'];
 }
}
?>
<?php if(!$payrollReady): ?><div class="alert danger">Pastikan migrasi <b>db/20261204_011_payroll_snapshot_lock.sql</b> dan <b>db/20261204_012_payroll_excel_special_products.sql</b> telah terpasang.</div><?php else: ?>
<div class="alert"><b>Periode payroll: <?=e($month)?></b>. Seluruh omset, KPI, % penggajian, % admin, gaji pokok, lembur, Bagian Admin, PPh 21, punishment, kasbon, Draft dan Final dibaca dari snapshot tersimpan bulan ini. Saat membuka bulan baru, komponen tetap otomatis diwarisi dari periode tersimpan sebelumnya; punishment dan kasbon selalu mulai dari 0. Insentif Dapur 20% kehadiran dan 80% poin pekerjaan sesuai Excel. Cuti dihitung dari tanggal aktual di menu Pegawai: hanya hari yang jadwal finalnya Kerja menjadi cuti efektif. Pool insentif dibagi per tanggal sesuai omset harian dan proporsi KPI/metode unit; tidak ada potongan cuti langsung dan tidak ada redistribusi manual. Hari Libur tetap hak pegawai. Terlambat/pulang cepat tetap koreksi tersendiri. Unit Toko mengikuti metode KPI/Tanpa KPI; Back Office mengikuti konfigurasi yang berlaku.</div>
<?php if($payrollPrimaryUnresolved): ?><div class="alert danger section"><b>PERLU PILIH PENEMPATAN PEGAWAI:</b> Ada <?=count($payrollPrimaryUnresolved)?> pegawai dengan email sama di beberapa unit yang belum ditentukan lokasi aktifnya: <?=e(implode(', ',array_column($payrollPrimaryUnresolved,'canonical_name')))?>. <a href="?p=employees&amp;month=<?=e($month)?>#konflikEmailPegawai">Buka menu Pegawai</a>. Simpan/Hitung Ulang Draft payroll akan ditolak sampai pilihan selesai.</div><?php endif; ?>
<?php if($payrollLocked): ?>
<?php if($payrollIntegrity===false): ?><div class="alert danger section"><b>PERINGATAN INTEGRITAS:</b> Snapshot Final/Paid saat ini berbeda dari arsip versi terakhir. Jangan gunakan untuk pembayaran sampai perubahan di database diperiksa.</div><?php endif; ?>
<div class="alert section"><b>TERKUNCI — <?=e(strtoupper((string)$payrollRun['status']))?></b>. Semua nominal di bawah berasal dari database periode <?=e($month)?>, tanpa perhitungan ulang. Pengubahan pengaturan payroll periode ini ditolak.</div>
<?php elseif($payrollDraftSaved): ?>
<div class="alert section"><b>DRAFT TERSIMPAN</b> (<?=e((string)($payrollRun['updated_at']?:$payrollRun['created_at']))?>). Angka berasal dari database dan tidak berubah hanya karena halaman dibuka. Untuk memperbarui dari sumber terbaru, gunakan tombol <b>Hitung Ulang & Simpan Draft</b>. Periksa dan cocokkan angka lama sebelum mengunci.</div>
<?php else: ?>
<div class="alert section"><b>PREVIEW BELUM DISIMPAN</b>. Ini hasil perhitungan sementara dari sumber saat ini. Klik <b>Simpan Draft</b> untuk membuat snapshot permanen, lalu periksa sebelum Final & Kunci.</div>
<?php endif; ?>
<div class="grid">
  <div class="card metric"><div class="label">Budget Penggajian</div><div class="value"><?=money_id($payrollSnapshotSaved?$lockedBudget:($payrollCalc['totals']['budget']??0))?></div><div class="sub">Σ basis omset setelah non-gaji × % penggajian</div></div><div class="card metric"><div class="label">Budget Admin</div><div class="value"><?=money_id($payrollSnapshotSaved?$lockedAdminBudget:($payrollCalc['totals']['admin_budget']??0))?></div><div class="sub">Σ basis omset setelah non-gaji × % admin</div></div>
 <div class="card metric"><div class="label">Gaji Pokok</div><div class="value"><?=money_id($payrollSnapshotSaved?($payrollRun['total_base_salary']??0):($payrollCalc['totals']['base_salary']??0))?></div></div>
 <div class="card metric"><div class="label">Insentif</div><div class="value"><?=money_id($payrollSnapshotSaved?($payrollRun['total_incentive']??0):($payrollCalc['totals']['incentive']??0))?></div></div>
 <div class="card metric"><div class="label">Take Home Pay</div><div class="value"><?=money_id($payrollSnapshotSaved?($payrollRun['total_take_home']??0):($payrollCalc['totals']['take_home']??0))?></div><div class="sub">Gaji pokok + lembur + Bagian Admin + insentif − BPJS Kesehatan − BPJS Ketenagakerjaan − PPh 21 − punishment − kasbon</div></div>
</div>
<?php if(!$payrollLocked): ?>
<div class="card section payroll-unit-settings"><div class="section-head"><div><h3>Persentase Penggajian, Admin & Pengurangan Omset per Unit</h3><div class="muted">Urutan wajib: Omset Bruto − Omset Non-Gaji = Basis Omset. Setelah itu baru dihitung % Penggajian dan % Admin. Toko dapat memilih insentif berbasis KPI atau Tanpa KPI (dibagi rata). Dapur memakai KPI 100% dengan koreksi cuti/keterlambatan; Back Office selalu Tanpa KPI dan % penggajiannya diatur terpisah Belitung/Bangka.</div></div></div><div class="table-wrap"><table><thead><tr><th>Jenis</th><th>Unit</th><th>Omset Bruto</th><th>Pengurangan Omset Non-Gaji</th><th>Basis Omset</th><th>% Penggajian</th><th>Budget Penggajian</th><th>% Admin</th><th>Budget Admin</th><th>Metode Insentif</th><th>Gaji Tenaga Harian</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach($payrollUnits as $u): $formId='pu-'.preg_replace('/[^a-zA-Z0-9_-]/','-',(string)$u['unit_type'].'-'.(string)$u['system_key']);$basis=0;$gross=0;$grossDetail='';if($payrollCalc){if($u['unit_type']==='store'){$basis=(float)($payrollCalc['financial']['store'][$u['system_key']]['revenue']??0);$gross=(float)($payrollCalc['financial']['store'][$u['system_key']]['gross_revenue']??$basis);}elseif($u['unit_type']==='dapur'){$basis=(float)($payrollCalc['financial']['dapur'][$u['system_key']]['revenue']??0);$gross=(float)($payrollCalc['financial']['dapur'][$u['system_key']]['gross_revenue']??$basis);}else{$basis=(float)($payrollCalc['financial']['backoffice_revenue']??0);$gross=(float)($payrollCalc['financial']['backoffice_gross_revenue']??$basis);$grossDetail='Belitung '.money_id($payrollCalc['financial']['backoffice_gross_belitung']??0).' · Bangka '.money_id($payrollCalc['financial']['backoffice_gross_bangka']??0);$dapurGross=(float)($payrollCalc['financial']['backoffice_gross_dapur_external']??0);if($dapurGross>0)$grossDetail.=' · Dapur eksternal '.money_id($dapurGross);}}$budget=$basis*(float)$u['pool_percentage']/100;$adminBudget=$basis*(float)($u['admin_percentage']??0)/100;$canDeduct=in_array((string)$u['unit_type'],['store','dapur'],true);$method=(string)($u['incentive_method']??($u['unit_type']==='backoffice'?'equal':'kpi')); ?><tr><td><?=e(strtoupper($u['unit_type']))?><form id="<?=e($formId)?>" method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="save_payroll_unit"><input type="hidden" name="unit_type" value="<?=e($u['unit_type'])?>"><input type="hidden" name="system_key" value="<?=e($u['system_key'])?>"><input type="hidden" name="unit_name" value="<?=e($u['unit_name'])?>"></form></td><td><b><?=e($u['unit_name'])?></b><br><small><?=e($u['system_key'])?></small></td><td><?=money_id($gross)?><?php if($grossDetail!==''): ?><br><small><?=e($grossDetail)?></small><?php endif; ?></td><td><?php if($canDeduct): ?><input form="<?=e($formId)?>" type="number" name="non_salary_revenue_deduction" min="0" step="1" value="<?=e($u['non_salary_revenue_deduction']??0)?>"><?php else: ?><input form="<?=e($formId)?>" type="hidden" name="non_salary_revenue_deduction" value="0"><span class="muted">Tidak diterapkan</span><?php endif; ?>
<?php if($u['unit_type']==='store'): ?><div style="margin-top:5px"><small>Metode pengurangan:</small><select form="<?=e($formId)?>" name="product_deduction_mode"><option value="manual" <?=($u['product_deduction_mode']??'manual')==='manual'?'selected':''?>>Manual (legacy)</option><option value="products" <?=($u['product_deduction_mode']??'manual')==='products'?'selected':''?>>Dari total produk</option></select></div><?php else: ?><input form="<?=e($formId)?>" type="hidden" name="product_deduction_mode" value="manual"><?php endif; ?></td><td><b><?=money_id($basis)?></b></td><td><?php if($u['unit_type']==='backoffice'): ?><input form="<?=e($formId)?>" type="hidden" name="pool_percentage" value="<?=e($u['pool_percentage'])?>"><span class="muted">Terpisah Belitung/Bangka ↓</span><?php else: ?><input form="<?=e($formId)?>" type="number" name="pool_percentage" min="0" max="100" step="0.01" value="<?=e($u['pool_percentage'])?>"><?php endif; ?></td><td><?php if($u['unit_type']==='backoffice'): ?><span class="muted">Lihat tabel wilayah ↓</span><?php else: ?><b><?=money_id($budget)?></b><?php endif; ?></td><td><input form="<?=e($formId)?>" type="number" name="admin_percentage" min="0" max="100" step="0.01" value="<?=e($u['admin_percentage']??0)?>"></td><td><b><?=money_id($adminBudget)?></b></td><td><?php if($u['unit_type']==='store'): ?><select form="<?=e($formId)?>" name="incentive_method"><option value="kpi" <?=$method==='kpi'?'selected':''?>>Menggunakan KPI</option><option value="equal" <?=$method==='equal'?'selected':''?>>Tanpa KPI</option></select><?php elseif($u['unit_type']==='backoffice'): ?><input form="<?=e($formId)?>" type="hidden" name="incentive_method" value="equal"><span class="badge">Tanpa KPI</span><br><small>dibagi rata</small><?php else: ?><input form="<?=e($formId)?>" type="hidden" name="incentive_method" value="kpi"><span class="badge">KPI</span><br><small>sinkron dapur</small><?php endif; ?></td><td><?php if($u['unit_type']==='dapur'): ?><input form="<?=e($formId)?>" type="number" name="daily_worker_salary" min="0" step="1" value="<?=e($u['daily_worker_salary']??0)?>"><?php else: ?><input form="<?=e($formId)?>" type="hidden" name="daily_worker_salary" value="0"><span class="muted">—</span><?php endif; ?></td><td><label><input form="<?=e($formId)?>" style="width:auto" type="checkbox" name="is_active" <?=!empty($u['is_active'])?'checked':''?>> Aktif</label></td><td><button form="<?=e($formId)?>" class="btn">Simpan</button></td></tr><?php endforeach; ?></tbody></table></div></div>
<?php $boU=$payrollUnits['backoffice:backoffice']??[];$boBelBase=(float)($payrollCalc['financial']['backoffice_base_belitung']??0);$boBangBase=(float)($payrollCalc['financial']['backoffice_base_bangka']??0);$boBelPct=(float)($boU['bo_belitung_percentage']??0);$boBangPct=(float)($boU['bo_bangka_percentage']??0); ?>
<div class="card section"><h3>Basis & % Penggajian Admin Back Office</h3><div class="muted">Adena Belitung dan Adena Bangka dihitung terpisah. Gaji pokok admin tetap diinput manual pada tabel Admin Back Office.</div><form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="save_backoffice_region"><div class="table-wrap"><table><thead><tr><th>Wilayah</th><th>Omset Bruto</th><th>Pengurangan Non-Gaji BO</th><th>Basic Omset</th><th>% Penggajian</th><th>Budget</th></tr></thead><tbody><tr><td><b>Adena Belitung</b></td><td><?=money_id($payrollCalc['financial']['backoffice_gross_belitung']??0)?></td><td><input type="number" min="0" step="1" name="bo_belitung_non_salary_deduction" value="<?=e($boU['bo_belitung_non_salary_deduction']??0)?>"></td><td><b><?=money_id($boBelBase)?></b></td><td><input type="number" min="0" max="100" step="0.01" name="bo_belitung_percentage" value="<?=e($boBelPct)?>"></td><td><b><?=money_id($boBelBase*$boBelPct/100)?></b></td></tr><tr><td><b>Adena Bangka</b></td><td><?=money_id($payrollCalc['financial']['backoffice_gross_bangka']??0)?></td><td><input type="number" min="0" step="1" name="bo_bangka_non_salary_deduction" value="<?=e($boU['bo_bangka_non_salary_deduction']??0)?>"></td><td><b><?=money_id($boBangBase)?></b></td><td><input type="number" min="0" max="100" step="0.01" name="bo_bangka_percentage" value="<?=e($boBangPct)?>"></td><td><b><?=money_id($boBangBase*$boBangPct/100)?></b></td></tr></tbody></table></div><div class="section"><button class="btn primary">Simpan Basis / % Back Office</button></div></form></div>

<div class="card section"><h3>Insentif Produk Khusus · <?=e($month)?></h3>
<div class="muted">Contoh default: Sepiak 5%, Jajanan 1%; Kemasan 0% (tidak mendapatkan insentif). Produk baru dapat ditambahkan tanpa mengubah kode. Isi <b>Omset dikeluarkan dari reguler</b> (contoh Nov: Sepiak Rp425.000, Jajanan Rp246.000, Kemasan Rp850.000), dan <b>Omset khusus untuk insentif</b> (seperti I2/I4 Excel) secara terpisah. Kedua nominal bisa berbeda sesuai Excel. <b>Nov 2026:</b> Sepiak dasar komisi Rp585.000 × 5%, Jajanan Rp182.000 × 1% = total Rp31.070, atau Rp6.214 masing-masing dari 5 pegawai eligible. Nilai pengurangan omset bukan dasar komisi. Data transaksi produk belum tersedia sebagai sumber terverifikasi di BO, sehingga nominal diinput/rekonsiliasi manual. Untuk menghindari pengurangan dua kali, pilih metode pengurangan omset di tabel Anggaran Unit: <b>Manual</b> (pakai angka pengurangan lama) ATAU <b>Dari total produk</b>, jangan keduanya.</div>
<?php if(!$payrollLocked&&$canWrite): ?>
<form method="post" class="finance-form-grid" style="margin:14px 0"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="add_payroll_special_product"><label>Unit Toko<select name="product_system_key" required><?php foreach($payrollUnits as $ku=>$u)if(($u['unit_type']??'')==='store'): ?><option value="<?=e($u['system_key'])?>"><?=e($u['unit_name'])?></option><?php endif; ?></select></label><label>Nama produk / kategori<input name="product_name" required maxlength="160" placeholder="Produk baru"></label><label>Jenis<select name="product_mode"><option value="special">Insentif khusus</option><option value="exclude">Tanpa insentif / kemasan</option></select></label><label>Persentase (%)<input type="number" min="0" max="100" step="0.01" value="0" name="incentive_percentage"></label><div><button class="btn primary">Tambah Produk Baru</button></div></form>
<?php endif; ?>
<div class="table-wrap"><table><thead><tr><th>Unit</th><th>Produk/Kategori</th><th>Jenis</th><th>% khusus</th><th>Omset dikeluarkan dari reguler (Rp)</th><th>Omset dasar insentif khusus (Rp)</th><th>Insentif khusus total</th><th>Berlaku</th><th>Aksi</th></tr></thead><tbody>
<?php foreach($payrollProductRows as $pr):$fid='payprod-'.(int)$pr['id'];$prSpecial=($pr['mode']==='special')?(float)$pr['special_revenue']*(float)$pr['incentive_percentage']/100:0; ?><tr><td><?=e($payrollUnits[bo_payroll_unit_key((string)$pr['unit_type'],(string)$pr['system_key'])]['unit_name']??$pr['system_key'])?></td><td><b><?=e($pr['product_name'])?></b><form id="<?=e($fid)?>" method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="save_payroll_product_month"><input type="hidden" name="product_month_id" value="<?=(int)$pr['id']?>"></form></td>
<td><select form="<?=e($fid)?>" name="product_mode" <?=$payrollLocked?'disabled':''?>><option value="special" <?=$pr['mode']==='special'?'selected':''?>>Khusus</option><option value="exclude" <?=$pr['mode']==='exclude'?'selected':''?>>Tanpa insentif</option></select></td><td><input form="<?=e($fid)?>" type="number" min="0" max="100" step="0.01" name="incentive_percentage" value="<?=e($pr['incentive_percentage'])?>" <?=$payrollLocked?'disabled':''?>></td>
<td><input form="<?=e($fid)?>" type="number" min="0" step="0.01" name="excluded_revenue" value="<?=e($pr['excluded_revenue'])?>" <?=$payrollLocked?'disabled':''?>></td><td><input form="<?=e($fid)?>" type="number" min="0" step="0.01" name="special_revenue" value="<?=e($pr['special_revenue'])?>" <?=$payrollLocked?'disabled':''?>></td><td><b><?=money_id($prSpecial)?></b></td><td><input form="<?=e($fid)?>" type="checkbox" name="is_active" <?=!empty($pr['is_active'])?'checked':''?> <?=$payrollLocked?'disabled':''?>></td><td><?php if(!$payrollLocked&&$canWrite): ?><label><small><input style="width:auto" form="<?=e($fid)?>" type="checkbox" name="future_default"> Jadikan default bulan berikutnya</small></label><button form="<?=e($fid)?>" class="btn">Simpan</button><?php else: ?>Terkunci<?php endif; ?></td></tr><?php endforeach; if(!$payrollProductRows): ?><tr><td colspan="9">Belum ada aturan produk. Jalankan migrasi atau tambahkan produk baru.</td></tr><?php endif; ?></tbody></table></div>
<div class="muted">Nilai produk merupakan input periode yang tersimpan; setelah Final &amp; Lock angka hasil distribusi, persentase, dan dasar perhitungan ikut tersimpan dalam snapshot payroll. Mengubah master tidak mengubah bulan yang sudah dikunci.</div></div>

<div class="card section"><div class="section-head"><div><h3>Komponen Payroll Pegawai</h3><div class="muted">Tampilan diringkas. Cuti dan jadwal dikelola dari menu Pegawai → Jadwal & Cuti. Gunakan Detail untuk komponen gaji, terlambat/pulang cepat, dan potongan lain.</div></div></div><div class="table-wrap"><table><thead><tr><th>Pegawai</th><th>Unit</th><th>Gaji Pokok</th><th>Metode Insentif</th><th>Jadwal / Terlambat</th><th>Eligible</th><th>Aksi</th></tr></thead><tbody>
<?php foreach($payrollAssignments as $a): $es=$payrollEmpSettings['assignment:'.(int)$a['assignment_id']]??[];$isDapur=(string)$a['source_system']==='dapur';$storeMethod=(string)($payrollUnits['store:'.(string)$a['system_key']]['incentive_method']??'kpi');$dlg='dlg-pe-'.(int)$a['assignment_id'];$defaultTarget=$isDapur?(float)(bo_payroll_attendance_map($month,'dapur')['target_workdays']??0):(float)(bo_payroll_attendance_map($month,'store')['target_workdays']??0);$targetVal=(float)($es['leave_target_workdays']??0)>0?(float)$es['leave_target_workdays']:$defaultTarget; ?>
<tr><td><b><?=e($a['canonical_name'])?></b><br><small><?=e($a['external_employee_id'])?></small></td><td><?=e($a['system_name'])?><br><small><?=e($a['role_label']?:$a['role_key'])?></small></td><td><?=money_id($es['base_salary']??0)?></td><td><?php if($isDapur): ?><span class="badge">KPI 20%/80%</span><?php elseif($storeMethod==='equal'): ?><span class="badge">Tanpa KPI</span><?php else: ?><span class="badge">KPI</span><?php endif; ?></td><td><span class="muted">Cuti via menu Pegawai</span><br><small>Terlambat <?=money_id($es['late_early_deduction']??0)?></small></td><td><?=!isset($es['is_eligible'])||!empty($es['is_eligible'])?'<span class="badge ok">Ya</span>':'<span class="badge">Tidak</span>'?></td><td><button type="button" class="btn" onclick="document.getElementById('<?=e($dlg)?>').showModal()">Detail</button></td></tr>
<dialog class="payroll-dialog" id="<?=e($dlg)?>"><form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="save_payroll_employee"><input type="hidden" name="assignment_id" value="<?=e($a['assignment_id'])?>"><div class="dialog-head"><div><b><?=e($a['canonical_name'])?></b><div class="muted"><?=e($a['system_name'])?> · <?=e($a['role_label']?:$a['role_key'])?></div></div><button class="btn" type="button" onclick="this.closest('dialog').close()">Tutup</button></div><div class="dialog-grid"><section><h4>Komponen Tetap</h4><label>Gaji Pokok</label><input type="number" min="0" step="1" name="base_salary" value="<?=e($es['base_salary']??0)?>"><label>Lembur</label><input type="number" min="0" step="1" name="overtime" value="<?=e($es['overtime']??0)?>"><label>Faktor pembayaran insentif reguler (%)</label><input type="number" min="0" max="100" step="0.01" name="incentive_payout_pct" value="<?=e($es['incentive_payout_pct']??100)?>"><small>Contoh Excel Dapur: 50% Anita, 50% Dilla, 0% Anggie; tidak mengurangi insentif khusus produk.</small><label>Override KPI Toko (skor mentah, opsional)</label><input type="number" min="0" step="0.01" name="store_kpi_override" value="<?=e($es['store_kpi_override']??'')?>"><small>Isi 31 untuk KPI 3,1 sesuai Excel (bukan 51), jika assessment database belum diperbaiki. Nilai aslinya tidak dihapus.</small><label>Bagian Admin</label><input type="number" min="0" step="1" name="admin_share" value="<?=e($es['admin_share']??0)?>"></section><section><h4>Jadwal & Cuti</h4><div class="muted">Atur tanggal Kerja/Libur dan periode cuti dari menu <b>Pegawai → Jadwal & Cuti</b>. Payroll menghitung cuti efektif otomatis dari tanggal aktual.</div></section><section><h4>Terlambat / Pulang Cepat</h4><label>Nominal pengurangan insentif</label><input type="number" min="0" step="1" name="late_early_deduction" value="<?=e($es['late_early_deduction']??0)?>"><label>Keterangan</label><textarea name="late_early_notes" rows="3"><?=e($es['late_early_notes']??'')?></textarea></section><section><h4>Potongan Lain</h4><label>BPJS Kesehatan</label><input type="number" min="0" step="1" name="bpjs_kesehatan" value="<?=e($es['bpjs_kesehatan']??0)?>"><label>BPJS Ketenagakerjaan</label><input type="number" min="0" step="1" name="bpjs_ketenagakerjaan" value="<?=e($es['bpjs_ketenagakerjaan']??0)?>"><label>PPh 21</label><input type="number" min="0" step="1" name="pph21" value="<?=e($es['pph21']??0)?>"><div class="grid-2"><div><label>Punishment</label><input type="number" min="0" step="1" name="punishment" value="<?=e($es['punishment']??0)?>"></div><div><label>Kasbon</label><input type="number" min="0" step="1" name="kasbon" value="<?=e($es['kasbon']??0)?>"></div></div></section></div><label style="display:flex;gap:8px;align-items:center"><input style="width:auto" type="checkbox" name="is_eligible" <?=!isset($es['is_eligible'])||!empty($es['is_eligible'])?'checked':''?>> Eligible menerima insentif</label><div class="dialog-actions"><button type="button" class="btn" onclick="this.closest('dialog').close()">Batal</button><button class="btn primary">Simpan Perubahan</button></div></form></dialog>
<?php endforeach; ?>
<?php foreach($payrollAdmins as $a): $es=$payrollEmpSettings['admin:'.(int)$a['id']]??[];$dlg='dlg-pa-'.(int)$a['id']; ?><tr><td><b><?=e($a['name'])?></b><br><small><?=e($a['username'])?></small></td><td>Back Office<br><small>Admin</small></td><td><?=money_id($es['base_salary']??0)?></td><td><span class="badge">Tanpa KPI</span></td><td><span class="muted">Cuti via menu Pegawai</span><br><small>Terlambat <?=money_id($es['late_early_deduction']??0)?></small></td><td><?=!isset($es['is_eligible'])||!empty($es['is_eligible'])?'<span class="badge ok">Ya</span>':'<span class="badge">Tidak</span>'?></td><td><button type="button" class="btn" onclick="document.getElementById('<?=e($dlg)?>').showModal()">Detail</button></td></tr>
<dialog class="payroll-dialog" id="<?=e($dlg)?>"><form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="save_payroll_employee"><input type="hidden" name="bo_user_id" value="<?=e($a['id'])?>"><div class="dialog-head"><div><b><?=e($a['name'])?></b><div class="muted">Back Office · Admin</div></div><button class="btn" type="button" onclick="this.closest('dialog').close()">Tutup</button></div><div class="dialog-grid"><section><h4>Komponen Tetap</h4><label>Gaji Pokok</label><input type="number" min="0" step="1" name="base_salary" value="<?=e($es['base_salary']??0)?>"><label>Lembur</label><input type="number" min="0" step="1" name="overtime" value="<?=e($es['overtime']??0)?>"><label>Faktor pembayaran insentif reguler (%)</label><input type="number" min="0" max="100" step="0.01" name="incentive_payout_pct" value="<?=e($es['incentive_payout_pct']??100)?>"><small>Contoh Excel Dapur: 50% Anita, 50% Dilla, 0% Anggie; tidak mengurangi insentif khusus produk.</small><label>Override KPI Toko (skor mentah, opsional)</label><input type="number" min="0" step="0.01" name="store_kpi_override" value="<?=e($es['store_kpi_override']??'')?>"><small>Isi 31 untuk KPI 3,1 sesuai Excel (bukan 51), jika assessment database belum diperbaiki. Nilai aslinya tidak dihapus.</small><label>Bagian Admin</label><input type="number" min="0" step="1" name="admin_share" value="<?=e($es['admin_share']??0)?>"></section><section><h4>Jadwal & Cuti</h4><div class="muted">Atur tanggal Kerja/Libur dan periode cuti dari menu <b>Pegawai → Jadwal & Cuti</b>. Payroll menghitung cuti efektif otomatis dari tanggal aktual.</div></section><section><h4>Terlambat / Pulang Cepat</h4><label>Nominal pengurangan insentif</label><input type="number" min="0" step="1" name="late_early_deduction" value="<?=e($es['late_early_deduction']??0)?>"><label>Keterangan</label><textarea name="late_early_notes" rows="3"><?=e($es['late_early_notes']??'')?></textarea></section><section><h4>Potongan Lain</h4><label>BPJS Kesehatan</label><input type="number" min="0" step="1" name="bpjs_kesehatan" value="<?=e($es['bpjs_kesehatan']??0)?>"><label>BPJS Ketenagakerjaan</label><input type="number" min="0" step="1" name="bpjs_ketenagakerjaan" value="<?=e($es['bpjs_ketenagakerjaan']??0)?>"><label>PPh 21</label><input type="number" min="0" step="1" name="pph21" value="<?=e($es['pph21']??0)?>"><div class="grid-2"><div><label>Punishment</label><input type="number" min="0" step="1" name="punishment" value="<?=e($es['punishment']??0)?>"></div><div><label>Kasbon</label><input type="number" min="0" step="1" name="kasbon" value="<?=e($es['kasbon']??0)?>"></div></div></section></div><label style="display:flex;gap:8px;align-items:center"><input style="width:auto" type="checkbox" name="is_eligible" <?=!isset($es['is_eligible'])||!empty($es['is_eligible'])?'checked':''?>> Eligible menerima insentif</label><div class="dialog-actions"><button type="button" class="btn" onclick="this.closest('dialog').close()">Batal</button><button class="btn primary">Simpan Perubahan</button></div></form></dialog>
<?php endforeach; if(!$payrollAssignments&&!$payrollAdmins): ?><tr><td colspan="7">Belum ada pegawai aktif.</td></tr><?php endif; ?></tbody></table></div></div>
<?php endif; ?>

<?php if($payrollCalc): ?><div class="card section"><h3>Kontrol Budget per Unit <?= $payrollSnapshotSaved?"(Snapshot tersimpan)":"(Preview)" ?></h3><div class="table-wrap"><table><thead><tr><th>Unit</th><th>Omset Bruto</th><th>Metode Insentif</th><th>Pengurangan Non-Gaji</th><th>Basis Omset</th><th>% Penggajian</th><th>Budget Penggajian</th><th>% Admin</th><th>Budget Admin</th><th>Gaji Pokok + Lembur</th><th>Gaji Tenaga Harian</th><th>Sisa untuk Insentif</th><th>Insentif Khusus Produk</th><th>Bagian Admin Terpakai</th><th>Realisasi THP</th><th>Selisih Penggajian</th></tr></thead><tbody><?php foreach($payrollCalc['unit_summary'] as $us): $boGrossDetail='';if(($us['unit_type']??'')==='backoffice'){$boGrossDetail='Belitung '.money_id($payrollCalc['financial']['backoffice_gross_belitung']??0).' · Bangka '.money_id($payrollCalc['financial']['backoffice_gross_bangka']??0);$dg=(float)($payrollCalc['financial']['backoffice_gross_dapur_external']??0);if($dg>0)$boGrossDetail.=' · Dapur eksternal '.money_id($dg);} ?><tr><td><b><?=e($us['unit_name'])?></b><br><small><?=e($us['unit_type'])?></small></td><td><?=money_id($us['revenue_gross']??$us['revenue'])?><?php if($boGrossDetail!==''): ?><br><small><?=e($boGrossDetail)?></small><?php endif; ?></td><td><span class="badge"><?=($us['incentive_method']??'kpi')==='equal'?'Tanpa KPI':'KPI'?></span></td><td><?=money_id($us['revenue_non_salary_deduction']??0)?></td><td><?=money_id($us['revenue'])?></td><td><?php if(($us['unit_type']??'')==='backoffice'): ?>Belitung <?=e(number_format((float)($us['bo_belitung_percentage']??0),2,',','.'))?>%<br><small>Bangka <?=e(number_format((float)($us['bo_bangka_percentage']??0),2,',','.'))?>%</small><?php else: ?><?=e(number_format((float)$us['percentage'],2,',','.'))?>%<?php endif; ?></td><td><?=money_id($us['budget'])?></td><td><?=e(number_format((float)($us['admin_percentage']??0),2,',','.'))?>%</td><td><?=money_id($us['admin_budget']??0)?></td><td><?=money_id($us['fixed_gross'])?></td><td><?=money_id($us['daily_worker_salary']??0)?></td><td><?=money_id($us['incentive_pool'])?></td><td><?=money_id($us['special_incentive_pool']??0)?></td><td><?=money_id($us['admin_share_total']??0)?></td><td><?=money_id($us['realization'])?></td><td><span class="badge <?=!empty($us['over_budget'])?'danger':'ok'?>"><?=money_id($us['variance'])?></span></td></tr><?php endforeach; ?></tbody></table></div></div><?php endif; ?>

<?php if($month==='2026-11' && !$payrollLocked && $canWrite && strtolower((string)($user['role_key']??''))==='owner'): ?>
<div class="card section" style="border:1px solid #d0a34d"><h3>Pemulihan Input November 2026 — Acuan Excel</h3>
<p class="muted">Hanya untuk pemulihan komponen input (gaji pokok, lembur, BPJS, PPh21, bagian admin, faktor pembayaran insentif Dapur, pengurangan omset/gaji harian, serta dasar komisi Sepiak/Jajanan). Angka KPI tetap memakai data KPI Final. <b>Tidak mengubah aplikasi ADN/Dapur, tidak menghitung ulang Draft secara otomatis, dan tidak menyentuh bulan lainnya.</b></p>
<form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="import_payroll_nov_excel_inputs"><button class="btn" data-confirm="PULIHKAN INPUT NOVEMBER SESUAI EXCEL? Data input saat ini akan diganti; nilai sebelum & sesudah dicatat dalam DB. Snapshot Draft tidak berubah sampai Hitung Ulang & Simpan Draft dijalankan. Pastikan backup sudah dibuat.">Pulihkan Input Excel November (Owner)</button></form>
<small class="muted">Setelah pemulihan: Hitung Ulang & Simpan Draft → cocokkan setiap komponen → Simpan Validasi per unit & pegawai → Sahkan Validasi Akhir → Final & Kunci.</small></div>
<?php endif; ?>
<div class="card section"><div class="section-head"><div><h3>Perhitungan Payroll</h3><div class="muted">Basis omset dihitung lebih dulu setelah Pengurangan Omset Non-Gaji. Budget Penggajian = basis omset × % Penggajian; Budget Admin = basis omset × % Admin. Insentif = sisa Budget Penggajian setelah gaji pokok + lembur, dan khusus Dapur juga dikurangi Gaji Tenaga Harian. Unit mode KPI membagi sisa menurut KPI; unit Tanpa KPI mengikuti metode unit. Dapur membagi insentif 20% kehadiran + 80% poin kerja sesuai Excel November. Untuk Toko KPI bobot = (kehadiran/10) + (skor KPI Final/10). Insentif khusus produk terpisah dan dapat diatur per periode. Cuti dihitung per tanggal: pegawai tidak ikut pool hanya pada cuti efektif (periode cuti yang jadwal finalnya Kerja), sedangkan Libur tetap eligible. Toko KPI mengikuti anggaran insentif normal/efektif menurut Excel, tanpa redistribusi; unit lainnya mengikuti pembagian pool harian. Hari libur tetap eligible. Terlambat/pulang cepat mengurangi insentif pegawai terkait saja. BPJS Kesehatan, BPJS Ketenagakerjaan, PPh 21, punishment dan kasbon mengurangi THP.</div></div><?php if(!$payrollLocked&&$canWrite): ?><div class="finance-actions">
<form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="recalculate_payroll"><button class="btn" <?php if($payrollDraftSaved): ?>data-confirm="Hitung ulang akan mengganti nilai Draft yang sedang tampil dengan hasil terbaru. Versi lama diarsipkan. Lanjut?"<?php endif; ?>><?=$payrollDraftSaved?'Hitung Ulang & Simpan Draft':'Simpan Draft'?></button></form>
<?php if($payrollDraftSaved): ?><form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="finalize_payroll"><button class="btn primary" <?=(empty($payrollValidation['signed']))?'disabled':''?> data-confirm="FINAL & KUNCI snapshot DRAFT tersimpan dan seluruh bukti validasi dalam database. Periode tidak bisa diedit lagi.">Final & Kunci</button></form><?php endif; ?>
</div><?php endif; ?></div>
<?php $payrollWarnings=array_values(array_unique(array_merge((array)($payrollCalc['financial_errors']??[]),(array)($payrollCalc['kpi_errors']??[]),(array)($payrollCalc['payroll_errors']??[]))));if($payrollWarnings): ?><div class="alert danger"><strong>Perhitungan payroll memerlukan verifikasi (<?=count($payrollWarnings)?> masalah). Finalisasi diblokir hingga seluruh sumber valid.</strong><details style="margin-top:6px"><summary>Lihat detail masalah</summary><ul><?php foreach($payrollWarnings as $er): ?><li><?=e($er)?></li><?php endforeach; ?></ul></details></div><?php endif; ?>
<div class="table-wrap"><table><thead><tr><th>Pegawai</th><th>Unit</th><th>Gapok</th><th>Lembur</th><th>Hari Cuti Efektif</th><th>Omset Saat Cuti</th><th>Basis Omset Eligible</th><th>Insentif Reguler Bruto</th><th>Faktor Bayar</th><th>Pengurangan Faktor</th><th>Pot. Terlambat</th><th>Insentif Reguler Dibayar</th><th>Insentif Produk Khusus</th><th>Bagian Admin</th><th>BPJS Kesehatan</th><th>BPJS Ketenagakerjaan</th><th>PPh 21</th><th>Punishment</th><th>Kasbon</th><th>Insentif Final</th><th>THP</th><th>Aksi</th></tr></thead><tbody>
<?php foreach($payrollItems as $it):
 $snap=$payrollSnapshotSaved;$nm=$snap?($it['employee_name_snapshot']??$it['employee_name']??''):($it['employee_name']??'');
 $incentiveGross=(float)($it['incentive_gross']??0);
 $payoutFactor=(float)($it['incentive_payout_pct']??100);
 $incentiveFactorReduction=round($incentiveGross*(1-max(0,min(100,$payoutFactor))/100),2);
 $special=(float)($it['special_incentive']??0);
 $finalInc=(float)($snap?($it['incentive_amount']??0):($it['incentive']??0));
 $regularPaid=round($finalInc-$special,2);
 $slipUrl='payroll_slip.php?'.http_build_query(['month'=>$month,'assignment_id'=>(int)($it['assignment_id']??0),'bo_user_id'=>(int)($it['bo_user_id']??0)]);
 ?><tr><td><b><?=e($nm)?></b><br><small><?=e($snap?($it['role_key_snapshot']??''):($it['role_key']??''))?></small></td><td><?=e($snap?($it['unit_name_snapshot']??''):($it['unit_name']??''))?></td><td><?=money_id($it['base_salary']??0)?></td><td><?=money_id($it['overtime']??0)?></td><td><?=e(number_format((float)($it['leave_effective_days']??0),0,',','.'))?> hari</td><td><?=money_id($it['leave_revenue']??0)?></td><td><?=money_id($it['eligible_revenue']??($it['revenue_base']??0))?></td><td><?=money_id($incentiveGross)?></td><td><?=e(number_format($payoutFactor,2,',','.'))?>%</td><td><?=money_id($incentiveFactorReduction)?></td><td><?=money_id($it['late_early_deduction']??0)?></td><td><?=money_id($regularPaid)?></td><td><b><?=money_id($special)?></b><?php if($special>0 && !empty($it['special_incentive_details'])): ?><details><summary>Produk</summary><?php foreach((array)$it['special_incentive_details'] as $pd): ?><small><?=e($pd['product']??'')?>: <?=money_id($pd['pool']??0)?> / <?=e($pd['eligible_employees']??'-')?> pegawai<br></small><?php endforeach; ?></details><?php endif; ?></td><td><?=money_id($it['admin_share']??0)?></td><td><?=money_id($it['bpjs_kesehatan']??0)?></td><td><?=money_id($it['bpjs_ketenagakerjaan']??0)?></td><td><b><?=money_id($it['pph21']??0)?></b></td><td><?=money_id($it['punishment']??0)?></td><td><?=money_id($it['kasbon']??0)?></td><td><b><?=money_id($finalInc)?></b></td><td><b><?=money_id($it['take_home']??0)?></b></td><td><a class="btn" target="_blank" href="<?=e($slipUrl)?>">Slip Gaji</a></td></tr><?php endforeach;if(!$payrollItems): ?><tr><td colspan="22">Belum ada pegawai eligible untuk payroll.</td></tr><?php endif; ?></tbody></table></div>
<div class="muted" style="padding:8px 0">Insentif final = insentif reguler dibayar + insentif produk khusus. THP = gaji pokok + lembur + insentif final + bagian admin − BPJS − PPh21 − punishment − kasbon. Pengurangan faktor dan terlambat sudah tercermin pada insentif reguler dibayar; jangan dikurangi dua kali. Nominal Draft tersimpan hanya berubah lewat Hitung Ulang &amp; Simpan Draft.</div></div>
<?php if($payrollDraftSaved && bo_pv_ready() && $payrollValidation): ?>
<style>
.payroll-validate-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:8px}
.payroll-validate-grid label{display:flex;flex-direction:column;gap:4px;font-size:12px;font-weight:600}
.payroll-validate-grid input{max-width:100%;padding:6px 8px}
.payroll-validation-item{padding:10px 0;border-bottom:1px solid #dce3e9}
.payroll-validation-item summary{cursor:pointer;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.payroll-validation-fields{padding:12px;background:rgba(148,163,184,.06);border-radius:8px;margin-top:8px}
</style>
<div class="card section" id="payrollValidation">
 <div class="section-head"><div><h3>Validasi Akhir vs Excel — Tersimpan di Database</h3>
  <p class="muted">Bandingkan <b>unit dan setiap pegawai</b> dengan acuan Excel. Nominal BO dibaca dari snapshot Draft yang sudah disimpan. Perubahan hasil wajib melalui Hitung Ulang & Simpan Draft, lalu divalidasi ulang. Tidak ada perubahan otomatis pada ADN/Dapur.</p></div>
  <div><b><?=e($payrollValidation['valid'])?>/<?=e($payrollValidation['total'])?></b> cocok <span class="badge <?=$payrollValidation['signed']?'ok':'warn'?>"><?=$payrollValidation['signed']?'DISAHKAN':'BELUM DISAHKAN'?></span></div>
 </div>
 <?php foreach(['unit'=>'Validasi Anggaran per Unit','employee'=>'Validasi Rincian per Pegawai'] as $type=>$heading): ?>
 <h4><?=e($heading)?></h4>
 <?php foreach(($payrollValidation['rows'][$type]??[]) as $key=>$row):
  $event=$payrollValidation['events'][$type][$key]??null;
  $fixedExcel=bo_pv_excel_reference($month,$type,$key);
  $target=$fixedExcel??(($event&&is_array(json_decode((string)$event['reference_json'],true)))?json_decode((string)$event['reference_json'],true):[]);
  $actual=bo_pv_actual($row,$type);
  $fields=$type==='unit'?bo_pv_unit_fields():bo_pv_employee_fields();
  $title=$type==='unit'?(string)($row['unit_name']??$key):(string)($row['employee_name_snapshot']??$row['employee_name']??$key);
  $valid=$event&&$event['status']==='matched'&&hash_equals((string)$event['snapshot_sha256'],bo_pv_snapshot_hash($row,$type));
  $status=$valid?'SESUAI':($event?'BELUM SESUAI':'BELUM DIVALIDASI');
 ?>
 <details class="payroll-validation-item"><summary><span><b><?=e($title)?></b> <small class="muted"><?=e($key)?></small></span><span class="badge <?=$valid?'ok':'warn'?>"><?=e($status)?></span></summary>
 <div class="payroll-validation-fields">
 <?php if($event): ?><div class="muted">Validasi #<?=(int)$event['id']?> pada <?=e($event['validated_at'])?> oleh User #<?=(int)$event['validated_by']?>. Selisih terbesar: <?=money_id($event['max_difference'])?>.</div>
 <?php $detail=json_decode((string)$event['differences_json'],true);$different=array_filter(is_array($detail)?$detail:[],static fn($d)=>empty($d['matches']));if($different): ?>
 <div class="alert danger"><b>Komponen belum sesuai:</b><div class="table-wrap"><table><thead><tr><th>Komponen</th><th>BO</th><th>Excel/Acuan</th><th>Selisih (BO − Acuan)</th></tr></thead><tbody>
 <?php foreach($different as $f=>$v): ?><tr><td><?=e($fields[$f]??$f)?></td><td><?=e(number_format((float)($v['actual']??0),2,',','.'))?></td><td><?=e(number_format((float)($v['reference']??0),2,',','.'))?></td><td><?=e(number_format((float)($v['difference']??0),2,',','.'))?></td></tr><?php endforeach; ?>
 </tbody></table></div></div>
 <?php endif; ?><?php endif; ?>
 <?php if($canWrite): ?>
 <form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="validate_payroll_target"><input type="hidden" name="target_type" value="<?=e($type)?>"><input type="hidden" name="target_key" value="<?=e($key)?>">
 <label>Sumber rujukan (nama file dan sheet)<input name="source_label" required minlength="3" maxlength="200" value="<?=e($event['source_label']??bo_pv_excel_source($month))?>"></label>
 <div class="payroll-validate-grid">
 <?php foreach($fields as $field=>$caption): $value=$target[$field]??''; ?><label><?=e($caption)?>
  <small class="muted">BO: <?=e(number_format($actual[$field]??0,2,',','.'))?></small>
  <input type="number" name="reference[<?=e($field)?>]" step="any" required value="<?=e($value)?>" <?=$fixedExcel!==null?'readonly':''?>></label><?php endforeach; ?>
 </div><div class="section"><button class="btn primary" data-confirm="Simpan hasil pembandingan sebagai catatan audit baru? Acuan tidak mengubah perhitungan BO.">Simpan & Validasi <?=e($type==='unit'?'Unit':'Pegawai')?></button></div></form>
 <?php else: ?><p class="muted">Validasi hanya untuk Owner/Admin.</p><?php endif; ?>
 </div></details>
 <?php endforeach; ?>
 <?php endforeach; ?>
 <?php if($canWrite): ?><form method="post" class="section"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="signoff_payroll_validation"><button class="btn primary" <?=$payrollValidation['valid']<$payrollValidation['total']?'disabled':''?> data-confirm="Sahkan bukti validasi seluruh unit dan seluruh pegawai untuk Draft versi ini?">Sahkan Validasi Akhir</button><small class="muted">Tanda tangan & snapshot validasi disimpan secara permanen di DB. Final & Kunci hanya aktif setelah semuanya cocok dan disahkan.</small></form><?php endif; ?>
</div>
<?php elseif($payrollDraftSaved && !bo_pv_ready()): ?><div class="alert danger section">Migrasi validasi belum diimpor. Jalankan <b>db/20261204_014_payroll_validation_effective_placement.sql</b>. Final & Kunci diblokir hingga seluruh validasi tersimpan.</div><?php endif; ?>

<?php if($payrollLocked): ?><div class="alert section">Payroll <?=e($month)?> sudah <b><?=e(strtoupper($payrollRun['status']))?></b>. Snapshot omset, KPI, persentase dan nominal terkunci.<?php if(($payrollRun['status']??'')==='final'): ?><form method="post" style="display:inline-block;margin-left:8px"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="mark_payroll_paid"><button class="btn primary" data-confirm="Tandai payroll ini sudah dibayar?">Tandai Dibayar</button></form><?php endif; ?></div><?php endif; ?>
<?php if($payrollSnapshotSaved): ?>
<div class="card section"><h3>Histori Penyimpanan Payroll</h3><div class="muted">Setiap perubahan Draft, finalisasi, dan pembayaran tersimpan sebagai arsip terpisah di database. Histori lama tidak ditimpa.</div>
<?php if($payrollVersions): ?><div class="table-wrap"><table><thead><tr><th>Versi</th><th>Waktu</th><th>Aksi</th><th>Status</th><th>Pengguna ID</th><th>Arsip</th></tr></thead><tbody>
<?php foreach($payrollVersions as $ver): ?><tr><td>v<?=e($ver['version_no'])?></td><td><?=e($ver['recorded_at'])?></td><td><?=e(str_replace('_',' ',(string)$ver['event_key']))?></td><td><?=e(strtoupper((string)$ver['status']))?></td><td><?=e($ver['recorded_by']??'-')?></td><td><?php if($canWrite): ?><a class="btn" target="_blank" href="<?=e('payroll_version.php?'.http_build_query(['month'=>$month,'version'=>(int)$ver['version_no']]))?>">Lihat</a><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div>
<?php else: ?><p class="muted">Snapshot bulan lama berasal dari sistem sebelum pencatatan histori versi diaktifkan. Data tersimpan tetap dipakai tanpa dihitung ulang. Versi awal akan diarsipkan sebelum perubahan berikutnya.</p><?php endif; ?></div>
<?php endif; ?>
<?php endif; ?>

<?php elseif($view==='profit'): ?>
<div class="card"><h3>Estimasi Laba Rugi Konsolidasi — <?=e($month)?></h3><div class="finance-pair"><span>Penjualan toko</span><strong><?=money_id($storeSales)?></strong></div><div class="finance-pair"><span>− Pembelian eksternal toko</span><strong><?=money_id($storePurchases)?></strong></div><div class="finance-pair"><span>− Pembelian bahan baku dapur</span><strong><?=money_id($kitchenPurchases)?></strong></div><div class="finance-pair"><span>− Pengeluaran toko</span><strong><?=money_id($storeExpenses)?></strong></div><div class="finance-pair"><span>− Pengeluaran dapur</span><strong><?=money_id($kitchenExpenses)?></strong></div><div class="finance-pair"><span>− Pengeluaran Back Office</span><strong><?=money_id($local['expenses'])?></strong></div><div class="finance-pair"><span>− Payroll Final/Paid</span><strong><?=money_id($payrollAccounting)?></strong></div><div class="finance-pair"><span><b>Estimasi laba operasional</b></span><strong><?=money_id($estimatedProfit)?></strong></div></div><div class="alert section">Transfer internal dapur–toko sebesar <?=money_id(max($storeInternal,$internalDistribution))?> hanya ditampilkan sebagai informasi dan tidak dikurangkan lagi. Payroll hanya masuk laba rugi setelah berstatus Final/Paid. Nilai ini belum merupakan laba akuntansi final karena persediaan awal/akhir, HPP penjualan, depresiasi, pajak terutang, serta penyesuaian akrual belum lengkap.</div>

<?php elseif($view==='cashflow'): ?>
<?php $cashOut=$storePurchases+$kitchenPurchases+$storeExpenses+$kitchenExpenses+$local['expenses']+$payrollPaidCash;$netCash=$storeSales-$cashOut; ?><div class="grid"><div class="card metric"><div class="label">Arus Kas Masuk Operasional</div><div class="value"><?=money_id($storeSales)?></div><div class="sub">Pendapatan penjualan yang tercatat</div></div><div class="card metric"><div class="label">Arus Kas Keluar Teridentifikasi</div><div class="value"><?=money_id($cashOut)?></div><div class="sub">Pembelian dan pengeluaran berstatus aktual</div></div><div class="card metric"><div class="label">Arus Kas Bersih Sementara</div><div class="value"><?=money_id($netCash)?></div><div class="sub">Payroll berstatus Paid sudah masuk arus kas; mutasi kas nonoperasional belum lengkap</div></div></div>
<?php endif; ?>
