<?php
require_once __DIR__.'/OperationalSummary.php';
function bo_distribution_period(array $d,string $month): bool {
 $period=bo_ops_first($d,[['distribution','month'],['distribution','period'],['month','period'],'month','period'],null);
 return is_string($period)&&$period===$month;
}
function bo_distribution_value(array $d): ?float {
 $v=bo_ops_first($d,[['distribution','received_value'],['distribution','received_value_month'],'distribution_received_value_month','distribution_received_value'],null);
 return is_numeric($v)&&(float)$v>=0?(float)$v:null;
}
function bo_distribution_can_delete(array $d):bool {return ($d['distribution']['capabilities']['delete_failed_month']??false)===true;}
