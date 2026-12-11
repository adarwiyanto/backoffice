<?php
require_once __DIR__.'/../core/Sync.php';
require_once __DIR__.'/../core/payroll/EmployeeSalary.php';

function bo_employees_redirect(string $message,string $type='success',?string $month=null): void {
  $query=[
    'p'=>'employees','section'=>($_GET['section']??'master'),
    'source'=>(string)($_GET['source'] ?? $_POST['source'] ?? 'all'),
    'status'=>(string)($_GET['status'] ?? $_POST['status'] ?? 'active'),
    'month'=>$month ?: (string)($_GET['month'] ?? $_POST['month'] ?? date('Y-m')),
    'sync_notice'=>$message,
    'sync_type'=>$type,
  ];
  header('Location: ?'.http_build_query($query)); exit;
}
function bo_emp_csrf(): string {
  bo_session_start();
  if(empty($_SESSION['bo_emp_csrf']))$_SESSION['bo_emp_csrf']=bin2hex(random_bytes(24));
  return (string)$_SESSION['bo_emp_csrf'];
}
function bo_emp_check_csrf(): void {
  bo_session_start();$v=(string)($_POST['csrf']??'');
  if($v===''||empty($_SESSION['bo_emp_csrf'])||!hash_equals((string)$_SESSION['bo_emp_csrf'],$v))throw new RuntimeException('Sesi formulir tidak valid; muat ulang halaman.');
}
function bo_emp_valid_month(string $m): bool {return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/',$m);}
function bo_emp_valid_date_in_month(string $d,string $m): bool {return bo_emp_valid_month($m)&&preg_match('/^\d{4}-\d{2}-\d{2}$/',$d)&&checkdate((int)substr($d,5,2),(int)substr($d,8,2),(int)substr($d,0,4))&&str_starts_with($d,$m.'-')&&$d>=($m.'-01')&&$d<=date('Y-m-t',strtotime($m.'-01'));}
function bo_emp_schedule_ready(): bool {return function_exists('bo_table_exists')&&bo_table_exists('bo_employee_schedule_days')&&bo_table_exists('bo_employee_leave_periods');}
function bo_emp_schedule_people(?string $month=null): array {
  $out=[];
  $rows=bo_exec("SELECT a.id assignment_id,a.source_system,a.system_key,a.system_name,a.external_employee_id,a.role_key,a.role_label,a.location,p.canonical_name FROM bo_employee_assignments a JOIN bo_employee_people p ON p.id=a.person_id WHERE a.is_active=1 AND p.is_active=1 AND p.manually_disabled=0 AND LOWER(TRIM(COALESCE(a.role_key,''))) NOT IN ('owner','superadmin')".bo_employee_assignment_filter_sql('a','p',$month)." ORDER BY a.source_system,a.system_name,p.canonical_name")->fetchAll()?:[];
  foreach($rows as $r){$r['employee_key']='assignment:'.(int)$r['assignment_id'];$r['source_label']=(string)$r['source_system']==='dapur'?'Dapur':'Toko';$out[]=$r;}
  if(bo_table_exists('bo_users'))foreach(bo_exec("SELECT u.id,u.name,u.username,u.role_key FROM bo_users u WHERE u.is_active=1 AND LOWER(TRIM(u.role_key))='admin'".bo_employee_admin_filter_sql('u',$month)." ORDER BY u.name")->fetchAll()?:[] as $r){$out[]=['employee_key'=>'admin:'.(int)$r['id'],'canonical_name'=>(string)$r['name'],'system_name'=>'Back Office','source_label'=>'Back Office','role_label'=>'Admin','role_key'=>'admin','external_employee_id'=>(string)$r['username'],'location'=>''];}
  return $out;
}

$month=(string)($_GET['month']??$_POST['month']??date('Y-m'));if(!bo_emp_valid_month($month))$month=date('Y-m');
$user=bo_user()??[];$canWrite=in_array(strtolower((string)($user['role_key']??'')),['owner','admin'],true);$uid=(int)($user['id']??0);

if($_SERVER['REQUEST_METHOD']==='POST'){
  $action=(string)($_POST['action'] ?? '');
  try {
    bo_emp_check_csrf();
    if($action==='live_account_reset'){
 if(!$canWrite)throw new RuntimeException('Akses ditolak');require_once __DIR__.'/../core/AttendanceLive.php';al_schema();$people=al_active_identities();$k=(string)($_POST['identity']??'');$pw=(string)($_POST['password']??'');if(!isset($people[$k])||strlen($pw)<10)throw new RuntimeException('Pegawai aktif dan password minimal 10 karakter diperlukan');$db=bo_db();$db->beginTransaction();try{$aliases=al_aliases($k);$marks=implode(',',array_fill(0,count($aliases),'?'));bo_exec("DELETE FROM bo_live_accounts WHERE employee_key IN ($marks)",$aliases);bo_exec('INSERT INTO bo_live_accounts(employee_key,password_hash) VALUES(?,?)',[$k,password_hash($pw,PASSWORD_DEFAULT)]);al_audit($uid,null,'account_reset',$k);$db->commit();}catch(Throwable $ex){$db->rollBack();throw $ex;}bo_employees_redirect('Akun absensi disimpan; perangkat lama direset.','success',$month);
 }
 if($action==='save_base_salary'){
 if(!$canWrite)throw new RuntimeException('Akses ditolak.');
 $rows=$_POST['base_salary']??null;if(!is_array($rows))throw new RuntimeException('Daftar gaji tidak valid.');
 pf_salary_schema();$db=bo_db();$db->beginTransaction();try{foreach($rows as $id=>$raw){if(!ctype_digit((string)$id)||!bo_exec('SELECT id FROM bo_employee_people WHERE id=?',[$id])->fetchColumn())throw new RuntimeException('Pegawai tidak ditemukan.');if($raw==='')continue;$amount=pf_salary_amount($raw);
 bo_exec('INSERT INTO bo_pf_employee_salary(person_id,base_salary,updated_by,updated_at) VALUES(?,?,?,NOW()) ON DUPLICATE KEY UPDATE base_salary=VALUES(base_salary),updated_by=VALUES(updated_by),updated_at=NOW()',[$id,$amount,$uid]);}$db->commit();}catch(Throwable $ex){$db->rollBack();throw $ex;}
 bo_employees_redirect('Gaji pokok master disimpan. Snapshot payroll lama tidak berubah.','success',$month);
 }
 if($action==='sync_employees'){
      if(!$canWrite)throw new RuntimeException('Hanya Owner/Admin dapat melakukan sync pegawai.');
      $res=bo_sync_employees();
      $message='Sync pegawai selesai. Diterima: '.(int)($res['received'] ?? 0).', disimpan: '.(int)($res['saved'] ?? 0).'.';
      $type='success';
      if(empty($res['ok'])){ $type='error'; $message.=' Error: '.implode('; ', $res['errors'] ?? []); }
      bo_employees_redirect($message,$type,$month);
    }
    if(!$canWrite)bo_employees_redirect('Perubahan jadwal/pegawai hanya dapat dilakukan Owner atau Admin.','error',$month);
    if($action==='select_primary_assignment'){
      if(!bo_employee_choice_ready())throw new RuntimeException('Jalankan SQL 20261204_013 terlebih dahulu.');
      $personId=(int)($_POST['person_id']??0);
      $choice=trim((string)($_POST['choice_key']??''));
      if($personId<=0||!preg_match('/^(assignment|admin):([1-9][0-9]*)$/',$choice,$matches))throw new RuntimeException('Pilihan pegawai/penempatan tidak valid.');
      $kind=$matches[1];$candidateId=(int)$matches[2];
      bo_db()->beginTransaction();
      $person=bo_exec('SELECT id,email_norm,canonical_name FROM bo_employee_people WHERE id=? FOR UPDATE',[$personId])->fetch();
      if(!$person||trim((string)$person['email_norm'])==='')throw new RuntimeException('Pegawai dengan email ganda tidak ditemukan.');
      $assignments=bo_exec("SELECT id,system_name FROM bo_employee_assignments WHERE person_id=? AND is_active=1 AND LOWER(TRIM(COALESCE(role_key,''))) NOT IN ('owner','superadmin')",[$personId])->fetchAll()?:[];
      $admins=bo_exec("SELECT id,name FROM bo_users WHERE is_active=1 AND LOWER(TRIM(COALESCE(role_key,'')))='admin' AND LOWER(TRIM(COALESCE(email,'')))=?",[(string)$person['email_norm']])->fetchAll()?:[];
      if(count($assignments)+count($admins)<2)throw new RuntimeException('Pegawai ini tidak memiliki email ganda di beberapa penempatan aktif.');
      $selected=null;
      $candidates=$kind==='assignment'?$assignments:$admins;
      foreach($candidates as $row)if((int)$row['id']===$candidateId)$selected=$row;
      if(!$selected)throw new RuntimeException('Penempatan yang dipilih tidak aktif atau tidak cocok dengan email.');
      $assignmentId=$kind==='assignment'?$candidateId:null;
      $boUserId=$kind==='admin'?$candidateId:null;
      if(!bo_employee_placement_ready())throw new RuntimeException('Import migrasi 014 (penempatan per bulan) terlebih dahulu.');
      if(!bo_emp_valid_month($month))throw new RuntimeException('Periode penempatan tidak valid.');
      $locked=bo_exec("SELECT id FROM bo_payroll_runs WHERE payroll_month=? AND status IN ('final','paid') LIMIT 1",[$month])->fetch();
      if($locked)throw new RuntimeException('Penempatan '.$month.' sudah Final/Paid dan tidak boleh diganti.');
      $old=bo_employee_selected_placement($personId,$month);
      $oldId=$old['assignment_id']!==null?(int)$old['assignment_id']:null;
      $oldBo=$old['bo_user_id']!==null?(int)$old['bo_user_id']:null;
      bo_exec('INSERT INTO bo_employee_placement_effective(person_id,effective_from_month,assignment_id,bo_user_id,selected_by,selected_at) VALUES(?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE assignment_id=VALUES(assignment_id),bo_user_id=VALUES(bo_user_id),selected_by=VALUES(selected_by),selected_at=NOW()',[$personId,$month,$assignmentId,$boUserId,$uid]);
      if($oldId!==$assignmentId||$oldBo!==$boUserId)bo_exec('INSERT INTO bo_employee_primary_assignment_logs(person_id,previous_assignment_id,previous_bo_user_id,new_assignment_id,new_bo_user_id,changed_by,effective_from_month) VALUES(?,?,?,?,?,?,?)',[$personId,$oldId,$oldBo,$assignmentId,$boUserId,$uid,$month]);
      bo_db()->commit();
      $label=$kind==='assignment'?(string)$selected['system_name']:'Back Office ('.(string)$selected['name'].')';
      bo_employees_redirect('Penempatan mulai '. $month .' '.(string)$person['canonical_name'].' di Back Office: '.$label.'. Data sumber dan payroll Final tidak diubah. Draft periode tersebut perlu dihitung ulang dan divalidasi kembali.','success',$month);
    }
    if($action==='toggle_employee'){
      $id=(int)($_POST['id'] ?? 0);
      $person=bo_exec('SELECT id,canonical_name,manually_disabled FROM bo_employee_people WHERE id=? LIMIT 1',[$id])->fetch();
      if(!$person) bo_employees_redirect('Pegawai tidak ditemukan.','error',$month);
      $disabled=(int)$person['manually_disabled'] ? 0 : 1;
      bo_exec('UPDATE bo_employee_people SET manually_disabled=?,updated_at=NOW() WHERE id=?',[$disabled,$id]);
      bo_employees_redirect(($disabled?'Pegawai dinonaktifkan dan dikeluarkan dari perhitungan.':'Pegawai diaktifkan kembali.'),'success',$month);
    }
    if(in_array($action,['save_schedule','add_leave','edit_leave','delete_leave'],true)&&!bo_emp_schedule_ready())throw new RuntimeException('Import db/20261005_010_schedule_leave_eligibility.sql terlebih dahulu.');
    if(in_array($action,['save_schedule','add_leave','edit_leave','delete_leave'],true) && bo_table_exists('bo_payroll_runs')){
      $locked=bo_exec("SELECT id FROM bo_payroll_runs WHERE payroll_month=? AND status IN ('final','paid') LIMIT 1",[$month])->fetch();
      if($locked)throw new RuntimeException('Jadwal/cuti '.$month.' sudah Final/Paid dan terkunci.');
    }
    if($action==='save_schedule'){
      $key=trim((string)($_POST['employee_key']??''));if(!preg_match('/^(assignment|admin):\d+$/',$key))throw new RuntimeException('Pegawai jadwal tidak valid.');
      $statuses=(array)($_POST['status']??[]);$notes=(array)($_POST['day_notes']??[]);$first=$month.'-01';$last=date('Y-m-t',strtotime($first));
      bo_db()->beginTransaction();
      for($d=$first;$d<=$last;$d=date('Y-m-d',strtotime($d.' +1 day'))){$st=(string)($statuses[$d]??'work');if(!in_array($st,['work','off'],true))$st='work';$note=trim((string)($notes[$d]??''));bo_exec("INSERT INTO bo_employee_schedule_days(schedule_month,employee_key,work_date,planned_status,final_status,notes,created_by,updated_by,created_at) VALUES(?,?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE final_status=VALUES(final_status),notes=VALUES(notes),updated_by=VALUES(updated_by),updated_at=NOW()",[$month,$key,$d,$st,$st,$note!==''?$note:null,$uid,$uid]);}
      bo_db()->commit();bo_employees_redirect('Jadwal final bulan '.$month.' disimpan. Jadwal awal tetap tersimpan sebagai rencana.','success',$month);
    }
    if(in_array($action,['add_leave','edit_leave','delete_leave'],true)){
      if(!$canWrite)throw new RuntimeException('Akses ditolak.');
      require_once __DIR__.'/../core/payroll/MonthlyDraft.php';
      $db=bo_db();$db->beginTransaction();
      $old=null;$id=(int)($_POST['leave_id']??0);
      if($action!=='add_leave'){$old=bo_exec('SELECT * FROM bo_employee_leave_periods WHERE id=? FOR UPDATE',[$id])->fetch();if(!$old)throw new RuntimeException('Cuti tidak ditemukan.');}
      $check=function($start,$end){for($m=substr($start,0,7);$m<=substr($end,0,7);$m=date('Y-m',strtotime($m.'-01 +1 month'))){if(pf_locked($m))throw new RuntimeException('Periode '.$m.' terkunci.');}};
      if($old)$check($old['start_date'],$old['end_date']);
      if($action==='delete_leave'){bo_exec('DELETE FROM bo_employee_leave_periods WHERE id=?',[$id]);}
      else{
       $key=trim((string)($_POST['employee_key']??''));$start=(string)($_POST['start_date']??'');$end=(string)($_POST['end_date']??'');
       if(!in_array($key,array_column(bo_emp_schedule_people($month),'employee_key'),true))throw new RuntimeException('Pegawai tidak valid.');
       foreach([$start,$end] as $date)if(!bo_emp_valid_date_in_month($date,substr($date,0,7)))throw new RuntimeException('Tanggal tidak valid.');
       if($end<$start||strtotime($end)-strtotime($start)>366*86400)throw new RuntimeException('Rentang cuti tidak valid (maksimal satu tahun).');
       $check($start,$end);$type=$_POST['leave_type']??'Cuti';if(!in_array($type,['Cuti','Sakit','Izin','Alpa'],true))throw new RuntimeException('Jenis tidak valid.');
       $note='['.$type.'] '.trim((string)($_POST['leave_notes']??''));
       if(strlen($note)>255)throw new RuntimeException('Catatan terlalu panjang.');
       if($old)bo_exec('UPDATE bo_employee_leave_periods SET leave_month=?,employee_key=?,start_date=?,end_date=?,notes=?,updated_by=?,updated_at=NOW() WHERE id=?',[substr($start,0,7),$key,$start,$end,$note,$uid,$id]);
       else bo_exec('INSERT INTO bo_employee_leave_periods(leave_month,employee_key,start_date,end_date,notes,created_by,updated_by,created_at) VALUES(?,?,?,?,?,?,?,NOW())',[substr($start,0,7),$key,$start,$end,$note,$uid,$uid]);
      }
      $db->commit();bo_employees_redirect('Data ketidakhadiran berhasil disimpan.','success',$month);
    }
    bo_employees_redirect('Aksi pegawai tidak dikenali.','error',$month);
  } catch(Throwable $e){
    if(bo_db()->inTransaction())bo_db()->rollBack();
    error_log('[BackOffice Employees] action='.$action.' error='.$e->getMessage().' file='.$e->getFile().':'.$e->getLine());
    bo_employees_redirect($e->getMessage(),'error',$month);
  }
}

$msg=trim((string)($_GET['sync_notice']??''));
$err=(($_GET['sync_type']??'')==='error')?$msg:'';
if($err!=='') $msg='';
$leaveView=($_GET['section']??'')==='leave';
$src=(string)($_GET['source'] ?? 'all');
$status=(string)($_GET['status'] ?? 'active');
if(!in_array($src,['all','adena','dapur'],true)) $src='all';
if(!in_array($status,['active','inactive','all'],true)) $status='active';
$duplicateEmails=bo_employee_assignment_conflicts($month);$choiceReady=bo_employee_choice_ready();$csrf=bo_emp_csrf();
$rows=bo_employee_rows($src,$status);$liveCodes=[];$livePeople=[];$liveError='';if($canWrite){try{require_once __DIR__.'/../core/AttendanceLive.php';al_schema();$liveCodes=al_codes();$livePeople=al_active_identities();}catch(Throwable $ex){$liveError='ID absensi belum tersedia. Periksa database.';error_log($ex->getMessage());}}$salaryError=false;$salaryMap=[];try{pf_salary_schema();$salaryMap=pf_salary_map();}catch(Throwable $ex){$salaryError=true;error_log($ex->getMessage());}$scheduleReady=bo_emp_schedule_ready();$schedulePeople=$scheduleReady?bo_emp_schedule_people($month):[];$schedule=[];$leaves=[];
if($scheduleReady){foreach(bo_exec('SELECT employee_key,work_date,planned_status,final_status,notes FROM bo_employee_schedule_days WHERE schedule_month=?',[$month])->fetchAll()?:[] as $r)$schedule[(string)$r['employee_key']][(string)$r['work_date']]=$r;foreach(bo_exec('SELECT id,employee_key,start_date,end_date,notes FROM bo_employee_leave_periods WHERE leave_month=? ORDER BY start_date',[$month])->fetchAll()?:[] as $r)$leaves[(string)$r['employee_key']][]=$r;}
$calendar=[];$first=$month.'-01';$last=date('Y-m-t',strtotime($first));for($d=$first;$d<=$last;$d=date('Y-m-d',strtotime($d.' +1 day')))$calendar[]=$d;
$schedulePayload=['month'=>$month,'calendar'=>$calendar,'schedule'=>$schedule,'leaves'=>$leaves];
?>
<style>
.employee-list.table-wrap{box-shadow:none;border-radius:10px}.employee-list table{min-width:980px}.employee-list th,.employee-list td{padding:6px 8px;font-size:12px;line-height:1.25;vertical-align:middle}.employee-list th{font-size:11px}.employee-list small{font-size:11px}.employee-list .btn{padding:4px 7px;border-radius:7px;font-size:12px}.employee-list .badge{padding:2px 6px;font-size:11px}.employee-name{font-weight:700}.employee-id{color:var(--muted);font-size:11px}.filters.compact-filters{margin-bottom:10px}.filters.compact-filters>*{max-width:190px}
.schedule-dialog{width:min(980px,96vw);border:0;border-radius:14px;padding:0}.schedule-dialog::backdrop{background:rgba(15,23,42,.55)}.schedule-body{padding:16px;max-height:78vh;overflow:auto}.schedule-head{display:flex;justify-content:space-between;align-items:center;padding:16px;border-bottom:1px solid #e5e7eb;gap:12px}.week-card{border:1px solid #e5e7eb;border-radius:10px;padding:10px;margin:10px 0}.week-grid{display:grid;grid-template-columns:repeat(7,minmax(95px,1fr));gap:8px}.day-box{border:1px solid #eef2f7;border-radius:8px;padding:7px}.day-box .date{font-weight:700;font-size:12px;margin-bottom:5px}.day-box select{padding:6px;font-size:12px}.leave-row{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:8px;border-bottom:1px solid #eef2f7}.schedule-actions{position:sticky;bottom:0;background:#fff;border-top:1px solid #e5e7eb;padding:12px 16px;display:flex;justify-content:flex-end;gap:8px}.legend{display:flex;gap:10px;flex-wrap:wrap;font-size:12px}.legend span{padding:3px 7px;border-radius:999px;background:#f3f4f6}@media(max-width:760px){.week-grid{grid-template-columns:repeat(2,minmax(120px,1fr))}}
</style>
<div class="page-title"><div><h1><?=$leaveView?'Cuti Pegawai':'Pegawai'?></h1><?php if(in_array(bo_user()['role_key']??'',['owner','admin'],true)):?><a class="btn" href="?p=employee_telegram">Pairing Telegram</a><?php endif;?><div class="muted">Master pegawai serta jadwal kerja/libur dan cuti bulanan. Hari libur mingguan tetap merupakan hak pegawai dan tidak dihitung sebagai cuti efektif.</div></div><form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="sync_employees"><input type="hidden" name="source" value="<?=e($src)?>"><input type="hidden" name="status" value="<?=e($status)?>"><input type="hidden" name="month" value="<?=e($month)?>"><button class="btn primary">Sync Pegawai Sekarang</button></form></div>
<?php if($msg): ?><div class="alert"><?=e($msg)?></div><?php endif; ?>
<?php if($err): ?><div class="alert danger"><?=e($err)?></div><?php endif; ?>
<?php if(!$choiceReady): ?><div class="alert danger">Pilih penempatan aktif pegawai membutuhkan SQL <b>db/20261204_013_kpi_edit_primary_assignment.sql</b>. Sinkronisasi sumber masih berjalan seperti sebelumnya sampai SQL dipasang.</div><?php endif; ?>
<?php if($duplicateEmails): ?>
<div class="card section" id="konflikEmailPegawai" style="border:1px solid #f59e0b">
 <div class="section-head"><div><h3>⚠ Email sama di beberapa cabang / tempat — <?=count($duplicateEmails)?> pegawai</h3>
 <div class="muted">Pilih <b>satu penempatan aktif per periode</b> untuk payroll, KPI, absensi, dan jadwal baru di Back Office. Data pegawai pada sistem asal (ADN/Dapur) tidak diubah. Hasil payroll yang sudah Final/Paid tetap terkunci.</div></div></div>
 <?php foreach($duplicateEmails as $p): ?>
 <div class="employee-choice-row" style="border-top:1px solid #e5e7eb;padding:12px 0">
 <b><?=e($p['canonical_name'])?></b> <span class="muted">(<?=e($p['email_norm'])?>)</span>
 <span class="badge <?=$p['resolved']?'ok':'danger'?>"><?=$p['resolved']?'Sudah dipilih':'PERLU DIPILIH'?></span>
 <?php if($canWrite): ?>
 <form method="post" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap;margin-top:8px">
  <input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="select_primary_assignment"><input type="hidden" name="person_id" value="<?=(int)$p['id']?>">
  <input type="hidden" name="source" value="<?=e($src)?>"><input type="hidden" name="status" value="<?=e($status)?>"><input type="hidden" name="month" value="<?=e($month)?>">
  <label style="min-width:260px;flex:1">Penempatan aktif sejak <?=e($month)?> (mengikuti aturan cabang)
   <select name="choice_key" required>
    <option value="">— Pilih cabang/tempat —</option>
    <?php foreach($p['assignments'] as $a): ?><option value="assignment:<?=(int)$a['id']?>" <?=(int)$p['selected_assignment_id']===(int)$a['id']?'selected':''?>><?=e($a['system_name'])?> · <?=e($a['role_label']?:$a['role_key'])?> · <?=e($a['location'])?> [<?=e($a['system_key'])?>]</option><?php endforeach; ?>
    <?php foreach($p['bo_users'] as $a): ?><option value="admin:<?=(int)$a['id']?>" <?=(int)$p['selected_bo_user_id']===(int)$a['id']?'selected':''?>>Back Office · <?=e($a['name'])?> (<?=e($a['role_key'])?>)</option><?php endforeach; ?>
   </select></label>
  <button class="btn primary" data-confirm="Tetapkan cabang terpilih sebagai satu-satunya penempatan aktif untuk perhitungan BO berikutnya? Payroll yang telah Final tidak diubah.">Simpan Pilihan</button>
 </form>
 <?php else: ?><p class="muted">Hubungi Owner/Admin untuk memilih penempatan yang digunakan Back Office.</p><?php endif; ?>
 </div>
 <?php endforeach; ?>
</div>
<?php endif; ?>
<?php if(!$leaveView): ?><form class="filters compact-filters" method="get"><input type="hidden" name="p" value="employees"><div><label>Sumber</label><select name="source" onchange="this.form.submit()"><option value="all">Semua</option><option value="adena" <?=$src==='adena'?'selected':''?>>Toko / Adena</option><option value="dapur" <?=$src==='dapur'?'selected':''?>>Dapur</option></select></div><div><label>Status</label><select name="status" onchange="this.form.submit()"><option value="active" <?=$status==='active'?'selected':''?>>Aktif</option><option value="inactive" <?=$status==='inactive'?'selected':''?>>Nonaktif</option><option value="all" <?=$status==='all'?'selected':''?>>Semua status</option></select></div><div><label>Periode Jadwal</label><input type="month" name="month" value="<?=e($month)?>" onchange="this.form.submit()"></div></form>
<?php if($salaryError):?><p class="alert danger">Master gaji pokok belum tersedia.</p><?php endif;?><?php if($canWrite&&!$salaryError):?><form method="post" id="master-salary-form"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="save_base_salary"><input type="hidden" name="month" value="<?=e($month)?>"></form><?php endif;?><div class="table-wrap employee-list"><table><thead><tr><th>Nama</th><th>Email/HP</th><th>Sumber</th><th>Role & Lokasi</th><th>Status</th><th>Aktivitas</th><th>Terakhir Sync</th><th>Gaji Pokok (Rp)</th><th>Aksi</th></tr></thead><tbody>
<?php foreach($rows as $r): $inactive=(int)($r['manually_disabled']??0)===1; ?><tr><td><span class="employee-name"><?=e($r['canonical_name']??'-')?></span><br><span class="employee-id">ID Pegawai: <?=e($liveCodes['person:'.$r['id']]??'—')?></span></td><td><?=e(($r['email'] ?? '') ?: '-')?><br><small><?=e(($r['phone'] ?? '') ?: '')?></small></td><td><span class="badge <?=str_contains((string)($r['sources']??''),'dapur')?'warn':'ok'?>"><?=e(strtoupper((string)($r['sources']??'-')))?></span></td><td><?=e($r['roles_locations']??'-')?><br><small><?=e($r['locations']??'')?></small></td><td><span class="badge <?=$inactive?'danger':'ok'?>"><?=$inactive?'Nonaktif':'Aktif'?></span></td><td><?=e((int)($r['activity_count']??0))?></td><td><?=e($r['assignment_seen_at']??$r['last_seen_at']??'-')?></td><td><?php if($canWrite&&!$salaryError):?><input form="master-salary-form" type="number" name="base_salary[<?=e($r['id'])?>]" min="0" max="9999999999999.99" step="0.01" style="width:130px" value="<?=e($salaryMap[$r['id']]??'')?>"><?php else:?><?=e($salaryMap[$r['id']]??'—')?><?php endif;?></td><td><form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="toggle_employee"><input type="hidden" name="id" value="<?=e($r['id'])?>"><input type="hidden" name="source" value="<?=e($src)?>"><input type="hidden" name="status" value="<?=e($status)?>"><input type="hidden" name="month" value="<?=e($month)?>"><button class="btn" data-confirm="<?=$inactive?'Aktifkan kembali pegawai ini?':'Nonaktifkan pegawai ini dari perhitungan?'?>"><?=$inactive?'Aktifkan':'Nonaktifkan'?></button></form></td></tr><?php endforeach; if(!$rows): ?><tr><td colspan="9">Tidak ada pegawai pada filter ini. Role owner memang tidak ditampilkan.</td></tr><?php endif; ?></tbody></table></div><?php if($canWrite&&!$salaryError&&$rows):?><div class="salary-bulk-actions"><strong>Total gaji pokok: <output data-salary-total="master-salary-form">—</output></strong> <button form="master-salary-form" class="btn primary">Simpan Semua Gaji Pokok</button></div><?php endif;?>

<?php endif; ?>
<?php if($leaveView): ?><div class="card section"><div class="section-head"><div><h3>Jadwal Kerja, Libur & Cuti — <?=e($month)?></h3><div class="muted">Setoran jadwal dapat diedit sepanjang bulan. Simpan pertama menjadi rencana awal; perubahan berikutnya menjadi jadwal final. Payroll hanya menganggap cuti pada tanggal yang jadwal finalnya <b>Kerja</b>.</div></div><form method="get" class="filters"><input type="hidden" name="p" value="employees"><input type="hidden" name="section" value="leave"><input type="hidden" name="source" value="<?=e($src)?>"><input type="hidden" name="status" value="<?=e($status)?>"><input type="month" name="month" value="<?=e($month)?>"><button class="btn">Tampilkan</button></form></div>
<?php if(!$scheduleReady): ?><div class="alert danger">Import <b>db/20261005_010_schedule_leave_eligibility.sql</b> terlebih dahulu.</div><?php else: ?>
<div class="legend"><span>Kerja = tetap eligible</span><span>Libur = tetap eligible/hak pegawai</span><span>Cuti efektif = periode cuti ∩ jadwal Kerja</span></div>
<div class="table-wrap section"><table><thead><tr><th>Pegawai</th><th>Unit</th><th>Rencana/Final</th><th>Periode Cuti</th><th>Aksi</th></tr></thead><tbody>
<?php foreach($schedulePeople as $sp): $key=(string)$sp['employee_key'];$saved=count($schedule[$key]??[]);$leaveCount=count($leaves[$key]??[]); ?><tr><td><b><?=e($sp['canonical_name'])?></b><br><small><?=e($sp['external_employee_id']??'')?></small></td><td><?=e($sp['system_name'])?><br><small><?=e($sp['role_label']?:$sp['role_key'])?></small></td><td><?=$saved?>/<?=count($calendar)?> tanggal tersimpan</td><td><?=$leaveCount?> periode</td><td><button type="button" class="btn primary js-open-schedule" data-key="<?=e($key)?>" data-name="<?=e($sp['canonical_name'])?>" data-unit="<?=e($sp['system_name'])?>">Jadwal & Cuti</button></td></tr><?php endforeach;if(!$schedulePeople): ?><tr><td colspan="5">Belum ada pegawai aktif.</td></tr><?php endif; ?></tbody></table></div>
<?php endif; ?></div>

<?php endif; ?>
<?php if(!$leaveView): ?><?php if($canWrite): ?><div class="card section"><h3>Akun Absensi Pegawai</h3><p><?=e($liveError)?></p><p>ID permanen mengikuti tahun pertama tercatat di Back Office. Reset password juga melepas perangkat lama.</p><form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="live_account_reset"><select name="identity" required><?php foreach($livePeople as $id=>$lp):?><option value="<?=e($id)?>"><?=e($lp['code'].' · '.$lp['name'].' · '.$lp['label'])?></option><?php endforeach?></select><input type="password" name="password" minlength="10" required placeholder="Password baru"><button class="btn primary">Aktifkan / reset</button></form></div><?php endif; ?>
<?php endif; ?>
<?php if($leaveView): ?><?php if($scheduleReady): ?><dialog class="schedule-dialog" id="scheduleDialog"><div class="schedule-head"><div><b id="scheduleName">Jadwal Pegawai</b><div class="muted" id="scheduleUnit"></div></div><button type="button" class="btn" onclick="document.getElementById('scheduleDialog').close()">Tutup</button></div><div class="schedule-body">
<form method="post" id="scheduleForm"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="save_schedule"><input type="hidden" name="employee_key" id="scheduleEmployeeKey"><input type="hidden" name="month" value="<?=e($month)?>"><div class="alert">Pilih <b>Libur</b> hanya untuk hari libur normal. Jika tanggal tersebut berada di rentang cuti, status Libur tetap tidak dihitung sebagai cuti efektif.</div><div id="weeksContainer"></div><div class="schedule-actions"><button type="button" class="btn" onclick="document.getElementById('scheduleDialog').close()">Batal</button><?php if($canWrite): ?><button class="btn primary">Simpan Jadwal Final</button><?php endif; ?></div></form>
<div class="section"><h3>Periode Cuti</h3><div class="muted">Boleh lebih dari satu rentang dalam satu bulan. Sistem otomatis mengabaikan tanggal Libur di dalam rentang cuti.</div><div id="leaveList"></div><?php if($canWrite): ?><form method="post" class="filters section"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="add_leave"><input type="hidden" name="employee_key" id="leaveEmployeeKey"><input type="hidden" name="month" value="<?=e($month)?>"><div><label>Dari tanggal</label><input type="date" name="start_date" min="<?=e($first)?>" max="<?=e($last)?>" required></div><div><label>Sampai tanggal</label><input type="date" name="end_date" min="<?=e($first)?>" max="<?=e($last)?>" required></div><div><label>Jenis</label><select name="leave_type"><option>Cuti</option><option>Sakit</option><option>Izin</option><option>Alpa</option></select></div><div><label>Catatan</label><input type="text" name="leave_notes" placeholder="Opsional"></div><div><button class="btn primary">Tambah Cuti</button></div></form><?php endif; ?></div></div></dialog>
<script type="application/json" id="schedulePayload"><?=json_encode($schedulePayload,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE)?></script>
<script>(function(){const data=JSON.parse(document.getElementById('schedulePayload').textContent),dlg=document.getElementById('scheduleDialog'),weeks=document.getElementById('weeksContainer'),leaveList=document.getElementById('leaveList');const dayNames=['Min','Sen','Sel','Rab','Kam','Jum','Sab'];function esc(s){return String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));}function weekNo(d){const x=new Date(d+'T12:00:00');const one=new Date(x.getFullYear(),0,1);return Math.ceil((((x-one)/86400000)+one.getDay()+1)/7);}function render(key){document.getElementById('scheduleEmployeeKey').value=key;document.getElementById('leaveEmployeeKey').value=key;const grouped={};data.calendar.forEach(d=>{const w=weekNo(d);(grouped[w]??=[]).push(d)});weeks.innerHTML=Object.entries(grouped).map(([w,dates])=>`<div class="week-card"><div class="section-head"><b>Minggu ${w}</b><button type="button" class="btn js-week-work" data-week="${w}">Set semua Kerja</button></div><div class="week-grid">${dates.map(d=>{const r=(data.schedule[key]||{})[d]||{};const st=r.final_status||'work';const dt=new Date(d+'T12:00:00');return `<div class="day-box" data-week="${w}"><div class="date">${dayNames[dt.getDay()]} · ${d.slice(8,10)}</div><select name="status[${d}]" ${<?= $canWrite?'false':'true' ?>?'disabled':''}><option value="work" ${st==='work'?'selected':''}>Kerja</option><option value="off" ${st==='off'?'selected':''}>Libur</option></select><input type="text" name="day_notes[${d}]" value="${esc(r.notes||'')}" placeholder="Catatan" ${<?= $canWrite?'false':'true' ?>?'disabled':''}></div>`}).join('')}</div></div>`).join('');document.querySelectorAll('.js-week-work').forEach(b=>b.onclick=()=>document.querySelectorAll(`.day-box[data-week="${b.dataset.week}"] select`).forEach(s=>s.value='work'));
 const ls=data.leaves[key]||[];leaveList.innerHTML=ls.length?ls.map(r=>`<div class="leave-row"><div><b>${esc(r.start_date)} s/d ${esc(r.end_date)}</b><br><small>${esc(r.notes||'')}</small></div>${<?= $canWrite?'true':'false' ?>?`<form method="post"><input type="hidden" name="csrf" value="<?=e($csrf)?>"><input type="hidden" name="action" value="delete_leave"><input type="hidden" name="month" value="${esc(data.month)}"><input type="hidden" name="leave_id" value="${esc(r.id)}"><button class="btn" data-confirm="Hapus periode cuti ini?">Hapus</button></form>`:''}</div>`).join(''):'<div class="muted section">Belum ada periode cuti.</div>';}
document.querySelectorAll('.js-open-schedule').forEach(b=>b.addEventListener('click',()=>{document.getElementById('scheduleName').textContent=b.dataset.name;document.getElementById('scheduleUnit').textContent=b.dataset.unit+' · '+data.month;render(b.dataset.key);dlg.showModal();}));})();</script><?php endif; ?>

<?php endif; ?>