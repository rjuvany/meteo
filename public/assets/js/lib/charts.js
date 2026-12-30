/**
 * ECharts integration: lazy loading of the locally hosted library, theme
 * aware colours, shared options and chart actions (reset zoom, PNG export,
 * fullscreen). Tooltips use richText rendering so no inline-style HTML is
 * generated (strict CSP).
 */
import { config, fmt, num, t, onThemeChange, debounce } from './core.js';

let loader = null;

export function loadECharts() {
    if (window.echarts) return Promise.resolve(window.echarts);
    if (!loader) {
        loader = new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = `/assets/vendor/echarts.min.js?v=${encodeURIComponent(config.assetVersion || '')}`;
            script.async = true;
            script.onload = () => resolve(window.echarts);
            script.onerror = () => {
                loader = null;
                reject(new Error('ECharts failed to load'));
            };
            document.head.appendChild(script);
        });
    }
    return loader;
}

const css = (name) => getComputedStyle(document.documentElement).getPropertyValue(name).trim();

export function palette() {
    return {
        text: css('--text'),
        muted: css('--text-muted'),
        soft: css('--text-soft'),
        border: css('--border'),
        surface: css('--surface-solid'),
        bg: css('--bg-elevated'),
        temp: css('--c-temp'),
        temp2: css('--c-temp-2'),
        hum: css('--c-hum'),
        press: css('--c-press'),
        wind: css('--c-wind'),
        gust: css('--c-gust'),
        rain: css('--c-rain'),
        solar: css('--c-solar'),
        uv: css('--c-uv'),
        air: css('--c-air'),
    };
}

/** Colour per metric (theme aware). */
export function metricColor(metric, p = palette()) {
    const map = {
        outdoor_temperature: p.temp,
        indoor_temperature: '#c2410c',
        feels_like: '#e11d48',
        dew_point: p.temp2,
        heat_index: '#b91c1c',
        wind_chill: '#0369a1',
        outdoor_humidity: p.hum,
        indoor_humidity: '#0891b2',
        pressure_relative: p.press,
        pressure_absolute: '#8b5cf6',
        wind_speed: p.wind,
        wind_gust: p.gust,
        wind_direction: p.soft,
        rainfall: p.rain,
        rainfall_rate: '#1d4ed8',
        solar_radiation: p.solar,
        uv_index: p.uv,
        pm1: '#65a30d',
        pm25: p.air,
        pm10: '#a16207',
        co2: '#64748b',
    };
    return map[metric] || p.muted;
}

const registry = new Map();

/** Creates (or returns) a chart instance bound to an element. */
export async function createChart(el) {
    const echarts = await loadECharts();
    if (registry.has(el)) return registry.get(el).chart;
    el.querySelector('.chart__placeholder')?.remove();
    const chart = echarts.init(el, null, { renderer: 'canvas', locale: 'EN' });
    const resize = debounce(() => chart.resize(), 120);
    const ro = 'ResizeObserver' in window ? new ResizeObserver(resize) : null;
    ro?.observe(el);
    registry.set(el, { chart, render: null });
    return chart;
}

/** Stores a render function so charts are redrawn on theme change. */
export function setRenderer(el, render) {
    const entry = registry.get(el);
    if (entry) entry.render = render;
}

onThemeChange(() => {
    for (const { render } of registry.values()) render?.();
});

export function chartFor(el) {
    return registry.get(el)?.chart ?? null;
}

export function showMessage(el, message) {
    const chart = chartFor(el);
    chart?.clear();
    let note = el.querySelector('.chart__placeholder');
    if (!note) {
        note = document.createElement('p');
        note.className = 'chart__placeholder';
        el.appendChild(note);
    }
    note.textContent = message;
}

export function clearMessage(el) {
    el.querySelector('.chart__placeholder')?.remove();
}

/** Base option shared by all charts. */
export function baseOption(p = palette()) {
    return {
        animation: !window.matchMedia('(prefers-reduced-motion: reduce)').matches,
        animationDuration: 400,
        backgroundColor: 'transparent',
        textStyle: { fontFamily: getComputedStyle(document.body).fontFamily, color: p.muted },
        aria: { enabled: true },
        grid: { left: 8, right: 8, top: 36, bottom: 28, containLabel: true },
        legend: {
            type: 'scroll',
            top: 0,
            left: 'center',
            textStyle: { color: p.muted, fontSize: 12 },
            pageIconColor: p.muted,
            pageTextStyle: { color: p.muted },
            itemWidth: 14,
            itemHeight: 8,
        },
        tooltip: {
            trigger: 'axis',
            renderMode: 'richText',
            confine: true,
            backgroundColor: p.surface,
            borderColor: p.border,
            textStyle: { color: p.text, fontSize: 12 },
            axisPointer: { type: 'line', lineStyle: { color: p.soft, type: 'dashed' } },
        },
    };
}

