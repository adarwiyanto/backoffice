<?php
declare(strict_types=1);
require_once __DIR__.'/Payroll.php';
require_once __DIR__.'/OperationalSummary.php';
require_once __DIR__.'/UnitPayrollEngine.php';

function pu_region(string $key,string $name): string {
    if(preg_match('/bangka|pangkal|pgk/i',$key.' '.$name)) return 'bangka';
    if(preg_match('/belitung|tanjung.?pandan|tjq/i',$key.' '.$name) || $key==='adena') return 'belitung';
    return ''; // Bazar dan koneksi selain empat unit payroll.
}
function pu_connections(string $unit): array {
    $rows=bo_connections_by_type($unit==='dapur'?'dapur':'adena');
    $out=[];
    foreach($rows as $r) {
        $region=$unit==='dapur'?'dapur':pu_region($r['system_key'],$r['system_name']);
        if($region==='' || ($unit!=='bo' && $region!==$unit)) continue;
        if(isset($out[$region])) throw new DomainException('Lebih dari satu koneksi aktif untuk '.$region.'.');
        $out[$region]=$r;
    }
    return $out;
}
function pu_api(array $conn,string $endpoint,array $query): array {
    $reply=bo_api_request_connection($conn,'api/backoffice/'.$endpoint.'.php',$query);
    if(empty($reply['ok']) || !is_array(bo_ops_payload($reply))) throw new DomainException('API '.$endpoint.' dari '.$conn['system_name'].' gagal (HTTP '.(int)($reply['status_code']??0).'). Periksa log sinkronisasi dan pairing.');
    // Some POS endpoints return rows alongside summary at the top level.
    return isset($reply['rows']) || isset($reply['products']) ? $reply : bo_ops_payload($reply);
}
function pu_pack(string $label): bool {
    return (bool)preg_match('~^(kemasan|plastik)(\s*(?:[/&-]|\s)\s*(kemasan|plastik))?$~iu',trim($label));
}
function pu_default_config(string $month,string $unit): array {
    $cfg=['rate'=>['belitung'=>5,'bangka'=>8,'dapur'=>7,'bo'=>0][$unit],'admin'=>['belitung'=>.5,'bangka'=>0,'dapur'=>.3,'bo'=>0][$unit],
        'belitung'=>null,'bangka'=>null,'ded_belitung'=>0,'ded_bangka'=>0,'deduction'=>0,'casual'=>0,'components'=>[],'presence'=>[],
        'special_sales'=>[], 'rules'=>$unit==='belitung'?pu_rules():[],'admin_split'=>null,'incentive_split'=>null];
    $prior=bo_exec('SELECT payroll_month,config_json FROM bo_pay_unit_state WHERE unit_key=? AND payroll_month<? ORDER BY payroll_month DESC LIMIT 1',[$unit,$month])->fetch();
    $conns=pu_connections($unit); $key=$unit==='bo'?'backoffice':($conns[$unit]['system_key']??'');
    $type=match($unit){'bo'=>'backoffice','dapur'=>'dapur',default=>'store'};
    $old=bo_exec('SELECT * FROM bo_payroll_unit_period_settings WHERE payroll_month<=? AND unit_type=? AND system_key=? ORDER BY payroll_month DESC LIMIT 1',[$month,$type,$key])->fetch();
    if($old) {
        if($unit==='bo') {
            foreach(['belitung','bangka'] as $region) {
                $cfg[$region]=$old['bo_'.$region.'_percentage']===null?null:(float)$old['bo_'.$region.'_percentage'];
                if($old['payroll_month']===$month) $cfg['ded_'.$region]=pu_integer($old['bo_'.$region.'_non_salary_deduction']);
            }
        } else {
            $cfg['rate']=(float)$old['pool_percentage']; $cfg['admin']=(float)$old['admin_percentage'];
            if($unit==='dapur' && $old['payroll_month']===$month) {
                $cfg['casual']=pu_integer($old['daily_worker_salary']); $cfg['deduction']=pu_integer($old['non_salary_revenue_deduction']);
            }
        }
    }
    if($prior) {
        $p=json_decode($prior['config_json'],true,512,JSON_THROW_ON_ERROR);
        if(!$old || $prior['payroll_month']>=$old['payroll_month']) foreach(['rate','admin','belitung','bangka'] as $f) if(array_key_exists($f,$p)) $cfg[$f]=$p[$f];
        if(is_array($p['rules']??null)) $cfg['rules']=$p['rules']; $cfg['inherited_from']=$prior['payroll_month'];
        foreach(($p['components']??[]) as $id=>$values) if(!empty($p['edited'][$id]) || !empty($p['inherited_from'])) $cfg['components'][$id]=array_intersect_key($values,array_flip(['base','health','labor','eligible']));
    }
    return $unit==='belitung'?pu_normalize_belitung_config($cfg):$cfg;
}
function pu_roster(string $month,string $unit,array $cfg,bool $all=false): array {
    $rows=[]; $seen=[]; $issues=[];
    $master=[];
    if(bo_table_exists('bo_payroll_employee_settings')) {
        foreach(bo_exec('SELECT * FROM bo_payroll_employee_settings WHERE created_at < DATE_ADD(?, INTERVAL 1 MONTH)',[$month.'-01'])->fetchAll() as $r) {
            $master[bo_payroll_employee_key($r['assignment_id'],$r['bo_user_id'])]=$r;
        }
    }
    $settings=bo_exec('SELECT * FROM bo_payroll_employee_period_settings WHERE payroll_month<=? ORDER BY payroll_month',[$month])->fetchAll();
    $legacy=[];
    foreach($settings as $s) $legacy[bo_payroll_employee_key($s['assignment_id'],$s['bo_user_id'])]=$s;
    $people=bo_payroll_assignment_rows($month);
    foreach(bo_payroll_admin_rows($month) as $admin) $people[]=['bo_user_id'=>$admin['id'],'canonical_name'=>$admin['name'],'role_key'=>$admin['role_key'],'email'=>$admin['email'],'system_key'=>'backoffice','source_system'=>'backoffice'];
    $unitChoices=pu_connections($unit);
    foreach($people as $p) {
        $isAdmin=isset($p['bo_user_id']); $id=bo_payroll_employee_key($p['assignment_id']??null,$p['bo_user_id']??null);
        $belongs=$unit==='bo'?$isAdmin:(!$isAdmin && $p['system_key']===($unitChoices[$unit]['system_key']??null));
        $period=$legacy[$id]??[]; $m=$master[$id]??[];
        $fixed=$period?:$m;
        if($m && (!$period || ($m['updated_at']??$m['created_at']??'')>($period['updated_at']??$period['created_at']??''))) $fixed=$m;
        $values=$cfg['components'][$id]??[];
        if(empty($cfg['edited'][$id]) && $fixed) {
            $sourceMonth=substr(($fixed['updated_at']??$fixed['created_at']??''),0,7);
            if(empty($cfg['inherited_from']) || max($sourceMonth,$fixed['payroll_month']??'')>$cfg['inherited_from']) $values=[];
        }
        $eligible=(int)($values['eligible']??$fixed['is_eligible']??1);
        if(!$eligible && !$all) continue;
        $identity=$isAdmin?'user:'.$p['bo_user_id']:'person:'.$p['person_id'];
        $ids=[hash('sha256',$identity)];
        $email=strtolower(trim($p['email']??''));
        if($email!=='') $ids[]=hash('sha256','email:'.$email);
        foreach($ids as $hash) $seen[$hash][]=$id;
        if(!$belongs) continue;
        $row=['name'=>$p['canonical_name'],'role'=>$p['role_label']??$p['role_key'],'identities'=>$ids,'source_key'=>$p['system_key'],'external_id'=>$p['external_employee_id']??null,'eligible'=>$eligible];
        $map=['base'=>'base_salary','overtime'=>'overtime','health'=>'bpjs_kesehatan','labor'=>'bpjs_ketenagakerjaan','tax'=>'pph21','penalty'=>'punishment','loan'=>'kasbon','late'=>'late_early_deduction'];
        foreach(PU_FIELDS as $f=>$label) {
            $carry=in_array($f,['base','health','labor'],true);
            $source=$carry?$fixed:((($period['payroll_month']??null)===$month)?$period:[]);
            $raw=$values[$f]??$source[$map[$f]??'']??($f==='base'?null:0);
            $row[$f]=$raw===null?null:pu_integer($raw);
        }
        if($eligible && $row['base']===null) $issues[]='Gaji pokok belum diatur untuk '.$row['name'].'.';
        $rows[$id]=$row;
    }
    foreach($rows as $id=>$row) foreach($row['identities'] as $hash) if(count($seen[$hash])>1) $issues[]='Penempatan ganda untuk '.$row['name'].'. Periksa SDM.';
    foreach(bo_employee_unresolved_conflicts($month) as $conflict) {
        foreach($conflict['assignments'] as $a) if($unit!=='bo' && ($a['system_key']??'')===($unitChoices[$unit]['system_key']??null)) $issues[]='Pilih penempatan aktif di SDM untuk '.$conflict['canonical_name'].'.';
        foreach($conflict['bo_users'] as $a) if($unit==='bo') $issues[]='Pilih penempatan aktif di SDM untuk '.$conflict['canonical_name'].'.';
    }
    // A legacy primary row may reflect a placement whose first effective date is in the future.
    if(bo_employee_placement_ready()) {
        foreach(bo_exec('SELECT person_id FROM bo_employee_placement_effective GROUP BY person_id HAVING MIN(effective_from_month)>?',[$month])->fetchAll() as $future) {
            $affected=bo_exec('SELECT system_key FROM bo_employee_assignments WHERE person_id=? AND is_active=1',[$future['person_id']])->fetchAll();
            foreach($affected as $a) if(($unitChoices[$unit]['system_key']??null)===$a['system_key']) $issues[]='Penempatan pegawai belum berlaku untuk periode ini.';
            if($unit==='bo' && bo_exec("SELECT COUNT(*) FROM bo_employee_people p JOIN bo_users u ON LOWER(TRIM(u.email))=p.email_norm WHERE p.id=? AND p.email_norm<>'' AND u.is_active=1",[$future['person_id']])->fetchColumn()) $issues[]='Penempatan Back Office belum berlaku untuk periode ini.';
        }
    }
    if(!$rows) $issues[]='Tidak ada pegawai aktif untuk unit ini. Periksa sinkronisasi Pegawai dan penempatan SDM.';
    ksort($rows,SORT_STRING);
    return [$rows,array_values(array_unique($issues))];
}
function pu_catalog(array $conn): array {
    static $requestCache=[];
    $key=hash('sha256',($conn['system_key']??'').'|'.($conn['base_url']??''));
    if(isset($requestCache[$key])) {
        if($requestCache[$key] instanceof DomainException) throw $requestCache[$key];
        return $requestCache[$key];
    }
    $errors=[];
    // Reuse the export endpoint already used by Back Office backup/pairing.
    foreach([[bo_backup_dataset_endpoint('products'),['mode'=>'full']],['api/backoffice/products.php',[]]] as [$endpoint,$query]) {
        try {
            $reply=bo_api_request_connection($conn,$endpoint,$query);
            if(empty($reply['ok'])) throw new DomainException('HTTP '.(int)($reply['status_code']??0).' / API gagal');
            return $requestCache[$key]=pu_normalize_catalog($reply);
        } catch(DomainException $e) { $errors[]=$endpoint.': '.$e->getMessage(); }
        catch(Throwable $e) {
            error_log('Payroll catalogue '.get_class($e).' '.$e->getFile().':'.$e->getLine());
            $errors[]=$endpoint.': gagal memproses respons ('.get_class($e).')';
        }
    }
    $requestCache[$key]=new DomainException('Master produk belum tersedia ('.implode('; ',$errors).'). Aturan tersimpan tetap dapat digunakan.');
    throw $requestCache[$key];
}
function pu_sales_days(array $conn,string $start,string $end,array $catalog,array &$rules,array &$days,array &$seen): void {
    $p=pu_api($conn,'sales_list',['start_date'=>$start,'end_date'=>$end,'limit'=>500]);
    if(($p['start_date']??null)!==$start || ($p['end_date']??null)!==$end || !isset($p['summary']['transactions'],$p['summary']['net_sales']) || !is_array($p['rows']??null)) throw new DomainException('API sales_list: tanggal/ringkasan transaksi tidak lengkap pada '.$start.' s.d. '.$end.'. Endpoint harus menyediakan start_date, end_date, summary.transactions, summary.net_sales dan rows.');
    if(count($p['rows'])<(int)$p['summary']['transactions'] || count($p['rows'])>=500) {
        if($start===$end) throw new DomainException('Transaksi '.$start.' melebihi batas API.');
        $mid=date('Y-m-d',strtotime($start.' +'.intdiv((int)((strtotime($end)-strtotime($start))/86400),2).' days'));
        pu_sales_days($conn,$start,$mid,$catalog,$rules,$days,$seen);
        pu_sales_days($conn,date('Y-m-d',strtotime($mid.' +1 day')),$end,$catalog,$rules,$days,$seen);
        return;
    }
    $sum=0;
    foreach($p['rows'] as $tx) {
        if(!is_array($tx)) throw new DomainException('Baris transaksi sales_list tidak valid.');
        $date=substr((string)($tx['date']??''),0,10); $key=$tx['transaction_no']??'';
        if($key==='' || !isset($tx['status'])) throw new DomainException('API sales_list: metadata rincian transaksi tidak lengkap pada '.$date.'.');
        if($date<$start || $date>$end || !isset($days[$date]) || $key==='' || isset($seen[$key]) || ($tx['status']??'')!=='active') throw new DomainException('API sales_list: tanggal, nomor atau status transaksi tidak valid/ganda pada '.$date.'.');
        if(!is_array($tx['items']??null)) throw new DomainException('API sales_list: rincian item transaksi '.$key.' tanggal '.$date.' tidak tersedia; pembobotan omzet khusus harian tidak dapat diverifikasi.');
        $seen[$key]=true; $total=0;
        foreach($tx['items'] as $line) {
            $pid=(int)($line['product_id']??0); $prod=$catalog[$pid]??null;
            if(!$prod) {
                // Only use explicit historical category, never infer from the product name.
                $historical=$line['category']??$line['category_name']??null;
                if($pid<=0 || !is_string($historical) || trim($historical)==='') throw new DomainException('Produk historis ID '.$pid.' pada '.$date.' tidak memiliki kategori terverifikasi.');
                $prod=['category'=>trim($historical),'name'=>(string)($line['product_name']??$line['name']??('ID '.$pid))];
            }
            if(!isset($line['net'])) throw new DomainException('API sales_list: rincian item transaksi tanpa nominal neto pada '.$date.'.');
            $amount=pu_integer($line['net']); $total+=$amount;
            $cat='c:'.strtolower($prod['category']); $pk='p:'.$pid;
            if(pu_pack($prod['category'])) {
                $matched='c:kemasan';
                $rules[$matched]=['kind'=>'category','value'=>'Kemasan','name'=>'Kemasan / Plastik','rate'=>0];
            } else {
                if(isset($rules[$pk],$rules[$cat])) throw new DomainException('Aturan produk dan kategori bertumpuk untuk '.$prod['name'].'.');
                $matched=isset($rules[$pk])?$pk:(isset($rules[$cat])?$cat:null);
            }
            if($matched===null) $days[$date]['regular']+=$amount;
            else $days[$date]['products'][$matched]=($days[$date]['products'][$matched]??0)+$amount;
        }
        if($total!==pu_integer($tx['total']??null)) throw new DomainException('Subtotal item berbeda dari transaksi '.$date.'.');
        $sum+=$total;
    }
    if($sum!==pu_integer($p['summary']['net_sales'])) throw new DomainException('Omset item dan omset neto POS berbeda. Periksa retur dan rincian item '.$start.' s.d. '.$end.'.');
}
function pu_financial_source(string $month,string $unit): array {
    $conns=pu_connections($unit); $branches=[]; $gross=0; $sources=[];
    foreach($unit==='bo'?['belitung','bangka']:[$unit] as $region) {
        if(!isset($conns[$region])) throw new DomainException('Koneksi aktif belum tersedia untuk '.$region.'.');
        $conn=$conns[$region]; $p=pu_api($conn,'financial_summary',['month'=>$month,'include_rows'=>0]);
        if(isset($p['month']) && $p['month']!==$month) throw new DomainException('Periode omset tidak sesuai.');
        if($unit==='dapur') {
            $sources['distribution']=pu_integer($p['internal_distribution_value']??null);
            $sources['external']=pu_integer($p['sales_revenue']??null);
            $branches[$region]=$sources['distribution']+$sources['external'];
        } else $branches[$region]=pu_integer($p['sales_revenue']??null);
        $gross+=$branches[$region]; $sources[$region]=$conn['system_key'];
    }
    return compact('conns','branches','gross','sources');
}
// Draft scores may be calculated, but payroll cannot be validated until KPI is final.
function pu_belitung_kpi(string $month): array {
    $out=[];
    foreach(bo_exec("SELECT id,assignment_id,final_score,status,total_weight FROM bo_kpi_assessments WHERE assessment_month=? AND scope_key='store' ORDER BY id",[$month])->fetchAll() as $r) {
        if(!is_numeric($r['final_score']) || $r['final_score']<0 || abs((float)$r['total_weight']-100)>.01) continue;
        $id=(int)$r['assignment_id'];
        if(($out[$id]['status']??null)==='final' && $r['status']!=='final') continue;
        $out[$id]=$r;
    }
    return $out;
}
// Infer attendance only when the SDM monthly count exactly reconciles with
// complete schedules, known leave and explicit attendance exceptions.
function pu_belitung_presence(array $days,array $schedule,array $leave,array $actual,?float $attendance): array {
    $status=[]; $known=0; $unknown=[]; $complete=true;
    foreach($days as $date=>$d) {
        $sched=$schedule[$date]??null; $a=$actual[$date]??null;
        if(!in_array($sched,['work','off'],true)) { $status[$date]='belum'; $complete=false; continue; }
        if($sched==='off') $status[$date]=$a==='hadir'?'hadir':'libur';
        elseif(isset($leave[$date])) $status[$date]='cuti';
        elseif(in_array($a,['hadir','absen'],true)) $status[$date]=$a;
        else { $status[$date]='belum'; $unknown[]=$date; }
        if($status[$date]==='hadir') $known++;
    }
    if($complete && $attendance!==null && abs($attendance-$known-count($unknown))<.00001) foreach($unknown as $date) $status[$date]='hadir';
    return $status;
}
/** Independently reconcile the daily source and saved manual amounts.
 * Optional loaders allow a deterministic API-contract regression test. */
