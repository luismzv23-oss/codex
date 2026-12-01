/*
 * Codex · gráficos declarativos con Chart.js.
 * Las vistas emiten <canvas data-chart='{...}'> (helper PHP chart_canvas). Este script:
 *  - crea los gráficos visibles y, al abrirse un <details>, los que estaban ocultos;
 *  - los vuelve a crear cuando un refresco AJAX reemplaza el HTML (MutationObserver);
 *  - destruye las instancias cuyo canvas ya no está en la página.
 * API: window.CodexCharts.create(canvas, config), .scan(root), .format(value, kind, currency).
 */
(() => {
    if (!window.Chart) return;

    const palette = {
        violet: '#6354db', green: '#24836c', red: '#b85149', orange: '#e08a2e',
        blue: '#2f6fa3', gray: '#a7b0c2', amber: '#d9a520', ink: '#1c2942',
    };
    const soft = (hex, alpha) => hex + Math.round(alpha * 255).toString(16).padStart(2, '0');
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const loadedAt = Date.now();

    const nf = (digits) => new Intl.NumberFormat('es-AR', { maximumFractionDigits: digits, minimumFractionDigits: 0 });
    const format = (value, kind = 'number', currency = '') => {
        const v = Number(value) || 0;
        switch (kind) {
            case 'money': return '$ ' + nf(0).format(v) + (currency ? ' ' + currency : '');
            case 'days': return nf(1).format(v) + ' d';
            case 'percent': return nf(1).format(v) + ' %';
            default: return nf(2).format(v);
        }
    };
    const compact = (value, kind) => {
        const abs = Math.abs(value);
        const short = abs >= 1e6 ? nf(1).format(value / 1e6) + ' M' : abs >= 1e3 ? nf(1).format(value / 1e3) + ' k' : nf(1).format(value);
        return kind === 'money' ? '$ ' + short : kind === 'days' ? short + ' d' : kind === 'percent' ? short + ' %' : short;
    };

    Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
    Chart.defaults.font.size = 11;
    Chart.defaults.color = '#66748b';
    Chart.defaults.borderColor = '#eef0f5';
    Chart.defaults.plugins.legend.labels.boxWidth = 10;
    Chart.defaults.plugins.legend.labels.boxHeight = 10;
    Chart.defaults.plugins.tooltip.backgroundColor = '#1c2942';
    Chart.defaults.plugins.tooltip.padding = 10;
    Chart.defaults.maintainAspectRatio = false;

    const colorize = (config) => {
        const circular = ['doughnut', 'pie', 'polarArea'].includes(config.type);
        (config.data?.datasets || []).forEach((ds, i) => {
            const isLine = (ds.type || config.type) === 'line';
            if (Array.isArray(ds.colors)) {
                const list = ds.colors.map((c) => palette[c] || c);
                ds.backgroundColor ??= list;
                ds.borderColor ??= circular ? '#fff' : list;
            } else {
                const base = palette[ds.color] || ds.color || Object.values(palette)[i % 6];
                ds.borderColor ??= base;
                ds.backgroundColor ??= isLine ? soft(base, 0.12) : soft(base, 0.85);
            }
            if (isLine) {
                ds.borderWidth ??= 2.5;
                ds.pointRadius ??= 0;
                ds.pointHoverRadius ??= 4;
                ds.tension ??= 0.3;
            } else if (!circular) {
                ds.borderWidth ??= 0;
                ds.borderRadius ??= 4;
                ds.maxBarThickness ??= 38;
            } else {
                ds.borderWidth ??= 2;
            }
            if (ds.axis === 'y1') ds.yAxisID = 'y1';
        });
        return circular;
    };

    const build = (raw) => {
        const config = structuredClone(raw);
        const kind = config.format || 'number';
        const currency = config.currency || '';
        const circular = colorize(config);
        const horizontal = config.options?.indexAxis === 'y';
        const valueAxis = horizontal ? 'x' : 'y';
        config.options ||= {};
        const o = config.options;
        o.responsive = true;
        o.maintainAspectRatio = false;
        if (reducedMotion || Date.now() - loadedAt > 3000) o.animation = false;
        o.interaction ||= { mode: circular ? 'nearest' : 'index', intersect: circular };
        o.plugins ||= {};
        o.plugins.legend ||= { position: circular ? 'right' : 'bottom', display: circular || (config.data?.datasets || []).length > 1 };
        o.plugins.tooltip ||= {};
        o.plugins.tooltip.callbacks = {
            label: (ctx) => {
                const ds = ctx.dataset;
                const raw = circular ? ctx.parsed : (horizontal ? ctx.parsed.x : ctx.parsed.y);
                if (raw === null || raw === undefined || Number.isNaN(raw)) return null;
                let text = (ds.label ? ds.label + ': ' : (circular ? ctx.label + ': ' : '')) + format(raw, ds.format || kind, currency);
                if (circular) {
                    const total = ctx.dataset.data.reduce((a, b) => a + (Number(b) || 0), 0);
                    if (total > 0) text += ' (' + nf(1).format((raw / total) * 100) + ' %)';
                }
                return text;
            },
        };
        if (!circular) {
            o.scales ||= {};
            o.scales[valueAxis] = Object.assign({ beginAtZero: true, grid: { color: '#eef0f5' }, ticks: { callback: (v) => compact(v, kind) } }, o.scales[valueAxis] || {});
            const indexAxis = horizontal ? 'y' : 'x';
            o.scales[indexAxis] = Object.assign({ grid: { display: false }, ticks: { autoSkip: true, maxRotation: 0 } }, o.scales[indexAxis] || {});
            const secondary = (config.data?.datasets || []).find((ds) => ds.axis === 'y1');
            if (secondary) {
                o.scales.y1 = Object.assign({ position: 'right', beginAtZero: true, grid: { drawOnChartArea: false }, ticks: { callback: (v) => compact(v, secondary.format || kind) } }, o.scales.y1 || {});
            }
        } else {
            o.cutout ??= config.type === 'doughnut' ? '64%' : undefined;
        }
        return config;
    };

    const create = (canvas, raw) => {
        Chart.getChart(canvas)?.destroy();
        try {
            return new Chart(canvas, build(raw));
        } catch (error) {
            console.error('Codex chart:', error);
            return null;
        }
    };

    const visible = (el) => !el.closest('details:not([open])') && el.isConnected;

    const scan = (root = document) => {
        Object.values(Chart.instances).forEach((chart) => { if (!chart.canvas?.isConnected) chart.destroy(); });
        root.querySelectorAll?.('canvas[data-chart]').forEach((canvas) => {
            if (Chart.getChart(canvas) || !visible(canvas)) return;
            let config;
            try { config = JSON.parse(canvas.dataset.chart); } catch { return; }
            create(canvas, config);
        });
    };

    let pending = null;
    const schedule = () => {
        if (pending) return;
        pending = requestAnimationFrame(() => { pending = null; scan(); });
    };

    document.addEventListener('toggle', (e) => { if (e.target.open) scan(e.target); }, true);
    const start = () => {
        scan();
        new MutationObserver((mutations) => {
            if (mutations.some((m) => [...m.addedNodes, ...m.removedNodes].some((n) => n.nodeType === 1))) schedule();
        }).observe(document.body, { childList: true, subtree: true });
    };
    document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', start) : start();

    window.CodexCharts = { create, scan, format, palette };
})();
