<?php
declare(strict_types=1);

const PU_UNITS = ['belitung'=>'Adena Belitung','bangka'=>'Adena Bangka','dapur'=>'Dapur','bo'=>'Back Office'];
const PU_FIELDS = ['base'=>'Gaji pokok','overtime'=>'Lembur','bonus'=>'Bonus / tambahan','health'=>'BPJS kesehatan','labor'=>'BPJS ketenagakerjaan','tax'=>'PPh21','penalty'=>'Punishment','loan'=>'Kasbon','late'=>'Terlambat / pulang cepat','other'=>'Potongan lain'];

function pu_integer($value): int {
    if (!is_numeric($value) || !is_finite((float)$value) || (float)$value < 0 || floor((float)$value)!=(float)$value || (float)$value>1000000000000) {
        throw new DomainException('Nominal harus berupa rupiah bulat non-negatif dalam rentang yang didukung.');
    }
    return (int)$value;
}
function pu_rate($value): float {
    if (!is_numeric($value) || $value<0 || $value>100 || round((float)$value,2)!=(float)$value) {
        throw new DomainException('Persentase harus 0–100 dengan maksimal dua desimal.');
    }
    return (float)$value;
}
function pu_percent(int $amount,$rate): int {
    return intdiv($amount*(int)round(pu_rate($rate)*100)+5000,10000);
}
/** Largest remainder with stable key ties. A zero denominator leaves the pool unallocated. */
function pu_split(int $pool,array $weights): array {
    ksort($weights,SORT_STRING);
    foreach($weights as $weight) if(!is_numeric($weight) || !is_finite((float)$weight) || $weight<0) throw new DomainException('Bobot negatif atau tidak valid.');
    $total=array_sum($weights);
    $out=array_fill_keys(array_keys($weights),0);
    if (!$pool || !$total) return $out;
    $fractions=[];
    foreach ($weights as $key=>$weight) {
        $share=$pool*($weight/$total);
        $out[$key]=(int)floor($share);
        $fractions[$key]=$share-$out[$key];
    }
    arsort($fractions,SORT_NUMERIC);
    $n=$pool-array_sum($out);
    foreach(array_keys($fractions) as $key) {
        if ($n--<=0) break;
        $out[$key]++;
    }
    return $out;
}
/** Keep actual daily gross intact; distribute all monthly manual amounts
 * using actual product-day weights first, then remaining daily capacity. */
