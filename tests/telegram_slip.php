<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../core/payroll/SlipPdf.php';require_once __DIR__.'/../core/telegram/Gateway.php';
function check(bool $test,string $msg):void{if(!$test)throw new RuntimeException($msg);}
$itemA=['101',['name'=>'FIKTIF_A (test)','role'=>'Kasir'],['thp'=>4500000,'kpi'=>90,'coefficient'=>1],['Gaji Pokok'=>3000000,'Insentif KPI Efektif'=>1000000,'Insentif Produk Khusus'=>300000,'Insentif Admin'=>200000,'Lembur'=>100000],['BPJS Kesehatan'=>100000,'BPJS TK'=>0,'PPh 21'=>0,'Punishment'=>0,'Kasbon'=>0]];
$itemB=$itemA;$itemB[0]='102';$itemB[1]['name']='FIKTIF_B';
$a=sp_pdf($itemA,'ADENA BELITUNG','November 2026',3,true);$b=sp_pdf($itemB,'ADENA BELITUNG','November 2026',3,false);
check(str_starts_with($a,'%PDF-1.4')&&strpos($a,'/Count 1')!==false,'single-page PDF');check(str_contains($a,'FIKTIF_A')&&!str_contains($a,'FIKTIF_B'),'separation A');check(str_contains($b,'FIKTIF_B')&&!str_contains($b,'FIKTIF_A'),'separation B');check(str_contains($a,'Rp 4.500.000')&&str_contains($a,'FINAL')&&!str_contains($a,'(DRAFT)'),'final snapshot');check(str_contains($b,'(DRAFT)'),'draft watermark');check(sp_filename($itemA,'2026-11')!==sp_filename($itemB,'2026-11'),'distinct filenames');
putenv('ADENA_TELEGRAM_KEY='.bin2hex(random_bytes(32)));$token='123456:dummy_test';$cipher=tg_encrypt($token);check(!str_contains($cipher,$token),'not plaintext');check(tg_token(['token_cipher'=>$cipher])===$token,'decrypt');$tampered=base64_decode($cipher);$tampered[30]=chr(ord($tampered[30])^1);try{tg_token(['token_cipher'=>base64_encode($tampered)]);throw new RuntimeException('tamper accepted');}catch(DomainException $e){}
echo "PASS individual PDF, draft/final, distinct names, encryption and tamper rejection\n";
