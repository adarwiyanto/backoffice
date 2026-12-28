<?php
require_once __DIR__.'/Database.php';
bo_bootstrap_schema();

function bo_connection(string $key): ?array {
  $st=bo_exec('SELECT * FROM bo_system_connections WHERE system_key=? AND is_active=1 LIMIT 1',[$key]);
  $r=$st->fetch();
  return $r ?: null;
}

function bo_connections_by_type(string $type): array {
  try {
    $st=bo_exec('SELECT * FROM bo_system_connections WHERE is_active=1 AND (system_type=? OR system_key=?) ORDER BY id ASC',[$type,$type]);
    return $st->fetchAll() ?: [];
  } catch(Throwable $e) {
    $conn=bo_connection($type);
    return $conn ? [$conn] : [];
  }
}

function bo_next_system_key(string $type): string {
  $base=preg_replace('~[^a-z0-9_\-]+~i','_',strtolower(trim($type)));
  if($base==='') $base='system';
  $st=bo_exec('SELECT system_key FROM bo_system_connections WHERE system_key=? LIMIT 1',[$base]);
  if(!$st->fetch()) return $base;
  for($i=2;$i<10000;$i++){
    $key=$base.'_'.$i;
    $st=bo_exec('SELECT system_key FROM bo_system_connections WHERE system_key=? LIMIT 1',[$key]);
    if(!$st->fetch()) return $key;
  }
  return $base.'_'.date('YmdHis');
}

function bo_secret_key(): string {
  $cfg=bo_config();
  $seed=($cfg['app']['base_url']??'').'|'.($cfg['app']['session_name']??'').'|'.($cfg['db']['name']??'').'|'.($cfg['db']['pass']??'');
  return hash('sha256',$seed,true);
}
function bo_encrypt_secret(string $plain): string {
  if($plain==='') return '';
  if(function_exists('openssl_encrypt')){
    $iv=random_bytes(16);
    $cipher=openssl_encrypt($plain,'AES-256-CBC',bo_secret_key(),OPENSSL_RAW_DATA,$iv);
    if($cipher!==false) return 'v1:'.base64_encode($iv.$cipher);
  }
  throw new RuntimeException('OpenSSL dibutuhkan untuk menyimpan secret API secara terenkripsi.');
}
function bo_decrypt_secret(?string $stored): string {
  $stored=(string)$stored;
  if($stored==='') return '';
  if(str_starts_with($stored,'v1:') && function_exists('openssl_decrypt')){
    $raw=base64_decode(substr($stored,3),true);
    if(is_string($raw) && strlen($raw)>16){
      $iv=substr($raw,0,16); $cipher=substr($raw,16);
      $plain=openssl_decrypt($cipher,'AES-256-CBC',bo_secret_key(),OPENSSL_RAW_DATA,$iv);
      if(is_string($plain)) return $plain;
    }
  }
  return '';
}
function bo_api_token_from_conn(array $conn): string {
  if (($conn['system_type'] ?? '') === 'dapur' && strtolower(rtrim((string)($conn['base_url'] ?? ''), '/')) === 'https://dapur.adena.co.id') {
    $token = trim((string)getenv('BO_DAPUR_API_TOKEN'));
    if ($token !== '') return $token;
  }
  $encrypted=bo_decrypt_secret($conn['api_token_encrypted'] ?? '');
  return $encrypted;
}
function bo_redact_secret(string $text): string {
  $text=preg_replace('/(Bearer\s+)[A-Za-z0-9._\-]+/i','$1[REDACTED]',$text);
  $text=preg_replace('/(api[_-]?token|access[_-]?token|token[_-]?plain|request[_-]?secret|secret|password|authorization)(\"?\s*[:=]\s*\"?)[^\"\s,}]+/i','$1$2[REDACTED]',$text);
  return $text;
}

function bo_api_request(string $systemKey, string $endpoint, array $query=[]): array {
  $conn=bo_connection($systemKey);
  if(!$conn) return ['ok'=>false,'message'=>'Koneksi '.$systemKey.' belum aktif','data'=>null,'status_code'=>0];
  return bo_api_request_connection($conn,$endpoint,$query);
}

function bo_api_request_connection(array $conn, string $endpoint, array $query=[]): array {
  $handle = bo_api_read_handle($conn, $endpoint, $query, 18000);
  if ($handle === null) return bo_api_read_error('Base URL koneksi kosong');
  $body = curl_exec($handle);
  return bo_api_read_result($conn, $endpoint, $handle, $body);
}

function bo_api_read_error(string $message): array {
  return ['ok'=>false, 'message'=>$message, 'data'=>null, 'status_code'=>0];
}

function bo_api_read_handle(array $conn, string $endpoint, array $query, int $timeoutMs, bool $dashboard = false): ?CurlHandle {
  if (empty($conn['base_url'])) return null;
  $url = rtrim($conn['base_url'], '/') . '/' . ltrim($endpoint, '/');
  if ($query) $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
  $headers = ['Accept: application/json'];
  $token = bo_api_token_from_conn($conn);
  if ($token !== '') $headers[] = 'Authorization: Bearer ' . $token;
  $handle = curl_init($url);
  $options = [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT_MS=>$timeoutMs, CURLOPT_HTTPHEADER=>$headers];
  if ($dashboard) {
    $options[CURLOPT_CONNECTTIMEOUT_MS] = min(2000, $timeoutMs);
    $options[CURLOPT_ENCODING] = '';
  }
  curl_setopt_array($handle, $options);
  return $handle;
}

