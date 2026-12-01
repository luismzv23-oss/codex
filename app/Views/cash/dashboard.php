<?php
$d = $dashboard;
$money = static fn($n) => number_format((float)$n, 2, ',', '.');
$names = ['cash'=>'Efectivo','card'=>'Tarjeta','transfer'=>'Transferencia','qr'=>'QR','check'=>'Cheque','wallet'=>'Billetera'];
$cumulative = [];
$running = 0.0;
foreach ($d['days'] as $row) { $running += (float) $row['income'] - (float) $row['expense']; $cumulative[] = round($running, 2); }
$dayLabels = array_map(static fn(string $day): string => date('d/m', strtotime($day)), array_keys($d['days']));
$totalIncome = max(0.01, (float) ($d['income'] ?? 0));
?>
<section class="cash-dash" aria-label="Resumen operativo de caja">
    <div class="insight-kpis">
        <a class="insight-kpi insight-kpi-primary" href="#movements-table">
            <div class="insight-kpi-label">Flujo neto <i class="bi bi-arrow-up-right" aria-hidden="true"></i></div>
            <strong class="<?= (float)$d['net'] < 0 ? 'insight-danger' : '' ?>">$<?= $money($d['net']) ?></strong>
            <span>Ingresos menos egresos</span>
        </a>
        <a class="insight-kpi" href="#movements-table">
            <div class="insight-kpi-label">Ingresos <i class="bi bi-arrow-down-left text-success" aria-hidden="true"></i></div>
            <strong class="text-success">$<?= $money($d['income']) ?></strong>
            <span>Movimientos positivos del período</span>
        </a>
        <a class="insight-kpi" href="#movements-table">
            <div class="insight-kpi-label">Egresos <i class="bi bi-arrow-up-right text-danger" aria-hidden="true"></i></div>
            <strong class="<?= (float)$d['expense'] > 0 ? 'text-danger' : '' ?>">$<?= $money($d['expense']) ?></strong>
            <span>Movimientos negativos del período</span>
        </a>
        <a class="insight-kpi" href="#movements-table">
            <div class="insight-kpi-label">Movimientos <i class="bi bi-receipt" aria-hidden="true"></i></div>
            <strong><?= number_format((int)$d['count'], 0, ',', '.') ?></strong>
            <span>Operaciones registradas</span>
        </a>
        <a class="insight-kpi <?= (int)$d['pending'] > 0 ? 'insight-kpi-alert' : '' ?>" href="#reconciliations-table">
            <div class="insight-kpi-label">Por conciliar <i class="bi bi-clock-history" aria-hidden="true"></i></div>
            <strong><?= number_format((int)$d['pending'], 0, ',', '.') ?></strong>
            <span>Arqueos y diferencias pendientes</span>
        </a>
        <a class="insight-kpi" href="#sessions-table">
            <div class="insight-kpi-label">Sesiones abiertas <i class="bi bi-box-arrow-in-up" aria-hidden="true"></i></div>
            <strong><?= number_format((int)$d['open'], 0, ',', '.') ?></strong>
            <span>Cajas con turno activo</span>
        </a>
    </div>

    <div class="insight-analysis-grid">
        <section class="insight-panel cash-chart">
            <div class="insight-panel-heading">
                <div>
                    <span class="insight-overline">EVOLUCIÓN DIARIA</span>
                    <h2>¿Cómo se mueve el dinero?</h2>
                    <p>Ingresos y egresos por día · línea: neto acumulado (eje derecho)</p>
                </div>
                <span class="insight-tag"><span class="insight-series-dot"></span> <?= esc($d['from']) ?> — <?= esc($d['to']) ?></span>
            </div>
            <?php if (!$d['count']): ?>
                <div class="insight-empty">
                    <i class="bi bi-graph-up" aria-hidden="true"></i>
                    <strong>Sin movimientos en este período</strong>
                    <span>Prueba otro rango de fechas o selecciona otra caja para consultar la actividad.</span>
                </div>
            <?php else: ?>
                <?= chart_canvas([
                    'type' => 'bar', 'format' => 'money',
                    'data' => [
                        'labels' => $dayLabels,
                        'datasets' => [
                            ['label' => 'Ingresos', 'color' => 'green', 'data' => array_map(static fn(array $r): float => (float) $r['income'], array_values($d['days']))],
                            ['label' => 'Egresos', 'color' => 'red', 'data' => array_map(static fn(array $r): float => (float) $r['expense'], array_values($d['days']))],
                            ['type' => 'line', 'label' => 'Neto acumulado', 'color' => 'violet', 'axis' => 'y1', 'data' => $cumulative],
                        ],
                    ],
                    'options' => ['scales' => ['y1' => ['beginAtZero' => false]]],
                ], 'Ingresos y egresos diarios con el neto acumulado. Los importes exactos están en el detalle inferior.', 240) ?>
            <?php endif; ?>
            <details>
                <summary>Ver importes por día <i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
                <div class="insight-table-scroll">
                    <table>
                        <thead><tr><th>Día</th><th class="text-end">Ingresos</th><th class="text-end">Egresos</th></tr></thead>
                        <tbody>
                        <?php foreach($d['days'] as $day => $row): ?>
                            <tr>
                                <td><?= esc($day) ?></td>
                                <td class="text-end text-success font-monospace">$<?= $money($row['income']) ?></td>
                                <td class="text-end text-danger font-monospace">$<?= $money($row['expense']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
        </section>

        <section class="insight-panel">
            <div class="insight-panel-heading">
                <div>
                    <span class="insight-overline">DISTRIBUCIÓN</span>
                    <h2>¿Por dónde ingresó?</h2>
                    <p>Participación por canal de cobro</p>
                </div>
                <span class="insight-tag">Total: $<?= $money($d['income']) ?></span>
            </div>
            <?php $positive = array_filter($d['methods'], static fn($amount) => $amount > 0); if ($positive): ?>
                <?= chart_canvas([
                    'type' => 'doughnut', 'format' => 'money',
                    'data' => ['labels' => array_values(array_map(static fn($m) => $names[$m] ?? ucfirst((string) $m), array_keys($positive))),
                        'datasets' => [['colors' => array_slice(['violet', 'green', 'blue', 'orange', 'amber', 'gray', 'red'], 0, count($positive)), 'data' => array_values(array_map('floatval', $positive))]]],
                ], 'Ingresos por medio de cobro', 150, 'codex-chart-sm mb-3') ?>
            <?php endif; ?>
            <?php $hasIncome = false; foreach($d['methods'] as $method => $amount): if($amount <= 0) continue; $hasIncome = true; $pct = round(($amount / $totalIncome) * 100, 1); ?>
                <div class="cash-method-rank">
                    <div>
                        <span><strong><?= esc($names[$method] ?? ucfirst($method)) ?></strong> <small class="text-muted">(<?= $pct ?>%)</small></span>
                        <strong>$<?= $money($amount) ?></strong>
                    </div>
                    <div class="cash-method-bar">
                        <span style="width: <?= min(100, max(2, $pct)) ?>%;"></span>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php if(!$hasIncome): ?>
                <div class="insight-empty">
                    <i class="bi bi-cash-stack" aria-hidden="true"></i>
                    <strong>Sin ingresos registrados</strong>
                    <span>No hay cobros en este rango de fechas.</span>
                </div>
            <?php endif; ?>
        </section>
    </div>
</section>
