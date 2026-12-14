<?php
require_once __DIR__.'/MonthlyDraft.php';
require_once __DIR__.'/DapurSource.php';
require_once __DIR__.'/PayrollRouter.php';

function pd_read(string $month, bool $lock = false): ?array {
 $row = bo_exec("SELECT payload,version FROM bo_pf_monthly_draft WHERE payroll_month=? AND unit_key='dapur'".($lock?' FOR UPDATE':''), [$month])->fetch();
 return $row ? ['data'=>json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR), 'version'=>(int)$row['version']] : null;
}

function pd_legacy_locked(string $month): bool {
 if (pf_table_exists('bo_pay_unit_state') && bo_exec("SELECT 1 FROM bo_pay_unit_state WHERE payroll_month=? AND unit_key='dapur' AND (locked=1 OR paid=1)", [$month])->fetchColumn()) return true;
 return pf_table_exists('bo_payroll_runs') && pf_table_exists('bo_payroll_items') &&
  (bool)bo_exec("SELECT 1 FROM bo_payroll_runs r JOIN bo_payroll_items i ON i.run_id=r.id WHERE r.payroll_month=? AND r.status IN ('final','paid') AND i.unit_type='dapur' LIMIT 1", [$month])->fetchColumn();
}

function pd_amount($value): string {
 if ($value === null || $value === '') return '0';
 if (!is_string($value) || !preg_match('/^(?:[0-9]+|[0-9]{1,3}(?:\.[0-9]{3})+)(?:,[0-9]{1,2})?$/D', $value)) {
  throw new DomainException('Gunakan format angka Indonesia, misalnya 1.500.000,00.');
 }
 return str_replace(',', '.', str_replace('.', '', $value));
}

