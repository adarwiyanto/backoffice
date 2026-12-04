<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../core/UnitPayrollEngine.php';
function cat_check($condition){if(!$condition)throw new RuntimeException('Catalog assertion failed');}
$a=['id'=>2,'name'=>'Sepiak','category'=>'Jajanan'];
$b=['product_id'=>1,'product_name'=>'Plastik','category'=>['name'=>'Kemasan']];
foreach([[$a,$b],['rows'=>[$a,$b],'total_count'=>2],['products'=>[$a,$b]]] as $payload){$result=pu_normalize_catalog($payload);cat_check(array_keys($result)===[1,2]);cat_check($result[1]['category']==='Kemasan');}
foreach([[],[$a,$a],['rows'=>[$a],'total_count'=>2],['rows'=>[$a],'has_more'=>true],[['id'=>1,'name'=>'Tidak lengkap']]] as $payload){try{pu_normalize_catalog($payload);throw new RuntimeException('Invalid catalog accepted');}catch(DomainException $e){}}
echo "PASS catalog response shapes, ordering, duplicate, missing category and truncation\n";
