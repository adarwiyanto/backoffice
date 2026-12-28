<?php
require_once __DIR__.'/ProductCatalog.php';

final class AdenaPgkSalesReader {
 public static function supports(array $connection): bool {
  return strcasecmp(rtrim((string)($connection['base_url'] ?? ''), '/'), pc_targets()['bangka']['url']) === 0;
 }

 public static function transactions(array $connection, string $start, string $end, int $offset, int $limit): array {
  $data = pc_api($connection, 'sales_list', [
   'start_date'=>$start, 'end_date'=>$end, 'paged'=>1, 'limit'=>$limit, 'offset'=>$offset,
  ])['data'];
  $page = self::transactionPage($data, $start, $end, $offset, $limit);
  $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
  if ($offset === 0 && !$page['rows'] && !$page['pagination']['has_more'] && $start <= $today && $today <= $end) {
   $dashboard = bo_api_request_connection($connection, 'api/backoffice/dashboard_summary.php', ['month'=>substr($today, 0, 7)]);
   if (!empty($dashboard['ok']) && ($dashboard['data']['period']['today'] ?? null) === $today
       && ($dashboard['data']['transactions_today'] ?? 0) > 0) {
    throw new DomainException('Dashboard AdenaPGK mencatat penjualan hari ini, tetapi daftar transaksi API kosong.');
   }
  }
  return $page;
 }

 public static function newestTransactions(
  array $connection, string $start, string $end, int $offset, int $limit,
  ?callable $read = null
 ): array {
  $read ??= [self::class, 'transactions'];
  $page = $read($connection, $start, $end, 0, 1);
  $total = $page['pagination']['total'];
  $size = min($limit, max(0, $total - $offset));
  if ($size === 0) {
   $page['rows'] = [];
  } elseif ($total > 1) {
   // The PGK API slices the oldest-first list. Address the page from the end.
   $sourceOffset = $total - $offset - $size;
   $page = $read($connection, $start, $end, $sourceOffset, $size);
   if ($page['pagination']['total'] !== $total) {
    throw new DomainException('Jumlah transaksi AdenaPGK berubah saat dibaca. Muat ulang penjualan.');
   }
   $page['rows'] = array_reverse($page['rows']);
  }
  $page['pagination']['offset'] = $offset;
  $page['pagination']['has_more'] = $offset + $size < $total;
  return $page;
 }

 public static function daily(array $connection, string $month): array {
  return self::dailyPayload(pc_api($connection, 'payroll_daily', ['month'=>$month])['data'], $month);
 }

 public static function transactionPage(array $data, string $start, string $end, int $offset, int $limit): array {
  $page = $data['pagination'] ?? [];
  $rows = $data['rows'] ?? null;
  $total = $page['total'] ?? null;
  if (($data['start_date'] ?? null) !== $start || ($data['end_date'] ?? null) !== $end
      || !is_int($total) || $total < 0 || ($page['offset'] ?? null) !== $offset
      || !is_bool($page['has_more'] ?? null) || !is_array($rows)
      || count($rows) !== min($limit, max(0, $total - $offset))
      || $page['has_more'] !== ($offset + count($rows) < $total)) {
   throw new DomainException('Halaman transaksi AdenaPGK tidak lengkap atau periodenya berbeda.');
  }

  $visible = [];
  foreach ($rows as $row) {
   $timestamp = $row['date'] ?? null;
   $date = is_string($timestamp) ? substr($timestamp, 0, 10) : '';
   if (!self::validDate($date) || !self::number($row['total'] ?? null) || !is_array($row['items'] ?? null)) {
    throw new DomainException('Data transaksi AdenaPGK tidak valid.');
   }
   // PGK can include older sales in this page when their returns fall in the requested range.
   if ($date < $start || $date > $end) continue;
   $visible[] = $row;
  }
  // Pagination refers to the source rows, including entries skipped above.
  $data['rows'] = $visible;
  return $data;
 }

 public static function dailyPayload(array $data, string $month): array {
  if (($data['month'] ?? null) !== $month || !is_array($data['rows'] ?? null)
      || !is_array($data['products'] ?? null) || !self::number($data['net_sales'] ?? null)
      || ($data['status'] ?? 'ok') !== 'ok') {
   throw new DomainException('Rekap harian AdenaPGK tidak valid.');
  }
  $total = 0.0;
  foreach ($data['rows'] as $row) {
   if (!self::number($row['net_sales'] ?? null)
       || !is_int($row['transactions'] ?? null) || $row['transactions'] < 0) {
    throw new DomainException('Omset atau jumlah transaksi harian AdenaPGK tidak valid.');
   }
   $total += (float)$row['net_sales'];
  }
  foreach ($data['products'] as $product) {
   if (!is_int($product['product_id'] ?? null) || !self::number($product['omzet'] ?? null)) {
    throw new DomainException('Omset per produk AdenaPGK tidak valid.');
   }
  }
  if (abs($total - (float)$data['net_sales']) > .01) {
   throw new DomainException('Total omset harian AdenaPGK berbeda dari ringkasan API.');
  }
  return $data;
 }

 private static function validDate(string $date): bool {
  $value = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
  return $value && $value->format('Y-m-d') === $date;
 }

 private static function number($value): bool {
  return is_numeric($value) && is_finite((float)$value);
 }
}
