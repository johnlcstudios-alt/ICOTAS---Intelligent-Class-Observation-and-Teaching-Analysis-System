/* Shared Chart.js renderers — Aurora palette, theme aware.
   Charts are progressively enhanced: without JavaScript the surrounding
   tables still communicate the data. */
(function () {
    'use strict';

    function read(id) {
        const el = document.getElementById(id);
        if (!el) { return null; }
        try { return JSON.parse(el.textContent); } catch (e) { return null; }
    }

    function palette() {
        return (window.ICOTAS && window.ICOTAS.palette) ||
               ['#6366f1', '#a855f7', '#0d9488', '#f59e0b', '#e11d48', '#0284c7', '#94a3b8'];
    }

    function isDark() {
        return document.documentElement.getAttribute('data-theme') === 'dark';
    }

    function gridColor() {
        return isDark() ? 'rgba(148,163,184,.14)' : 'rgba(100,116,139,.12)';
    }

    function fillColor(alpha) {
        return isDark() ? 'rgba(129,140,248,' + (alpha || .16) + ')' : 'rgba(99,102,241,' + (alpha || .10) + ')';
    }

    function borderColor() {
        return isDark() ? '#a5b4fc' : '#4f46e5';
    }

    function make(id, config) {
        const canvas = document.getElementById(id);
        if (!canvas || !window.Chart) { return null; }
        return new Chart(canvas, config);
    }

    window.ICOTASCharts = {
        bar: function (id, labels, values, label, max) {
            return make(id, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [{
                        label: label || 'Average', data: values,
                        backgroundColor: function (ctx) {
                            const chart = ctx.chart;
                            const { ctx: c, chartArea } = chart;
                            if (!chartArea) return 'rgba(99,102,241,.8)';
                            const g = c.createLinearGradient(0, chartArea.bottom, 0, chartArea.top);
                            g.addColorStop(0, 'rgba(99,102,241,.45)');
                            g.addColorStop(1, 'rgba(168,85,247,.9)');
                            return g;
                        },
                        borderRadius: 7, maxBarThickness: 38, borderSkipped: false
                    }]
                },
                options: {
                    responsive: true, maintainAspectRatio: false,
                    scales: { y: { beginAtZero: true, max: max || undefined, grid: { color: gridColor() }, ticks: { precision: 1 } }, x: { grid: { display: false } } },
                    plugins: { legend: { display: false } }
                }
            });
        },
        line: function (id, labels, values, label, max) {
            const p = palette();
            return make(id, {
                type: 'line',
                data: {
                    labels: labels,
                    datasets: [{
                        label: label || 'Average', data: values,
                        borderColor: borderColor(),
                        backgroundColor: fillColor(.12),
                        fill: true, tension: .38,
                        pointRadius: 3.5, pointBorderWidth: 2,
                        pointBackgroundColor: isDark() ? '#0f172a' : '#ffffff',
                        pointBorderColor: p[1] || '#a855f7',
                        pointHoverRadius: 5.5, borderWidth: 2.5
                    }]
                },
                options: {
                    responsive: true, maintainAspectRatio: false,
                    scales: { y: { beginAtZero: false, min: 1, max: max || 5, grid: { color: gridColor() } }, x: { grid: { display: false } } },
                    plugins: { legend: { display: false } }
                }
            });
        },
        doughnut: function (id, labels, values) {
            const p = palette();
            return make(id, {
                type: 'doughnut',
                data: {
                    labels: labels,
                    datasets: [{
                        data: values,
                        backgroundColor: [p[0], p[3], p[4], p[1], p[2], p[5], p[6]],
                        borderWidth: 2,
                        borderColor: isDark() ? '#0f172a' : '#ffffff',
                        hoverOffset: 6
                    }]
                },
                options: { responsive: true, maintainAspectRatio: false, cutout: '64%', plugins: { legend: { position: 'bottom' } } }
            });
        },
        initFromJson: function () {
            document.querySelectorAll('[data-chart]').forEach(function (canvas) {
                const config = read(canvas.id + '_data');
                if (!config) { return; }
                const type = canvas.getAttribute('data-chart');
                const fn = window.ICOTASCharts[type];
                if (fn) { fn(canvas.id, config.labels || [], config.values || [], config.label || '', config.max || 0); }
            });
        }
    };

    document.addEventListener('DOMContentLoaded', function () {
        if (window.Chart) { window.ICOTASCharts.initFromJson(); }
    });
})();