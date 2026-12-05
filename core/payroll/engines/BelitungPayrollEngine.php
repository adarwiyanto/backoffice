<?php
declare(strict_types=1);
/** Dedicated Belitung engine. No salary rules are authorized in foundation phase. */
final class BelitungPayrollEngine {
    public function calculate(array $input): array {
        throw new LogicException('Rumus penggajian Belitung belum diaktifkan.');
    }
}
