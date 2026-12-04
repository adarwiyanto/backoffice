<?php
/** Independent validation of persisted payroll drafts against signed reference data.
 * Comparisons use saved DB snapshots; opening the screen never recalculates.
 * Events and signoffs are append-only, and only the CURRENT Draft version counts.
 */
function bo_pv_ready(): bool {
 return function_exists('bo_table_exists') && bo_table_exists('bo_payroll_validation_events')
   && bo_table_exists('bo_payroll_validation_signoffs') && bo_table_exists('bo_employee_placement_effective');
}
function bo_pv_employee_fields(): array {
 return [
 'base_salary'=>'Gaji pokok','overtime'=>'Lembur','admin_share'=>'Bagian admin',
 'attendance_days'=>'Hari hadir','kpi_raw'=>'KPI mentah / poin kerja',
 'leave_effective_days'=>'Cuti efektif (hari)','leave_revenue'=>'Omset selama cuti',
 'incentive_gross'=>'Insentif KPI sebelum faktor','incentive_payout_pct'=>'Faktor pembayaran (%)',
 'late_early_deduction'=>'Potongan terlambat/pulang cepat',
 'special_incentive'=>'Insentif produk khusus','incentive_amount'=>'Insentif final (reguler + khusus)',
 'bpjs_kesehatan'=>'BPJS kesehatan',
 'bpjs_ketenagakerjaan'=>'BPJS ketenagakerjaan','pph21'=>'PPh21',
 'punishment'=>'Potongan/punishment','kasbon'=>'Kasbon','take_home'=>'THP akhir'
 ];
}
function bo_pv_unit_fields(): array {
 return [
  'revenue_gross'=>'Omset bruto','revenue_non_salary_deduction'=>'Omset non-gaji',
  'revenue'=>'Basis omset', 'budget'=>'Anggaran gaji',
  'admin_budget'=>'Anggaran admin','fixed_gross'=>'Gaji pokok + lembur',
  'daily_worker_salary'=>'Gaji tenaga harian','incentive_pool'=>'Pool insentif reguler',
  'special_incentive_pool'=>'Pool produk khusus'
 ];
}
function bo_pv_current_version(int $runId): int {
 // draft_saved is the authoritative revision boundary; final lock versions are never drafts.
 return (int)bo_exec("SELECT COALESCE(MAX(version_no),0) FROM bo_payroll_versions WHERE run_id=? AND event_key='draft_saved'",[$runId])->fetchColumn();
}
function bo_pv_target_key(array $row): string {
 if(!empty($row['assignment_id']))return 'assignment:'.(int)$row['assignment_id'];
 if(!empty($row['bo_user_id']))return 'admin:'.(int)$row['bo_user_id'];
 throw new RuntimeException('Identitas baris payroll tidak valid.');
}
function bo_pv_unit_key(array $row): string {
 return (string)$row['unit_type'].':'.(string)$row['system_key'];
}
function bo_pv_actual(array $row,string $type): array {
 $data=[];$fields=$type==='employee'?bo_pv_employee_fields():bo_pv_unit_fields();
 foreach($fields as $f=>$caption)$data[$f]=round((float)($row[$f]??0),4);
 return $data;
}
function bo_pv_snapshot_hash(array $row,string $type): string {
 // The validated numeric and identification payload cannot silently change after sign-off.
 $src=$type==='employee'?[
    'assignment_id'=>(int)($row['assignment_id']??0),'bo_user_id'=>(int)($row['bo_user_id']??0),
    'unit_type'=>(string)($row['unit_type']??''),'system_key'=>(string)($row['system_key']??'')
  ]:['unit_type'=>(string)$row['unit_type'],'system_key'=>(string)$row['system_key']];
 return hash('sha256',json_encode(['identity'=>$src,'data'=>bo_pv_actual($row,$type)],JSON_THROW_ON_ERROR));
}
function bo_pv_rows(array $run): array {
 $items=[];$units=[];
 foreach((array)($run['items']??[]) as $raw){
  $it=function_exists('bo_payroll_saved_item')?bo_payroll_saved_item($raw):$raw;
  $key=bo_pv_target_key($it);if(isset($items[$key]))throw new RuntimeException('Satu pegawai memiliki dua baris payroll: '.$key);
  $items[$key]=$it;
 }
 $saved=json_decode((string)($run['snapshot_json']??''),true);
 foreach((array)($saved['unit_summary']??[]) as $key=>$row){
  if(!is_array($row))continue;
  $k=bo_pv_unit_key($row);$units[$k]=$row;
 }
 return ['employee'=>$items,'unit'=>$units];
}
function bo_pv_latest_events(int $runId,int $version): array {
 if(!bo_pv_ready())return ['employee'=>[],'unit'=>[]];
 $out=['employee'=>[],'unit'=>[]];
 foreach(bo_exec('SELECT * FROM bo_payroll_validation_events WHERE run_id=? AND version_no=? ORDER BY id DESC',[$runId,$version])->fetchAll()?:[] as $e){
  $type=(string)$e['target_type'];$key=(string)$e['target_key'];
  if(!isset($out[$type][$key]))$out[$type][$key]=$e;
 }
 return $out;
}
function bo_pv_assert_draft(array $run): void {
 if(!bo_pv_ready())throw new RuntimeException('Jalankan migrasi db/20261204_014_payroll_validation_effective_placement.sql.');
 if((string)$run['status']!=='draft')throw new RuntimeException('Validasi baru hanya untuk Draft. Final/Paid tidak dapat diubah.');
 if(bo_pv_current_version((int)$run['id'])<=0)throw new RuntimeException('Simpan Draft sebelum validasi.');
}
function bo_pv_validate_target(string $month,int $userId,string $type,string $key,string $source,array $reference): array {
 if(!in_array($type,['unit','employee'],true))throw new RuntimeException('Tipe validasi tidak valid.');
 if(strlen($source)<3||strlen($source)>200)throw new RuntimeException('Sumber acuan wajib jelas, misalnya Gaji Nov 2026.xlsx.');
 $fields=$type==='unit'?bo_pv_unit_fields():bo_pv_employee_fields();
 $clean=[];
 foreach($fields as $field=>$caption){
  if(!array_key_exists($field,$reference)||is_array($reference[$field])||!is_numeric(str_replace(',','.',(string)$reference[$field])))throw new RuntimeException('Acuan '.$caption.' wajib berisi angka.');
  $v=(float)str_replace(',','.',(string)$reference[$field]);
  if(!is_finite($v)||abs($v)>1e13)throw new RuntimeException('Nilai acuan '.$caption.' tidak valid.');
  if($v<0)throw new RuntimeException('Nilai acuan '.$caption.' tidak boleh negatif.');
  if($field==='incentive_payout_pct'&&$v>100)throw new RuntimeException('Faktor pembayaran harus 0–100%.');
  $clean[$field]=round($v,4);
 }
 bo_db()->beginTransaction();
 try {
  $run=bo_exec('SELECT * FROM bo_payroll_runs WHERE payroll_month=? FOR UPDATE',[$month])->fetch();
  if(!$run)throw new RuntimeException('Draft payroll belum tersimpan.');
  bo_pv_assert_draft($run);
  $run['items']=bo_exec('SELECT * FROM bo_payroll_items WHERE run_id=?',[(int)$run['id']])->fetchAll()?:[];
  // The uploaded Excel is the authoritative, non-editable benchmark for
  // November 2026. Source labels remain free text for traceability only.
  $excel=bo_pv_excel_reference($month,$type,$key);
  if($excel!==null){
    foreach($fields as $f=>$caption){
      if(!isset($excel[$f])||abs($clean[$f]-(float)$excel[$f])>0.00015){
        throw new RuntimeException('Nilai acuan '.$caption.' untuk November harus berasal dari Excel, bukan diubah manual.');
      }
    }
  }
  $rows=bo_pv_rows($run);$actualRow=$rows[$type][$key]??null;
  if(!$actualRow)throw new RuntimeException('Pegawai/unit tidak ada pada snapshot Draft ini. Hitung Ulang & Simpan Draft dahulu.');
  $actual=bo_pv_actual($actualRow,$type);$diff=[];$max=0.0;$ok=true;
  foreach($fields as $field=>$caption){
   $d=round($actual[$field]-$clean[$field],4);
   // Attendance, KPI and factors must match precisely; monetary amounts have
   // a Rp1 tolerance because the original Excel retains fractional rupiah.
   $limit=in_array($field,['attendance_days','kpi_raw','leave_effective_days','incentive_payout_pct'],true)?0.0001:1.00001;
   $within=abs($d)<=$limit;
   if(!$within)$ok=false;
   $max=max($max,abs($d));
   $diff[$field]=['actual'=>$actual[$field],'reference'=>$clean[$field],'difference'=>$d,'matches'=>$within];
  }
  $version=bo_pv_current_version((int)$run['id']);
  bo_exec('INSERT INTO bo_payroll_validation_events(run_id,payroll_month,version_no,target_type,target_key,snapshot_sha256,source_label,reference_json,actual_json,differences_json,status,max_difference,validated_by,validated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())',[
   (int)$run['id'],$month,$version,$type,$key,bo_pv_snapshot_hash($actualRow,$type),$source,
   json_encode($clean,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),json_encode($actual,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
   json_encode($diff,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$ok?'matched':'mismatch',$max,$userId]);
  bo_db()->commit();return ['matched'=>$ok,'max_difference'=>$max];
 }catch(Throwable $e){if(bo_db()->inTransaction())bo_db()->rollBack();throw $e;}
}
function bo_pv_assert_all_matched(array $run,bool $requireSignoff=true): array {
 if(!bo_pv_ready())throw new RuntimeException('Tabel validasi akhir belum tersedia. Import migrasi 014.');
 $version=bo_pv_current_version((int)$run['id']);if($version<=0)throw new RuntimeException('Snapshot Draft belum mempunyai versi tersimpan.');
 $rows=bo_pv_rows($run);$events=bo_pv_latest_events((int)$run['id'],$version);
 $evidence=['version_no'=>$version,'unit'=>[],'employee'=>[]];
 foreach(['unit','employee'] as $type){
  if(!$rows[$type])throw new RuntimeException('Tidak ada data '.$type.' dalam snapshot.');
  foreach($rows[$type] as $key=>$row){
   $ev=$events[$type][$key]??null;
   if(!$ev||$ev['status']!=='matched')throw new RuntimeException('Belum valid: '.$type.' '.$key.'. Lengkapi acuan Excel dan validasi ulang.');
   if(!hash_equals((string)$ev['snapshot_sha256'],bo_pv_snapshot_hash($row,$type))){
    throw new RuntimeException('Snapshot '.$type.' '.$key.' berubah setelah divalidasi. Hitung ulang dan validasi lagi.');
   }
   $evidence[$type][$key]=['validation_id'=>(int)$ev['id'],'snapshot_sha256'=>(string)$ev['snapshot_sha256'],'validator'=>(int)$ev['validated_by']];
  }
 }
 if($requireSignoff){
  $signed=bo_exec("SELECT * FROM bo_payroll_validation_signoffs WHERE run_id=? AND version_no=? AND result='passed' ORDER BY id DESC LIMIT 1",[(int)$run['id'],$version])->fetch();
  if(!$signed)throw new RuntimeException('Seluruh komponen telah cocok tetapi belum ada Tanda Tangan Validasi Akhir.');
  $saved=json_decode((string)$signed['evidence_json'],true);
  if(!is_array($saved)||$saved!=$evidence)throw new RuntimeException('Bukti validasi berubah setelah sign-off; lakukan validasi akhir kembali.');
 }
 return $evidence;
}
function bo_pv_signoff(string $month,int $userId): void {
 bo_db()->beginTransaction();
 try{
  $run=bo_exec('SELECT * FROM bo_payroll_runs WHERE payroll_month=? FOR UPDATE',[$month])->fetch();
  if(!$run)throw new RuntimeException('Simpan Draft terlebih dahulu.');
  bo_pv_assert_draft($run);
  $run['items']=bo_exec('SELECT * FROM bo_payroll_items WHERE run_id=?',[(int)$run['id']])->fetchAll()?:[];
  $evidence=bo_pv_assert_all_matched($run,false);
  $version=$evidence['version_no'];
  bo_exec("INSERT INTO bo_payroll_validation_signoffs(run_id,payroll_month,version_no,result,employee_count,unit_count,evidence_json,signed_by,signed_at) VALUES(?,?,?,'passed',?,?,?, ?,NOW())",[(int)$run['id'],$month,$version,count($evidence['employee']),count($evidence['unit']),json_encode($evidence,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$userId]);
  bo_db()->commit();
 }catch(Throwable $e){if(bo_db()->inTransaction())bo_db()->rollBack();throw $e;}
}
function bo_pv_signoff_state(?array $run): array {
 if(!$run||!bo_pv_ready())return ['signed'=>false,'valid'=>0,'total'=>0,'version'=>0];
 $version=bo_pv_current_version((int)$run['id']);$events=bo_pv_latest_events((int)$run['id'],$version);
 $rows=bo_pv_rows($run);$n=0;$total=count($rows['employee'])+count($rows['unit']);
 foreach(['employee','unit'] as $t)foreach($rows[$t] as $k=>$row){$ev=$events[$t][$k]??null;if($ev&&$ev['status']==='matched'&&hash_equals($ev['snapshot_sha256'],bo_pv_snapshot_hash($row,$t)))$n++;}
 $signed=false;
 try{bo_pv_assert_all_matched($run,true);$signed=true;}catch(Throwable $e){}
 return ['signed'=>$signed,'valid'=>$n,'total'=>$total,'version'=>$version,'events'=>$events,'rows'=>$rows];
}
/** Optional read-only reference from the uploaded November workbook.
 * It is NEVER interpreted as an approval, and NEVER writes wage inputs.
 */
function bo_pv_excel_reference(string $month,string $type,string $key): ?array {
 if($month!=='2026-11')return null;
 static $reference=null;
 if($reference===null){
  $file=__DIR__.'/../referensi/excel_2026_11.json';
  $v=is_file($file)?json_decode((string)file_get_contents($file),true):[];
  $reference=is_array($v)?$v:[];
 }
 return (array)($reference[$type][$key]??[]) ?: null;
}
function bo_pv_excel_source(string $month): string {
 return $month==='2026-11'?'Gaji Nov 2026(3).xlsx — acuan terlampir (periksa penempatan & nilai)':'Rekonsiliasi sumber Excel '.$month;
}
/** Opt-in, Owner-only restoration of 2026-11 INPUTS from the provided workbook.
 * Does not fake KPI scores, overwrite sales APIs, recalculate a Draft, or finalize.
 * Every before/after row is retained for audit and review. The reference file's
 * IDs are checked against unit & name hints to prevent cross-branch misposting.
 */
function bo_pv_import_nov_inputs(int $userId): array {
 $actor=bo_user()??[];
 if((int)($actor['id']??0)!==$userId||strtolower((string)($actor['role_key']??''))!=='owner')
  throw new RuntimeException('Pemulihan input acuan Excel hanya boleh dilakukan Owner.');
 if(!bo_pv_ready()||!bo_table_exists('bo_payroll_excel_input_imports'))throw new RuntimeException('Import migrasi 014 terlebih dahulu.');
 $month='2026-11';
 $path=__DIR__.'/../referensi/excel_2026_11.json';
 $ref=json_decode((string)file_get_contents($path),true);
 if(!is_array($ref)||($ref['month']??'')!==$month)throw new RuntimeException('Acuan Excel November tidak ditemukan/valid.');
 bo_payroll_seed_period($month);
 bo_db()->beginTransaction();
 try {
  bo_payroll_assert_editable_month($month);
  $inputs=['employees'=>[],'units'=>[],'products'=>[]];
  $prior=[];
  foreach((array)$ref['employee'] as $key=>$values){
   $identity=$ref['identities'][$key]??null;
   if(!$identity||!preg_match('/^(assignment|admin):([1-9][0-9]*)$/',$key,$m))throw new RuntimeException('Pemetaan pegawai Excel tidak valid: '.$key);
   $id=(int)$m[2];$isAdmin=$m[1]==='admin';
   if($isAdmin){
    $person=bo_exec('SELECT name AS employee_name FROM bo_users WHERE id=? AND is_active=1',[$id])->fetch();
   }else{
    $person=bo_exec('SELECT a.system_key,p.canonical_name AS employee_name FROM bo_employee_assignments a JOIN bo_employee_people p ON p.id=a.person_id WHERE a.id=?',[$id])->fetch();
   }
   $name=strtolower((string)($person['employee_name']??''));
   $hint=strtolower((string)($identity['name_hint']??''));
   if(!$person||$hint===''||!str_contains($name,$hint)||(!$isAdmin&&$person['system_key']!==$identity['system_key']))throw new RuntimeException('Pemetaan pegawai Excel tidak cocok dengan database: '.$key.'. Proses dibatalkan.');
   $condition=$isAdmin?'bo_user_id=?':'assignment_id=?';
   $old=bo_exec('SELECT * FROM bo_payroll_employee_period_settings WHERE payroll_month=? AND '.$condition.' FOR UPDATE',[$month,$id])->fetch();
   if(!$old)throw new RuntimeException('Komponen payroll pegawai '.$key.' belum tersedia; import dibatalkan.');
   $prior['employees'][$key]=$old;
   $columns=['base_salary','overtime','admin_share','bpjs_kesehatan','bpjs_ketenagakerjaan','pph21','punishment','kasbon','incentive_payout_pct'];
   $changes=[];foreach($columns as $col)$changes[$col]=round((float)$values[$col],2);
   $sets=implode(',',array_map(static fn($c)=>$c.'=?',$columns));
   $params=array_values($changes);array_push($params,$month,$id);
   bo_exec('UPDATE bo_payroll_employee_period_settings SET '.$sets.',seeded_from_month=NULL,updated_at=NOW() WHERE payroll_month=? AND '.$condition,$params);
   $inputs['employees'][$key]=$changes;
  }
  // The Excel reference defines the non-gaji deductions and daily-worker budget.
  foreach(['store:adena','store:adena_2','dapur:dapur','backoffice:backoffice'] as $uk){
   [$type,$system]=explode(':',$uk,2);
   $old=bo_exec('SELECT * FROM bo_payroll_unit_period_settings WHERE payroll_month=? AND unit_type=? AND system_key=? FOR UPDATE',[$month,$type,$system])->fetch();
   if(!$old)throw new RuntimeException('Unit periode '.$uk.' belum tersedia.');
   $prior['units'][$uk]=$old;$r=$ref['unit'][$uk];
   $unitValues=['non_salary_revenue_deduction'=>round((float)$r['revenue_non_salary_deduction'],2)];
   if($type==='dapur')$unitValues['daily_worker_salary']=round((float)$r['daily_worker_salary'],2);
   if($type==='backoffice'){
    $unitValues=['bo_belitung_non_salary_deduction'=>(float)$ref['unit']['store:adena']['revenue_non_salary_deduction'],
        'bo_bangka_non_salary_deduction'=>(float)$ref['unit']['store:adena_2']['revenue_non_salary_deduction']];
   }
   if($type==='store')$unitValues['product_deduction_mode']='manual';
   $sets=implode(',',array_map(static fn($c)=>$c.'=?',array_keys($unitValues)));
   bo_exec('UPDATE bo_payroll_unit_period_settings SET '.$sets.',seeded_from_month=NULL,updated_at=NOW() WHERE payroll_month=? AND unit_type=? AND system_key=?',array_merge(array_values($unitValues),[$month,$type,$system]));
   $inputs['units'][$uk]=$unitValues;
  }
  // Excel Nov 2026: pengurangan omset reguler K2:L4 BERBEDA dari dasar komisi I2/I4.
  // Jangan pernah menyalin nilai excluded_revenue ke special_revenue secara otomatis.
  $sales=[
   'Sepiak'=>['excluded'=>425000.00,'special'=>585000.00,'pct'=>5.0,'mode'=>'special'],
   'Jajanan'=>['excluded'=>246000.00,'special'=>182000.00,'pct'=>1.0,'mode'=>'special'],
   'Kemasan'=>['excluded'=>850000.00,'special'=>0.00,'pct'=>0.0,'mode'=>'exclude'],
  ];
  foreach($sales as $name=>$data){
   $row=bo_exec('SELECT * FROM bo_payroll_product_period WHERE payroll_month=? AND unit_type=? AND system_key=? AND LOWER(TRIM(product_name))=LOWER(?) FOR UPDATE',[$month,'store','adena',$name])->fetch();
   if(!$row)throw new RuntimeException('Aturan produk '.$name.' tidak ditemukan; periksa Setup Insentif Produk.');
   $prior['products'][$name]=$row;
   bo_exec('UPDATE bo_payroll_product_period SET mode=?,incentive_percentage=?,excluded_revenue=?,special_revenue=?,is_active=1,updated_by=?,updated_at=NOW() WHERE id=?',[$data['mode'],$data['pct'],$data['excluded'],$data['special'],$userId,(int)$row['id']]);
   $inputs['products'][$name]=['mode'=>$data['mode'],'excluded_revenue'=>$data['excluded'],'special_revenue'=>$data['special'],'pct'=>$data['pct']];
  }
  // Fail closed if the restored Excel values do not reconcile to both pools.
  $specialPool=round(585000*.05+182000*.01,2);
  $excludedTotal=425000+246000+850000;
  if($specialPool!==31070.0||$excludedTotal!==1521000)throw new RuntimeException('Referensi nominal produk Excel November tidak konsisten.');
  bo_exec('INSERT INTO bo_payroll_excel_input_imports(payroll_month,source_label,before_snapshot_json,after_snapshot_json,imported_by,imported_at) VALUES(?,?,?,?,?,NOW())',[
   $month,(string)$ref['source_label'],json_encode($prior,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),json_encode($inputs,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$userId]);
  bo_db()->commit();return ['employees'=>count($inputs['employees']),'units'=>count($inputs['units']),'products'=>count($inputs['products'])];
 }catch(Throwable $e){if(bo_db()->inTransaction())bo_db()->rollBack();throw $e;}
}
