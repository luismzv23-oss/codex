/* Compras > Reposición inteligente: selección, totales, filtros e informe IA. */
(() => {
    const root = document.getElementById('replenishment');
    if (!root) return;

    const money = (v) => '$ ' + Math.round(v).toLocaleString('es-AR');
    const rows = [...root.querySelectorAll('.repl-row')];
    let activeFilter = '';

    // Análisis: feedback mientras el servidor calcula.
    const params = document.getElementById('repl-params');
    params?.addEventListener('submit', () => {
        const btn = params.querySelector('.repl-analyze');
        btn.setAttribute('aria-busy', 'true');
        btn.disabled = true;
    });

    // Totales de la selección.
    const recalc = () => {
        let count = 0, total = 0;
        const suppliers = new Set();
        rows.forEach((row) => {
            const qty = parseFloat(row.querySelector('.repl-qty').value) || 0;
            const cost = parseFloat(row.querySelector('.repl-cost').value) || 0;
            const supplier = row.querySelector('.repl-supplier').value;
            const sub = qty * cost;
            row.querySelector('.repl-subtotal').textContent = sub > 0 ? money(sub) : '—';
            row.querySelector('.repl-supplier').classList.toggle('is-invalid', row.querySelector('.repl-check').checked && !supplier);
            if (row.querySelector('.repl-check').checked && qty > 0) {
                count++;
                total += sub;
                if (supplier) suppliers.add(supplier);
            }
        });
        const set = (id, value) => { const el = document.getElementById(id); if (el) el.textContent = value; };
        set('repl-selected-count', count);
        set('repl-selected-total', money(total));
        set('repl-selected-suppliers', suppliers.size);
        const create = document.getElementById('repl-create-orders');
        if (create) create.disabled = suppliers.size === 0;
    };
    root.addEventListener('input', (e) => { if (e.target.closest('.repl-row')) recalc(); });
    root.addEventListener('change', (e) => { if (e.target.closest('.repl-row')) recalc(); });

    // Filtros por prioridad y búsqueda.
    const search = document.getElementById('repl-search');
    const applyFilters = () => {
        const term = (search?.value || '').trim().toLowerCase();
        rows.forEach((row) => {
            const byPriority = !activeFilter
                || (activeFilter === 'sin-proveedor' ? !row.querySelector('.repl-supplier').value : row.dataset.priority === activeFilter);
            row.hidden = !(byPriority && (!term || row.dataset.search.includes(term)));
        });
    };
    root.querySelectorAll('[data-repl-filter]').forEach((btn) => btn.addEventListener('click', () => {
        root.querySelectorAll('[data-repl-filter]').forEach((b) => b.classList.toggle('active', b === btn));
        activeFilter = btn.dataset.replFilter;
        applyFilters();
    }));
    search?.addEventListener('input', applyFilters);

    document.getElementById('repl-select-all')?.addEventListener('change', (e) => {
        rows.filter((row) => !row.hidden).forEach((row) => { row.querySelector('.repl-check').checked = e.target.checked; });
        recalc();
    });

    // Solo se envían las líneas seleccionadas (evita superar max_input_vars con catálogos grandes).
    document.getElementById('repl-orders-form')?.addEventListener('submit', (e) => {
        rows.forEach((row) => {
            if (!row.querySelector('.repl-check').checked) {
                row.querySelectorAll('input:not(.repl-check), select').forEach((el) => { el.disabled = true; });
            }
        });
        if (e.defaultPrevented) rows.forEach((row) => row.querySelectorAll('input, select').forEach((el) => { el.disabled = false; }));
    });
    window.addEventListener('pageshow', () => rows.forEach((row) => row.querySelectorAll('input, select').forEach((el) => { el.disabled = false; })));

    // Informe ejecutivo con IA.
    const aiBtn = document.getElementById('repl-ai-btn');
    const aiOut = document.getElementById('repl-ai-output');
    const aiMeta = document.getElementById('repl-ai-meta');
    aiBtn?.addEventListener('click', async () => {
        const body = new FormData();
        body.append(root.dataset.csrfName, root.dataset.csrfHash);
        body.append('refresh', aiBtn.dataset.hasSummary === '1' ? '1' : '0');
        aiBtn.disabled = true;
        aiOut.hidden = false;
        aiOut.classList.add('is-loading');
        const previous = aiOut.textContent;
        aiOut.textContent = 'Analizando los resultados con el modelo de IA… puede demorar hasta un minuto.';
        try {
            const response = await fetch(root.dataset.aiUrl, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            const data = await response.json();
            if (data.csrfHash) root.dataset.csrfHash = data.csrfHash;
            if (!response.ok) throw new Error(data.error || 'No se pudo generar el informe.');
            aiOut.textContent = data.summary;
            aiMeta.textContent = 'Generado ' + new Date(data.generated_at.replace(' ', 'T')).toLocaleString('es-AR') + ' · ' + data.provider
                + (data.provider === 'reglas' ? ' (el modelo de IA no respondió; se muestran los hallazgos del motor)' : '');
            aiBtn.dataset.hasSummary = '1';
            aiBtn.querySelector('span').textContent = 'Regenerar';
        } catch (error) {
            aiOut.textContent = previous || '';
            aiOut.hidden = !previous;
            aiMeta.textContent = error.message;
        } finally {
            aiOut.classList.remove('is-loading');
            aiBtn.disabled = false;
        }
    });

    // Gráficos por producto: se construyen al abrir "¿Por qué?".
    root.addEventListener('toggle', (e) => {
        const details = e.target;
        if (!details.open || !details.matches('.repl-why') || details.dataset.chartsReady || !window.CodexCharts) return;
        details.dataset.chartsReady = '1';
        const info = JSON.parse(details.dataset.replChart);
        const past = info.series.length;
        const labels = info.series.map((_, i) => (i === past - 1 ? 'Últ.' : '-' + (past - 1 - i))).concat(['+1', '+2', '+3', '+4']);
        window.CodexCharts.create(details.querySelector('[data-role=demand]'), {
            type: 'bar', format: 'number',
            data: { labels, datasets: [
                { label: 'Vendido', color: 'violet', data: info.series.concat([null, null, null, null]) },
                { type: 'line', label: 'Pronóstico (' + info.method + ')', color: 'orange', borderDash: [6, 4], tension: 0,
                    data: info.series.map((_, i) => (i === past - 1 ? info.forecast : null)).concat([info.forecast, info.forecast, info.forecast, info.forecast]) },
            ] },
            options: { scales: { x: { title: { display: true, text: 'Semanas' } } } },
        });
        const p = info.projection;
        const flat = (v) => p.days.map(() => v);
        window.CodexCharts.create(details.querySelector('[data-role=stock]'), {
            type: 'line', format: 'number',
            data: { labels: p.days.map((d) => (d === p.arrival_day ? 'Llega ' + d : String(d))), datasets: [
                { label: 'Comprando ' + info.qty + ' u hoy', color: 'green', data: p.with, stepped: false, fill: true },
                { label: 'Sin comprar', color: 'red', data: p.without, borderDash: [5, 4] },
                { label: 'Punto de pedido', color: 'gray', data: flat(p.reorder_point), borderWidth: 1.5, borderDash: [2, 3], backgroundColor: 'transparent' },
                { label: 'Stock de seguridad', color: 'amber', data: flat(p.safety_stock), borderWidth: 1.5, borderDash: [2, 3], backgroundColor: 'transparent' },
            ] },
            options: { scales: { x: { ticks: { maxTicksLimit: 8 } } }, plugins: { legend: { labels: { font: { size: 10 } } } } },
        });
    }, true);

    recalc();
})();