const TZ = config.timezone || 'Europe/Madrid';
const axisFormats = {
    time: new Intl.DateTimeFormat('ca-ES', { timeZone: TZ, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }),
    dayTime: new Intl.DateTimeFormat('ca-ES', { timeZone: TZ, day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }),
    day: new Intl.DateTimeFormat('ca-ES', { timeZone: TZ, day: 'numeric', month: 'short' }),
    month: new Intl.DateTimeFormat('ca-ES', { timeZone: TZ, month: 'short', year: 'numeric' }),
    year: new Intl.DateTimeFormat('ca-ES', { timeZone: TZ, year: 'numeric' }),
};

/** Axis label formatter in Catalan, chosen from the visible span. */
export function timeLabel(spanSeconds) {
    if (spanSeconds <= 36 * 3600) return (v) => axisFormats.time.format(new Date(v));
    if (spanSeconds <= 8 * 86400) return (v) => axisFormats.dayTime.format(new Date(v));
    if (spanSeconds <= 200 * 86400) return (v) => axisFormats.day.format(new Date(v));
    if (spanSeconds <= 6 * 366 * 86400) return (v) => axisFormats.month.format(new Date(v));
    return (v) => axisFormats.year.format(new Date(v));
}

export function timeAxis(p = palette(), spanSeconds = 86400, extra = {}) {
    return {
        type: 'time',
        axisLine: { lineStyle: { color: p.border } },
        axisTick: { show: false },
        splitLine: { show: false },
        axisLabel: { color: p.soft, fontSize: 11, hideOverlap: true, formatter: timeLabel(spanSeconds) },
        ...extra,
    };
}

export function valueAxis(p, { name = '', position = 'left', offset = 0, color, min, max, inverse = false } = {}) {
    return {
        type: 'value',
        name,
        nameTextStyle: { color: color || p.soft, fontSize: 11, align: position === 'left' ? 'left' : 'right' },
        position,
        offset,
        min,
        max,
        inverse,
        scale: min === undefined,
        axisLine: { show: !!color, lineStyle: { color: color || p.border } },
        axisLabel: { color: color || p.soft, fontSize: 11, formatter: (v) => num(v, Math.abs(v) < 10 && v % 1 !== 0 ? 1 : 0) },
        splitLine: { show: position === 'left' && offset === 0, lineStyle: { color: p.border } },
    };
}

/** Tooltip formatter for time series (Catalan dates, units, missing data). */
export function timeTooltip(unitBySeries, decimalsBySeries) {
    return (params) => {
        const list = Array.isArray(params) ? params : [params];
        if (!list.length) return '';
        const ts = list[0].axisValue ?? list[0].value?.[0];
        const lines = [fmt.axis(ts)];
        for (const p of list) {
            const value = Array.isArray(p.value) ? p.value[1] : p.value;
            const unit = unitBySeries[p.seriesName] ?? '';
            const decimals = decimalsBySeries[p.seriesName] ?? 1;
            const text = value === null || value === undefined ? t('charts.missing') : `${num(value, decimals)}${unit ? ` ${unit}` : ''}`;
            lines.push(`${p.marker}${p.seriesName}: ${text}`);
        }
        return lines.join('\n');
    };
}

export const dataZoom = (p) => [
    { type: 'inside', throttle: 50, zoomOnMouseWheel: 'shift', moveOnMouseWheel: false },
    {
        type: 'slider',
        height: 18,
        bottom: 4,
        borderColor: 'transparent',
        backgroundColor: 'transparent',
        fillerColor: 'rgba(120, 150, 200, .15)',
        dataBackground: { lineStyle: { color: p.soft, opacity: 0.5 }, areaStyle: { color: p.soft, opacity: 0.1 } },
        handleStyle: { color: p.surface, borderColor: p.soft },
        textStyle: { color: p.soft, fontSize: 10 },
        labelFormatter: (value) => fmt.axis(value),
        brushSelect: false,
    },
];

/** Wires toolbar buttons: reset zoom, PNG export, fullscreen. */
export function initChartToolbar(resolveElement) {
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-chart-action]');
        if (!button) return;
        const el = resolveElement(button.dataset.chartTarget);
        const chart = el ? chartFor(el) : null;
        if (!el) return;
        switch (button.dataset.chartAction) {
            case 'reset':
                chart?.dispatchAction({ type: 'dataZoom', start: 0, end: 100 });
                chart?.dispatchAction({ type: 'restore' });
                break;
            case 'png': {
                if (!chart) return;
                const p = palette();
                const url = chart.getDataURL({ type: 'png', pixelRatio: 2, backgroundColor: p.bg || '#ffffff' });
                const a = document.createElement('a');
                a.href = url;
                a.download = `meteo-${button.dataset.chartTarget}-${new Date().toISOString().slice(0, 16).replace(/[:T]/g, '')}.png`;
                document.body.appendChild(a);
                a.click();
                a.remove();
                break;
            }
            case 'fullscreen': {
                const card = el.closest('.chart-card');
                if (!card) return;
                if (document.fullscreenElement) {
                    document.exitFullscreen?.();
                } else if (card.requestFullscreen) {
                    card.requestFullscreen().catch(() => {});
                } else if (card.webkitRequestFullscreen) {
                    card.webkitRequestFullscreen();
                }
                break;
            }
            default:
        }
    });
    document.addEventListener('fullscreenchange', () => {
        for (const { chart } of registry.values()) setTimeout(() => chart.resize(), 60);
    });
}