function pu_manual_sales_days(array $days,array $rules,array $manual): array {
    $capacity=$weights=[];
    foreach($days as $date=>&$day) {
        $capacity[$date]=$day['regular'];
        foreach($day['products'] as $key=>$amount) {
            $capacity[$date]+=$amount; $weights[$key][$date]=$amount;
            unset($day['products'][$key]);
        }
    } unset($day);
    $amounts=[];
    foreach($rules as $key=>$rule) $amounts[$key]=pu_integer($manual[$key]??0);
    if(array_sum($amounts)>array_sum($capacity)) throw new DomainException('Omset khusus manual melebihi omset total.');
    ksort($amounts,SORT_STRING);
    foreach($amounts as $key=>$amount) {
        $shares=pu_split($amount,$weights[$key]??[]); $used=0;
        foreach($capacity as $date=>&$cap) {
            $n=min($cap,$shares[$date]??0); $cap-=$n; $used+=$n; $days[$date]['products'][$key]=$n;
        } unset($cap);
        $extra=pu_split($amount-$used,$capacity);
        foreach($extra as $date=>$n) { $capacity[$date]-=$n; $days[$date]['products'][$key]+=$n; }
    }
    foreach($capacity as $date=>$n) $days[$date]['regular']=$n;
    return $days;
}
function pu_alloc(int $pool,array $people,?array $setting,bool $defaultAll,array &$errors): array {
    if ($setting===null) return pu_split($pool,array_fill_keys(array_keys($people),$defaultAll?1:0));
    $weights=array_fill_keys(array_keys($people),0);
    foreach($setting['rows'] as $key=>$amount) {
        if (!isset($people[$key])) { $errors[]='Pembagian tersimpan memuat penerima yang tidak lagi berhak.'; continue; }
        $weights[$key]=$setting['mode']==='equal'?1:pu_integer($amount);
    }
    if ($setting['mode']==='equal') return pu_split($pool,$weights);
    if (array_sum($weights)>$pool) $errors[]='Alokasi manual melebihi anggaran terbaru. Sesuaikan pembagian.';
    return $weights;
}
function pu_distribute_day(array $normal,array $weights,array $statuses): array {
    $lost=$present=[];
    foreach($weights as $id=>$weight) {
        $lost[$id]=in_array($statuses[$id],['cuti','absen'],true)?$normal[$id]:0;
        if ($statuses[$id]==='hadir') $present[$id]=$weight;
    }
    $extra=pu_split(array_sum($lost),$present);
    $audit=[];
    foreach ($normal as $id=>$value) {
        $plus=$extra[$id]??0;
        $audit[$id]=['awal'=>$value,'potongan'=>$lost[$id],'redistribusi'=>$plus,'akhir'=>$value-$lost[$id]+$plus];
    }
    return $audit;
}
function pu_belitung(array $input,int $pool,array $weights,array &$rows,array &$errors): array {
    $days=$input['days']; $sales=array_column($days,'regular','date');
    $daily=pu_split($pool,$sales);
    $equal=array_fill_keys(array_keys($rows),1);
    $special=array_fill_keys(array_keys($sales),0);
    $products=[]; $dayLedger=[];
    foreach ($input['rules'] as $key=>$rule) {
        $weightsByDay=[];
        foreach($days as $day) $weightsByDay[$day['date']]=$day['products'][$key]??0;
        $revenue=array_sum($weightsByDay);
        $amount=pu_percent($revenue,$rule['rate']);
        $products[$key]=$rule+['sales'=>$revenue,'incentive'=>$amount];
        foreach(pu_split($amount,$weightsByDay) as $date=>$value) $special[$date]+=$value;
    }
    // Spend the remaining monthly entitlements in date order. This prevents the
    // same employee receiving a rounding rupiah on every small trading day.
    $remainingRegular=pu_split($pool,$weights);
    $remainingSpecial=pu_split(array_sum($special),$equal);
    foreach($days as $day) {
        $date=$day['date']; $statuses=[];
        foreach($rows as $id=>$row) {
            $statuses[$id]=$input['status'][$id][$date]??'belum';
            if ($statuses[$id]==='belum') $errors[]=$row['name'].' · konfirmasi jadwal/kehadiran '.$date;
        }
        $initialRegular=pu_split($daily[$date],$remainingRegular);
        $initialSpecial=pu_split($special[$date],$remainingSpecial);
        foreach($weights as $id=>$weight) {
            $remainingRegular[$id]-=$initialRegular[$id];
            $remainingSpecial[$id]-=$initialSpecial[$id];
        }
        $reg=pu_distribute_day($initialRegular,$weights,$statuses);
        $sp=pu_distribute_day($initialSpecial,$equal,$statuses);
        $dayLedger[$date]=['regular_pool'=>$daily[$date],'special_pool'=>$special[$date],
            'regular_left'=>$daily[$date]-array_sum(array_column($reg,'akhir')),
            'special_left'=>$special[$date]-array_sum(array_column($sp,'akhir'))];
        foreach($rows as $id=>&$row) {
            $lost=in_array($statuses[$id],['absen','cuti'],true)?$day['regular']:0;
            $row['lost_sales']+=$lost;
            $row['regular']+=$reg[$id]['akhir'];
            $row['special']+=$sp[$id]['akhir'];
            $row['daily'][$date]=['status'=>$statuses[$id],'schedule'=>$input['schedule'][$id][$date]??null,'regular_sales'=>$day['regular'],'special_sales'=>array_sum($day['products']),'lost_sales'=>$lost,'regular'=>$reg[$id],'special'=>$sp[$id]];
        }
        unset($row);
    }
    return [$products,$dayLedger];
}
function pu_calculate(array $input,array $cfg): array {
    $unit=$input['unit']; $rows=$input['people']; $errors=$input['issues']??[];
    $weights=[]; $base=$overtime=0;
    foreach($rows as $id=>&$row) {
        foreach(PU_FIELDS as $field=>$label) $row[$field]=pu_integer($row[$field]??0);
        $row['regular']=$row['special']=$row['lost_sales']=0; $row['daily']=[];
        $base+=$row['base']; $overtime+=$row['overtime'];
        $points=$row['points']??null;
        if ($points!==null && (!is_numeric($points) || $points<0)) throw new DomainException('Nilai KPI tidak valid.');
        $weights[$id]=(float)($points??0);
    }
    unset($row);
    if (!$rows) $errors[]='Belum ada pegawai payroll yang berhak.';
    $gross=$input['gross']; $basis=$gross;
    if($unit==='belitung') $basis=array_sum(array_column($input['days'],'regular'));
    if($unit==='dapur') $basis=$gross-$cfg['deduction'];
    if($basis<0) throw new DomainException('Pengurangan omset melebihi omset bruto.');
    if($unit==='bo') {
        $budget=0;
        foreach(['belitung','bangka'] as $region) {
            $rate=$cfg[$region]??null;
            if($rate===null) $errors[]='Lengkapi persentase BO '.$region.'.';
            $net=$input['branches'][$region]-$cfg['ded_'.$region];
            if($net<0) throw new DomainException('Pengurangan omset cabang melebihi basis.');
            $budget+=pu_percent($net,$rate??0);
        }
        $admin=0;
    } else {
        $budget=pu_percent($basis,$cfg['rate']);
        $admin=pu_percent($basis,$cfg['admin']);
    }
    $casual=$unit==='dapur'?$cfg['casual']:0;
    $balance=$budget-$base-$overtime-$casual; $pool=max(0,$balance);
    if(in_array($unit,['belitung','dapur'],true)) {
        foreach($rows as $row) if(!isset($row['points'])) $errors[]='KPI belum tersedia untuk '.$row['name'].'.';
        if($pool && !array_sum($weights)) $errors[]='Pool positif dengan total KPI nol.';
    }
    $products=$dayLedger=[];
    if($unit==='belitung') [$products,$dayLedger]=pu_belitung($input,$pool,$weights,$rows,$errors);
    elseif($unit==='dapur') $incentives=pu_split($pool,$weights);
    else $incentives=pu_alloc($pool,$rows,$cfg['incentive_split']??null,true,$errors);
    $adminParts=$unit==='belitung' ? pu_split($admin,array_fill_keys(array_keys($rows),1))
        : pu_alloc($admin,$rows,$cfg['admin_split']??null,false,$errors);
    foreach($rows as $id=>&$row) {
        if($unit!=='belitung') $row['regular']=$incentives[$id];
        $row['effective_sales']=$basis-$row['lost_sales'];
        $row['admin']=$adminParts[$id];
        $row['incentive']=$row['regular']+$row['special'];
        $row['thp']=$row['base']+$row['overtime']+$row['bonus']+$row['incentive']+$row['admin']
            -$row['health']-$row['labor']-$row['tax']-$row['penalty']-$row['loan']-$row['late']-$row['other'];
    }
    unset($row);
    $special=array_sum(array_column($products,'incentive'));
    $totals=compact('gross','basis','budget','admin','base','overtime','casual','pool','special');
    $totals['deficit']=max(0,-$balance);
    foreach(['pool'=>'regular','special'=>'special','admin'=>'admin'] as $key=>$field) {
        $totals['left_'.$key]=$totals[$key]-array_sum(array_column($rows,$field));
    }
    $totals['thp']=array_sum(array_column($rows,'thp'));
    return ['input'=>$input,'config'=>$cfg,'rows'=>$rows,'totals'=>$totals,'daily_pools'=>$dayLedger,'products'=>$products,'errors'=>array_values(array_unique($errors))];
}


