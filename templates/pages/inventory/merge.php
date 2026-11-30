<?php
$layout       = 'app';
$pageTitle    = 'Merge duplicates – ' . label('nav.inventory', 'Inventory');
$sidebarItems = adminSidebar('inventory');
$breadcrumbs  = [
    ['label' => label('nav.inventory', 'Inventory'), 'url' => '/inventory'],
    ['label' => 'Merge duplicates'],
];
$first = $assets[0];
$when  = static fn(?string $ts): string => $ts ? date('M j, Y g:i A', strtotime($ts)) : '';
$day   = static fn(?string $d): string => $d ? date('M j, Y', strtotime($d)) : '';

/** Escaped display of one merge field for one record; '' = no value. */
$show = static function (array $a, string $key) use ($when, $day): string {
    return match ($key) {
        'asset_tag', 'serial' => $a[$key] ? '<span class="font-monospace">' . e($a[$key]) . '</span>' : '',
        'name', 'order_number' => e((string) $a[$key]),
        'model_id'            => e($a['model_name'] . ($a['manufacturer_name'] ? ' · ' . $a['manufacturer_name'] : '')),
        'status_id'           => e($a['status_name']),
        'assigned'            => $a['assigned_type'] !== null || $a['import_assignee'] ? Assets::assigneeHtml($a) : '',
        'location_id'         => e((string) $a['location_name']),
        'default_location_id' => e((string) $a['default_location_name']),
        'supplier_id'         => e((string) $a['supplier_name']),
        'purchase_date', 'eol_date' => e($day($a[$key])),
        'purchase_cost'       => $a['purchase_cost'] !== null ? '$' . number_format((float) $a['purchase_cost'], 2) : '',
        'warranty_months'     => $a['warranty_months'] !== null ? (int) $a['warranty_months'] . ' months' : '',
        'warranty'            => $a['warranty_end'] ? 'Ends ' . e($day($a['warranty_end'])) . ($a['warranty_service'] ? ' · ' . e($a['warranty_service']) : '') : e((string) $a['warranty_error']),
        'audit'               => trim(($a['last_audit_at'] ? 'Last ' . e($when($a['last_audit_at'])) : '') . ($a['next_audit_date'] ? ' · next ' . e($day($a['next_audit_date'])) : ''), ' ·'),
        'image'               => $a['image'] ? '<img src="/inventory/' . (int) $a['id'] . '/image" alt="Photo" class="rounded border" width="64" height="64" style="object-fit:contain;">' : '',
        'notes'               => $a['notes'] ? '<div style="white-space:pre-wrap;">' . e($a['notes']) . '</div>' : '',
        default               => '',
    };
};
?>
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
    <h2 class="fw-bold mb-0">Merge duplicate assets</h2>
    <a href="/inventory/<?= (int) $first['id'] ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back</a>
</div>

<?php if (count($assets) === 1): ?>
<div class="card border-0 shadow-sm">
    <div class="card-body p-4">
        <h6 class="fw-bold">Which record is a duplicate of <span class="font-monospace"><?= e($first['asset_tag']) ?></span><?= $first['name'] ? ' — ' . e($first['name']) : '' ?>?</h6>
        <p class="text-muted small">Scan or type the other record's asset tag or serial number. You'll see both side by side and choose what to keep before anything changes.</p>
        <form method="GET" action="/inventory/merge" class="d-flex gap-2 flex-wrap">
            <input type="hidden" name="ids" value="<?= (int) $first['id'] ?>">
            <input type="text" name="with" class="form-control" style="max-width:280px;" placeholder="Asset tag or serial" aria-label="Asset tag or serial of the duplicate" autofocus required>
            <button type="submit" class="btn text-white" style="background:var(--ld-primary);"><i class="bi bi-layout-split me-1"></i>Compare</button>
        </form>
        <?php if ($suggest): ?>
        <h6 class="fw-bold mt-4 mb-2">Possible duplicates <span class="text-muted fw-normal small">(same serial or name)</span></h6>
        <div class="list-group">
            <?php foreach ($suggest as $s): ?>
            <a href="/inventory/merge?ids=<?= (int) $first['id'] ?>,<?= (int) $s['id'] ?>" class="list-group-item list-group-item-action small">
                <span class="font-monospace fw-semibold"><?= e($s['asset_tag']) ?></span>
                <?= $s['name'] ? ' — ' . e($s['name']) : '' ?>
                <span class="text-muted"> · <?= e($s['model_name']) ?><?= $s['serial'] ? ' · <span class="font-monospace">' . e($s['serial']) . '</span>' : '' ?></span>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php else: ?>
<style>
    .merge-table td.pick:has(input:checked), .merge-table th.keep:has(input:checked) { --bs-table-bg-state: var(--bs-success-bg-subtle); }
    .merge-table label { cursor: pointer; }
    .merge-table .val { overflow-wrap: anywhere; }
