<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>
<?php
$salesLive = false;
$creditNoteCode = $creditNoteCode ?? null;
$creditNoteBlocked = $creditNoteBlocked ?? null;
$paidTotal = (float) ($paidTotal ?? 0);
$anonymousCustomer = (bool) ($anonymousCustomer ?? false);
$fiscal = $creditNoteCode !== null;
$mode = old('mode', 'return');
$settlement = $anonymousCustomer ? 'refund' : old('settlement', 'credit');
$saleItemsGross = array_sum(array_map(static fn(array $i): float => (float) $i['line_total'], $saleItems));
$priceFactor = $saleItemsGross > 0 ? (float) $sale['total'] / $saleItemsGross : 0;
?>
<?= view('sales/ui_start', get_defined_vars()) ?>
<div class="card border-0 shadow-sm rounded-4">
    <div class="card-body p-4">
        <div class="mb-3 d-flex justify-content-between align-items-start gap-3 flex-wrap">
            <div>
                <h2 class="h5 mb-1"><?= $fiscal ? 'Nota de crédito' : 'Registrar devolución' ?></h2>
                <p class="text-secondary mb-0">
                    <?= $fiscal
                        ? 'Se emite el comprobante fiscal vinculado a la venta, se descuenta su saldo y, si corresponde, se reingresa la mercadería y se reintegra el dinero.'
                        : 'Reingresa stock y deja trazabilidad con la venta original.' ?>
                </p>
            </div>
            <?php if ($fiscal): ?>
                <span class="badge text-bg-primary fs-6"><?= esc(str_replace('_', ' ', $creditNoteCode)) ?></span>
            <?php endif; ?>
        </div>

        <div class="border rounded-4 p-3 bg-light-subtle mb-4">
            <div class="row g-3">
                <div class="col-md-3">
                    <div class="small text-secondary">Comprobante</div>
                    <div class="fw-semibold"><?= esc($sale['sale_number']) ?></div>
                </div>
                <div class="col-md-3">
                    <div class="small text-secondary">Cliente</div>
                    <div class="fw-semibold"><?= esc($sale['customer_name_snapshot'] ?: 'Consumidor Final') ?></div>
                </div>
                <div class="col-md-2">
                    <div class="small text-secondary">Total</div>
                    <div class="fw-semibold">$<?= number_format((float) ($sale['total'] ?? 0), 2, ',', '.') ?></div>
                </div>
                <div class="col-md-2">
                    <div class="small text-secondary">Cobrado</div>
                    <div class="fw-semibold">$<?= number_format($paidTotal, 2, ',', '.') ?></div>
                </div>
                <div class="col-md-2">
                    <div class="small text-secondary">CAE</div>
                    <div class="fw-semibold"><?= esc($sale['cae'] ?: '—') ?></div>
                </div>
            </div>
        </div>

        <?php if ($creditNoteBlocked): ?>
            <div class="alert alert-warning d-flex gap-2 align-items-start" role="alert">
                <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
                <div><?= esc($creditNoteBlocked) ?></div>
            </div>
        <?php else: ?>
        <form method="post" action="<?= esc($formAction) . ($isPopup ? '?popup=1' : '') ?>" class="row g-4" id="credit-note-form" data-price-factor="<?= esc((string) $priceFactor) ?>">
            <?= csrf_field() ?>
            <?php if ($isPopup): ?><input type="hidden" name="popup" value="1"><?php endif; ?>
            <?php if (! empty($companyId)): ?><input type="hidden" name="company_id" value="<?= esc($companyId) ?>"><?php endif; ?>

            <div class="col-12">
                <label class="form-label d-block">Tipo</label>
                <div class="btn-group" role="group" aria-label="Tipo de nota de crédito">
                    <input type="radio" class="btn-check" name="mode" id="mode-return" value="return" <?= $mode === 'return' ? 'checked' : '' ?>>
                    <label class="btn btn-outline-dark" for="mode-return"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i> Devolución de mercadería</label>
                    <input type="radio" class="btn-check" name="mode" id="mode-adjustment" value="adjustment" <?= $mode === 'adjustment' ? 'checked' : '' ?>>
                    <label class="btn btn-outline-dark" for="mode-adjustment"><i class="bi bi-percent" aria-hidden="true"></i> Ajuste / bonificación (sin stock)</label>
                </div>
                <div class="form-text">La devolución reingresa la mercadería al depósito. El ajuste acredita el importe sin mover stock (error de precio, mercadería dañada que no vuelve, bonificación).</div>
            </div>

            <div class="col-md-6" data-show-mode="return">
                <label class="form-label">Depósito de reingreso</label>
                <select name="warehouse_id" class="form-select">
                    <option value="">Seleccionar</option>
                    <?php foreach ($warehouses as $warehouse): ?>
                        <option value="<?= esc($warehouse['id']) ?>" <?= old('warehouse_id', $sale['warehouse_id'] ?? '') === $warehouse['id'] ? 'selected' : '' ?>>
                            <?= esc($warehouse['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label">Motivo general</label>
                <input type="text" name="reason" class="form-control" value="<?= esc(old('reason')) ?>" placeholder="Producto defectuoso, error de precio, cliente arrepentido...">
            </div>

            <?php if ($paidTotal > 0): ?>
                <div class="col-12">
                    <label class="form-label d-block">Si el cliente ya pagó</label>
                    <div class="d-flex flex-wrap gap-3 align-items-center">
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="settlement" id="settle-credit" value="credit" <?= $settlement === 'credit' ? 'checked' : '' ?> <?= $anonymousCustomer ? 'disabled' : '' ?>>
                            <label class="form-check-label" for="settle-credit">Dejar saldo a favor del cliente</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="settlement" id="settle-refund" value="refund" <?= $settlement === 'refund' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="settle-refund">Reintegrar en caja</label>
                        </div>
                        <select name="refund_method" class="form-select form-select-sm w-auto" data-show-settlement="refund" aria-label="Medio del reintegro">
                            <option value="cash" <?= old('refund_method') !== 'transfer' ? 'selected' : '' ?>>Efectivo</option>
                            <option value="transfer" <?= old('refund_method') === 'transfer' ? 'selected' : '' ?>>Transferencia</option>
                        </select>
                    </div>
                    <div class="form-text">
                        Solo se reintegra lo cobrado que exceda el nuevo saldo de la venta<?= $anonymousCustomer ? '. Consumidor Final: no admite saldo a favor, se reintegra en caja (requiere una sesión de caja abierta).' : '. El reintegro requiere una sesión de caja abierta.' ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="col-12">
                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead>
                            <tr>
                                <th>Producto</th>
                                <th class="text-end">Vendida</th>
                                <th class="text-end">Acreditada</th>
                                <th class="text-end">Disponible</th>
                                <th>Cantidad</th>
                                <th class="text-end">Importe</th>
                                <th>Motivo</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($saleItems as $item): ?>
                                <?php
                                $available = max(0, (float) $item['quantity'] - (float) ($item['returned_quantity'] ?? 0));
                                $unit = (float) $item['quantity'] > 0 ? (float) $item['line_total'] / (float) $item['quantity'] * $priceFactor : 0;
                                ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold"><?= esc($item['product_name']) ?></div>
                                        <div class="small text-secondary"><?= esc($item['sku']) ?> · $<?= number_format($unit, 2, ',', '.') ?> c/u</div>
                                    </td>
                                    <td class="text-end"><?= number_format((float) $item['quantity'], 2, ',', '.') ?></td>
                                    <td class="text-end"><?= number_format((float) ($item['returned_quantity'] ?? 0), 2, ',', '.') ?></td>
                                    <td class="text-end"><?= number_format($available, 2, ',', '.') ?></td>
                                    <td style="max-width:140px">
                                        <div class="input-group input-group-sm">
                                            <input type="number" step="0.01" min="0" max="<?= esc((string) $available) ?>" name="return_items[<?= esc($item['id']) ?>][quantity]" class="form-control" data-unit="<?= esc((string) round($unit, 4)) ?>" value="<?= esc(old('return_items.' . $item['id'] . '.quantity', '0')) ?>" <?= $available <= 0 ? 'disabled' : '' ?>>
                                            <button type="button" class="btn btn-outline-secondary" data-fill="<?= esc((string) $available) ?>" title="Todo" aria-label="Acreditar todo" <?= $available <= 0 ? 'disabled' : '' ?>><i class="bi bi-chevron-double-right"></i></button>
                                        </div>
                                    </td>
                                    <td class="text-end font-monospace" data-line-amount>$0,00</td>
                                    <td>
                                        <input type="text" name="return_items[<?= esc($item['id']) ?>][reason]" class="form-control form-control-sm" value="<?= esc(old('return_items.' . $item['id'] . '.reason')) ?>">
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr>
                                <th colspan="5" class="text-end">Total de la nota de crédito</th>
                                <th class="text-end font-monospace" id="credit-note-total">$0,00</th>
                                <th></th>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <div class="col-12 d-flex gap-2 pt-2">
                <button class="btn btn-dark" id="credit-note-submit" disabled><i class="bi bi-check-lg" aria-hidden="true"></i> <?= $fiscal ? 'Emitir nota de crédito' : 'Registrar devolución' ?></button>
                <button type="button" class="btn btn-outline-dark icon-btn" onclick="window.parent.postMessage({ type: 'codex-popup-close' }, window.location.origin)" title="Cerrar" aria-label="Cerrar"><i class="bi bi-x-lg"></i></button>
            </div>
        </form>
        <script>
        (() => {
            const form = document.getElementById('credit-note-form');
            if (!form) return;
            const money = (v) => '$' + v.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            const qtyInputs = [...form.querySelectorAll('input[data-unit]')];
            const sync = () => {
                const mode = form.querySelector('input[name=mode]:checked')?.value;
                form.querySelectorAll('[data-show-mode]').forEach((el) => { el.hidden = el.dataset.showMode !== mode; });
                const warehouse = form.querySelector('select[name=warehouse_id]');
                if (warehouse) warehouse.required = mode === 'return';
                const settlement = form.querySelector('input[name=settlement]:checked')?.value;
                form.querySelectorAll('[data-show-settlement]').forEach((el) => { el.hidden = el.dataset.showSettlement !== settlement; });
                let total = 0;
                qtyInputs.forEach((input) => {
                    const amount = (parseFloat(input.value) || 0) * parseFloat(input.dataset.unit);
                    total += amount;
                    input.closest('tr').querySelector('[data-line-amount]').textContent = money(amount);
                });
                document.getElementById('credit-note-total').textContent = money(total);
                document.getElementById('credit-note-submit').disabled = total <= 0;
            };
            form.addEventListener('input', sync);
            form.addEventListener('change', sync);
            form.querySelectorAll('[data-fill]').forEach((btn) => btn.addEventListener('click', () => {
                btn.closest('.input-group').querySelector('input').value = btn.dataset.fill;
                sync();
            }));
            form.addEventListener('submit', () => { document.getElementById('credit-note-submit').disabled = true; });
            sync();
        })();
        </script>
        <?php endif; ?>
    </div>
</div>
<?= view('sales/ui_end') ?>
<?= $this->endSection() ?>
