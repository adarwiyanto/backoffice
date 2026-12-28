<?php

require_once __DIR__.'/ApiClient.php';

final class DashboardReads {
  private const PARALLEL = 4;
  private int $deadline;
  private array $results = [];

  public function __construct() {
    $this->deadline = hrtime(true) + 10_000_000_000;
  }

  private function key(array $conn, string $endpoint, array $query): string {
    ksort($query);
    return serialize([
      $conn['id'] ?? null, $conn['system_key'] ?? '', $conn['system_type'] ?? '',
      $conn['base_url'] ?? '', $conn['api_token_encrypted'] ?? '', $endpoint, $query,
    ]);
  }

  public function get(array $conn, string $endpoint, array $query = []): array {
    $this->fetch([[$conn, $endpoint, $query]]);
    return $this->results[$this->key($conn, $endpoint, $query)];
  }

  public function fetch(array $requests): void {
    $pending = [];
    foreach ($requests as [$conn, $endpoint, $query]) {
      $key = $this->key($conn, $endpoint, $query);
      if (!isset($this->results[$key])) $pending[$key] = [$conn, $endpoint, $query];
    }
    foreach (array_chunk($pending, self::PARALLEL, true) as $batch) {
      $retry = $this->run($batch);
      if ($retry && hrtime(true) < $this->deadline) $this->run($retry);
    }
  }

  private function run(array $batch): array {
    $multi = function_exists('curl_multi_init') ? curl_multi_init() : null;
    $active = [];
    $retry = [];
    try {
      foreach ($batch as $key => [$conn, $endpoint, $query]) {
        $timeout = min(4500, (int)(($this->deadline - hrtime(true)) / 1_000_000));
        if ($timeout <= 0 || !function_exists('curl_init')) {
          $this->results[$key] = bo_api_read_error($timeout <= 0 ? 'Batas waktu dashboard tercapai' : 'cURL tidak tersedia');
          continue;
        }
        $handle = bo_api_read_handle($conn, $endpoint, $query, $timeout, true);
        if ($handle === null) {
          $this->results[$key] = bo_api_read_error('Base URL koneksi kosong');
          continue;
        }
        if ($multi !== null && curl_multi_add_handle($multi, $handle) === CURLM_OK) {
          $active[spl_object_id($handle)] = [$handle, $key];
          continue;
        }
        $body = curl_exec($handle);
        if (curl_errno($handle) === CURLE_COULDNT_CONNECT) $retry[$key] = $batch[$key];
        $this->results[$key] = bo_api_read_result($conn, $endpoint, $handle, $body, true);
      }
      if (!$active) return $retry;
      do {
        $status = curl_multi_exec($multi, $running);
        while ($done = curl_multi_info_read($multi)) {
          $handle = $done['handle'];
          $id = spl_object_id($handle);
          [, $key] = $active[$id];
          [$conn, $endpoint] = $batch[$key];
          $body = $done['result'] === CURLE_OK ? curl_multi_getcontent($handle) : false;
          if ($done['result'] === CURLE_COULDNT_CONNECT) $retry[$key] = $batch[$key];
          $this->results[$key] = bo_api_read_result($conn, $endpoint, $handle, $body ?? false, true);
          curl_multi_remove_handle($multi, $handle);
          unset($active[$id]);
        }
        if ($running && $status === CURLM_OK && curl_multi_select($multi, 0.1) === -1) usleep(1000);
      } while ($running && $status === CURLM_OK && hrtime(true) < $this->deadline);
    } finally {
      foreach ($active as [$handle, $key]) {
        [$conn, $endpoint] = $batch[$key];
        $this->results[$key] = bo_api_read_result($conn, $endpoint, $handle, false, true);
        curl_multi_remove_handle($multi, $handle);
      }
      if ($multi !== null) curl_multi_close($multi);
    }
    return $retry;
  }
}
