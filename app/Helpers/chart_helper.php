<?php

/**
 * Gráficos (Chart.js) declarativos: la vista arma un array de configuración y
 * public/assets/js/codex-charts.js crea el gráfico, también después de cada refresco AJAX.
 *
 * Extensiones admitidas en $config (además de type/data/options de Chart.js):
 *  - format: 'money' | 'number' | 'days' | 'percent'  → formato es-AR de ejes y tooltips.
 *  - currency: texto que acompaña los montos (por ejemplo 'ARS').
 *  - data.datasets[].color: 'violet' | 'green' | 'red' | 'orange' | 'blue' | 'gray' | 'amber'.
 *  - data.datasets[].colors: lista de colores de la paleta, uno por barra o porción.
 *  - data.datasets[].format / axis: formato propio de la serie y eje 'y1' (secundario).
 */
if (! function_exists('chart_canvas')) {
    function chart_canvas(array $config, string $label, int $height = 260, string $class = ''): string
    {
        $json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return '<div class="codex-chart ' . esc($class, 'attr') . '" style="height:' . max(80, $height) . 'px">'
            . '<canvas role="img" aria-label="' . esc($label, 'attr') . '" data-chart="' . esc((string) $json, 'attr') . '"></canvas></div>';
    }
}
