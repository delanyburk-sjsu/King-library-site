<?php
/**
 * Finance Tracker: a single self-submitting PHP application.
 * The page posts back to itself and keeps history in transactions.txt
 * (one JSON record per line), created automatically on first run.
 */
session_start();

define('DATA_FILE', __DIR__ . '/transactions.txt');
const TYPES = ['Income', 'Expense'];

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

// Money is handled as whole cents to avoid floating point rounding errors.
function money($cents) { return ($cents < 0 ? '-$' : '$') . number_format(abs($cents) / 100, 2); }

function readTransactions() {
    if (!is_readable(DATA_FILE)) return [];
    $fp = fopen(DATA_FILE, 'r');
    if (!$fp) return [];
    flock($fp, LOCK_SH);
    $rows = [];
    while (($line = fgets($fp)) !== false) {
        $r = json_decode($line, true);
        if (is_array($r) && isset($r['id'], $r['type'], $r['date'], $r['cents'], $r['description'])) {
            $rows[] = $r;
        }
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    return $rows;
}

function addTransaction($record) {
    $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    return @file_put_contents(DATA_FILE, $line, FILE_APPEND | LOCK_EX) !== false;
}

function deleteTransaction($id) {
    $fp = @fopen(DATA_FILE, 'c+');
    if (!$fp) return false;
    flock($fp, LOCK_EX);
    $keep = '';
    $found = false;
    while (($line = fgets($fp)) !== false) {
        $r = json_decode($line, true);
        if (is_array($r) && ($r['id'] ?? '') === $id) { $found = true; continue; }
        $keep .= $line;
    }
    if ($found) {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, $keep);
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    return $found;
}

// Create the history file the first time the app is opened.
$fileError = !file_exists(DATA_FILE) && @file_put_contents(DATA_FILE, '', LOCK_EX) === false;

if (empty($_SESSION['token'])) $_SESSION['token'] = bin2hex(random_bytes(32));

$errors = [];
$old = ['type' => 'Income', 'date' => '', 'amount' => '', 'description' => ''];

// ---------- Handle form submissions (the page calls itself) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $post = function ($k) { return is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : ''; };

    if (!hash_equals($_SESSION['token'], $post('token'))) {
        $errors[] = 'Your session expired. Please try again.';
    } elseif ($post('action') === 'delete') {
        $ok = deleteTransaction($post('id'));
        $_SESSION['flash'] = $ok ? 'Transaction deleted.' : 'That transaction could not be deleted.';
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit;
    } else {
        foreach ($old as $k => $v) $old[$k] = $post($k);

        if (!in_array($old['type'], TYPES, true)) $errors[] = 'Choose Income or Expense.';

        $d = DateTime::createFromFormat('!Y-m-d', $old['date']);
        if (!$d || $d->format('Y-m-d') !== $old['date']) $errors[] = 'Enter a valid date.';

        $amount = str_replace([',', '$'], '', $old['amount']);
        if (!preg_match('/^(\d{1,10}(\.\d{0,2})?|\.\d{1,2})$/', $amount) || (float)$amount <= 0) {
            $errors[] = 'Enter an amount greater than 0 with no more than 2 decimal places.';
        }

        if ($old['description'] === '') $errors[] = 'Enter a description.';
        elseif (strlen($old['description']) > 400) $errors[] = 'The description is too long.';

        if (!$errors) {
            $saved = addTransaction([
                'id'          => bin2hex(random_bytes(8)),
                'type'        => $old['type'],
                'date'        => $old['date'],
                'cents'       => (int)round((float)$amount * 100),
                'description' => $old['description'],
            ]);
            if ($saved) {
                // Redirect so that refreshing the page does not add a duplicate.
                $_SESSION['flash'] = 'Transaction saved.';
                header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
                exit;
            }
            $errors[] = 'Could not write to transactions.txt. Check the folder permissions.';
        }
    }
}

if ($fileError) $errors[] = 'Could not create transactions.txt. Make this folder writable by the web server.';

$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

// ---------- Load history and total it ----------
$transactions = readTransactions();
$income = $expense = 0;
foreach ($transactions as $t) {
    if ($t['type'] === 'Income') $income += $t['cents'];
    else $expense += $t['cents'];
}
$balance = $income - $expense;