/** Defaults for old Belitung configs. Only absent keys are backfilled; monthly
 * manual sales are never inherited or fabricated. Historical snapshots stay immutable. */
function pu_rules(): array {
    $out=[];
    foreach(['Sepiak'=>5,'Jajanan'=>1,'Kemasan'=>0] as $label=>$rate) {
        $out['c:'.strtolower($label)]=['kind'=>'category','value'=>$label,'name'=>$label==='Kemasan'?'Kemasan / Plastik':$label,'rate'=>$rate];
    }
    return $out;
}
function pu_normalize_belitung_config(array $cfg): array {
    $defaults=['rate'=>5,'admin'=>.5,'rules'=>pu_rules(),'special_sales'=>[],
        'components'=>[],'presence'=>[],'edited'=>[],'admin_split'=>null,'incentive_split'=>null];
    $cfg += $defaults;
    foreach(['rules','special_sales','components','presence','edited'] as $key) {
        if($cfg[$key]===null) $cfg[$key]=$defaults[$key];
        if(!is_array($cfg[$key])) throw new DomainException('Format pengaturan payroll Belitung tidak valid: '.$key.'.');
    }
    // Packaging is excluded from regular turnover and never earns incentive.
    if(!isset($cfg['rules']['c:kemasan'])) $cfg['rules']['c:kemasan']=pu_rules()['c:kemasan'];
    $cfg['rules']['c:kemasan']['rate']=0;
    return $cfg;
}
function pu_missing_manual_sales(array $cfg): array {
    $missing=[];
    foreach($cfg['rules'] as $key=>$rule) if(!isset($cfg['special_sales'][$key]) || $cfg['special_sales'][$key]==='') $missing[]=$rule['name']??$key;
    return $missing;
}
/** Browser sends independent month/year fields; old canonical month links remain valid. */
function pu_selected_period(array $query,string $fallback): string {
    if(!array_key_exists('payroll_year',$query) && !array_key_exists('payroll_month_part',$query)) return $fallback;
    $y=$query['payroll_year']??null; $m=$query['payroll_month_part']??null;
    if(!is_string($y) || !is_string($m) || !preg_match('/^[0-9]{4}$/D',$y) || !preg_match('/^(0[1-9]|1[0-2])$/D',$m)) return $fallback;
    return $y.'-'.$m;
}
function pu_actual_period_end(string $month,?string $today=null): string {
    return min(date('Y-m-t',strtotime($month.'-01')),$today??date('Y-m-d'));
}