function bo_api_read_result(array $conn, string $endpoint, CurlHandle $handle, string|false $body, bool $compactLog = false): array {
  $systemKey = (string)($conn['system_key'] ?? $conn['system_type'] ?? 'unknown');
  $code = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
  if ($body === false) {
    $json = bo_api_read_error(curl_error($handle) ?: 'Koneksi API gagal');
  } else {
    $json = json_decode($body, true);
    if (!is_array($json)) {
      $json = ['ok'=>false, 'message'=>'Response bukan JSON'];
      if (!$compactLog) $json['raw'] = $body;
    }
  }
  if ($code < 200 || $code >= 300) {
    $json['ok'] = false;
    $json['message'] ??= 'HTTP ' . $code;
  }
  $ok = !empty($json['ok']);
  $log = $compactLog ? json_encode([
    'bytes' => $body === false ? 0 : strlen($body),
    'curl_error' => curl_errno($handle),
    'valid_json' => $body !== false && json_last_error() === JSON_ERROR_NONE,
  ]) : ($body === false ? $json['message'] : $body);
  bo_log_sync($systemKey, 'out', $endpoint, 'GET', $ok ? 'success' : 'failed', $code, '', $log);
  $json['status_code'] = $code;
  return $json;
}

function bo_api_request_connection_any(array $conn, array $endpoints, array $query=[]): array {
  $attempts=[]; $first=null;
  foreach($endpoints as $endpoint){
    $endpoint=trim((string)$endpoint);
    if($endpoint==='') continue;
    $res=bo_api_request_connection($conn,$endpoint,$query);
    $res['_endpoint']=$endpoint;
    $attempts[]=['endpoint'=>$endpoint,'ok'=>!empty($res['ok']),'status_code'=>$res['status_code']??0,'message'=>$res['message']??''];
    if($first===null) $first=$res;
    $payload=$res['data'] ?? $res['summary'] ?? $res['dashboard'] ?? $res['payload'] ?? null;
    $hasPayload=is_array($payload) && count($payload)>0;
    if(!empty($res['ok']) && ($hasPayload || count($res)>2)){
      $res['_attempts']=$attempts;
      return $res;
    }
  }
  $out=$first ?: ['ok'=>false,'message'=>'Tidak ada endpoint dashboard yang tersedia','data'=>null,'status_code'=>0];
  $out['_attempts']=$attempts;
  return $out;
}

function bo_log_sync(string $system,string $direction,string $endpoint,string $method,string $status,int $code,string $request,string $response): void {
  try{ bo_exec('INSERT INTO bo_sync_logs(system_key,direction,endpoint,method,status,status_code,request_payload,response_payload,created_at) VALUES(?,?,?,?,?,?,?,?,NOW())',[$system,$direction,$endpoint,$method,$status,$code,bo_redact_secret($request),bo_redact_secret($response)]); }catch(Throwable $e){}
}

function bo_health_check(string $system): array {
  $res=bo_api_request($system,'api/backoffice/health.php');
  try{ bo_exec('UPDATE bo_system_connections SET last_health_check_at=NOW(), last_health_status=?, last_health_message=?, updated_at=NOW() WHERE system_key=?',[($res['ok']??false)?'ok':'failed',$res['message']??'', $system]); }catch(Throwable $e){}
  return $res;
}

function bo_health_check_connection(array $conn): array {
  $res=bo_api_request_connection($conn,'api/backoffice/health.php');
  $key=(string)($conn['system_key'] ?? '');
  if($key!==''){
    try{ bo_exec('UPDATE bo_system_connections SET last_health_check_at=NOW(), last_health_status=?, last_health_message=?, updated_at=NOW() WHERE system_key=?',[($res['ok']??false)?'ok':'failed',$res['message']??'', $key]); }catch(Throwable $e){}
  }
  return $res;
}

function bo_remote_json(string $baseUrl,string $path,array $payload=[],string $method='POST',string $token=''): array {
  $url=rtrim(trim($baseUrl),'/').'/'.ltrim($path,'/');
  if($method==='GET' && $payload) $url.=(str_contains($url,'?')?'&':'?').http_build_query($payload);
  $headers=['Accept: application/json','Content-Type: application/json']; if($token!=='') $headers[]='Authorization: Bearer '.$token;
  $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>18,CURLOPT_HTTPHEADER=>$headers]);
  if($method!=='GET'){ curl_setopt($ch,CURLOPT_CUSTOMREQUEST,$method); curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)); }
  $body=curl_exec($ch); $err=curl_error($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
  $json=is_string($body)?json_decode($body,true):null; if(!is_array($json)) $json=['ok'=>false,'message'=>$err?:'Respons bukan JSON','raw'=>(string)$body]; $json['_http_code']=$code; return $json;
}
