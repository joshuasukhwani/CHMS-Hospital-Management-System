<?php
/**
 * Module 10: Medicine Inventory. Stock changes go through adjust_stock() (row lock; a missing medicine or a removal
 * below zero changes nothing and says so).
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('medicines.view');

const FORMS = ['Tablet', 'Capsule', 'Syrup', 'Suspension', 'Injection', 'Nebule', 'Ointment', 'Sachet', 'Other'];
$action = get('action', 'list');
$id = int_param('id');
$errors = [];

if (is_post()) {
    verify_csrf();
    require_perm('medicines.manage');
    $op = post('op');

    if ($op === 'stock') {
        $qty = filter_var(post('qty'), FILTER_VALIDATE_INT);
        try {
            if ($qty === false) throw new WorkflowError('Enter a whole number, e.g. 100 to receive or -5 to remove.', 422);
            [$before, $after] = adjust_stock($id, $qty, post('reason'));
            flash('success', sprintf('Stock updated: %d → %d.', $before, $after));
        } catch (WorkflowError $e) {
            flash('error', $e->getMessage());
        }
        redirect('medicines.php' . qs(['id' => null]));
    }

    if ($op === 'save') {
        $v = new Validator($_POST);
        $v->required('generic_name', 'Generic name')->max('generic_name', 100)->max('brand_name', 100)
          ->required('dosage_form', 'Dosage form')->in('dosage_form', FORMS)->required('strength')->max('strength', 40)
          ->required('unit_price', 'Unit price')->numeric('unit_price', 0, 100000)
          ->required('reorder_level', 'Reorder level')->integer('reorder_level', 0)->date('expiry_date');
        if (!$id) { $v->required('stock_qty', 'Opening stock')->integer('stock_qty', 0); }
        if ($id && !val('SELECT 1 FROM medicines WHERE medicine_id = ?', [$id])) { flash('error', 'Medicine not found.'); redirect('medicines.php'); }
        if ($v->fails()) {
            $errors = $v->errors;
            $action = $id ? 'edit' : 'new';
        } else {
            try {
                $data = [post('generic_name'), nullable(post('brand_name')), post('dosage_form'), post('strength'), post('unit_price'),
                         post('reorder_level'), nullable(post('expiry_date')), post('is_active') === '1' ? 1 : 0];
                if ($id) {
                    $data[] = $id;
                    q('UPDATE medicines SET generic_name=?, brand_name=?, dosage_form=?, strength=?, unit_price=?, reorder_level=?, expiry_date=?, is_active=? WHERE medicine_id=?', $data);
                    audit_log('UPDATE', 'medicines', $id, 'Medicine details updated');
                } else {
                    $data[] = post('stock_qty');
                    q('INSERT INTO medicines (generic_name, brand_name, dosage_form, strength, unit_price, reorder_level, expiry_date, is_active, stock_qty) VALUES (?,?,?,?,?,?,?,?,?)', $data);
                    audit_log('CREATE', 'medicines', db()->lastInsertId(), 'Medicine added: ' . post('generic_name'));
                }
                flash('success', 'Medicine saved.');
                redirect('medicines.php');
            } catch (PDOException $e) {
                $errors['generic_name'] = db_error_message($e);
                $action = $id ? 'edit' : 'new';
            }
        }
    }
}

if (($action === 'new' || $action === 'edit') && can('medicines.manage')) {
    $m = $id ? row('SELECT * FROM medicines WHERE medicine_id = ?', [$id]) : ['is_active' => 1];
    if (!$m) { flash('error', 'Medicine not found.'); redirect('medicines.php'); }
    $f = fn($k, $d = '') => e(old($k, $m[$k] ?? $d));
    render_header($id ? 'Edit medicine' : 'Add a medicine', '', ['back' => ['Medicine inventory', 'medicines.php'], 'sub' => $id ? 'Stock is changed with “Adjust stock” on the inventory list, so every change has a reason.' : '']);
    ?>
    <form method="post" class="panel js-validate" novalidate>
      <?= csrf_field() ?><input type="hidden" name="op" value="save">
      <?php if ($errors): ?><div class="alert alert-error" role="alert"><?= icon('alert') ?><div><strong>Not saved.</strong> Correct the highlighted fields.</div></div><?php endif; ?>
      <div class="form-grid">
        <label>Generic name *<input name="generic_name" required maxlength="100" value="<?= $f('generic_name') ?>"><?= field_error($errors, 'generic_name') ?></label>
        <label>Brand name<input name="brand_name" maxlength="100" value="<?= $f('brand_name') ?>"></label>
        <label>Dosage form *<select name="dosage_form" required><?= enum_options(FORMS, old('dosage_form', $m['dosage_form'] ?? ''), '— Select —') ?></select><?= field_error($errors, 'dosage_form') ?></label>
        <label>Strength *<input name="strength" required maxlength="40" placeholder="500 mg" value="<?= $f('strength') ?>"><?= field_error($errors, 'strength') ?></label>
        <label>Unit price (₱) *<input type="number" step="0.01" min="0" name="unit_price" required value="<?= $f('unit_price') ?>"><?= field_error($errors, 'unit_price') ?></label>
        <?php if (!$id): ?><label>Opening stock *<input type="number" min="0" name="stock_qty" required value="<?= $f('stock_qty', '0') ?>"><?= field_error($errors, 'stock_qty') ?></label><?php endif; ?>
        <label>Reorder level *<input type="number" min="0" name="reorder_level" required value="<?= $f('reorder_level', '20') ?>"><?= field_error($errors, 'reorder_level') ?></label>
        <label>Expiry date<input type="date" name="expiry_date" value="<?= $f('expiry_date') ?>"><?= field_error($errors, 'expiry_date') ?></label>
        <label class="check"><input type="checkbox" name="is_active" value="1"<?= checked((bool) old('is_active', $m['is_active'] ?? 1)) ?>> Active (can be prescribed)</label>
      </div>
      <div class="form-actions"><button class="btn btn-primary" type="submit">Save medicine</button><a class="btn" href="<?= e(url('medicines.php')) ?>">Cancel</a></div>
    </form>
    <?php render_footer();
    exit;
}

$params = [];
$where = ['1=1'];
$low = get('low') === '1';
$exp = get('expiring') === '1';
if ($low) { $where[] = 'stock_qty <= reorder_level AND is_active = 1'; }
if ($exp) { $where[] = 'expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)'; }
if (get('q') !== '') { $where[] = '(generic_name LIKE ? OR brand_name LIKE ?)'; $params[] = '%' . get('q') . '%'; $params[] = '%' . get('q') . '%'; }
[$orderBy, $sortControl] = list_sort([
    'name' => ['Medicine', ['generic_name', 'strength'], 'text'],
    'price' => ['Price', 'unit_price', 'number'],
    'stock' => ['Stock', 'stock_qty', 'number'],
    'expiry' => ['Expiry', 'expiry_date', 'schedule'],
    'form' => ['Form', 'dosage_form', 'text'],
], 'medicine_id');
$list = rows('SELECT * FROM medicines WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $orderBy, $params);
render_header('Medicine inventory', '', ['sub' => 'Stock as of ' . date('M j, Y g:i A') . '. Amber rows are at or below their reorder level.',
    'actions' => can('medicines.manage') ? '<a class="btn btn-primary" href="' . e(url('medicines.php?action=new')) . '">' . icon('plus') . 'Add medicine</a>' : '']);
?>
<?= filter_panel(['q' => get('q') !== '' ? '“' . get('q') . '”' : '', 'low' => $low ? 'Low stock' : '', 'expiring' => $exp ? 'Expiring ≤ 90 days' : '']) ?>
<form method="get" class="toolbar" role="search" aria-label="Filter medicines">
  <div class="filters">
    <label>Medicine<input type="search" name="q" value="<?= e(get('q')) ?>" placeholder="Generic or brand name"></label>
    <label class="check"><input type="checkbox" name="low" value="1"<?= checked($low) ?>> At or below reorder level</label>
    <label class="check"><input type="checkbox" name="expiring" value="1"<?= checked($exp) ?>> Expiring within 90 days</label>
    <?= $sortControl ?>
    <button class="btn" type="submit">Apply</button>
  </div>
</form>
</details>
<?= filter_chips(['q' => get('q') !== '' ? '“' . get('q') . '”' : '', 'low' => $low ? 'Low stock' : '', 'expiring' => $exp ? 'Expiring ≤ 90 days' : ''], 'medicines.php') ?>
<section class="panel">
  <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Medicine</th><th scope="col">Form</th><th scope="col" class="num">Price</th><th scope="col" class="num">Stock</th><th scope="col" class="num">Reorder at</th><th scope="col">Expiry</th><th scope="col">Status</th><?= can('medicines.manage') ? '<th scope="col">Adjust stock</th>' : '' ?></tr></thead><tbody>
  <?php foreach ($list as $m):
      $isLow = $m['stock_qty'] <= $m['reorder_level'];
      $isExp = $m['expiry_date'] && strtotime($m['expiry_date']) <= strtotime('+90 days'); ?>
    <tr<?= $isLow && $m['is_active'] ? ' class="row-alert"' : '' ?>><td data-label="Medicine"><strong><?= e($m['generic_name']) ?></strong> <?= e($m['strength']) ?><span class="sub"><?= e($m['brand_name'] ?: '') ?></span></td><td data-label="Form"><?= e($m['dosage_form']) ?></td>
      <td data-label="Price" class="num"><?= money($m['unit_price']) ?></td>
      <td data-label="Stock" class="num"><strong><?= (int) $m['stock_qty'] ?></strong><?= $isLow ? ' <span class="text-warn small">reorder</span>' : '' ?></td>
      <td data-label="Reorder at" class="num"><?= (int) $m['reorder_level'] ?></td>
      <td data-label="Expiry" class="<?= $isExp ? 'text-danger' : '' ?>"><?= e(fmt_date($m['expiry_date'])) ?><?= $isExp ? ' <span class="small">(soon)</span>' : '' ?></td>
      <td data-label="Status"><?= badge($m['is_active'] ? 'Active' : 'Inactive') ?></td>
      <?php if (can('medicines.manage')): ?>
      <td class="actions-cell"><form method="post" action="<?= e(url('medicines.php' . qs(['id' => $m['medicine_id']]))) ?>" class="inline-form compact js-validate" novalidate>
          <?= csrf_field() ?><input type="hidden" name="op" value="stock">
          <label class="sr-only" for="q<?= (int) $m['medicine_id'] ?>">Quantity to add or remove for <?= e($m['generic_name'] . ' ' . $m['strength']) ?></label>
          <input type="number" id="q<?= (int) $m['medicine_id'] ?>" name="qty" placeholder="+/- qty" required>
          <label class="sr-only" for="r<?= (int) $m['medicine_id'] ?>">Reason</label>
          <input id="r<?= (int) $m['medicine_id'] ?>" name="reason" placeholder="Reason (delivery, expired…)" maxlength="150" required>
          <button class="btn btn-sm" type="submit">Apply</button></form>
        <a class="btn btn-sm btn-ghost" href="<?= e(url('medicines.php?action=edit&id=' . $m['medicine_id'])) ?>">Edit</a></td>
      <?php endif; ?></tr>
  <?php endforeach; if (!$list) echo empty_row(8, 'No medicines match.', 'Clear a filter to see the whole inventory.'); ?>
  </tbody></table></div>
</section>
<?php render_footer();
