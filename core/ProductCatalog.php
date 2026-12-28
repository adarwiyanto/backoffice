<?php
require_once __DIR__.'/ApiClient.php';
function pc_targets(): array {return ['belitung'=>['name'=>'Adena Belitung','url'=>'https://adena.co.id','type'=>'adena'],'bangka'=>['name'=>'Adena Pangkal Pinang','url'=>'https://adenapgk.com','type'=>'adena'],'dapur'=>['name'=>'Dapur Adena','url'=>'https://dapur.adena.co.id','type'=>'dapur']];}
function pc_connection(string $branch): array {
 $target=pc_targets()[$branch]??null;if(!$target)throw new DomainException('Cabang tidak valid.');
 $rows=array_values(array_filter(bo_connections_by_type($target['type']),fn($c)=>strtolower(rtrim($c['base_url'],'/'))===strtolower($target['url'])));
 if(count($rows)!==1)throw new DomainException('Pairing aktif unik belum tersedia untuk '.$target['name'].'.');return $rows[0];
}
function pc_schema(): void {
 bo_exec("CREATE TABLE IF NOT EXISTS bo_product_catalog (branch varchar(32) NOT NULL, external_id bigint unsigned NOT NULL, name varchar(255) NOT NULL, category varchar(255) NOT NULL, price decimal(18,2) NOT NULL, sku varchar(255) NOT NULL, barcode varchar(255) NOT NULL, source_active tinyint NULL, available tinyint NOT NULL DEFAULT 1, payload longtext NOT NULL, synced_at datetime NOT NULL, PRIMARY KEY(branch,external_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
 bo_exec("CREATE TABLE IF NOT EXISTS bo_product_sync_runs (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, branch varchar(32) NOT NULL, status varchar(20) NOT NULL, item_count int NOT NULL DEFAULT 0, message varchar(255) NOT NULL DEFAULT '', created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY(branch,id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
 bo_exec("CREATE TABLE IF NOT EXISTS bo_product_sync_state (branch varchar(32) NOT NULL PRIMARY KEY, item_count int NOT NULL, synced_at datetime NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function pc_api(array $conn,string $endpoint,array $query=[]): array {
 $r=bo_api_request_connection($conn,'api/backoffice/'.$endpoint.'.php',$query);
 if(empty($r['ok'])||!is_array($r['data']??null))throw new DomainException('API '.$endpoint.' gagal (HTTP '.(int)($r['status_code']??0).').');return $r;
}
function pc_sync(string $branch): int {
 if(!in_array($branch,['belitung','bangka'],true))throw new DomainException('Cabang tidak valid.');
 pc_schema();$db=bo_db();$lock='bo_catalog_'.$branch;
 if((int)bo_exec('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1)throw new DomainException('Sinkronisasi sedang berjalan.');
 try {
  $conn=pc_connection($branch);$after=0;$max=null;$total=null;$rows=[];$version=null;
  do {
   $q=['paged'=>1,'limit'=>500,'after_id'=>$after];if($max!==null)$q['max_id']=$max;
   if($version!==null)$q['data_version']=$version;
   $r=pc_api($conn,'products',$q);$p=$r['pagination']??null;
   if (array_key_exists('version_status', $r) || $version !== null) {
    $received = $r['data_version'] ?? null;
    if (($r['version_status'] ?? null) !== 'ok' || ($r['version_scope'] ?? null) !== 'products'
        || !is_string($received) || $received === '' || ($max !== null && $received !== $version)) {
     throw new DomainException('Versi katalog belum tersedia atau berubah. Ulangi sinkronisasi.');
    }
    $version = $received;
   }
   if(!is_array($p)||!isset($p['total'],$p['max_id'],$p['next_after_id'],$p['has_more']))throw new DomainException('API katalog belum mendukung pagination; pasang patch Adena.');
   if($max===null){$max=(int)$p['max_id'];$total=(int)$p['total'];}
   if($max!==(int)$p['max_id']||$total!==(int)$p['total'])throw new DomainException('Katalog berubah saat sinkronisasi. Ulangi.');
   foreach($r['data'] as $item){$id=(int)($item['id']??0);if($id<=$after||$id>$max||isset($rows[$id])||!isset($item['name'],$item['price'])||!is_numeric($item['price']))throw new DomainException('Data produk tidak valid.');$rows[$id]=$item;}
   $next=(int)$p['next_after_id'];if($p['has_more']&&($next<=$after||!isset($rows[$next])))throw new DomainException('Pagination tidak maju.');$after=$next;
  }while($p['has_more']);
  if(count($rows)!==$total)throw new DomainException('Jumlah produk tidak cocok. Katalog lama dipertahankan.');
  $db->beginTransaction();
  bo_exec('UPDATE bo_product_catalog SET available=0 WHERE branch=?',[$branch]);
  foreach($rows as $id=>$r)bo_exec('INSERT INTO bo_product_catalog(branch,external_id,name,category,price,sku,barcode,source_active,available,payload,synced_at) VALUES(?,?,?,?,?,?,?,?,1,?,NOW()) ON DUPLICATE KEY UPDATE name=VALUES(name),category=VALUES(category),price=VALUES(price),sku=VALUES(sku),barcode=VALUES(barcode),source_active=VALUES(source_active),available=1,payload=VALUES(payload),synced_at=NOW()',[$branch,$id,$r['name'],$r['category']??'',$r['price'],$r['sku']??'',$r['barcode']??'',isset($r['is_active'])?(int)$r['is_active']:null,json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
  bo_exec('INSERT INTO bo_product_sync_state VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE item_count=VALUES(item_count),synced_at=NOW()',[$branch,count($rows)]);
  bo_exec("INSERT INTO bo_product_sync_runs(branch,status,item_count) VALUES(?,'ok',?)",[$branch,count($rows)]);$db->commit();return count($rows);
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();error_log('Catalog: '.$e->getMessage());bo_exec("INSERT INTO bo_product_sync_runs(branch,status,message) VALUES(?,'failed','Sinkronisasi gagal; katalog terakhir dipertahankan')",[$branch]);throw $e;}finally{bo_exec('SELECT RELEASE_LOCK(?)',[$lock]);}
}
function pc_rows(string $branch): array {pc_schema();return bo_exec('SELECT * FROM bo_product_catalog WHERE branch=? AND available=1 ORDER BY name,external_id',[$branch])->fetchAll();}
