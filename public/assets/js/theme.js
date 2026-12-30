/*
 * Theme bootstrap (classic script, loaded in <head> to avoid a flash of the
 * wrong theme). Modes: auto (follows the system), light, dark. The choice is
 * stored in localStorage.
 */
(function () {
    'use strict';
    var KEY = 'meteo-theme';
    var MODES = ['auto', 'light', 'dark'];
    var root = document.documentElement;

    function stored() {
        try {
            var value = localStorage.getItem(KEY);
            return MODES.indexOf(value) >= 0 ? value : 'auto';
        } catch (e) {
            return 'auto';
        }
    }

    function isDark(mode) {
        return mode === 'dark' || (mode === 'auto' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
    }

    function apply(mode) {
        root.setAttribute('data-theme', mode);
        root.dispatchEvent(new CustomEvent('themechange', { detail: { mode: mode, dark: isDark(mode) } }));
    }

    apply(stored());

    window.meteoTheme = {
        current: stored,
        isDark: function () { return isDark(stored()); },
        set: function (mode) {
            try { localStorage.setItem(KEY, mode); } catch (e) { /* private mode */ }
            apply(mode);
        },
        cycle: function () {
            var next = MODES[(MODES.indexOf(stored()) + 1) % MODES.length];
            this.set(next);
            return next;
        }
    };

    if (window.matchMedia) {
        var mq = window.matchMedia('(prefers-color-scheme: dark)');
        var onChange = function () { if (stored() === 'auto') { apply('auto'); } };
        if (mq.addEventListener) { mq.addEventListener('change', onChange); } else if (mq.addListener) { mq.addListener(onChange); }
    }
})();
