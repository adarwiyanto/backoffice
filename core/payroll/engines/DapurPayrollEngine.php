<?php
declare(strict_types=1);
require_once __DIR__.'/BelitungPayrollEngine.php';

final class DapurPayrollEngine {
 public function calculate(array $draft, array $source): array {
  if ($draft['month'] !== $source['month']) throw new DomainException('Periode Dapur berbeda.');
  $sales = $source['sales'] ?? ['net'=>0, 'daily'=>[], 'groups'=>[]];
  $specialSales = $special = 0;
  foreach ($sales['groups'] as $key=>&$group) {
   $rate = $key === pf_key('Kemasan') ? null : ($draft['special_rates'][$key] ?? null);
   $group['rate'] = $rate;
   $group['incentive'] = (int)round($group['sales'] * ($rate ?? 0) / 100);
   if ($rate !== null) $specialSales += $group['sales'];
   $special += $group['incentive'];
  }
  unset($group);
  $regular = $sales['net'] - $specialSales;
  $budget = (int)round($regular * ($draft['budget_rate'] ?? 0) / 100);
  $admin = (int)round($regular * ($draft['admin_rate'] ?? 0) / 100);
  $totals = ['base'=>0, 'daily_worker'=>0, 'overtime'=>0];
  foreach ($draft['daily_workers'] ?? [] as $worker) {
   $totals['daily_worker'] += (int)round(100 * $worker['amount']);
  }
  $scoreTotal = 0.0;
  $rows = [];
  foreach ($draft['people'] as $id => $employee) {
   $assignment = $employee['assignment_id'];
   $key = 'assignment:'.$assignment;
   $dates = array_keys($source['leave']['effective_dates'][$key] ?? []);
   sort($dates);
   $absentSales = 0;
   foreach ($dates as $date) {
    $absentSales += $sales['daily'][$date] ?? 0;
   }
   $coefficient = isset($source['leave']) && (!$dates || $sales['net'] > 0)
    ? ($dates ? max(0, min(1, 1 - $absentSales / $sales['net'])) : 1.0)
    : null;
   $score = $source['kpi'][$id] ?? 0;
   $scoreTotal += $score;
   $components = $employee['components'] ?? [];
   $base = (int)round(100 * (float)($employee['base_salary'] ?? 0));
   $dailyWorker = (int)round(100 * ($components['daily_worker'] ?? 0));
   $overtime = (int)round(100 * ($components['overtime'] ?? 0));
   $deductions = (int)round(100 * array_sum(array_intersect_key($components, array_flip(['penalty','loan','bpjs','bpjs_tk','tax']))));
   $totals['base'] += $base;
   $totals['daily_worker'] += $dailyWorker;
   $totals['overtime'] += $overtime;
   $rows[$id] = [
    'kpi' => $score, 'coefficient' => $coefficient, 'effective' => $score * ($coefficient ?? 0),
    'absence_dates' => $dates, 'fixed_take_home' => $base + $dailyWorker + $overtime - $deductions,
   ];
  }
  $remaining = $budget - array_sum($totals);
  $pool = max(0, $remaining);
  $paid = 0;
  $specialShares = BelitungPayrollEngine::allocate($special, array_fill_keys(array_keys($rows), 1));
  $adminShares = BelitungPayrollEngine::allocate($admin, array_fill_keys(
   array_keys(array_intersect_key($rows, $draft['admin_shares'] ?? [])), 1
  ));
  // Keep the original points as denominator so absence reduces the employee's payout once.
  foreach ($rows as $id=>&$row) {
   $row['incentive'] = $scoreTotal > 0 ? min($pool - $paid, (int)floor($pool * $row['effective'] / $scoreTotal + 1e-7)) : 0;
   $paid += $row['incentive'];
   $row['special'] = $specialShares[$id] ?? 0;
   $row['admin'] = $adminShares[$id] ?? 0;
   $row['thp'] = $row['fixed_take_home'] + $row['incentive'] + $row['special'] + $row['admin'];
  }
  unset($row);
  return [
   'sales'=>$sales, 'regular'=>$regular, 'special_sales'=>$specialSales, 'special'=>$special,
   'admin'=>$admin, 'unallocated_admin'=>$admin-array_sum($adminShares),
   'budget'=>$budget, 'remaining'=>$remaining, 'unallocated'=>$pool-$paid,
   'totals' => $totals, 'rows' => $rows,
  ];
 }
}
