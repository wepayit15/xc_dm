<?php

/**
 * Payments (Bootstrap 5, XC_DM v084): the switch and currency, the products
 * a payment node sells, the payment nodes and the latest orders
 * (Domain\Payment). Saves through the admin Ajax actions payments_*.
 *
 * In scope: $rPaySettings (Payments::settings()), $rProducts, $rPackages (with
 * an official duration), $rOrders, $rTotals, $rNodes, $rCandidates,
 * $rProviderReady.
 */

use XcVm\Core\Util\LayoutRenderer;
use XcVm\Core\Config\SettingsManager;
use XcVm\Domain\Payment\LinePlan;
use XcVm\Domain\Payment\Payments;

$rCur = $rPaySettings['currency'];
$rDefaultPlan = LinePlan::of([], SettingsManager::getAll());
$rStatusClass = ['refunded' => 'secondary', 'applied' => 'success', 'pending' => 'warning', 'paid' => 'info', 'applying' => 'danger', 'failed' => 'danger', 'new' => 'secondary'];
?>

<div class="row">
    <div class="col-xl-4">
        <div class="card mb-6">
            <div class="card-header">
                <h5 class="card-title mb-1"><?= $language::get('payments'); ?></h5>
                <p class="mb-0 text-body-secondary"><?= $language::get('payments_intro'); ?></p>
            </div>
            <div class="card-body">
                <form id="pay-settings-form">
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="payments_enabled" name="payments_enabled" value="1" <?= $rPaySettings['enabled'] ? 'checked' : ''; ?>>
                        <label class="form-check-label" for="payments_enabled"><?= $language::get('payments_enabled'); ?></label>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="payments_currency"><?= $language::get('payments_currency'); ?></label>
                        <select class="form-select" id="payments_currency" name="payments_currency">
                            <?php foreach (Payments::CURRENCIES as $rC): ?>
                                <option value="<?= $rC; ?>" <?= $rC === $rCur ? 'selected' : ''; ?>><?= $rC; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="payments_default_amount"><?= $language::get('payments_default_plan'); ?></label>
                        <div class="input-group">
                            <input type="text" class="form-control" id="payments_default_amount" name="payments_default_amount" value="<?= Payments::money($rDefaultPlan['amount_cents']); ?>">
                            <select class="form-select" name="payments_default_period">
                                <option value="month" <?= $rDefaultPlan['period'] === 'month' ? 'selected' : ''; ?>><?= $language::get('payments_per_month'); ?></option>
                                <option value="year" <?= $rDefaultPlan['period'] === 'year' ? 'selected' : ''; ?>><?= $language::get('payments_per_year'); ?></option>
                            </select>
                        </div>
                        <div class="form-text"><?= $language::get('payments_default_plan_help'); ?></div>
                    </div>
                    <div class="mb-3 small">
                        <?= $language::get('payments_provider'); ?>:
                        <?php if ($rProviderReady): ?>
                            <span class="text-success">Viva Wallet (<?= $rViva['viva_env'] === 'live' ? $language::get('payments_viva_live') : $language::get('payments_viva_demo'); ?>)</span>
                        <?php else: ?>
                            <span class="text-warning"><?= $language::get('payments_provider_not_ready'); ?></span>
                        <?php endif; ?>
                    </div>
                    <button type="submit" class="btn btn-primary"><?= $language::get('save'); ?></button>
                </form>
                <hr>
                <div class="d-flex justify-content-between small">
                    <span><?= $language::get('payments_today'); ?></span><strong><?= Payments::money($rTotals['today']) . ' ' . $rCur; ?></strong>
                </div>
                <div class="d-flex justify-content-between small">
                    <span><?= $language::get('payments_30_days'); ?></span><strong><?= Payments::money($rTotals['month']) . ' ' . $rCur; ?></strong>
                </div>
            </div>
        </div>

        <div class="card mb-6">
            <div class="card-header">
                <h5 class="card-title mb-1">Viva Wallet</h5>
                <p class="mb-0 text-body-secondary"><?= $language::get('payments_viva_intro'); ?></p>
            </div>
            <div class="card-body">
                <form id="pay-viva-form" autocomplete="off">
                    <div class="mb-3">
                        <label class="form-label" for="viva_env"><?= $language::get('payments_viva_env'); ?></label>
                        <select class="form-select" id="viva_env" name="viva_env">
                            <option value="demo" <?= $rViva['viva_env'] !== 'live' ? 'selected' : ''; ?>><?= $language::get('payments_viva_demo'); ?></option>
                            <option value="live" <?= $rViva['viva_env'] === 'live' ? 'selected' : ''; ?>><?= $language::get('payments_viva_live'); ?></option>
                        </select>
                    </div>
                    <h6 class="mt-4 mb-1"><?= $language::get('payments_viva_checkout_keys'); ?></h6>
                    <div class="form-text mb-2"><?= $language::get('payments_viva_checkout_help'); ?></div>
                    <div class="mb-3">
                        <label class="form-label" for="viva_client_id"><?= $language::get('payments_viva_client_id'); ?></label>
                        <input type="text" class="form-control" id="viva_client_id" name="viva_client_id" value="<?= htmlspecialchars((string) $rViva['viva_client_id']); ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="viva_client_secret"><?= $language::get('payments_viva_client_secret'); ?></label>
                        <input type="password" class="form-control" id="viva_client_secret" name="viva_client_secret" value="" placeholder="<?= $rViva['viva_client_secret'] ? $language::get('payments_viva_secret_set') : ''; ?>" autocomplete="new-password">
                    </div>
                    <h6 class="mt-4 mb-1"><?= $language::get('payments_viva_refund_keys'); ?></h6>
                    <div class="form-text mb-2"><?= $language::get('payments_viva_refund_help'); ?></div>
                    <div class="mb-3">
                        <label class="form-label" for="viva_merchant_id"><?= $language::get('payments_viva_merchant_id'); ?></label>
                        <input type="text" class="form-control" id="viva_merchant_id" name="viva_merchant_id" value="<?= htmlspecialchars((string) $rViva['viva_merchant_id']); ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="viva_api_key"><?= $language::get('payments_viva_api_key'); ?></label>
                        <input type="password" class="form-control" id="viva_api_key" name="viva_api_key" value="" placeholder="<?= $rViva['viva_api_key'] ? $language::get('payments_viva_secret_set') : ''; ?>" autocomplete="new-password">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="viva_source_code"><?= $language::get('payments_viva_source_code'); ?></label>
                        <input type="text" class="form-control" id="viva_source_code" name="viva_source_code" value="<?= htmlspecialchars((string) $rViva['viva_source_code']); ?>">
                    </div>
                    <button type="submit" class="btn btn-primary"><?= $language::get('save'); ?></button>
                    <button type="button" class="btn btn-label-secondary" id="pay-viva-test"><?= $language::get('payments_viva_test'); ?></button>
                </form>
            </div>
        </div>

        <div class="card mb-6">
            <div class="card-header">
                <h5 class="card-title mb-1"><?= $language::get('payments_nodes'); ?></h5>
                <p class="mb-0 text-body-secondary"><?= $language::get('payments_nodes_intro'); ?></p>
            </div>
            <div class="card-body">
                <?php if ($rNodes === []): ?>
                    <p class="text-body-secondary"><?= $language::get('payments_nodes_none'); ?></p>
                <?php endif; ?>
                <?php foreach ($rNodes as $rNode): ?>
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <div>
                            <strong><?= htmlspecialchars((string) $rNode['server_name']); ?></strong>
                            <span class="text-body-secondary small"><?= htmlspecialchars((string) $rNode['server_ip']); ?></span><br>
                            <span class="small <?= ($rNode['cluster_state'] ?? '') === 'active' ? 'text-success' : 'text-warning'; ?>"><?= htmlspecialchars((string) ($rNode['cluster_state'] ?? $language::get('payments_node_not_enrolled'))); ?><?= $rNode['cluster_mode'] !== null ? ' · mode ' . (int) $rNode['cluster_mode'] : ''; ?></span>
                        </div>
                        <button class="btn btn-sm btn-label-secondary" data-pay-node="<?= (int) $rNode['id']; ?>" data-on="0"><?= $language::get('payments_node_unset'); ?></button>
                    </div>
                <?php endforeach; ?>
                <?php if ($rCandidates !== []): ?>
                    <div class="input-group mt-3">
                        <select class="form-select" id="pay-node-candidate">
                            <?php foreach ($rCandidates as $rC): ?>
                                <option value="<?= (int) $rC['id']; ?>"><?= htmlspecialchars($rC['server_name'] . ' (' . $rC['server_ip'] . ')'); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button class="btn btn-label-primary" id="pay-node-add"><?= $language::get('payments_node_set'); ?></button>
                    </div>
                    <div class="form-text"><?= $language::get('payments_node_set_help'); ?></div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-xl-8">
        <div class="card mb-6">
            <div class="card-header">
                <h5 class="card-title mb-1"><?= $language::get('payments_packs'); ?></h5>
                <p class="mb-0 text-body-secondary"><?= $language::get('payments_packs_intro'); ?></p>
            </div>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th><?= $language::get('name'); ?></th>
                            <th><?= $language::get('credits'); ?></th>
                            <th class="text-end"><?= $language::get('payments_price'); ?></th>
                            <th class="text-center"><?= $language::get('enabled'); ?></th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($rProducts === []): ?>
                            <tr><td colspan="5" class="text-center text-body-secondary"><?= $language::get('payments_packs_none'); ?></td></tr>
                        <?php endif; ?>
                        <?php foreach ($rProducts as $rP): ?>
                            <tr class="<?= $rP['sellable'] ? '' : 'text-body-secondary'; ?>">
                                <td><?= htmlspecialchars((string) $rP['name']); ?></td>
                                <td><?= (int) $rP['credits']; ?></td>
                                <td class="text-end"><?= Payments::money($rP['price_cents']) . ' ' . $rCur; ?></td>
                                <td class="text-center"><?= $rP['enabled'] ? '<i class="ti tabler-check text-success"></i>' : '<i class="ti tabler-x text-body-secondary"></i>'; ?></td>
                                <td class="text-end text-nowrap">
                                    <button class="btn btn-sm btn-icon btn-label-primary" data-pay-edit='<?= htmlspecialchars(json_encode(['id' => $rP['id'], 'name' => $rP['name'], 'credits' => $rP['credits'], 'price' => Payments::money($rP['price_cents']), 'enabled' => $rP['enabled'], 'sort' => (int) $rP['sort']]), ENT_QUOTES); ?>'><i class="ti tabler-pencil"></i></button>
                                    <button class="btn btn-sm btn-icon btn-label-danger" data-pay-delete="<?= (int) $rP['id']; ?>"><i class="ti tabler-trash"></i></button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="card-body border-top">
                <form id="pay-product-form" class="row g-3 align-items-end">
                    <input type="hidden" name="id" value="0">
                    <input type="hidden" name="kind" value="credits">
                    <div class="col-md-3">
                        <label class="form-label"><?= $language::get('credits'); ?></label>
                        <input type="number" min="1" class="form-control" name="credits" value="10">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?= $language::get('name'); ?></label>
                        <input type="text" class="form-control" name="name" maxlength="100" placeholder="<?= $language::get('payments_name_auto'); ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label"><?= $language::get('payments_price'); ?> (<?= $rCur; ?>)</label>
                        <input type="text" class="form-control" name="price" placeholder="10.00">
                    </div>
                    <div class="col-md-1">
                        <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" name="enabled" value="1" checked></div>
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary w-100"><?= $language::get('save'); ?></button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card mb-6">
            <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
                <h5 class="card-title mb-0"><?= $language::get('payments_orders'); ?></h5>
                <?php // XC_DM v091: find an order by line or reseller, order number, Viva transaction or status. ?>
                <input type="search" class="form-control form-control-sm" id="orders-search" style="max-width: 18rem;" autocomplete="off" placeholder="<?= htmlspecialchars($language::get('payments_orders_search'), ENT_QUOTES); ?>">
            </div>
            <div class="table-responsive">
                <table class="table table-sm" id="orders-table">
                    <thead>
                        <tr>
                            <th><?= $language::get('date'); ?></th>
                            <th><?= $language::get('payments_order'); ?></th>
                            <th><?= $language::get('payments_for'); ?></th>
                            <th><?= $language::get('payments_product'); ?></th>
                            <th class="text-end"><?= $language::get('payments_amount'); ?></th>
                            <th><?= $language::get('status'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($rOrders === []): ?>
                            <tr><td colspan="6" class="text-center text-body-secondary"><?= $language::get('payments_orders_none'); ?></td></tr>
                        <?php endif; ?>
                        <?php foreach ($rOrders as $rO): ?>
                            <tr>
                                <td class="text-nowrap"><?= date('Y-m-d H:i', (int) $rO['created_at']); ?></td>
                                <td class="small"><?= htmlspecialchars((string) $rO['order_ref']); ?><?php if (!empty($rO['provider_tx'])): ?><br><span class="text-body-secondary"><?= htmlspecialchars((string) $rO['provider_tx']); ?></span><?php endif; ?></td>
                                <td>
                                    <?php if ($rO['kind'] === 'renew'): ?>
                                        <a href="line?id=<?= (int) $rO['line_id']; ?>"><?= htmlspecialchars((string) ($rO['line_username'] ?? ('#' . (int) $rO['line_id']))); ?></a>
                                        <?php if ($rO['exp_after'] !== null): ?><br><span class="small text-body-secondary"><?= $language::get('payments_until'); ?> <?= date('Y-m-d', (int) $rO['exp_after']); ?></span><?php endif; ?>
                                    <?php else: ?>
                                        <?= htmlspecialchars((string) ($rO['reseller_username'] ?? ('#' . (int) $rO['reseller_id']))); ?>
                                    <?php endif; ?>
                                </td>
                                <td><?= $rO['kind'] === 'renew' ? (int) $rO['months'] . ' ' . $language::get('payments_months') : htmlspecialchars((string) ($rO['product_name'] ?? '')); ?></td>
                                <td class="text-end text-nowrap"><?= Payments::money((int) $rO['amount_cents']) . ' ' . htmlspecialchars((string) $rO['currency']); ?></td>
                                <td><span class="badge bg-label-<?= $rStatusClass[$rO['status']] ?? 'secondary'; ?>"><?= htmlspecialchars((string) $rO['status']); ?></span><?php if (in_array($rO['status'], ['applied', 'failed'], true) && !empty($rO['provider_tx'])): ?> <button class="btn btn-xs btn-label-danger" data-pay-refund="<?= htmlspecialchars((string) $rO['order_ref']); ?>"><?= $language::get('payments_refund'); ?></button><?php endif; ?><?php if (!empty($rO['detail'])): ?><br><span class="small text-body-secondary"><?= htmlspecialchars((string) $rO['detail']); ?></span><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php LayoutRenderer::renderFooter('admin'); ?>
<script>
    // XC_DM v091: the orders table filters as you type (the list holds the newest orders).
    (function () {
        var box = document.getElementById('orders-search');
        var table = document.getElementById('orders-table');
        if (!box || !table) { return; }
        box.addEventListener('input', function () {
            var q = box.value.trim().toLowerCase();
            Array.prototype.forEach.call(table.tBodies[0].rows, function (row) {
                if (row.cells.length < 2) { return; }
                row.style.display = (q === '' || row.textContent.toLowerCase().indexOf(q) !== -1) ? '' : 'none';
            });
        });
    })();
</script>
<script>
    (function() {
        var texts = <?= json_encode([
            'error' => $language::get('error_occured'),
            'saved' => $language::get('payments_saved'),
            'confirm_delete' => $language::get('payments_confirm_delete'),
            'payments_error_kind' => $language::get('payments_error_kind'),
            'payments_error_price' => $language::get('payments_error_price'),
            'payments_error_package' => $language::get('payments_error_package'),
            'payments_error_credits' => $language::get('payments_error_credits'),
            'payments_error_duplicate' => $language::get('payments_error_duplicate'),
            'payments_error_currency' => $language::get('payments_error_currency'),
            'payments_error_default_plan' => $language::get('payments_error_default_plan'),
            'payments_error_node' => $language::get('payments_error_node'),
            'payments_error_node_streams' => $language::get('payments_error_node_streams'),
            'payments_error_viva_field' => $language::get('payments_error_viva_field'),
            'payments_viva_test_ok' => $language::get('payments_viva_test_ok'),
            'payments_viva_test_failed' => $language::get('payments_viva_test_failed'),
            'confirm_refund' => $language::get('payments_confirm_refund'),
        ]); ?>;

        function post(action, fd) {
            return fetch('./api?action=' + action, {
                method: 'POST',
                body: fd,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            }).then(function(r) {
                return r.json();
            });
        }

        function done(r) {
            if (r && r.result) {
                window.location.reload();
                return;
            }
            var msg = (r && r.error && texts[r.error]) ? texts[r.error] : texts.error;
            if (window.showError) {
                window.showError(msg);
            } else {
                window.alert(msg);
            }
        }

        document.getElementById('pay-settings-form').addEventListener('submit', function(e) {
            e.preventDefault();
            post('payments_settings_save', new FormData(this)).then(done, done);
        });

        var form = document.getElementById('pay-product-form');

        form.addEventListener('submit', function(e) {
            e.preventDefault();
            post('payments_product_save', new FormData(form)).then(done, done);
        });

        document.querySelectorAll('[data-pay-edit]').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var p = JSON.parse(btn.getAttribute('data-pay-edit'));
                form.elements.id.value = p.id;
                form.elements.credits.value = p.credits || 10;
                form.elements.name.value = p.name;
                form.elements.price.value = p.price;
                form.elements.enabled.checked = !!p.enabled;
                form.scrollIntoView({
                    behavior: 'smooth'
                });
            });
        });

        document.querySelectorAll('[data-pay-delete]').forEach(function(btn) {
            btn.addEventListener('click', function() {
                if (!window.confirm(texts.confirm_delete)) {
                    return;
                }
                var fd = new FormData();
                fd.append('id', btn.getAttribute('data-pay-delete'));
                post('payments_product_delete', fd).then(done, done);
            });
        });

        function setNode(id, on) {
            var fd = new FormData();
            fd.append('id', id);
            fd.append('on', on ? '1' : '');
            post('payments_node_set', fd).then(done, done);
        }
        document.querySelectorAll('[data-pay-node]').forEach(function(btn) {
            btn.addEventListener('click', function() {
                setNode(btn.getAttribute('data-pay-node'), false);
            });
        });
        document.getElementById('pay-viva-form').addEventListener('submit', function(e) {
            e.preventDefault();
            post('payments_viva_save', new FormData(this)).then(function(r) {
                if (r && !r.result && r.field) {
                    r.error = 'payments_error_viva_field';
                }
                done(r);
            }, done);
        });
        document.getElementById('pay-viva-test').addEventListener('click', function() {
            post('payments_viva_test', new FormData()).then(function(r) {
                var msg = r && r.result ? texts.payments_viva_test_ok : texts.payments_viva_test_failed + (r && r.detail ? ': ' + r.detail : '');
                window.alert(msg);
            }, done);
        });
        document.querySelectorAll('[data-pay-refund]').forEach(function(btn) {
            btn.addEventListener('click', function() {
                if (!window.confirm(texts.confirm_refund)) {
                    return;
                }
                var fd = new FormData();
                fd.append('order_ref', btn.getAttribute('data-pay-refund'));
                post('payments_refund', fd).then(function(r) {
                    window.alert(r && r.detail ? r.detail : texts.error);
                    if (r && r.result) {
                        window.location.reload();
                    }
                }, done);
            });
        });

        var add = document.getElementById('pay-node-add');
        if (add) {
            add.addEventListener('click', function() {
                setNode(document.getElementById('pay-node-candidate').value, true);
            });
        }
    })();
</script>
</body>

</html>
