<?php
declare(strict_types=1);
require_once __DIR__.'/../MonthlyDraft.php';
final class BelitungPayrollEngine {
 public function categorySummary(array $draft,array $sources): array {return pf_category_totals($draft,$sources);}
 public function kpiScore(array $draft,string $employeeId): ?float {return pf_score($draft,$employeeId);}
 public static function allocate(int $total,array $weights):array {
  $out=array_fill_keys(array_keys($weights),0);$sum=array_sum($weights);if($sum<=0||$total<=0)return $out;
  $frac=[];foreach($weights as $id=>$w){if($w<=0)continue;$x=$total*$w/$sum;$out[$id]=(int)floor($x);$frac[$id]=$x-$out[$id];}arsort($frac,SORT_NUMERIC);foreach(array_keys($frac) as $id){if(array_sum($out)>=$total)break;$out[$id]++;}return $out;
 }
 public function calculate(array $input):array {
  $d=$input['draft'];$s=$input['sources'];$t=$this->categorySummary($d,$s);$o=$t['regular'];if($o<0||$t['special']<0)throw new DomainException('Omset atau insentif negatif.');
  if(!isset($d['budget_rate'],$d['admin_rate']))throw new DomainException('Terapkan persentase anggaran gaji dan admin dahulu (0 diperbolehkan).');
  if(!isset($s['leave'],$s['attendance']))throw new DomainException('Sumber absensi/cuti belum tersedia.');
  $daily=[];foreach($s['daily'] as $r){$date=$r['date']??'';if(!preg_match('/^'.preg_quote($d['month'],'/').'-\d{2}$/D',$date)||isset($daily[$date])||!is_numeric($r['net_sales']??null))throw new DomainException('Tanggal omzet harian tidak valid.');$daily[$date]=(float)$r['net_sales'];}
  // No assumption that monthly special sales are spread evenly across days.
  $regular=$daily;if($d['rules']){$regular=$d['regular_daily']??[];if(!$regular){$dated=[];foreach($s['product_sales'] as $r){if(!isset($r['date'])){$dated=[];break;}$date=$r['date'];if(!isset($daily[$date]))throw new DomainException('Tanggal produk tidak cocok.');$dated[$date]=($dated[$date]??0)+(float)$r['omzet'];}if($dated){$regular=array_fill_keys(array_keys($daily),0);foreach($daily as $date=>$v)if(abs(($dated[$date]??0)-$v)>.05)throw new DomainException('Rekap produk harian tidak cocok.');foreach($s['product_sales'] as $r)if(!isset($d['rules'][pf_key($d['catalog'][(string)$r['product_id']])]))$regular[$r['date']]+=(float)$r['omzet'];}}}
  $base=0;$weights=[];$rows=[];$admin=[];foreach($d['people'] as $id=>$p){$a=$p['assignment_id']??0;$key='assignment:'.$a;$k=pf_score($d,$id);if(!$a||$k===null||!isset($p['base_salary']))throw new DomainException('Lengkapi gaji pokok, penempatan dan KPI: '.$p['name']);if(!empty($s['leave']['missing_schedule_dates'][$key]))throw new DomainException('Lengkapi jadwal cuti: '.$p['name']);
   $dates=array_keys($s['leave']['effective_dates'][$key]??[]);$dates=array_values(array_unique(array_merge($dates,$p['absence_dates']??[])));$ded=0;foreach($dates as $date){if(!isset($daily[$date]))throw new DomainException('Tanggal absen di luar periode.');if(($s['leave']['schedule'][$key][$date]??'')==='off')continue;if(!array_key_exists($date,$regular))throw new DomainException('Isi omzet reguler harian terverifikasi untuk tanggal absen.');$ded+=(float)$regular[$date];}
   if($regular){if(count($regular)!==count($daily)||array_diff_key($daily,$regular)||abs(array_sum($regular)-$o)>.05)throw new DomainException('Total omzet reguler harian tidak cocok dengan bulanan.');foreach($regular as $v)if(!is_numeric($v)||$v<0)throw new DomainException('Omzet reguler harian tidak valid.');}
   $c=$o>0?max(0,min(1,($o-$ded)/$o)):0;$weights[$id]=$k*$c;$base+=(float)$p['base_salary'];$rows[$id]=['kpi'=>$k,'deduction'=>$ded,'effective'=>max(0,$o-$ded),'coefficient'=>$c,'weight'=>$weights[$id],'dates'=>$dates];if(isset($d['admin_shares'][$id]))$admin[$id]=$d['admin_shares'][$id];
  }
  $budget=(int)round($o*$d['budget_rate']/100);$pool=max(0,(int)round($budget-$base));$ab=(int)round($o*$d['admin_rate']/100);$special=(int)round($t['special']);if($admin&&abs(array_sum($admin)-100)>.001)throw new DomainException('Pembagian admin harus 100%.');
  $kpi=self::allocate($pool,$weights);$sp=self::allocate($special,array_fill_keys(array_keys($rows),1));$ad=self::allocate($ab,$admin);
  foreach($rows as $id=>&$r){$p=$d['people'][$id];$v=$p['components']??[];$r['incentive']=$kpi[$id];$r['special']=$sp[$id];$r['admin']=$ad[$id]??0;$r['thp']=(float)$p['base_salary']+$r['incentive']+$r['special']+$r['admin']+($v['overtime']??0)-array_sum(array_intersect_key($v,array_flip(['penalty','loan','bpjs','tax'])));}unset($r);
  return ['rows'=>$rows,'budget'=>$budget,'base'=>$base,'pool'=>$pool,'admin_budget'=>$ab,'special'=>$special,'unallocated_kpi'=>$pool-array_sum($kpi),'unallocated_admin'=>$ab-array_sum($ad),'unallocated_special'=>$special-array_sum($sp)];
 }
}
