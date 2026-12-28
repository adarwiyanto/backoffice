<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../core/AdenaPgkSalesReader.php';

function pgk_check(bool $condition, string $label): void {
 if (!$condition) throw new RuntimeException($label);
 echo "PASS $label\n";
}

pgk_check(AdenaPgkSalesReader::supports(['base_url'=>'https://adenapgk.com/']), 'PGK pairing uses its reader');
pgk_check(!AdenaPgkSalesReader::supports(['base_url'=>'https://adena.co.id']), 'Belitung keeps its reader');
pgk_check(!AdenaPgkSalesReader::supports(['base_url'=>'https://dapur.adena.co.id']), 'Dapur keeps its reader');

$day = '2026-12-10';
$payload = [
 'start_date'=>$day, 'end_date'=>$day,
 'pagination'=>['total'=>2, 'offset'=>0, 'has_more'=>true],
 'rows'=>[['date'=>'2026-12-09 09:00:00', 'total'=>12000, 'items'=>[]]],
];
$page = AdenaPgkSalesReader::transactionPage($payload, $day, $day, 0, 1);
pgk_check($page['rows'] === [] && $page['pagination']['has_more'], 'earlier sale is hidden while next source page remains available');
$payload['pagination'] = ['total'=>2, 'offset'=>1, 'has_more'=>false];
$payload['rows'][0]['date'] = $day.' 23:59:59';
$page = AdenaPgkSalesReader::transactionPage($payload, $day, $day, 1, 1);
pgk_check($page['rows'] === $payload['rows'], 'next page retains sales through the end of the requested day');

$source = range(1, 230);
$requests = [];
$read = static function (array $connection, string $start, string $end, int $offset, int $limit) use (&$requests, &$source): array {
 $requests[] = [$offset, $limit];
 return [
  'rows'=>array_slice($source, $offset, $limit),
  'pagination'=>['total'=>count($source), 'offset'=>$offset, 'has_more'=>$offset + $limit < count($source)],
 ];
};
$first = AdenaPgkSalesReader::newestTransactions([], $day, $day, 0, 100, $read);
pgk_check($requests === [[0, 1], [130, 100]] && $first['rows'] === range(230, 131) && $first['pagination']['has_more'],
 'the first page reads the newest 100 of 230 PGK transactions');
$second = AdenaPgkSalesReader::newestTransactions([], $day, $day, 100, 100, $read);
$third = AdenaPgkSalesReader::newestTransactions([], $day, $day, 200, 100, $read);
pgk_check($second['rows'] === range(130, 31) && $second['pagination']['offset'] === 100
 && $third['rows'] === range(30, 1) && !$third['pagination']['has_more'],
 'earlier pages cover the remaining transactions without overlap');
$pastEnd = AdenaPgkSalesReader::newestTransactions([], $day, $day, 300, 100, $read);
pgk_check($pastEnd['rows'] === [] && !$pastEnd['pagination']['has_more'], 'offset past the last page stays empty');
$source = [1];
$requests = [];
$single = AdenaPgkSalesReader::newestTransactions([], $day, $day, 0, 100, $read);
pgk_check($single['rows'] === [1] && $requests === [[0, 1]] && !$single['pagination']['has_more'],
 'one transaction needs only the initial request');

$daily = [
 'month'=>'2026-12', 'net_sales'=>10000,
 'rows'=>[['date'=>$day, 'transactions'=>1, 'net_sales'=>10000]],
 'products'=>[['product_id'=>1, 'omzet'=>10000]],
];
pgk_check(AdenaPgkSalesReader::dailyPayload($daily, '2026-12') === $daily, 'daily totals and products are preserved');
$daily['net_sales'] = 12000;
try {
 AdenaPgkSalesReader::dailyPayload($daily, '2026-12');
} catch (DomainException $exception) {
 echo "PASS inconsistent daily summary is rejected\n";
 exit(0);
}
throw new RuntimeException('Inconsistent daily summary was accepted');
