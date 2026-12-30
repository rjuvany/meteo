/**
 * Shared helpers: configuration, translations, Catalan formatting, API
 * access, theme toggle and service-worker registration.
 */

const readJson = (id) => {
    const el = document.getElementById(id);
    if (!el) return {};
    try {
        return JSON.parse(el.textContent || '{}');
    } catch {
        return {};
    }
};

export const config = readJson('app-config');
export const i18n = readJson('i18n');
const TZ = config.timezone || 'Europe/Madrid';
const LOCALE = 'ca-ES';

/** Translation lookup with dot keys and :param replacement. */
export function t(key, params = {}) {
    let node = i18n;
    for (const part of key.split('.')) {
        if (node && typeof node === 'object' && part in node) {
            node = node[part];
        } else {
            return key;
        }
    }
    if (typeof node !== 'string') return key;
    // Whole placeholder names only, so ":page" never matches inside ":pages".
    return node.replace(/:([a-z_][a-z0-9_]*)/gi, (m, k) => (k in params ? String(params[k]) : m));
}

const numberFormats = new Map();
export function num(value, decimals = 1, missing = '—') {
    if (value === null || value === undefined || Number.isNaN(Number(value))) return missing;
    if (!numberFormats.has(decimals)) {
        numberFormats.set(decimals, new Intl.NumberFormat(LOCALE, { minimumFractionDigits: decimals, maximumFractionDigits: decimals }));
    }
    const rounded = Number(Number(value).toFixed(decimals));
    return numberFormats.get(decimals).format(Object.is(rounded, -0) ? 0 : rounded);
}

export function signed(value, decimals = 1) {
    if (value === null || value === undefined) return '—';
    const sign = value > 0 ? '+' : value < 0 ? '−' : '±';
    return sign + num(Math.abs(value), decimals);
}

const timeFmt = new Intl.DateTimeFormat(LOCALE, { timeZone: TZ, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
const dateTimeFmt = new Intl.DateTimeFormat(LOCALE, { timeZone: TZ, day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
const longDateFmt = new Intl.DateTimeFormat(LOCALE, { timeZone: TZ, weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
const shortDateFmt = new Intl.DateTimeFormat(LOCALE, { timeZone: TZ, day: 'numeric', month: 'short' });
const dayFmt = new Intl.DateTimeFormat(LOCALE, { timeZone: TZ, day: 'numeric', month: 'short', year: 'numeric' });
const axisFmt = new Intl.DateTimeFormat(LOCALE, { timeZone: TZ, day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });

export const fmt = {
    time: (iso) => (iso ? timeFmt.format(new Date(iso)) : '—'),
    dateTime: (iso) => (iso ? dateTimeFmt.format(new Date(iso)) : '—'),
    longDate: (date) => longDateFmt.format(date),
    shortDate: (iso) => (iso ? shortDateFmt.format(new Date(iso)) : '—'),
    day: (iso) => (iso ? dayFmt.format(new Date(iso)) : '—'),
    axis: (ms) => axisFmt.format(new Date(ms)),
    age(seconds) {
        if (seconds === null || seconds === undefined) return '—';
        const s = Math.max(0, Math.round(seconds));
        let value;
        if (s < 90) value = t('status.seconds', { n: s });
        else if (s < 5400) value = t('status.minutes', { n: Math.round(s / 60) });
        else if (s < 172800) value = t('status.hours', { n: Math.round(s / 3600) });
        else value = t('status.days', { n: Math.round(s / 86400) });
        return t('status.ago', { value });
    },
    duration(seconds) {
        if (seconds === null || seconds === undefined) return '—';
        const h = Math.floor(seconds / 3600);
        const m = Math.floor((seconds % 3600) / 60);
        return `${h} h ${String(m).padStart(2, '0')} min`;
    },
};

/** Local wall-clock parts in the station time zone (for date inputs). */
export function localParts(date = new Date()) {
    const parts = Object.fromEntries(
        new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
            .formatToParts(date)
            .map((p) => [p.type, p.value]),
    );
    return { date: `${parts.year}-${parts.month}-${parts.day}`, time: `${parts.hour}:${parts.minute}` };
}

export class ApiError extends Error {
    constructor(message, status, code) {
        super(message);
        this.status = status;
        this.code = code;
    }
}

/** GET an internal API endpoint and return its "data" member. */
export async function api(path, params = {}, { signal } = {}) {
    const url = new URL(path, window.location.origin);
    for (const [key, value] of Object.entries(params)) {
        if (value !== null && value !== undefined && value !== '') url.searchParams.set(key, String(value));
    }
    const response = await fetch(url, { headers: { Accept: 'application/json' }, signal, credentials: 'same-origin' });
    let body = null;
    try {
        body = await response.json();
    } catch {
        body = null;
    }
    if (!response.ok) {
        throw new ApiError(body?.error?.message || `HTTP ${response.status}`, response.status, body?.error?.code || 'http_error');
    }
    const result = body?.data ?? null;
    if (result && typeof result === 'object') {
        Object.defineProperty(result, '__cached', { value: response.headers.get('X-From-Cache') === '1', enumerable: false });
    }
    return result;
}

export function setText(el, text) {
    if (el && el.textContent !== text) el.textContent = text;
}

/** Reads a dot path from an object. */
export function pick(obj, path) {
    return path.split('.').reduce((node, key) => (node && typeof node === 'object' ? node[key] : undefined), obj);
}

/** Theme toggle button wiring (shared by all pages). */
export function initThemeToggle() {
    const button = document.getElementById('theme-toggle');
    const label = document.getElementById('theme-label');
    if (!button || !window.meteoTheme) return;
    const update = () => {
        const mode = window.meteoTheme.current();
        const text = t(`app.theme_${mode}`);
        setText(label, text);
        button.title = `${t('app.theme')}: ${text}`;
    };
    button.addEventListener('click', () => {
        window.meteoTheme.cycle();
        update();
    });
    update();
}

export function onThemeChange(callback) {
    document.documentElement.addEventListener('themechange', callback);
}

/** Registers the service worker and reports connectivity changes. */
export function initPwa(onConnectivity) {
    const banner = document.getElementById('offline-banner');
    const update = () => {
        const offline = !navigator.onLine;
        if (banner) banner.hidden = !offline;
        onConnectivity?.(!offline);
    };
    window.addEventListener('online', update);
    window.addEventListener('offline', update);
    update();

    if ('serviceWorker' in navigator && window.isSecureContext) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register('/service-worker.js', { scope: '/' }).catch(() => { /* optional */ });
        });
    }
}

/** Runs a callback once an element scrolls near the viewport. */
export function whenVisible(el, callback, rootMargin = '200px') {
    if (!('IntersectionObserver' in window)) {
        callback();
        return;
    }
    const observer = new IntersectionObserver((entries) => {
        if (entries.some((e) => e.isIntersecting)) {
            observer.disconnect();
            callback();
        }
    }, { rootMargin });
    observer.observe(el);
}

export function debounce(fn, wait = 150) {
    let timer;
    return (...args) => {
        clearTimeout(timer);
        timer = setTimeout(() => fn(...args), wait);
    };
}
