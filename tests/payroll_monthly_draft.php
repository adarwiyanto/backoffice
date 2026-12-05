<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../core/payroll/MonthlyDraft.php';require_once __DIR__.'/../core/payroll/KpiExcel.php';
function check_draft($condition,$name){if(!$condition)throw new RuntimeException($name);echo "PASS: $name\n";}
$d=['people'=>[1=>['employee_id'=>1,'name'=>'A'],2=>['employee_id'=>2,'name'=>'B']],'excluded'=>[],'catalog'=>[10=>'Sepiak',20=>'Kemasan',30=>'Reguler'],'rules'=>['sepiak'=>3],'master'=>[['id'=>1,'kpi_name'=>'A','weight'=>40,'max_score'=>10],['id'=>2,'kpi_name'=>'B','weight'=>60,'max_score'=>100]],'scores'=>[1=>[1=>8,2=>90]]];
$s=['daily'=>[['net_sales'=>1000]],'product_sales'=>[['product_id'=>10,'omzet'=>300],['product_id'=>20,'omzet'=>100],['product_id'=>30,'omzet'=>600]]];$r=pf_category_totals($d,$s);check_draft($r['regular']===700.0&&$r['special']===9.0,'net category and Kemasan regular');
$nov=$d;$dec=$d;$dec['rules']['sepiak']=4;$dec['excluded'][1]=$dec['people'][1];unset($dec['people'][1],$dec['scores'][1]);pf_sync_people($dec,['assignments'=>[],'salaries'=>[],'people'=>[['employee_id'=>1,'name'=>'A'],['employee_id'=>2,'name'=>'B'],['employee_id'=>3,'name'=>'C']]]);check_draft(!isset($dec['people'][1])&&isset($dec['people'][3])&&isset($nov['people'][1])&&$nov['rules']['sepiak']===3,'period copies and persistent employee exclusion');
check_draft(pf_score($nov,1)===86.0&&pf_score($nov,2)===null,'KPI weighted score and missing value');
check_draft(pf_template_signature($nov,'2026-11')!==pf_template_signature($nov,'2026-12'),'period-specific template');
try{pf_complete_scores($nov,[1=>[1=>5,2=>90]]);throw new RuntimeException('Incomplete rows accepted');}catch(DomainException $e){check_draft(true,'reject incomplete upload');}
try{pf_validate_scores($nov,[1=>[1=>11]]);throw new RuntimeException('Invalid score accepted');}catch(DomainException $e){check_draft(true,'reject score outside maximum');}
try{pf_category_totals($nov,['daily'=>[['net_sales'=>100]],'product_sales'=>[['product_id'=>99,'omzet'=>100]]]);throw new RuntimeException('Unknown product accepted');}catch(DomainException $e){check_draft(true,'reject unknown product');}
$p=pf_xlsx_file($nov,'2026-11');$zip=new PharData($p);check_draft(isset($zip['xl/worksheets/sheet1.xml'],$zip['xl/worksheets/sheet2.xml']),'XLSX generator package');unset($zip);unlink($p);
$d['rules']['kemasan']=5;$r=pf_category_totals($d,$s);check_draft($r['regular']===600.0&&$r['special']===14.0,'Kemasan eligible');
$d['rules']['kemasan']=0;$r=pf_category_totals($d,$s);check_draft($r['regular']===600.0&&$r['special']===9.0,'Kemasan zero rate');
$matrix=pf_excel_rows($nov,'2026-11');$matrix[2][2]='8';$matrix[2][3]='7';$matrix[3][2]='90';$matrix[3][3]='80';$parsed=pf_excel_matrix($nov,'2026-11',$matrix);check_draft($parsed[1][1]===8.0&&$parsed[2][2]===80.0,'transposed template score mapping');

function bo_exec($sql,$params=[]){if(str_contains($sql,'bo_kpi_masters'))return new class {function fetchAll(){return [['id'=>1,'weight'=>100,'max_score'=>100]];}};throw new RuntimeException('Unexpected query: '.$sql);}
$source=['month'=>'2026-12','people'=>[['employee_id'=>1,'name'=>'A']],'catalog'=>[['external_id'=>10,'category'=>'Sepiak']],'product_sales'=>[],'assignments'=>[1=>['assignment_id'=>9,'person_id'=>11]],'salaries'=>[11=>'3000000.00']];
$new=pf_initial($source);check_draft($new['rules']===[]&&$new['excluded']===[]&&$new['scores']===[]&&$new['people'][1]['base_salary']==='3000000.00','fresh monthly draft and master salary');
$source['month']='2027-01';$source['salaries'][11]='4000000.00';$next=pf_initial($source);check_draft($next['people'][1]['base_salary']==='4000000.00'&&$new['people'][1]['base_salary']==='3000000.00','salary snapshots independent');
$empty=$new;$empty['people'][1]['base_salary']=null;check_draft(pf_fill_salary($empty,$source)&&$empty['people'][1]['base_salary']==='4000000.00','fill missing salary');pf_edit_salary($empty,[1=>'3500000']);check_draft(!pf_fill_salary($empty,$source)&&$empty['people'][1]['base_salary']==='3500000'&&$new['people'][1]['base_salary']==='3000000.00','manual salary remains isolated');
$source['people'][0]['name']='Changed';pf_sync_people($new,$source);check_draft($new['people'][1]['name']==='A'&&$new['people'][1]['base_salary']==='3000000.00','sync preserves existing snapshots');
try{pf_apply('2026-12',$source,['rule_month'=>'2026-12','unit_key'=>'belitung']);throw new RuntimeException('Cross month accepted');}catch(DomainException $e){check_draft(true,'reject mismatched source month before DB write');}
