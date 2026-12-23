<?php
require 'db.php';

$message = '';
$lastTxn = ($_POST['form'] ?? '') === 'entry' ? ($_POST['txn_id'] ?? '') : '';

// ---------- Add a new customer (INSERT into customers + optional opening balance) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form'] ?? '') === 'customer') {
    $name   = trim($_POST['name'] ?? '');
    $phone  = trim($_POST['phone'] ?? '');
    $limit  = (int) ($_POST['credit_limit'] ?? 5000);
    $oldDue = (int) ($_POST['old_due'] ?? 0);

    if ($name === '') {
        $message = 'Error: customer name is required.';
    } elseif ($phone !== '' && !preg_match('/^[0-9]{10}$/', $phone)) {
        $message = 'Error: phone must be 10 digits.';
    } else {
        $customerId = 'c-' . bin2hex(random_bytes(4));   // unique customer ID
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare('INSERT INTO customers (id, name, phone, credit_limit) VALUES (?, ?, ?, ?)');
            $stmt->execute([$customerId, $name, $phone === '' ? null : $phone, $limit]);

            // Old due is stored as an "opening_balance" ledger entry, never as a balance column.
            if ($oldDue > 0) {
                $op = $pdo->prepare(
                    'INSERT INTO entries (txn_id, type, customer_id, amount, payment_mode, device_id, created_at)
                     VALUES (?, ?, ?, ?, NULL, ?, NOW())'
                );
                $op->execute(['t-' . bin2hex(random_bytes(6)), 'opening_balance', $customerId, $oldDue, 'laptop-demo']);
            }

            $message = "Customer added: $name" . ($oldDue > 0 ? " with old due ₹$oldDue" : '') . '.';
            $log = $pdo->prepare('INSERT INTO audit_log (action, ref_id, summary) VALUES (?, ?, ?)');
            $log->execute(['customer_added', $customerId, $message]);

            $pdo->commit();      // customer + opening balance + audit saved together
        } catch (PDOException $e) {
            $pdo->rollBack();
            $message = 'Error, rolled back: ' . $e->getMessage();
        }
    }
    $lastTxn = '';
}

// ---------- Add an entry (INSERT with prepared statement + transaction) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form'] ?? '') === 'entry') {
    $txnId      = $_POST['txn_id'];
    $customerId = $_POST['customer_id'];
    $type       = $_POST['type'];
    $amount     = (int) $_POST['amount'];
    $mode       = $type === 'payment' ? 'cash' : null;

    try {
        $pdo->beginTransaction();

        // INSERT IGNORE: if txn_id already exists (UNIQUE), the row is skipped -> no duplicate.
        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO entries (txn_id, type, customer_id, amount, payment_mode, device_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())'
        );
        $stmt->execute([$txnId, $type, $customerId, $amount, $mode, 'laptop-demo']);

        if ($stmt->rowCount() === 0) {
            $message = "Duplicate ignored: txn_id $txnId already exists (UNIQUE constraint).";
            $action  = 'duplicate_ignored';
        } else {
            $message = "Saved: $type of ₹$amount (txn_id $txnId).";
            $action  = 'entry_added';
        }

        $log = $pdo->prepare('INSERT INTO audit_log (action, ref_id, summary) VALUES (?, ?, ?)');
        $log->execute([$action, $txnId, $message]);

        $pdo->commit();      // both inserts saved together (atomic)
    } catch (PDOException $e) {
        $pdo->rollBack();    // nothing saved if anything failed
        $message = 'Error, rolled back: ' . $e->getMessage();
    }
}

// ---------- Read data (SELECT) ----------
$balances  = $pdo->query('SELECT * FROM customer_balance ORDER BY due DESC')->fetchAll();
$customers = $pdo->query('SELECT id, name FROM customers ORDER BY name')->fetchAll();
$entries   = $pdo->query(
    'SELECT e.server_seq, e.txn_id, e.type, c.name, e.amount, e.created_at
     FROM entries e JOIN customers c ON c.id = e.customer_id
     ORDER BY e.server_seq DESC LIMIT 10'
)->fetchAll();
$audit     = $pdo->query('SELECT * FROM audit_log ORDER BY id DESC LIMIT 8')->fetchAll();