function pu_belitung_sales_source(string $month,array $conn,int $gross,array $cfg,?string $today=null,
    ?callable $loadCatalog=null,?callable $loadItems=null,?callable $loadDaily=null): array {
    $cfg=pu_normalize_belitung_config($cfg);
    $rules=$cfg['rules']; $days=$catalog=$sources=[];
    $loadCatalog=$loadCatalog??'pu_catalog';
    $loadItems=$loadItems??'pu_sales_days';
    $loadDaily=$loadDaily??'bo_payroll_fetch_sales_interval';
    $end=pu_actual_period_end($month,$today); $seen=[];
    if($end<$month.'-01') throw new DomainException('Periode Belitung belum dimulai.');
    $missing=pu_missing_manual_sales($cfg);
    if($missing) throw new DomainException('Isi dan simpan omset manual (0 jika tidak ada): '.implode(', ',$missing).'.');
    for($date=$month.'-01';$date<=$end;$date=date('Y-m-d',strtotime($date.' +1 day'))) $days[$date]=['date'=>$date,'regular'=>0,'products'=>[]];
    // Catalogue is optional for calculations using saved manual monthly amounts.
    // It remains mandatory for adding new rules in the product editor.
    try { $catalog=$loadCatalog($conn); } catch(DomainException $e) { $catalog=[]; }
    $useFallback=!$catalog;
    if(!$useFallback) try {
        $loadItems($conn,$month.'-01',$end,$catalog,$rules,$days,$seen);
        $sources['belitung_daily_method']='item';
    } catch(DomainException $e) {
        // Only missing detail/contract triggers fallback; never hide inconsistent totals.
        $message=$e->getMessage();
        if(!str_contains($message,'rincian item transaksi') && !str_contains($message,'tanggal/ringkasan transaksi tidak lengkap') && !str_contains($message,'tidak memiliki kategori terverifikasi') && !str_contains($message,'metadata rincian transaksi tidak lengkap')) throw $e;
        $useFallback=true;
    }
    if($useFallback) {
        $daily=[]; $verified=[]; $errors=[];
        $loadDaily($conn,$month.'-01',$end,$daily,$verified,$errors);
        if($errors) throw new DomainException(implode(' ',$errors));
        $rules=$cfg['rules'];
        foreach($days as $date=>&$d) {
            if(empty($verified[$date])) throw new DomainException('Omset harian belum terverifikasi: '.$date);
            $d=['date'=>$date,'regular'=>pu_integer($daily[$date]??null),'products'=>[]];
        } unset($d);
        $catalog=[]; // unrelated catalogue availability must not alter fallback snapshots
        $sources['belitung_daily_method']='proportional_manual';
    }
    $sum=0; foreach($days as $d) $sum+=$d['regular']+array_sum($d['products']);
    if($sum!==$gross) throw new DomainException('Omset harian Rp '.number_format($sum,0,',','.').' berbeda dengan omset bulanan Rp '.number_format($gross,0,',','.').' (selisih Rp '.number_format($gross-$sum,0,',','.').').');
    $missing=pu_missing_manual_sales(array_replace($cfg,['rules'=>$rules]));
    if($missing) throw new DomainException('Isi dan simpan omset manual (0 jika tidak ada): '.implode(', ',$missing).'.');
    $days=pu_manual_sales_days($days,$rules,$cfg['special_sales']??[]);
    return compact('days','rules','catalog','sources');
}
function pu_collect(string $month,string $unit,array $cfg,?array $financial=null): array {
    if($unit==='belitung') $cfg=pu_normalize_belitung_config($cfg);
    [$people,$issues]=pu_roster($month,$unit,$cfg);
    $financial=$financial??pu_financial_source($month,$unit);
    $conns=$financial['conns']; $branches=$financial['branches']; $gross=$financial['gross']; $sources=$financial['sources'];
    $conn=$conns[$unit]??null;
    $days=$status=$schedule=$catalog=[]; $rules=$cfg['rules'];
    $attendance=$unit==='bo'?[]:bo_payroll_attendance_map($month,$unit==='dapur'?'dapur':'store');
    foreach($people as $id=>&$row) {
        $row['attendance_days']=$attendance['rows'][(int)substr($id,11)]??null;
        $row['attendance_target']=$attendance['target_workdays']??null;
    } unset($row);
    if($unit==='dapur') {
        $k=pu_api($conn,'kpi_dapur',['month'=>$month]);
        if(($k['month']??null)!==$month || !is_array($k['employees']??null)) throw new DomainException('Respons KPI Dapur tidak sesuai periode.');
        $points=[];
        foreach($k['employees'] as $r) {
            $id=$r['employee_id']??'';
            if($id==='' || isset($points[$id]) || !is_numeric($r['total_points']??null) || $r['total_points']<0) throw new DomainException('Data poin Dapur tidak valid.');
            $points[$id]=(float)$r['total_points'];
        }
        foreach($people as &$row) $row['points']=$points[$row['external_id']]??null;
        unset($row);
    }
    if($unit==='belitung') {
        $sales=pu_belitung_sales_source($month,$conn,$gross,$cfg);
        $days=$sales['days']; $rules=$sales['rules']; $catalog=$sales['catalog'];
        $sources=array_merge($sources,$sales['sources']);
        if($month>=date('Y-m')) $issues[]='Periode Belitung belum selesai; hasil hanya draft. Validasi setelah akhir bulan.';
        $kpi=pu_belitung_kpi($month); $leave=bo_payroll_schedule_leave_map($month);
        foreach($people as $id=>&$row) {
            $assessment=$kpi[(int)substr($id,11)]??null;
            $row['points']=$assessment['final_score']??null;
            $row['kpi_status']=$assessment['status']??null;
            if($assessment && $assessment['status']!=='final') $issues[]='KPI '.$row['name'].' masih Draft; finalisasi di menu KPI sebelum validasi payroll.';
            foreach($days as $date=>$d) $schedule[$id][$date]=$leave['schedule'][$id][$date]??null;
            $status[$id]=pu_belitung_presence($days,$schedule[$id],$leave['effective_dates'][$id]??[],$cfg['presence'][$id]??[],isset($row['attendance_days'])?(float)$row['attendance_days']:null);
        }
        unset($row);
    }
    return compact('month','unit','gross','branches','sources','people','issues','days','rules','catalog','status','schedule','attendance');
}

