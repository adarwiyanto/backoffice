<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../core/UnitPayrollSource.php';
$days=array_fill_keys(['2026-11-01','2026-11-02','2026-11-03'],[]);
$schedule=array_combine(array_keys($days),['work','work','off']);
$leave=['2026-11-02'=>true];
function check_presence($actual,$expected){if(array_values($actual)!==$expected)throw new RuntimeException(json_encode($actual));}
check_presence(pu_belitung_presence($days,$schedule,$leave,[],1),['hadir','cuti','libur']);
check_presence(pu_belitung_presence($days,$schedule,$leave,[],0),['belum','cuti','libur']);
check_presence(pu_belitung_presence($days,$schedule,$leave,['2026-11-01'=>'absen'],0),['absen','cuti','libur']);
check_presence(pu_belitung_presence($days,$schedule,$leave,[],null),['belum','cuti','libur']);
check_presence(pu_belitung_presence($days,array_slice($schedule,0,2,true),$leave,[],1),['belum','cuti','belum']);
echo "PASS 5 pemeriksaan kehadiran Belitung\n";