</style>
<p class="text-muted">Pick the value to keep for each field — the highlighted cells are what the kept record ends up with. Rows where both records agree have nothing to choose.</p>
<form method="POST" action="/inventory/merge" id="mergeForm"
      onsubmit="return confirm('Merge these two records? The one you are not keeping is deleted and this cannot be undone.');">
    <?= csrfField() ?>
    <input type="hidden" name="ids" value="<?= (int) $assets[0]['id'] ?>,<?= (int) $assets[1]['id'] ?>">
    <div class="card border-0 shadow-sm mb-3">
        <table class="table mb-0 align-middle merge-table" data-no-resize>
            <thead>
            <tr>
                <th style="width:22%;"><span class="visually-hidden">Field</span></th>
                <?php foreach ($assets as $i => $a): $c = $a['counts']; ?>
                <th class="keep" style="width:39%;">
                    <label class="d-flex gap-2 align-items-start m-0">
                        <input type="radio" class="form-check-input mt-1 flex-shrink-0" name="keep" value="<?= (int) $a['id'] ?>" <?= $i === 0 ? 'checked' : '' ?>>
                        <span class="min-w-0">
                            <span class="d-block">Keep <a href="/inventory/<?= (int) $a['id'] ?>" target="_blank" class="font-monospace text-decoration-none"><?= e($a['asset_tag']) ?></a></span>
                            <span class="d-block small text-muted fw-normal">Added <?= e($day($a['created_at'])) ?> · <?= (int) $c['tickets'] ?> ticket<?= (int) $c['tickets'] === 1 ? '' : 's' ?> · <?= (int) $c['history'] ?> history · <?= (int) $c['files'] ?> file<?= (int) $c['files'] === 1 ? '' : 's' ?></span>
                        </span>
                    </label>
                </th>
                <?php endforeach; ?>
            </tr>
            </thead>
            <tbody>
            <?php foreach (Assets::MERGE_FIELDS as $key => [$fieldLabel, $cols]):
                $vals  = [$show($assets[0], $key), $show($assets[1], $key)];
                $same  = array_intersect_key($assets[0], array_flip($cols)) == array_intersect_key($assets[1], array_flip($cols))
                      || ($key !== 'image' && $vals[0] === $vals[1]);
                $both  = !$same && $vals[0] !== '' && $vals[1] !== '';
                $pickI = $vals[0] === '' && $vals[1] !== '' ? 1 : 0;
                $fieldLabel = str_replace(['Location', 'location'], [label('location.singular'), strtolower(label('location.singular'))], $fieldLabel);
            ?>
            <tr data-both="<?= $both ? 1 : 0 ?>">
                <th class="small text-muted fw-semibold"><?= e($fieldLabel) ?>
                    <?php if ($key === 'notes' && $both): ?>
                    <label class="d-block fw-normal mt-1"><input type="radio" class="form-check-input me-1" name="pick[notes]" value="both">Keep both</label>
                    <?php endif; ?>
                </th>
                <?php if ($same): ?>
                <td colspan="2" class="small text-muted val"><?= $vals[0] !== '' ? $vals[0] . ' <span class="badge text-bg-light border ms-1">Same</span>' : '—' ?></td>
                <?php else: foreach ($assets as $i => $a): ?>
                <td class="pick">
                    <label class="d-flex gap-2 align-items-start m-0">
                        <input type="radio" class="form-check-input mt-1 flex-shrink-0" name="pick[<?= e($key) ?>]" value="<?= (int) $a['id'] ?>" <?= $i === $pickI ? 'checked' : '' ?>>
                        <span class="val min-w-0"><?= $vals[$i] !== '' ? $vals[$i] : '<span class="text-muted">— empty</span>' ?></span>
                    </label>
                </td>
                <?php endforeach; endif; ?>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="small text-muted">
        The record you don't keep is deleted. Its tickets, history, files and anything checked out to it move to the kept record,
        and its old link, QR label and asset tag open the kept record from now on.
    </p>
    <div class="d-flex gap-2">
        <button type="submit" class="btn text-white" style="background:var(--ld-primary);"><i class="bi bi-union me-1"></i>Merge records</button>
        <a href="/inventory" class="btn btn-outline-secondary">Cancel</a>
    </div>
</form>
<script>
/* Switching which record to keep moves the untouched two-value rows to that record's side. */
(function () {
    var form = document.getElementById('mergeForm');
    form.querySelectorAll('input[name="keep"]').forEach(function (k) {
        k.addEventListener('change', function () {
            form.querySelectorAll('tr[data-both="1"]:not([data-touched]) input[value="' + k.value + '"]').forEach(function (r) { r.checked = true; });
        });
    });
    form.querySelectorAll('tbody input[type="radio"]').forEach(function (r) {
        r.addEventListener('change', function () { r.closest('tr').setAttribute('data-touched', '1'); });
    });
})();
</script>
<?php endif; ?>
