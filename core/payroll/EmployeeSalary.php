<?php
/** Separate master, never populated from historical payroll. */
function pf_salary_schema():void {
 bo_exec('CREATE TABLE IF NOT EXISTS bo_pf_employee_salary (person_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, base_salary DECIMAL(15,2) NOT NULL, updated_by INT NOT NULL, updated_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}
function pf_salary_amount($value):string {
 if(!is_string($value)||!preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D',$value))throw new DomainException('Gaji pokok tidak valid.');
 return $value;
}
function pf_salary_map():array {return array_column(bo_exec('SELECT person_id,base_salary FROM bo_pf_employee_salary')->fetchAll(),'base_salary','person_id');}