function pd_apply(string $month, array $source, array $post): void {
 if (($post['rule_month'] ?? null) !== $month || ($post['unit_key'] ?? null) !== 'dapur') {
  throw new DomainException('Periode atau unit berbeda. Muat ulang halaman.');
 }
 $db = bo_db();
 $db->beginTransaction();
 try {
  $record = pd_read($month, true);
  if ((int)($post['version'] ?? -2) !== ($record['version'] ?? -1)) throw new DomainException('Draft berubah. Muat ulang halaman.');
  if (pd_legacy_locked($month)) throw new DomainException('Arsip penggajian Dapur terkunci.');
  $action = $post['action'] ?? '';
  if ($action === 'save' && ($post['submit_action'] ?? '') === 'calculate') $action = 'calculate';
  $draft = $record['data'] ?? ['month'=>$month,'status'=>'draft','people'=>[],'excluded'=>[]];
  if ((!$record && $action !== 'init') || ($record && $action === 'init')) throw new DomainException('Status draft berubah.');
  if ($draft['status'] === 'locked' && $action !== 'unlock') throw new DomainException('Periode terkunci.');
  $engine = PayrollRouter::engine('dapur');
  switch ($action) {
   case 'init':
   case 'sync':
    if (!isset($source['assignments'], $source['people'], $source['salaries'])) throw new DomainException('Data pegawai Dapur belum tersedia.');
    foreach ($draft['people'] as $id=>$person) {
     if (($source['assignments'][$id]['assignment_id'] ?? null) == $person['assignment_id']) continue;
     if (isset($source['assignments'][$id])) {
      $draft['people'][$id]['assignment_id'] = $source['assignments'][$id]['assignment_id'];
      continue;
     }
     $amount = $person['components']['daily_worker'] ?? 0;
     if ($amount > 0) $draft['daily_workers'][] = ['name'=>$person['name'], 'amount'=>$amount];
     unset($draft['people'][$id], $draft['admin_shares'][$id]);
    }
    pf_sync_people($draft, $source);
    pf_fill_salary($draft, $source);
    break;
   case 'budget':
    $draft['budget_rate'] = pf_rate(pd_amount($post['budget_rate'] ?? null));
    $draft['admin_rate'] = pf_rate(pd_amount($post['admin_rate'] ?? null));
    break;
   case 'admin':
    $draft['admin_shares'] = array_intersect_key(array_fill_keys($post['recipient'] ?? [], true), $draft['people']);
    break;
   case 'categories':
    if (!isset($source['sales'])) throw new DomainException('Omset kategori Dapur belum tersedia.');
    foreach ($source['sales']['groups'] as $key=>$group) {
     unset($draft['special_rates'][$key]);
     if ($key !== pf_key('Kemasan') && isset($post['special'][$key])) {
      $draft['special_rates'][$key] = pf_rate(pd_amount($post['rate'][$key] ?? null));
     }
    }
    break;
   case 'daily_workers':
    foreach ($draft['people'] as $id=>&$person) {
     if (array_key_exists($id, $post['employee_daily'] ?? [])) {
      $person['components']['daily_worker'] = (float)pf_salary_amount(pd_amount($post['employee_daily'][$id]));
     }
    }
    unset($person);
    $workers = [];
    foreach ($post['worker_name'] ?? [] as $index=>$name) {
     if (isset($post['remove_worker'][$index])) continue;
     $name = trim((string)$name);
     $amount = (float)pf_salary_amount(pd_amount($post['worker_amount'][$index] ?? null));
     if ($name === '' && $amount === 0.0) continue;
     if ($name === '' || strlen($name) > 160) throw new DomainException('Isi nama pekerja harian (maksimal 160 byte).');
     $workers[] = ['name'=>$name, 'amount'=>$amount];
    }
    $draft['daily_workers'] = $workers;
    break;
   case 'save':
   case 'calculate':
    $salaries = array_map('pd_amount', $post['base_salary'] ?? []);
    $components = [];
    foreach (array_keys($draft['people']) as $id) {
     foreach (['overtime','penalty','loan','bpjs','bpjs_tk','tax'] as $key) {
      $components[$id][$key] = pf_salary_amount(pd_amount($post['components'][$id][$key] ?? null));
     }
    }
    pf_save_components($draft, ['base_salary'=>$salaries,'components'=>$components]);
    if ($action === 'calculate') {
     $draft['calculation'] = $engine->calculate($draft, $source);
     $draft['status'] = 'calculated';
    }
    break;
   case 'validate':
   case 'lock':
    if ($draft['status'] !== ($action === 'lock' ? 'validated' : 'calculated')) {
     throw new DomainException($action === 'lock' ? 'Validasi hasil dahulu.' : 'Hitung Ulang dahulu.');
    }
    if (!isset($source['sales'], $source['kpi'], $source['assignments'], $source['leave'])) {
     throw new DomainException('Muat ulang data sumber sebelum memvalidasi atau mengunci periode.');
    }
    foreach ($draft['people'] as $id=>$person) {
     if (($source['assignments'][$id]['assignment_id'] ?? null) != $person['assignment_id']) {
      throw new DomainException('Sinkronkan penempatan pegawai sebelum validasi.');
     }
    }
    pf_assert_fresh($draft['calculation'], $engine->calculate($draft, $source));
    $draft['status'] = $action === 'lock' ? 'locked' : 'validated';
    if ($action === 'lock') $draft['finalized_at'] = date('Y-m-d H:i:s');
    break;
   case 'unlock':
    pf_unlock($draft, $post);
    break;
   default:
    throw new DomainException('Aksi tidak valid.');
  }
  if (in_array($action, ['init','sync','budget','save','admin','categories','daily_workers'], true)) {
   $draft['status'] = 'draft';
   unset($draft['calculation']);
  }
  $version = ($record['version'] ?? -1) + 1;
  $payload = json_encode($draft, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
  $uid = (int)(bo_user()['id'] ?? 0);
  if ($record) {
   bo_exec("UPDATE bo_pf_monthly_draft SET payload=?,version=?,updated_by=?,updated_at=NOW() WHERE payroll_month=? AND unit_key='dapur'", [$payload,$version,$uid,$month]);
  } else {
   bo_exec("INSERT INTO bo_pf_monthly_draft(payroll_month,unit_key,payload,version,updated_by,updated_at) VALUES(?,'dapur',?,?,?,NOW())", [$month,$payload,$version,$uid]);
  }
  bo_exec("INSERT INTO bo_pf_monthly_revision(payroll_month,unit_key,version,action_key,payload,changed_by,changed_at) VALUES(?,'dapur',?,?,?,?,NOW())", [$month,$version,$action,$payload,$uid]);
  $db->commit();
 } catch (Throwable $error) {
  if ($db->inTransaction()) $db->rollBack();
  throw $error;
 }
}
