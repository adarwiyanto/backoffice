<?php
declare(strict_types=1);
/** Dedicated Belitung engine: monthly input summary; salary calculation remains disabled. */
require_once __DIR__.'/../MonthlyDraft.php';
final class BelitungPayrollEngine {
    public function categorySummary(array $draft,array $sources): array { return pf_category_totals($draft,$sources); }
    public function kpiScore(array $draft,string $employeeId): ?float { return pf_score($draft,$employeeId); }
    public function calculate(array $input): array {
        throw new LogicException('Rumus penggajian Belitung belum diaktifkan.');
    }
}
