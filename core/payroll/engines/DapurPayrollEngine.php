<?php
declare(strict_types=1);

final class DapurPayrollEngine {
 public function calculate(array $draft, array $source): array {
  if ($draft['month'] !== $source['month'] || !isset($source['sales'], $source['kpi'], $source['assignments'], $source['leave'])) {
   throw new DomainException('Omset, KPI, penempatan, atau jadwal Dapur belum tersedia.');
  }
  if (!isset($draft['budget_rate']) || !$draft['people']) {
   throw new DomainException('Terapkan persentase anggaran dan lengkapi peserta Dapur.');
  }
  $sales = $source['sales'];
  $budget = (int)round($sales['net'] * $draft['budget_rate'] / 100); // cents
  $totals = ['base' => 0, 'daily_worker' => 0, 'overtime' => 0];
  $scoreTotal = 0.0;
  $rows = [];
  foreach ($draft['people'] as $id => $employee) {
   $assignment = $employee['assignment_id'];
   if (($source['assignments'][$id]['assignment_id'] ?? null) != $assignment || !isset($source['kpi'][$id], $employee['base_salary'])) {
    throw new DomainException('Lengkapi KPI, gaji pokok dan penempatan: '.$employee['name']);
   }
   $key = 'assignment:'.$assignment;
   $dates = array_keys($source['leave']['effective_dates'][$key] ?? []);
   sort($dates);
   $absentSales = 0;
   foreach ($dates as $date) {
    $absentSales += $sales['daily'][$date] ?? 0;
   }
   $coefficient = $sales['net'] > 0 ? max(0, 1 - $absentSales / $sales['net']) : 1.0;
   $score = $source['kpi'][$id];
   $scoreTotal += $score;
   $components = $employee['components'] ?? [];
   $base = (int)round(100 * (float)$employee['base_salary']);
   $dailyWorker = (int)round(100 * ($components['daily_worker'] ?? 0));
   $overtime = (int)round(100 * ($components['overtime'] ?? 0));
   $deductions = (int)round(100 * array_sum(array_intersect_key($components, array_flip(['penalty','loan','bpjs','bpjs_tk','tax']))));
   $totals['base'] += $base;
   $totals['daily_worker'] += $dailyWorker;
   $totals['overtime'] += $overtime;
   $rows[$id] = [
    'kpi' => $score, 'coefficient' => $coefficient, 'effective' => $score * $coefficient,
    'absence_dates' => $dates, 'fixed_take_home' => $base + $dailyWorker + $overtime - $deductions,
   ];
  }
  $remaining = $budget - array_sum($totals);
  $pool = max(0, $remaining);
  $paid = 0;
  // Keep the original points as denominator so absence reduces the employee's payout once.
  foreach ($rows as &$row) {
   $row['incentive'] = $scoreTotal > 0 ? min($pool - $paid, (int)floor($pool * $row['effective'] / $scoreTotal + 1e-7)) : 0;
   $paid += $row['incentive'];
   $row['thp'] = $row['fixed_take_home'] + $row['incentive'];
  }
  unset($row);
  return [
   'sales' => $sales, 'budget' => $budget, 'remaining' => $remaining, 'unallocated' => $pool - $paid,
   'totals' => $totals, 'rows' => $rows,
  ];
 }
}