/** Independent budget preview; missing inputs remain null, never silently zero. */
function pu_live_budget(string $unit, array $cfg, ?int $gross, array $branches, array $people): array {
    $basis=$gross; $special=$unit==='belitung'?0:null; $budget=$admin=null;
    if($unit==='belitung') {
        $cfg=pu_normalize_belitung_config($cfg);
        $sum=0; $complete=true;
        foreach($cfg['rules'] as $key=>$rule) {
            if(!isset($cfg['special_sales'][$key]) || $cfg['special_sales'][$key]==='') { $complete=false; continue; }
            $n=pu_integer($cfg['special_sales'][$key]); $sum+=$n; $special+=pu_percent($n,$rule['rate']);
        }
        $basis=$complete && $gross!==null && $sum<=$gross?$gross-$sum:null;
        if(!$complete || ($gross!==null && $sum>$gross)) $special=null;
    } elseif($unit==='dapur') $basis=$gross!==null && $gross>=$cfg['deduction']?$gross-$cfg['deduction']:null;
    if($unit==='bo') {
        $budget=0; $admin=0;
        foreach(['belitung','bangka'] as $region) {
            if(!isset($branches[$region],$cfg[$region]) || $branches[$region]<$cfg['ded_'.$region]) { $budget=null; break; }
            $budget+=pu_percent($branches[$region]-$cfg['ded_'.$region],$cfg[$region]);
        }
    } elseif($basis!==null) { $budget=pu_percent($basis,$cfg['rate']); $admin=pu_percent($basis,$cfg['admin']); }
    $base=$overtime=$people?0:null;
    foreach($people as $row) {
        foreach(['base','overtime'] as $field) {
            if(!isset($row[$field])) $$field=null;
            elseif($$field!==null) $$field+=pu_integer($row[$field]);
        }
    }
    $casual=$unit==='dapur'?$cfg['casual']:0;
    $balance=isset($budget,$base,$overtime)?$budget-$base-$overtime-$casual:null;
    $pool=$balance===null?null:max(0,$balance); $deficit=$balance===null?null:max(0,-$balance);
    return compact('gross','basis','budget','admin','base','overtime','casual','pool','special','deficit');
}

function pu_normalize_catalog(array $payload): array {
    $outer=$payload;
    for($depth=0;$depth<4;$depth++) {
        if(array_is_list($payload) || isset($payload['rows']) || isset($payload['products']) || isset($payload['items'])) break;
        $next=$payload['data']??$payload['payload']??$payload['result']??null;
        if(!is_array($next)) break;
        foreach(['total_rows','total_count','pagination','has_more'] as $field) if(isset($payload[$field]) && !isset($outer[$field])) $outer[$field]=$payload[$field];
        $payload=$next;
    }
    $list=$payload['rows']??$payload['products']??$payload['items']??$payload;
    if(!is_array($list) || !$list || !array_is_list($list)) throw new DomainException('Master produk: format respons atau daftar produk tidak valid.');
    $reported=max((int)($payload['total_rows']??$payload['total_count']??$payload['pagination']['total']??0),(int)($outer['total_rows']??$outer['total_count']??$outer['pagination']['total']??0));
    if(($reported>count($list)) || (!$reported && count($list)>=1000) || !empty($payload['pagination']['has_more']) || !empty($payload['has_more']) || !empty($outer['pagination']['has_more']) || !empty($outer['has_more'])) throw new DomainException('Master produk terpotong; endpoint products perlu menyediakan katalog lengkap atau pagination yang terverifikasi.');
    $out=[];
    foreach($list as $r) {
        if(!is_array($r)) throw new DomainException('Baris master produk tidak valid.');
        $id=(int)($r['id']??$r['product_id']??0);
        $name=$r['name']??$r['product_name']??null;
        $category=$r['category_name']??$r['category']??null;
        if(is_array($category)) $category=$category['name']??null;
        if($id<=0 || isset($out[$id]) || !is_string($name) || trim($name)==='' || !is_string($category) || trim($category)==='') throw new DomainException('Master produk/kategori tidak lengkap: ID '.$id.'.');
        $out[$id]=['id'=>$id,'name'=>trim($name),'category'=>trim($category)];
    }
    ksort($out,SORT_NUMERIC);
    return $out;
}
