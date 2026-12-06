<?php
require_once __DIR__.'/BelitungPayrollEngine.php';
final class BangkaPayrollEngine {
 public function categorySummary(array $d,array $s):array {
  if(($s['month']??null)!==$d['month']||!isset($s['omset'])||!is_numeric($s['omset'])||$s['omset']<0||isset($s['errors']['reconciliation']))throw new DomainException('Omset Pangkal Pinang belum valid.');
  if(empty($d['rules']))return ['regular'=>(float)$s['omset'],'special'=>0,'groups'=>[]];
  $t=pf_category_totals($d,$s);$specialSales=0;
  foreach($t['groups'] as $key=>$g)if(array_key_exists($key,$d['rules']))$specialSales+=(float)$g['omset'];
  if(abs(array_sum(array_column($t['groups'],'omset'))-(float)$s['omset'])>.05)throw new DomainException('Rekap kategori berbeda dari omset total.');
  $t['regular']=round((float)$s['omset']-$specialSales,2);
  if($t['regular']<0||$t['special']<0)throw new DomainException('Omset reguler atau insentif khusus negatif.');
  return $t;
 }
 public static function shares(array $people):array {
  $n=count($people);if(!$n)return []; $out=[];$left=10000;foreach($people as $id=>$p){$v=count($out)===$n-1?$left:intdiv(10000,$n);$out[$id]=$v/100;$left-=$v;}return $out;
 }
 public function calculate(array $input):array {
  $d=$input['draft'];$s=$input['sources'];
  if(($s['month']??null)!==$d['month']||!isset($s['omset'])||!is_numeric($s['omset'])||$s['omset']<0||isset($s['errors']['reconciliation']))throw new DomainException('Omset Pangkal Pinang belum valid.');
  $t=$this->categorySummary($d,$s);$budget=(int)round($t['regular']*pf_rate($d['budget_rate'])/100);$admin=(int)round($t['regular']*pf_rate($d['admin_rate'])/100);
  if(!$d['people'])throw new DomainException('Belum ada pegawai.');$base=0;$overtime=0;
  foreach($d['people'] as $id=>$p){if(!isset($p['base_salary'])||!isset($s['assignments'][$id])||$s['assignments'][$id]['assignment_id']!=$p['assignment_id'])throw new DomainException('Lengkapi gaji atau penempatan: '.$p['name']);$base+=(float)$p['base_salary'];$overtime+=(float)($p['components']['overtime']??0);}
  if($base+$overtime>$budget)throw new DomainException('Gaji pokok dan lembur melebihi anggaran gaji.');
  $weights=$d['shares'];if(array_diff_key($weights,$d['people'])||array_diff_key($d['people'],$weights)||abs(array_sum($weights)-100)>.00001)throw new DomainException('Total pembagian harus 100%.');foreach($weights as $w)pf_rate($w);
  $pool=(int)floor($budget-$base-$overtime);$recipients=array_intersect_key($d['admin_shares'],$d['people']);if($admin&&!$recipients)throw new DomainException('Pilih penerima admin.');
  $i=BelitungPayrollEngine::allocate($pool,$weights);$a=BelitungPayrollEngine::allocate($admin,$recipients);$sp=BelitungPayrollEngine::allocate((int)round($t['special']),array_fill_keys(array_keys($weights),1));$rows=[];
  foreach($d['people'] as $id=>$p){$v=$p['components']??[];$rows[$id]=['incentive'=>$i[$id],'admin'=>$a[$id]??0,'special'=>$sp[$id],'thp'=>(float)$p['base_salary']+$i[$id]+($a[$id]??0)+$sp[$id]+($v['overtime']??0)-array_sum(array_intersect_key($v,array_flip(['penalty','loan','bpjs','bpjs_tk','tax'])))];}
  return ['omset'=>$s['omset'],'budget'=>$budget,'base'=>$base,'remaining'=>$budget-$base,'pool'=>$pool,'admin_budget'=>$admin,'special'=>$t['special'],'regular'=>$t['regular'],'groups'=>$t['groups'],'rows'=>$rows];
 }
}
