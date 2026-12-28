<?php
declare(strict_types=1);
require_once __DIR__.'/../MonthlyDraft.php';
final class BelitungPayrollEngine {
 public function categorySummary(array $draft,array $sources): array {if(in_array('kemasan',array_map('pf_key',$draft['catalog']),true))$draft['rules']['kemasan']=0;return pf_category_totals($draft,$sources);}
 public function kpiScore(array $draft,string $employeeId): ?float {return pf_score($draft,$employeeId);}
 public static function allocate(int $total,array $weights):array {
  $out=array_fill_keys(array_keys($weights),0);$sum=array_sum($weights);if($sum<=0||$total<=0)return $out;
  $frac=[];foreach($weights as $id=>$w){if($w<=0)continue;$x=$total*$w/$sum;$out[$id]=(int)floor($x);$frac[$id]=$x-$out[$id];}arsort($frac,SORT_NUMERIC);foreach(array_keys($frac) as $id){if(array_sum($out)>=$total)break;$out[$id]++;}return $out;
 }
 public function calculate(array $input,bool $preview=false):array {
  $d=$input['draft'];$s=$input['sources'];$t=$this->categorySummary($d,$s);$o=$t['regular'];if($o<0||$t['special']<0)throw new DomainException('Omset atau insentif negatif.');
  if(!isset($d['budget_rate'],$d['admin_rate']))throw new DomainException('Terapkan persentase anggaran gaji dan admin dahulu (0 diperbolehkan).');
  if(!isset($s['leave'],$s['attendance']))throw new DomainException('Sumber absensi/cuti belum tersedia.');
  $daily=[];foreach($s['daily'] as $r){$date=$r['date']??'';if(!preg_match('/^'.preg_quote($d['month'],'/').'-\d{2}$/D',$date)||isset($daily[$date])||!is_numeric($r['net_sales']??null))throw new DomainException('Tanggal omzet harian tidak valid.');$daily[$date]=(float)$r['net_sales'];}
  $total=array_sum($daily);if(isset($s['omset'])&&abs($total-(float)$s['omset'])>.05)throw new DomainException('Total omzet harian tidak cocok.');
  $incomplete=false;$kpiIncomplete=false;
  $base=0.0;$overtime=0.0;foreach($d['people'] as $p){$base+=(float)($p['base_salary']??0);$overtime+=(float)($p['components']['overtime']??0);}
  $budget=(int)round($o*$d['budget_rate']/100);$remaining=(int)round($budget-$base-$overtime);$pool=max(0,$remaining);$deficit=max(0,-$remaining);
  $through = $s['daily_through'] ?? null;
  $lastDay = $through === null ? null : date('Y-m-t', strtotime($d['month'].'-01'));
  $weights=[];$rows=[];$admin=[];foreach($d['people'] as $id=>$p){$a=$p['assignment_id']??0;$key='assignment:'.$a;$k=pf_score($d,$id);if(!$a||!isset($p['base_salary'])){if(!$preview)throw new DomainException('Lengkapi gaji pokok, penempatan dan KPI: '.$p['name']);$incomplete=true;}if($pool>0&&$k===null){if(!$preview)throw new DomainException('Lengkapi KPI: '.$p['name']);$kpiIncomplete=true;}
   $dates=array_keys($s['leave']['effective_dates'][$key]??[]);
   $dates=array_values(array_unique(array_merge($dates,$p['absence_dates']??[])));
   $ded=0;
   foreach($dates as $index=>$date){
    if($through!==null && is_string($date) && $date>$through && $date<=$lastDay
       && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)){
     unset($dates[$index]);
     continue;
    }
    if(!isset($daily[$date]))throw new DomainException('Tanggal absen di luar periode.');
    if(($s['leave']['schedule'][$key][$date]??'')==='off')continue;
    $ded+=$daily[$date];
   }
   $dates=array_values($dates);
   $c=$total>0?max(0,min(1,($total-$ded)/$total)):(!$dates?1:null);if($c===null&&$pool>0){if(!$preview)throw new DomainException('Omzet nol: koefisien absen tidak dapat dihitung.');$kpiIncomplete=true;}$weights[$id]=$k!==null&&$c!==null?$k*$c:0;$rows[$id]=['kpi'=>$k,'deduction'=>$ded,'effective'=>max(0,$total-$ded),'coefficient'=>$c,'weight'=>$k!==null&&$c!==null?$k*$c:null,'dates'=>$dates];if(isset($d['admin_shares'][$id]))$admin[$id]=1;
  }
  $incomplete=$incomplete||$kpiIncomplete;$ab=(int)round($o*$d['admin_rate']/100);$special=(int)round($t['special']);
  $kpi=self::allocate($pool,$incomplete?[]:$weights);$sp=self::allocate($special,array_fill_keys(array_keys($rows),1));$ad=self::allocate($ab,$admin);
  foreach($rows as $id=>&$r){$p=$d['people'][$id];$v=$p['components']??[];$r['incentive']=$pool===0?0:($incomplete?null:($kpi[$id]??0));$r['special']=$sp[$id];$r['admin']=$ad[$id]??0;$r['thp']=$incomplete?null:(float)$p['base_salary']+$r['incentive']+$r['special']+$r['admin']+($v['overtime']??0)-array_sum(array_intersect_key($v,array_flip(['penalty','loan','bpjs','bpjs_tk','tax'])));}unset($r);
  return ['complete'=>!$incomplete,'rows'=>$rows,'budget'=>$budget,'base'=>$base,'overtime'=>$overtime,'remaining'=>$remaining,'deficit'=>$deficit,'pool'=>$pool,'gross_cost'=>$base+$overtime+array_sum($kpi)+array_sum($sp)+array_sum($ad),'admin_budget'=>$ab,'special'=>$special,'unallocated_kpi'=>$pool-array_sum($kpi),'unallocated_admin'=>$ab-array_sum($ad),'unallocated_special'=>$special-array_sum($sp)];
 }
}
