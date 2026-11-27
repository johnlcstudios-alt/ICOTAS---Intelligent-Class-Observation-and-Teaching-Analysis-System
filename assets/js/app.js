(function () {
    'use strict';

    /* ================================================================
     * Theme (light / dark) with persistence
     * ================================================================ */
    const THEME_KEY = 'icotas-theme';
    function currentTheme() {
        return document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
    }
    function applyThemeIcon() {
        const icon = document.querySelector('[data-theme-icon]');
        if (!icon) return;
        icon.className = currentTheme() === 'dark' ? 'bi bi-sun' : 'bi bi-moon-stars';
    }
    document.querySelectorAll('[data-theme-toggle]').forEach(function (button) {
        button.addEventListener('click', function () {
            const next = currentTheme() === 'dark' ? 'light' : 'dark';
            if (next === 'dark') {
                document.documentElement.setAttribute('data-theme', 'dark');
            } else {
                document.documentElement.removeAttribute('data-theme');
            }
            try { localStorage.setItem(THEME_KEY, next); } catch (e) {}
            applyThemeIcon();
            if (window.ICOTAS && typeof window.ICOTAS.onThemeChange === 'function') {
                window.ICOTAS.onThemeChange(next);
            }
        });
    });
    applyThemeIcon();

    // ================================================================
    // Mobile sidebar
    // ================================================================
    const sidebar = document.getElementById('appSidebar');
    const toggles = document.querySelectorAll('[data-sidebar-toggle]');
    if (sidebar) {
        toggles.forEach(function (button) {
            button.addEventListener('click', function () {
                sidebar.classList.toggle('open');
                let backdrop = document.querySelector('.sidebar-backdrop');
                if (sidebar.classList.contains('open')) {
                    if (!backdrop) {
                        backdrop = document.createElement('div');
                        backdrop.className = 'sidebar-backdrop';
                        document.body.appendChild(backdrop);
                        backdrop.addEventListener('click', closeSidebar);
                    }
                } else if (backdrop) {
                    backdrop.remove();
                }
            });
        });
    }
    function closeSidebar() {
        if (!sidebar) { return; }
        sidebar.classList.remove('open');
        const backdrop = document.querySelector('.sidebar-backdrop');
        if (backdrop) { backdrop.remove(); }
    }

    // ================================================================
    // Show / hide password fields
    // ================================================================
    document.querySelectorAll('[data-toggle-password]').forEach(function (button) {
        button.addEventListener('click', function () {
            const field = document.querySelector(button.getAttribute('data-toggle-password'));
            if (!field) { return; }
            const reveal = field.type === 'password';
            field.type = reveal ? 'text' : 'password';
            button.innerHTML = '<i class="bi ' + (reveal ? 'bi-eye-slash' : 'bi-eye') + '"></i>';
            button.setAttribute('aria-label', reveal ? 'Hide password' : 'Show password');
        });
    });

    // ================================================================
    // Confirm destructive actions
    // ================================================================
    document.querySelectorAll('[data-confirm]').forEach(function (element) {
        element.addEventListener('click', function (event) {
            if (!window.confirm(element.getAttribute('data-confirm'))) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        });
    });

    // ================================================================
    // Copy buttons
    // ================================================================
    document.querySelectorAll('[data-copy]').forEach(function (button) {
        button.addEventListener('click', function () {
            const target = document.querySelector(button.getAttribute('data-copy'));
            const text = target ? (target.value || target.textContent) : button.getAttribute('data-copy-text');
            if (!text) { return; }
            const done = function () {
                const original = button.innerHTML;
                button.innerHTML = '<i class="bi bi-check2"></i> Copied';
                setTimeout(function () { button.innerHTML = original; }, 1800);
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text.trim()).then(done).catch(function () {});
            } else {
                const area = document.createElement('textarea');
                area.value = text.trim();
                document.body.appendChild(area);
                area.select();
                try { document.execCommand('copy'); done(); } catch (e) {}
                area.remove();
            }
        });
    });

    // ================================================================
    // Dismiss alerts after a while
    // ================================================================
    document.querySelectorAll('.app-alert').forEach(function (alert) {
        setTimeout(function () {
            if (window.bootstrap && bootstrap.Alert) {
                bootstrap.Alert.getOrCreateInstance(alert).close();
            }
        }, 9000);
    });

    // ================================================================
    // Tooltips
    // ================================================================
    if (window.bootstrap) {
        document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (el) {
            bootstrap.Tooltip.getOrCreateInstance(el);
        });
    }

    // ================================================================
    // Disable double submit on forms
    // ================================================================
    document.querySelectorAll('form[data-single-submit]').forEach(function (form) {
        form.addEventListener('submit', function () {
            const button = form.querySelector('button[type="submit"]');
            if (button) {
                setTimeout(function () {
                    button.disabled = true;
                    button.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Working…';
                }, 10);
            }
        });
    });

    // ================================================================
    // Chart defaults — theme aware
    // ================================================================
    function chartColors() {
        const dark = currentTheme() === 'dark';
        return {
            family: '"Inter", "Segoe UI", system-ui, sans-serif',
            color: dark ? '#94a3b8' : '#64748b',
            grid: dark ? 'rgba(148, 163, 184, .14)' : 'rgba(100, 116, 139, .12)',
            tooltipBg: dark ? '#1e1b4b' : '#312e81'
        };
    }
    function applyChartDefaults() {
        if (!window.Chart) return;
        const c = chartColors();
        Chart.defaults.font.family = c.family;
        Chart.defaults.color = c.color;
        Chart.defaults.borderColor = c.grid;
        Chart.defaults.plugins.legend.labels.usePointStyle = true;
        Chart.defaults.plugins.legend.labels.boxWidth = 8;
        Chart.defaults.plugins.tooltip.backgroundColor = c.tooltipBg;
        Chart.defaults.plugins.tooltip.padding = 12;
        Chart.defaults.plugins.tooltip.cornerRadius = 10;
    }
    applyChartDefaults();

    window.ICOTAS = {
        palette: ['#6366f1', '#a855f7', '#0d9488', '#f59e0b', '#e11d48', '#0284c7', '#94a3b8'],
        closeSidebar: closeSidebar,
        theme: currentTheme,
        onThemeChange: null
    };

    // Let pages re-theme charts when the toggle flips.
    document.querySelectorAll('[data-theme-toggle]').forEach(function (button) {
        button.addEventListener('click', function () {
            applyChartDefaults();
            if (window.ICOTAS.onThemeChange) { window.ICOTAS.onThemeChange(currentTheme()); }
        });
    });
})();