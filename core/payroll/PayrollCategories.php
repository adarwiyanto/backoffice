<?php
/** Category inventory only. No legacy product rules or payroll writes. */
function pf_catalog_categories(array $catalog): array {
    $groups=[];
    foreach($catalog as $row){
        $name=trim((string)($row['category']??''));
        if($name==='')continue;
        $key=strtolower($name);
        if(!isset($groups[$key]))$groups[$key]=['name'=>$name,'count'=>0,'excluded'=>$key==='kemasan'];
        $groups[$key]['count']++;
    }
    uasort($groups,fn($a,$b)=>strnatcasecmp($a['name'],$b['name']));
    return array_values($groups);
}
