<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../core/payroll/MonthlyDraft.php';
$role='admin';$active=true;
function bo_user(){return ['id'=>1,'role_key'=>$GLOBALS['role']];}
function bo_exec($sql,$params){return new class{function fetchColumn(){return $GLOBALS['active'];}};}
function reject($fn){try{$fn();}catch(DomainException $e){return;}throw new RuntimeException('Expected rejection');}
$d=['status'=>'locked','calculation'=>['rows'=>[1=>['thp'=>12345]]],'finalized_at'=>'2026-12-06'];$old=$d;
reject(function()use(&$d){pf_unlock($d,['reason'=>'Koreksi']);});if($d!==$old)throw new RuntimeException('Admin changed data');
$role='owner';$active=false;reject(function()use(&$d){pf_unlock($d,['reason'=>'Koreksi']);});$active=true;
reject(function()use(&$d){pf_unlock($d,['reason'=>'']);});pf_unlock($d,['reason'=>'Koreksi']);if($d['status']!=='calculated'||$d['calculation']!==$old['calculation']||isset($d['finalized_at']))throw new RuntimeException('Unlock snapshot');
reject(function()use(&$d){pf_unlock($d,['reason'=>'Koreksi']);});pf_assert_fresh(['x'=>1],['x'=>1]);reject(fn()=>pf_assert_fresh(['x'=>1],['x'=>2]));echo "PASS owner-only unlock, reason, saved result, fresh validation\n";

$draft=['month'=>'2026-11','calculation'=>['rows'=>[]],'rules'=>[],'catalog'=>[]];
$sources=['daily'=>[],'product_sales'=>[],'leave'=>[],'attendance'=>[]];
$legacy=hash('sha256',json_encode(['2026-11',$draft['calculation'],[],[],[],[],[],[]],JSON_THROW_ON_ERROR));
$first=pf_validation_fingerprint($draft,$sources+['sales_version'=>'fixture:1']);
$second=pf_validation_fingerprint($draft,$sources+['sales_version'=>'fixture:2']);
if(pf_validation_fingerprint($draft,$sources)!==$legacy||$first===$legacy||$first===$second){
 throw new RuntimeException('Validation must retain legacy compatibility and bind versioned sales.');
}
echo "PASS validation binds sales watermark with legacy compatibility\n";
