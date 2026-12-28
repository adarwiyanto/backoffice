<?php
require_once __DIR__.'/engines/BangkaPayrollEngine.php';
function pb_read(string $month,bool $lock=false):?array {
 $r=bo_exec("SELECT payload,version FROM bo_pf_monthly_draft WHERE payroll_month=? AND unit_key='bangka'".($lock?' FOR UPDATE':''),[$month])->fetch();return $r?['data'=>json_decode($r['payload'],true,512,JSON_THROW_ON_ERROR),'version'=>(int)$r['version']]:null;
}
function pb_save_rows(array &$d,array $post):void {if(!$d['people'])throw new DomainException('Belum ada pegawai.');pf_save_components($d,$post);$shares=$post['shares']??[];if(array_diff_key($shares,$d['people'])||array_diff_key($d['people'],$shares))throw new DomainException('Pembagian tidak lengkap.');$d['shares']=array_map('pf_rate',$shares);if(abs(array_sum($d['shares'])-100)>.00001)throw new DomainException('Total pembagian harus 100%.');$d['admin_shares']=array_fill_keys(array_keys(array_intersect_key($post['recipient']??[],$d['people'])),1);}
function pb_apply(string $month,array $s,array $post):void {
 if(($post['rule_month']??null)!==$month||($post['unit_key']??null)!=='bangka')throw new DomainException('Periode atau cabang berbeda.');
 $db=bo_db();$db->beginTransaction();try{$r=pb_read($month,true);$action=$post['pf_action']??'';if((int)($post['version']??-2)!==($r['version']??-1))throw new DomainException('Draft berubah.');
 if(pf_table_exists('bo_pay_unit_state')&&bo_exec("SELECT 1 FROM bo_pay_unit_state WHERE payroll_month=? AND unit_key='bangka' AND (locked=1 OR paid=1)",[$month])->fetchColumn())throw new DomainException('Arsip lama terkunci.');
 if(!$r){if($action!=='init')throw new DomainException('Buat draft dahulu.');$d=['month'=>$month,'people'=>[],'excluded'=>[],'catalog'=>[],'rules'=>[],'budget_rate'=>8,'admin_rate'=>0,'admin_shares'=>[],'shares'=>[],'status'=>'draft'];}else{$d=$r['data'];if($d['status']==='locked'&&$action!=='unlock')throw new DomainException('Periode terkunci.');}
 switch($action){
 case 'init':case 'sync':$old=array_keys($d['people']);pf_sync_people($d,$s);pf_fill_salary($d,$s);foreach($s['catalog']??[] as $p)$d['catalog'][(string)$p['external_id']]=trim($p['category']);if($old!==array_keys($d['people'])){$d['shares']=BangkaPayrollEngine::shares($d['people']);foreach(array_diff(array_keys($d['people']),$old) as $id)$d['admin_shares'][$id]=1;}break;
 case 'budget':$d['budget_rate']=pf_rate($post['budget_rate']??null);$d['admin_rate']=pf_rate($post['admin_rate']??null);break;
 case 'save_components':
 case 'calculate':
  if($action==='save_components'||isset($post['base_salary']))pb_save_rows($d,$post);
  $d['calculation']=(new BangkaPayrollEngine())->calculate(['draft'=>$d,'sources'=>$s]);
  $d['calculated_sales_version']=$s['sales_version']??null;
  $d['status']='calculated';
  break;
 case 'rule':$key=pf_key($post['category']??'');if(!$key||!in_array($key,array_map('pf_key',$d['catalog']),true))throw new DomainException('Kategori tidak valid.');$d['rules'][$key]=pf_rate($post['rate']??null);break;
 case 'unrule':unset($d['rules'][pf_key($post['category']??'')]);break;
 case 'remove':$id=$post['employee']??'';if(!isset($d['people'][$id]))throw new DomainException('Pegawai tidak valid.');$d['excluded'][$id]=$d['people'][$id];unset($d['people'][$id],$d['admin_shares'][$id]);$d['shares']=BangkaPayrollEngine::shares($d['people']);break;
 case 'restore':$id=$post['employee']??'';if(!isset($d['excluded'][$id]))throw new DomainException('Pegawai tidak valid.');$d['people'][$id]=$d['excluded'][$id];unset($d['excluded'][$id]);$d['shares']=BangkaPayrollEngine::shares($d['people']);break;

 case 'unlock':pf_unlock($d,$post);break;
 case 'validate':
 case 'lock':
  if (!isset($s['omset'], $s['finance'], $s['daily'])
      || isset($s['errors']['reconciliation']) || isset($s['errors']['daily_reconciliation'])) {
   throw new DomainException('Rekonsiliasi sumber omset belum lengkap.');
  }
  $allowed = $action === 'validate' ? ['calculated'] : ['calculated','validated'];
  if (!in_array($d['status'], $allowed, true)) throw new DomainException('Simpan Semua dahulu.');
  if (($d['calculated_sales_version'] ?? null) !== ($s['sales_version'] ?? null)) {
   throw new DomainException('Versi sumber berubah. Simpan Semua dahulu.');
  }
  $fresh = (new BangkaPayrollEngine())->calculate(['draft'=>$d, 'sources'=>$s]);
  if (json_encode($d['calculation']) !== json_encode($fresh)) throw new DomainException('Sumber berubah. Simpan Semua dahulu.');
  if ($action === 'validate') {
   $d['status'] = 'validated';
  } else {
   $d['status'] = 'locked';
   $d['finalized_at'] = date('Y-m-d H:i:s');
  }
  break;
 default:throw new DomainException('Aksi tidak valid.');}
 if(!in_array($action,['save_components','calculate','validate','lock','unlock'],true)){$d['status']='draft';unset($d['calculation'],$d['calculated_sales_version']);}
 $payload=json_encode($d,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$uid=(int)(bo_user()['id']??0);$v=$r?$r['version']+1:0;
 if($r)bo_exec("UPDATE bo_pf_monthly_draft SET payload=?,version=?,updated_by=?,updated_at=NOW() WHERE payroll_month=? AND unit_key='bangka'",[$payload,$v,$uid,$month]);else bo_exec('INSERT INTO bo_pf_monthly_draft VALUES(?,?,?,?,?,NOW())',[$month,'bangka',$payload,$v,$uid]);
 bo_exec('INSERT INTO bo_pf_monthly_revision(payroll_month,unit_key,version,action_key,payload,changed_by,changed_at) VALUES(?,?,?,?,?,?,NOW())',[$month,'bangka',$v,$action,$payload,$uid]);$db->commit();
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
