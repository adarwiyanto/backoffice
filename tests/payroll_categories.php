<?php
require_once __DIR__.'/../core/payroll/PayrollCategories.php';
$rows=pf_catalog_categories([['name'=>'A','category'=>'Jajanan'],['name'=>'B','category'=>' jajanan '],['name'=>'Sepiak','category'=>'Makanan'],['name'=>'C','category'=>'KEMASAN'],['name'=>'D','category'=>'']]);
if(count($rows)!==3||$rows[0]['count']!==2||$rows[1]['excluded']||$rows[2]['name']!=='Makanan'||pf_catalog_categories([])!==[])throw new RuntimeException('Category grouping failed');
echo "PASS category grouping without exclusion\n";