$newTxn = 't-' . bin2hex(random_bytes(6)); // unique ID for the next entry
function e($v) { return htmlspecialchars((string) $v); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Galla Petti · Database Connectivity Demo</title>
<style>
  body { font-family: Arial, sans-serif; background:#F5E9D3; color:#1B1A2E; margin:0; padding:24px; }
  h1 { color:#5A2318; margin:0 0 4px; } h2 { color:#5A2318; margin-top:28px; }
  .sub { color:#5C4A3F; margin:0 0 16px; }
  .ok { background:#0E5C46; color:#fff; padding:10px 14px; border-radius:6px; }
  .warn { background:#F28C28; color:#1B1A2E; padding:10px 14px; border-radius:6px; }
  table { border-collapse:collapse; width:100%; background:#FBF5EA; }
  th, td { border:1px solid #E6D3B1; padding:8px 10px; text-align:left; }
  th { background:#5A2318; color:#F5E9D3; }
  form { background:#FBF5EA; padding:14px; border-radius:8px; display:flex; gap:10px; flex-wrap:wrap; align-items:center; }
  select, input, button { padding:8px; font-size:15px; }
  button { background:#9B0020; color:#fff; border:none; border-radius:6px; cursor:pointer; }
  .due { color:#9B0020; font-weight:bold; }
</style>
</head>
<body>
<h1>Galla Petti</h1>
<p class="sub">Database connectivity demo · PHP (PDO) ↔ MySQL on WampServer</p>

<?php if ($message): ?>
  <p class="<?= (str_starts_with($message, 'Duplicate') || str_starts_with($message, 'Error')) ? 'warn' : 'ok' ?>"><?= e($message) ?></p>
<?php endif; ?>

<h2>Customer balances (computed from the ledger via a VIEW)</h2>
<table>
  <tr><th>Customer</th><th>Phone</th><th>Due (₹)</th></tr>
  <?php foreach ($balances as $b): ?>
    <tr><td><?= e($b['name']) ?></td><td><?= e($b['phone']) ?></td><td class="due"><?= e($b['due']) ?></td></tr>
  <?php endforeach; ?>
</table>

<h2>Add a new customer (INSERT into customers)</h2>
<form method="post">
  <input type="hidden" name="form" value="customer">
  <input type="text" name="name" placeholder="Customer name" required>
  <input type="text" name="phone" placeholder="Phone (10 digits, optional)" maxlength="10">
  <input type="number" name="credit_limit" min="0" value="5000" title="Credit limit">
  <input type="number" name="old_due" min="0" value="0" title="Old due (optional)">
  <button type="submit">Add customer</button>
</form>
<p class="sub" style="margin-top:6px">Fields: name · phone · credit limit (₹) · old due (₹, saved as an opening_balance entry)</p>

<h2>Add udhaar or payment (INSERT)</h2>
<form method="post">
  <input type="hidden" name="form" value="entry">
  <select name="customer_id">
    <?php foreach ($customers as $c): ?>
      <option value="<?= e($c['id']) ?>"><?= e($c['name']) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="type">
    <option value="credit_sale">Udhaar (credit sale)</option>
    <option value="payment">Payment received</option>
  </select>
  <input type="number" name="amount" min="1" value="100" required>
  <input type="hidden" name="txn_id" value="<?= e($newTxn) ?>">
  <button type="submit">Save (new txn_id)</button>
</form>

<?php if ($lastTxn): ?>
<form method="post" style="margin-top:10px">
  <input type="hidden" name="form" value="entry">
  <span>Send the <b>same</b> txn_id again (<?= e($lastTxn) ?>) to prove no duplicates:</span>
  <input type="hidden" name="txn_id" value="<?= e($lastTxn) ?>">
  <input type="hidden" name="customer_id" value="<?= e($_POST['customer_id'] ?? 'c1') ?>">
  <input type="hidden" name="type" value="<?= e($_POST['type'] ?? 'credit_sale') ?>">
  <input type="hidden" name="amount" value="<?= e($_POST['amount'] ?? 100) ?>">
  <button type="submit">Replay duplicate</button>
</form>
<?php endif; ?>

<h2>Latest ledger entries (SELECT with JOIN)</h2>
<table>
  <tr><th>server_seq</th><th>txn_id</th><th>Type</th><th>Customer</th><th>Amount (₹)</th><th>Time</th></tr>
  <?php foreach ($entries as $r): ?>
    <tr><td><?= e($r['server_seq']) ?></td><td><?= e($r['txn_id']) ?></td><td><?= e($r['type']) ?></td>
        <td><?= e($r['name']) ?></td><td><?= e($r['amount']) ?></td><td><?= e($r['created_at']) ?></td></tr>
  <?php endforeach; ?>
</table>

<h2>Audit log</h2>
<table>
  <tr><th>#</th><th>Time</th><th>Action</th><th>Summary</th></tr>
  <?php foreach ($audit as $a): ?>
    <tr><td><?= e($a['id']) ?></td><td><?= e($a['at']) ?></td><td><?= e($a['action']) ?></td><td><?= e($a['summary']) ?></td></tr>
  <?php endforeach; ?>
</table>
</body>
</html>
