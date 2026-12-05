<?php
declare(strict_types=1);
require_once __DIR__.'/Database.php';
require_once __DIR__.'/Payroll.php';


const PU_UNITS = ['belitung'=>'Adena Belitung','bangka'=>'Adena Bangka','dapur'=>'Dapur','bo'=>'Back Office'];
const PU_FIELDS = ['base'=>'Gaji pokok','overtime'=>'Lembur','bonus'=>'Bonus / tambahan','health'=>'BPJS kesehatan','labor'=>'BPJS ketenagakerjaan','tax'=>'PPh21','penalty'=>'Punishment','loan'=>'Kasbon','late'=>'Terlambat / pulang cepat','other'=>'Potongan lain'];


function pu_state(string $month,string $unit,bool $lock=false): ?array {
    $s=bo_exec('SELECT * FROM bo_pay_unit_state WHERE payroll_month=? AND unit_key=?'.($lock?' FOR UPDATE':''),[$month,$unit])->fetch();
    return $s?:null;
}
function pu_snapshot(string $month,string $unit,int $rev): ?array {
    if(!$rev) return null;
    $r=bo_exec('SELECT snapshot,digest FROM bo_pay_unit_revision WHERE payroll_month=? AND unit_key=? AND revision=?',[$month,$unit,$rev])->fetch();
    if(!$r || !hash_equals($r['digest'],hash('sha256',$r['snapshot']))) throw new DomainException('Integritas snapshot tidak dapat diverifikasi.');
    return json_decode($r['snapshot'],true,512,JSON_THROW_ON_ERROR);
}
