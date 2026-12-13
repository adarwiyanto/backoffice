<?php
final class PayrollRouter {
 public static function engine(string $unit) {
  if($unit==='dapur'){require_once __DIR__.'/engines/DapurPayrollEngine.php';return new DapurPayrollEngine();}
  if($unit==='bangka'){require_once __DIR__.'/engines/BangkaPayrollEngine.php';return new BangkaPayrollEngine();}
  if($unit!=='belitung')throw new DomainException('Unit belum aktif.');
  require_once __DIR__.'/engines/BelitungPayrollEngine.php';return new BelitungPayrollEngine();
 }
}
