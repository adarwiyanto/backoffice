<?php
require_once __DIR__.'/Database.php';
require_once __DIR__.'/Sync.php';
function al_schema(){
foreach([
"CREATE TABLE IF NOT EXISTS bo_live_accounts (employee_key VARCHAR(100) PRIMARY KEY, password_hash VARCHAR(255) NOT NULL, device_hash CHAR(64) NULL, token_hash CHAR(64) NULL, expires_at DATETIME NULL, challenge_hash CHAR(64) NULL, challenge_at DATETIME NULL, UNIQUE KEY token_lookup(token_hash)) ENGINE=InnoDB",
"CREATE TABLE IF NOT EXISTS bo_live_locations (unit_key VARCHAR(150) PRIMARY KEY, label VARCHAR(190) NOT NULL, lat DOUBLE NOT NULL, lng DOUBLE NOT NULL, radius INT NOT NULL DEFAULT 50) ENGINE=InnoDB",
"CREATE TABLE IF NOT EXISTS bo_live_periods (month CHAR(7) PRIMARY KEY, locked TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB",
"CREATE TABLE IF NOT EXISTS bo_live_events (id BIGINT AUTO_INCREMENT PRIMARY KEY, employee_key VARCHAR(100) NOT NULL, employee_name VARCHAR(190) NOT NULL, unit_key VARCHAR(150) NOT NULL, work_date DATE NOT NULL, month CHAR(7) NOT NULL, kind ENUM('in','out','break_start','break_end') NOT NULL, recorded_at DATETIME NOT NULL, lat DOUBLE NOT NULL, lng DOUBLE NOT NULL, accuracy DOUBLE NOT NULL, distance DOUBLE NOT NULL, photo MEDIUMBLOB NOT NULL, photo_hash CHAR(64) NOT NULL, status VARCHAR(20) NOT NULL, risk VARCHAR(255) NOT NULL, UNIQUE KEY one_event(employee_key,work_date,kind), KEY month_unit(month,unit_key)) ENGINE=InnoDB",
"CREATE TABLE IF NOT EXISTS bo_live_audit (id BIGINT AUTO_INCREMENT PRIMARY KEY, actor BIGINT NOT NULL, event_id BIGINT NULL, action VARCHAR(40) NOT NULL, detail VARCHAR(255) NOT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB",
"CREATE TABLE IF NOT EXISTS bo_live_attempts (bucket CHAR(64) PRIMARY KEY, attempts INT NOT NULL, started DATETIME NOT NULL) ENGINE=InnoDB"
 ,"CREATE TABLE IF NOT EXISTS bo_live_identity (identity_key VARCHAR(100) PRIMARY KEY, employee_code CHAR(7) NOT NULL UNIQUE) ENGINE=InnoDB"
] as $sql)bo_db()->exec($sql);
al_ensure_event_kinds();
}
function al_ensure_event_kinds(){
 $type=fn()=>strtolower((string)bo_exec("SHOW COLUMNS FROM bo_live_events LIKE 'kind'")->fetch()['Type']);
 $current="enum('in','out','break_start','break_end')";
 if($type()===$current)return;
 if(!(int)bo_exec("SELECT GET_LOCK('adena_live_event_kinds_v2',10)")->fetchColumn())throw new RuntimeException('Migrasi jenis absen sedang diproses');
 try{
  $existing=$type();
  if($existing===$current)return;
  if($existing!=="enum('in','out')")throw new RuntimeException('Skema jenis absen tidak dikenal');
  bo_db()->exec("ALTER TABLE bo_live_events MODIFY kind ENUM('in','out','break_start','break_end') NOT NULL");
 }finally{bo_exec("SELECT RELEASE_LOCK('adena_live_event_kinds_v2')");}
}
function al_allowed_kinds(array $kinds): array {
 $has=fn($kind)=>in_array($kind,$kinds,true);
 if(!$has('in'))return $kinds?[]:['in'];
 if($has('out'))return [];
 if($has('break_end')&&!$has('break_start'))return [];
 if($has('break_start'))return $has('break_end')?['out']:['break_end'];
 return ['break_start','out'];
}
function al_kind_label(string $kind): string {
 return ['in'=>'Masuk','break_start'=>'Mulai Istirahat','break_end'=>'Selesai Istirahat','out'=>'Pulang'][$kind]??$kind;
}
function al_codes(){
 $db=bo_db(); if(!(int)bo_exec("SELECT GET_LOCK('adena_live_codes_v2',10)")->fetchColumn())throw new RuntimeException('ID pegawai sedang diproses');
 try { $rows=bo_exec("SELECT CONCAT('person:',id) k,first_seen_at d FROM bo_employee_people UNION ALL SELECT CONCAT('admin:',id),created_at FROM bo_users WHERE LOWER(TRIM(role_key))='admin' ORDER BY d,k")->fetchAll();
 $map=bo_exec('SELECT identity_key,employee_code FROM bo_live_identity')->fetchAll(PDO::FETCH_KEY_PAIR);$max=[];foreach($map as $code){$y=substr($code,0,4);$max[$y]=max($max[$y]??0,(int)substr($code,4));}
 foreach($rows as $r){if(isset($map[$r['k']]))continue;$y=substr((string)$r['d'],0,4);if(!preg_match('/^20[0-9]{2}$/',$y))continue;$n=($max[$y]??0)+1;if($n>999)throw new RuntimeException('Nomor pegawai tahun '.$y.' habis');$code=$y.str_pad((string)$n,3,'0',STR_PAD_LEFT);bo_exec('INSERT INTO bo_live_identity VALUES(?,?)',[$r['k'],$code]);$map[$r['k']]=$code;$max[$y]=$n;}return $map;
 }finally{bo_exec("SELECT RELEASE_LOCK('adena_live_codes_v2')");}
}
function al_people(){ $codes=al_codes(); $m=date('Y-m');$out=[]; $rows=bo_exec("SELECT a.id,a.person_id,a.source_system,a.system_key,a.system_name,p.canonical_name FROM bo_employee_assignments a JOIN bo_employee_people p ON p.id=a.person_id WHERE a.is_active=1 AND p.is_active=1 AND p.manually_disabled=0 AND LOWER(TRIM(COALESCE(a.role_key,''))) NOT IN ('owner','superadmin')".bo_employee_assignment_filter_sql('a','p',$m))->fetchAll(); $counts=array_count_values(array_column($rows,'person_id'));foreach($rows as $r){if($counts[$r['person_id']]>1)continue;$out['assignment:'.$r['id']]=['identity'=>'person:'.$r['person_id'],'code'=>$codes['person:'.$r['person_id']]??null,'name'=>$r['canonical_name'],'unit'=>$r['source_system'].':'.$r['system_key'],'label'=>$r['system_name']?:$r['system_key']];}foreach(bo_exec("SELECT u.id,u.name FROM bo_users u WHERE u.is_active=1 AND LOWER(TRIM(u.role_key))='admin'".bo_employee_admin_filter_sql('u',$m))->fetchAll() as $r)$out['admin:'.$r['id']]=['identity'=>'admin:'.$r['id'],'code'=>$codes['admin:'.$r['id']]??null,'name'=>$r['name'],'unit'=>'backoffice','label'=>'Back Office'];return $out; }
function al_aliases($identity){if(str_starts_with($identity,'person:')){ $ids=bo_exec('SELECT id FROM bo_employee_assignments WHERE person_id=?',[substr($identity,7)])->fetchAll(PDO::FETCH_COLUMN);return array_merge([$identity],array_map(fn($id)=>'assignment:'.$id,$ids));}return [$identity];}
function al_account_key($identity){$aliases=al_aliases($identity);$q=implode(',',array_fill(0,count($aliases),'?'));$rows=bo_exec("SELECT employee_key FROM bo_live_accounts WHERE employee_key IN ($q)",$aliases)->fetchAll(PDO::FETCH_COLUMN);if(in_array($identity,$rows,true))return $identity;if(count($rows)>1)throw new RuntimeException('Akun lama ganda; hubungi admin untuk reset');return $rows[0]??$identity;}
function al_active_identities(){ $out=[];foreach(al_people() as $p)if($p['code'])$out[$p['identity']]=$p;return $out;}
function al_distance($a,$b,$c,$d){$h=sin(deg2rad($c-$a)/2)**2+cos(deg2rad($a))*cos(deg2rad($c))*sin(deg2rad($d-$b)/2)**2;return 12742000*asin(sqrt(min(1,max(0,$h))));}
function al_audit($actor,$event,$action,$detail){bo_exec('INSERT INTO bo_live_audit(actor,event_id,action,detail) VALUES(?,?,?,?)',[$actor,$event,$action,$detail]);}
function al_period($month){bo_exec('INSERT IGNORE INTO bo_live_periods(month) VALUES(?)',[$month]);return (int)bo_exec('SELECT locked FROM bo_live_periods WHERE month=? FOR UPDATE',[$month])->fetchColumn();}
