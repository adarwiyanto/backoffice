<?php
declare(strict_types=1);
require_once __DIR__.'/UnitPayrollSource.php';

function pu_json($data): string { return json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR); }
function pu_state(string $month,string $unit,bool $lock=false): ?array {
    $s=bo_exec('SELECT * FROM bo_pay_unit_state WHERE payroll_month=? AND unit_key=?'.($lock?' FOR UPDATE':''),[$month,$unit])->fetch();
    return $s?:null;
}
function pu_snapshot(string $month,string $unit,int $rev): ?array {
    if(!$rev) return null;
    $r=bo_exec('SELECT snapshot,digest FROM bo_pay_unit_revision WHERE payroll_month=? AND unit_key=? AND revision=?',[$month,$unit,$rev])->fetch();
    if(!$r || !hash_equals($r['digest'],hash('sha256',$r['snapshot']))) throw new DomainException('Integritas snapshot tidak dapat diverifikasi.');
    return json_decode($r['snapshot'],true,512,JSON_THROW_ON_ERROR);
}
function pu_save_revision(string $month,string $unit,int $rev,int $uid,array $snap): void {
    $json=pu_json($snap);
    bo_exec('INSERT INTO bo_pay_unit_revision(payroll_month,unit_key,revision,engine,snapshot,digest,actor,created_at) VALUES(?,?,?, ?,?,?,?,NOW())',[$month,$unit,$rev,'unit-1',$json,hash('sha256',$json),$uid]);
}
function pu_checks(array $snap,string $note,array $references=[]): array {
    $errors=$snap['errors']; $rows=[]; $t=$snap['totals'];
    foreach($snap['rows'] as $id=>$r) {
        $ref=$references[$id]??null;
        if($ref===null || $ref==='') $ref=bo_pv_excel_reference($snap['input']['month'],'employee',$id)['take_home']??null;
        $delta=$ref===null?null:$r['thp']-(int)round((float)$ref);
        $problems=[];
        if($r['thp']!==$r['base']+$r['overtime']+$r['bonus']+$r['regular']+$r['special']+$r['admin']-$r['health']-$r['labor']-$r['tax']-$r['penalty']-$r['loan']-$r['late']-$r['other']) $problems[]='Rincian THP berbeda.';
        if($delta && trim($note)==='') $problems[]='Jelaskan selisih THP terhadap Excel.';
        foreach($snap['errors'] as $issue) if(str_contains($issue,$r['name'])) $problems[]=$issue;
        $rows[$id]=['thp'=>$r['thp'],'excel'=>$ref,'difference'=>$delta,'checks'=>array_values(array_unique($problems)),'ok'=>!$problems];
        foreach($problems as $p) $errors[]=$r['name'].' Â· '.$p;
    }
    foreach(['pool'=>'regular','special'=>'special','admin'=>'admin'] as $pool=>$key) {
        if($t['left_'.$pool]<0 || $t[$pool]!==array_sum(array_column($snap['rows'],$key))+$t['left_'.$pool]) $errors[]='Rekonsiliasi '.$key.' gagal.';
    }
    return ['ok'=>!$errors,'errors'=>array_values(array_unique($errors)),'people'=>$rows,'note'=>$note];
}
function pu_mutate(string $month,string $unit,array $post,int $uid): string {
    if(!isset(PU_UNITS[$unit]) || !bo_payroll_valid_month($month)) throw new DomainException('Periode atau unit tidak valid.');
    $db=bo_db(); $db->beginTransaction();
    try {
        $run=bo_exec('SELECT status FROM bo_payroll_runs WHERE payroll_month=?',[$month])->fetchColumn();
        if(in_array($run,['final','paid'],true)) throw new DomainException('Payroll lama sudah dikunci.');
        $state=pu_state($month,$unit);
        if(!$state) {
            $initial=pu_default_config($month,$unit);
            bo_exec('INSERT INTO bo_pay_unit_state(payroll_month,unit_key,config_json) VALUES(?,?,?) ON DUPLICATE KEY UPDATE unit_key=VALUES(unit_key)',[$month,$unit,pu_json($initial)]);
        }
        $state=pu_state($month,$unit,true);

        if((string)$state['generation']!==(string)($post['generation']??'')) throw new DomainException('Data sudah berubah. Muat ulang sebelum menyimpan.');
        if(($post['action']??'')==='paid') {
            if(!$state['locked'] || $state['paid']) throw new DomainException('Revisi harus final dan belum dibayar.');
            pu_snapshot($month,$unit,(int)$state['revision']);
            bo_exec('UPDATE bo_pay_unit_state SET paid=1,generation=generation+1 WHERE payroll_month=? AND unit_key=?',[$month,$unit]);
            bo_exec("INSERT INTO bo_pay_unit_event(payroll_month,unit_key,revision,action_key,details,actor,created_at) VALUES(?,?,?,'paid','{}',?,NOW())",[$month,$unit,$state['revision'],$uid]);
            $db->commit(); return 'Pembayaran tercatat.';
        }
        if($state['locked']) throw new DomainException('Payroll sudah Final & Lock.');
        $cfg=json_decode($state['config_json'],true,512,JSON_THROW_ON_ERROR);
        if($unit==='belitung') $cfg=pu_normalize_belitung_config($cfg);
        $rev=(int)$state['revision']; $valid=$state['validated_revision']; $dirty=(int)$state['dirty']; $locked=0;
        $action=(string)($post['action']??''); $event=[]; $message='Tersimpan.';
        $snap=pu_snapshot($month,$unit,$rev);
        if($action==='calculate') {
            $input=pu_collect($month,$unit,$cfg);
            $result=pu_calculate($input,$cfg);
            pu_save_revision($month,$unit,++$rev,$uid,$result);
            $valid=null; $dirty=0; $message='Hasil revisi '.$rev.' tersimpan.';
            if($unit==='belitung' && $result['errors']) $message.=' Belum siap validasi: '.implode(' ',array_slice($result['errors'],0,3));
        } elseif($action==='validate' || $action==='lock') {
            if($unit==='belitung' && $month>=date('Y-m')) throw new DomainException('Periode Belitung belum selesai. Finalisasi setelah akhir bulan.');
            if(!$snap || $dirty) throw new DomainException('Hitung Ulang diperlukan sebelum melanjutkan.');
            // Recheck source at sign-off, regardless of the read-only GET preview.
            $live=pu_collect($month,$unit,$cfg);
            if(pu_json($live)!==pu_json($snap['input'])) {
                $dirty=1; $valid=null; $event=['ok'=>false,'reason'=>'Input sumber berubah.'];
                $message='Input sumber berubah. Hitung Ulang sebelum validasi.';
            } elseif($action==='validate') {
                $event=pu_checks($snap,substr(trim((string)($post['note']??'')),0,3000));
                $valid=$event['ok']?$rev:null;
                $message=$event['ok']?'Validasi revisi '.$rev.' berhasil.':'Validasi belum lulus. '.implode(' ',array_slice($event['errors'],0,3));
            } else {
                if((int)$valid!==$rev) throw new DomainException('Validasi revisi aktif belum selesai.');
                foreach($snap['rows'] as $row) foreach($row['identities'] as $hash) {
                    try {bo_exec('INSERT INTO bo_pay_identity_lock(payroll_month,identity_digest,unit_key) VALUES(?,?,?)',[$month,$hash,$unit]);}
                    catch(PDOException $e){if($e->getCode()==='23000') throw new DomainException('Identitas sudah menerima payroll pada unit lain.'); throw $e;}
                }
                $locked=1; $message='Revisi '.$rev.' dikunci.';
            }
        } elseif(in_array($action,['admin_split','incentive_split'],true)) {
            if(($action==='admin_split' && $unit==='bo') || ($action==='incentive_split' && !in_array($unit,['bangka','bo'],true))) throw new DomainException('Pembagian ini tidak berlaku untuk unit tersebut.');
            [$eligible]=pu_roster($month,$unit,$cfg);
            $financial=pu_financial_source($month,$unit);
            $budget=pu_live_budget($unit,$cfg,$financial['gross'],$financial['branches'],$eligible);
            $limit=$budget[$action==='admin_split'?'admin':'pool'];
            if($limit===null || !$eligible) throw new DomainException('Anggaran aktual atau pegawai belum tersedia. Lengkapi sumber data terlebih dahulu.');
            if($unit==='belitung' && $action==='admin_split') {
                $cfg[$action]=null;
                $dirty=1; $valid=null; $event=['config'=>$cfg];
                $message='Admin otomatis sama rata. Hitung Ulang untuk memperbarui THP.';
            } else {
            $data=json_decode((string)($post['allocation']??''),true,512,JSON_THROW_ON_ERROR);
            if(!in_array($data['mode']??'',['equal','manual'],true) || !is_array($data['rows']??null)) throw new DomainException('Mode alokasi tidak valid.');
            $amounts=[]; $percentages=[]; $percent=0.0;
            foreach($data['rows'] as $r) {
                $id=$r['id']??''; if(!isset($eligible[$id]) || isset($amounts[$id])) throw new DomainException('Penerima tidak berhak atau duplikat.');
                $amounts[$id]=pu_integer($r['amount']??null);
                $pct=$r['percentage']??null;
                if(!is_numeric($pct)||$pct<0||$pct>100) throw new DomainException('Persentase tidak valid.');
                if(abs((float)$pct-($limit?$amounts[$id]*100/$limit:0))>.011) throw new DomainException('Nominal dan persentase tidak sesuai.');
                $percent+=(float)$pct; $percentages[$id]=(float)$pct;
            }
            if(array_sum($amounts)>$limit || $percent>100.000001) throw new DomainException('Pembagian melebihi anggaran.');
            $cfg[$action]=['mode'=>$data['mode'],'rows'=>$amounts,'percentages'=>$percentages];
            $dirty=1; $valid=null; $event=['config'=>$cfg]; $message='Pembagian tersimpan. Hitung Ulang untuk memperbarui THP.';
            }
        } else {
            switch($action) {
            case 'budget':
                if($unit==='bo') foreach(['belitung','bangka'] as $region) {
                    $cfg[$region]=pu_rate($post[$region]??null); $cfg['ded_'.$region]=pu_integer($post['ded_'.$region]??null);
                } else {
                    $cfg['rate']=pu_rate($post['rate']??null); $cfg['admin']=pu_rate($post['admin']??null);
                    if($unit==='dapur') foreach(['deduction','casual'] as $f) $cfg[$f]=pu_integer($post[$f]??null);
                }
                break;
            case 'components':
            case 'presence':
                [$all]=pu_roster($month,$unit,$cfg,true);
                $id=$post['employee']??''; if(!isset($all[$id])) throw new DomainException('Pegawai di luar unit atau periode.');
                if($action==='components') {
                    foreach(PU_FIELDS as $f=>$label) $cfg['components'][$id][$f]=pu_integer($post[$f]??null);
                    $cfg['edited'][$id]=true;
                    $cfg['components'][$id]['eligible']=isset($post['eligible'])?1:0;
                } else {
                    if($unit!=='belitung') throw new DomainException('Konfirmasi ini hanya untuk Belitung.');
                    $dates=$post['day']??[];
                    foreach($dates as $date=>$value) {
                        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) || substr($date,0,7)!==$month || date('Y-m-d',strtotime($date))!==$date || !in_array($value,['','hadir','absen'],true)) throw new DomainException('Tanggal atau status tidak valid.');
                        if($value==='') unset($cfg['presence'][$id][$date]); else $cfg['presence'][$id][$date]=$value;
                    }
                }
                break;
            case 'special_sales':
                if($unit!=='belitung') throw new DomainException('Omset khusus hanya untuk Belitung.');
                $cfg['special_sales']=[];
                foreach($cfg['rules'] as $key=>$r) {
                    $raw=$post['sales'][$key]??'';
                    if($raw==='') continue;
                    if(!is_string($raw) || !preg_match('/^(?:[0-9]+|[0-9]{1,3}(?:\.[0-9]{3})+)$/D',$raw)) throw new DomainException('Format omset tidak valid.');
                    $cfg['special_sales'][$key]=pu_integer(str_replace('.','',(string)$raw));
                }
                if(array_sum($cfg['special_sales'])>pu_financial_source($month,$unit)['gross']) throw new DomainException('Omset khusus melebihi omset total.');
                break;
            case 'catalog':
                if($unit!=='belitung') throw new DomainException('Master ini khusus Belitung.');
                $conn=pu_connections($unit)[$unit]??null;
                if(!$conn) throw new DomainException('Koneksi Belitung tidak tersedia.');
                pu_catalog($conn);
                $db->commit(); return 'Master produk berhasil disinkronkan dari API toko.';
            case 'rule':
            case 'remove_rule':
                if($unit!=='belitung') throw new DomainException('Aturan khusus hanya untuk Belitung.');
                $key=$post['rule']??''; $rule=$cfg['rules'][$key]??null;
                if($action==='remove_rule') {
                    if(!$rule || ($rule['kind']==='category' && pu_pack($rule['value']))) throw new DomainException('Kategori kemasan wajib dikecualikan.');
                    unset($cfg['rules'][$key],$cfg['special_sales'][$key]); break;
                }
                $conn=pu_connections($unit)[$unit]??null;
                if(!$conn) throw new DomainException('Koneksi Belitung tidak tersedia.');
                $catalog=pu_catalog($conn);
                foreach($catalog as $p) {
                    if($key==='p:'.$p['id']) {
                        if(pu_pack($p['category'])) throw new DomainException('Kemasan tidak menerima insentif.');
                        $rule=['kind'=>'product','value'=>$p['id'],'name'=>$p['name']]; break;
                    }
                    if($key==='c:'.strtolower($p['category'])) {$rule=['kind'=>'category','value'=>$p['category'],'name'=>$p['category']]; break;}
                }
                if(!$rule) throw new DomainException('Pilih aturan dari master produk atau kategori.');
                $rule['rate']=pu_rate($post['rate']??null);
                if($rule['kind']==='category' && pu_pack($rule['value']) && $rule['rate']!=0) throw new DomainException('Tarif kemasan wajib nol.');
                if($rule['kind']==='category' && pu_pack($rule['value']) && $key!=='c:kemasan') throw new DomainException('Gunakan aturan Kemasan yang sudah tersedia.');
                foreach($catalog as $p) {
                    $pk='p:'.$p['id']; $ck='c:'.strtolower($p['category']);
                    if(($key===$pk && isset($cfg['rules'][$ck])) || ($key===$ck && isset($cfg['rules'][$pk]))) throw new DomainException('Aturan produk dan kategori bertumpuk.');
                }
                $cfg['rules'][$key]=$rule;
                break;
            default: throw new DomainException('Aksi payroll tidak dikenal.');
            }
            $dirty=1; $valid=null; $event=['config'=>$cfg];
            $message='Pengaturan tersimpan. Hitung Ulang untuk memperbarui hasil.';
        }
        bo_exec('UPDATE bo_pay_unit_state SET generation=generation+1,revision=?,validated_revision=?,dirty=?,locked=?,config_json=? WHERE payroll_month=? AND unit_key=?',[$rev,$valid,$dirty,$locked,pu_json($cfg),$month,$unit]);
        bo_exec('INSERT INTO bo_pay_unit_event(payroll_month,unit_key,revision,action_key,details,actor,created_at) VALUES(?,?,?,?,?,?,NOW())',[$month,$unit,$rev,$action,pu_json($event),$uid]);
        $db->commit(); return $message;
    } catch(Throwable $e) {if($db->inTransaction()) $db->rollBack(); throw $e;}
}