// Newest first; entries with the same date show the latest addition first.
$transactions = array_reverse($transactions);
usort($transactions, function ($a, $b) { return strcmp($b['date'], $a['date']); });
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Finance Tracker</title>
<style>
  :root { --blue:#2563eb; --navy:#1e1b4b; --purple:#7c3aed; --lav:#f3f0ff; --line:#ddd6fe; }
  * { box-sizing: border-box; }
  body { margin:0; min-height:100vh; padding:32px 16px; color:var(--navy);
         font-family:"Segoe UI",system-ui,sans-serif;
         background:linear-gradient(135deg,#1e3a8a,#4c1d95 60%,#7c3aed) fixed; }
  main { max-width:960px; margin:auto; }
  h1 { color:#fff; text-align:center; margin:0 0 24px; font-size:2.2rem; }
  h2 { margin:0 0 16px; font-size:1.25rem; color:#5b21b6; }
  .card { background:#fff; border-radius:16px; padding:24px; margin-bottom:20px;
          box-shadow:0 10px 30px rgba(15,10,60,.3); }
  .balance { text-align:center; color:#fff; border:1px solid rgba(255,255,255,.35);
             background:linear-gradient(120deg,var(--blue),var(--purple)); }
  .balance .big { font-size:3rem; font-weight:700; margin:4px 0 16px; overflow-wrap:anywhere; }
  .totals { display:flex; gap:12px; flex-wrap:wrap; justify-content:center; }
  .totals div { background:rgba(255,255,255,.16); border-radius:10px; padding:10px 24px; }
  .totals strong { display:block; font-size:1.3rem; }
  form.entry { display:grid; grid-template-columns:repeat(3,1fr); gap:14px; }
  label { display:block; font-weight:600; font-size:.9rem; }
  input, select { width:100%; margin-top:6px; padding:11px; font:inherit; color:inherit;
                  border:2px solid var(--line); border-radius:8px; background:#fff; }
  input:focus, select:focus { outline:none; border-color:var(--purple); box-shadow:0 0 0 3px #ede9fe; }
  .wide { grid-column:1 / -1; }
  button { font:inherit; font-weight:600; cursor:pointer; border:0; border-radius:8px; }
  .add { padding:13px; color:#fff; background:linear-gradient(90deg,var(--blue),var(--purple)); }
  .add:hover { filter:brightness(1.12); }
  .msg { padding:12px 16px; border-radius:10px; margin-bottom:20px; background:#dbeafe; }
  .msg.error { background:#fae8ff; border:2px solid #a21caf; color:#701a75; }
  .toolbar { display:flex; gap:12px; margin-bottom:14px; flex-wrap:wrap; }
  .toolbar input { flex:2 1 220px; width:auto; }
  .toolbar select { flex:1 1 140px; width:auto; }
  .scroll { overflow-x:auto; }
  table { width:100%; border-collapse:collapse; }
  th { background:linear-gradient(#4338ca,#4338ca); color:#fff; text-align:left; padding:12px; }
  td { padding:12px; border-bottom:1px solid var(--line); }
  tbody tr:nth-child(even) { background:var(--lav); }
  tbody tr:hover { background:#e0e7ff; }
  .num { text-align:right; white-space:nowrap; }
  .date { white-space:nowrap; }
  .desc { overflow-wrap:anywhere; min-width:160px; }
  .badge { padding:4px 12px; border-radius:20px; font-size:.82rem; font-weight:700; }
  .Income { background:#dbeafe; color:#1d4ed8; }
  .Expense { background:#ede9fe; color:#6d28d9; }
  .amt-Income { color:#1d4ed8; font-weight:700; }
  .amt-Expense { color:#6d28d9; font-weight:700; }
  .del { background:none; color:#6d28d9; border:1px solid #c4b5fd; padding:5px 10px; }
  .del:hover { background:#6d28d9; color:#fff; }
  .empty { text-align:center; color:#6b7280; padding:24px; }
  @media (max-width:640px) { form.entry { grid-template-columns:1fr; } .balance .big { font-size:2.2rem; } }
</style>
</head>
<body>
<main>
  <h1>&#128176; Finance Tracker</h1>

  <section class="card balance">
    <div>Current Balance</div>
    <div class="big"><?= h(money($balance)) ?></div>
    <div class="totals">
      <div>Total Income<strong><?= h(money($income)) ?></strong></div>
      <div>Total Expenses<strong><?= h(money($expense)) ?></strong></div>
    </div>
  </section>

  <?php if ($flash): ?><div class="msg" id="flash" role="status"><?= h($flash) ?></div><?php endif; ?>
  <?php if ($errors): ?>
    <div class="msg error" role="alert"><?php foreach ($errors as $e): ?><div><?= h($e) ?></div><?php endforeach; ?></div>
  <?php endif; ?>

  <section class="card">
    <h2>Add a Transaction</h2>
    <form class="entry" method="post" action="">
      <input type="hidden" name="token" value="<?= h($_SESSION['token']) ?>">
      <input type="hidden" name="action" value="add">
      <label>Transaction Type
        <select name="type" required>
          <?php foreach (TYPES as $type): ?>
            <option<?= $old['type'] === $type ? ' selected' : '' ?>><?= h($type) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Date
        <input type="date" name="date" id="date" value="<?= h($old['date']) ?>" required>
      </label>
      <label>Amount ($)
        <input type="number" name="amount" step="0.01" min="0.01" max="9999999999.99" placeholder="0.00" value="<?= h($old['amount']) ?>" required>
      </label>
      <label class="wide">Description
        <input type="text" name="description" maxlength="100" placeholder="e.g., Paycheck, groceries, rent" value="<?= h($old['description']) ?>" required>
      </label>
      <button class="add wide" type="submit">Add Transaction</button>
    </form>
  </section>

  <section class="card">
    <h2>Transaction History</h2>
    <?php if (!$transactions): ?>
      <p class="empty">No transactions yet. Add your first one above.</p>
    <?php else: ?>
      <div class="toolbar">
        <input type="search" id="search" placeholder="Search description or date (YYYY-MM-DD)" aria-label="Search">
        <select id="filter" aria-label="Filter by type">
          <option value="">All types</option><option>Income</option><option>Expense</option>
        </select>
      </div>
      <div class="scroll">
        <table>
          <thead><tr><th>Date</th><th>Type</th><th>Description</th><th class="num">Amount</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($transactions as $t): $type = $t['type'] === 'Income' ? 'Income' : 'Expense'; ?>
            <tr data-type="<?= $type ?>" data-search="<?= h($t['date'] . ' ' . $t['description']) ?>">
              <td class="date"><?= h(date('M j, Y', strtotime($t['date']))) ?></td>
              <td><span class="badge <?= $type ?>"><?= $type ?></span></td>
              <td class="desc"><?= h($t['description']) ?></td>
              <td class="num amt-<?= $type ?>"><?= $type === 'Income' ? '+' : '&minus;' ?><?= h(money($t['cents'])) ?></td>
              <td class="num">
                <form method="post" action="" class="delete-form">
                  <input type="hidden" name="token" value="<?= h($_SESSION['token']) ?>">
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= h($t['id']) ?>">
                  <button class="del" type="submit">Delete</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <p class="empty" id="nomatch" hidden>No matching transactions.</p>
    <?php endif; ?>
  </section>
</main>

<script>
// Default the date field to today in the user's own time zone.
const dateField = document.getElementById('date');
if (!dateField.value) {
  const now = new Date();
  dateField.value = new Date(now - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
}

// Confirm before deleting.
document.querySelectorAll('.delete-form').forEach(form =>
  form.addEventListener('submit', e => {
    if (!confirm('Delete this transaction?')) e.preventDefault();
  }));

// Live search and type filter (the balance always reflects all transactions).
const search = document.getElementById('search');
const filter = document.getElementById('filter');
function applyFilter() {
  const term = search.value.trim().toLowerCase();
  let shown = 0;
  document.querySelectorAll('tbody tr').forEach(row => {
    const match = row.dataset.search.toLowerCase().includes(term)
               && (!filter.value || row.dataset.type === filter.value);
    row.hidden = !match;
    if (match) shown++;
  });
  document.getElementById('nomatch').hidden = shown > 0;
}
if (search) {
  search.addEventListener('input', applyFilter);
  filter.addEventListener('change', applyFilter);
}

// Fade out the success message.
const flash = document.getElementById('flash');
if (flash) setTimeout(() => flash.remove(), 4000);
</script>
</body>
</html>
