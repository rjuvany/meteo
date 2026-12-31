/**
 * Live dashboard: periodic refresh from the internal API with minimal DOM
 * updates, pause while hidden, stale/offline indication, sparklines and
 * lazily loaded interactive charts.
 */
import { api, config, fmt, i18n, initPwa, initThemeToggle, localParts, num, pick, setText, signed, t, whenVisible } from './lib/core.js';
import {
    baseOption, clearMessage, createChart, dataZoom, metricColor, palette, setRenderer, showMessage,
    timeAxis, timeTooltip, valueAxis,
} from './lib/charts.js';

const REFRESH_MS = Math.max(15, Number(config.refreshInterval) || 60) * 1000;
const SERIES_REFRESH_MS = 5 * 60 * 1000;
const FORECAST_REFRESH_MS = 30 * 60 * 1000;
const root = document.getElementById('dashboard');

let data = null;
let timer = null;
let lastFetch = 0;
let inFlight = null;
let online = navigator.onLine;
let chartRange = '24h';
let chartsStarted = false;
let lastSeriesFetch = 0;

/* ------------------------------------------------------------------ */
/* Formatting of bound elements                                        */
/* ------------------------------------------------------------------ */

const ICON_HREF = (name) => `/assets/icons/sprite.svg#i-${name}`;

function conditionLabel(c) {
    if (!c) return '—';
    if (c.code === 'rain') return t(`rain_intensity.${c.rain_intensity || 'moderate'}`);
    return t(`condition.${c.code}`);
}

function conditionIcon(c) {
    if (!c) return 'sun-dim';
    const day = c.is_day !== false;
    switch (c.code) {
        case 'clear': return day ? 'sun' : 'moon';
        case 'partly_cloudy': return day ? 'cloud-sun' : 'cloud-moon';
        case 'cloudy': return 'cloud';
        case 'mist': return 'cloud-fog';
        case 'rain':
            if (c.rain_intensity === 'light') return 'cloud-drizzle';
            if (['heavy', 'very_heavy', 'torrential'].includes(c.rain_intensity)) return 'cloud-rain-wind';
            return 'cloud-rain';
        case 'night': return 'moon-star';
        default: return day ? 'sun-dim' : 'moon-star';
    }
}

function skyFor(c) {
    if (!c) return 'day';
    if (c.code === 'rain') return 'rain';
    if (c.code === 'cloudy' || c.code === 'mist') return c.is_day === false ? 'night' : 'cloudy';
    return c.is_day === false ? 'night' : 'day';
}

function format(el, value, payload) {
    const spec = el.dataset.format || 'text';
    const missing = el.dataset.missing ?? '—';
    const [kind, arg] = spec.split(':');

    switch (kind) {
        case 'num':
            return num(value, Number(arg ?? 1), missing);
        case 'signed':
            return value === null || value === undefined ? '—' : signed(value, Number(arg ?? 1));
        case 'percent':
            return value === null || value === undefined ? missing : num(value * 100, 0);
        case 'time':
            return value ? fmt.time(value) : missing;
        case 'datetime':
            return value ? fmt.dateTime(value) : missing;
        case 'age':
            return value === null || value === undefined ? '' : `(${fmt.age(value)})`;
        case 'duration':
            return fmt.duration(value);
        case 'status':
            return t(`status.${value || 'no_data'}`);
        case 'enum':
            return value === null || value === undefined || value === '' ? '—' : t(`${arg}.${value}`);
        case 'compass':
            return value === null || value === undefined ? '—' : (i18n.compass?.[value] ?? '—');
        case 'beaufort':
            return value === null || value === undefined ? '—' : `F${value} · ${i18n.beaufort?.[value] ?? ''}`;
        case 'condition':
            return conditionLabel(payload.condition);
        case 'pressureTrend': {
            const trend = payload.trends?.pressure?.trend;
            if (!trend) return t('trend.unknown');
            const rate = payload.trends.pressure.rate;
            return `${t(`trend.${trend}`)}${trend !== 'steady' && rate ? ` ${t(`pressure_rate.${rate}`)}` : ''}`.trim();
        }
        default:
            return value === null || value === undefined ? missing : String(value);
    }
}

/* ------------------------------------------------------------------ */
/* Rendering                                                           */
/* ------------------------------------------------------------------ */

function render(payload) {
    if (!root || !payload) return;

    root.querySelectorAll('[data-bind]').forEach((el) => {
        const value = pick(payload, el.dataset.bind);
        setText(el, format(el, value, payload));
        if (el.tagName === 'TIME' && typeof value === 'string') el.setAttribute('datetime', value);
    });
    document.querySelectorAll('.status-bar [data-bind]').forEach((el) => {
        setText(el, format(el, pick(payload, el.dataset.bind), payload));
    });

    root.querySelectorAll('[data-requires]').forEach((el) => {
        const present = el.dataset.requires.split(',').some((path) => {
            const v = pick(payload, path.trim());
            return v !== null && v !== undefined;
        });
        el.hidden = !present;
    });
    root.querySelectorAll('[data-show-if]').forEach((el) => {
        el.hidden = !pick(payload, el.dataset.showIf);
    });
    root.querySelectorAll('[data-unit-for]').forEach((el) => {
        const v = pick(payload, el.dataset.unitFor);
        el.hidden = v === null || v === undefined;
    });

    // Trends
    root.querySelectorAll('[data-trend-bind]').forEach((el) => {
        const trend = pick(payload, el.dataset.trendBind) || 'unknown';
        el.dataset.trend = trend;
        const use = el.querySelector('[data-trend-icon] use');
        const icon = trend === 'rising' ? 'trending-up' : trend === 'falling' ? 'trending-down' : 'minus';
        if (use && use.getAttribute('href') !== ICON_HREF(icon)) use.setAttribute('href', ICON_HREF(icon));
    });

    // Chips with colour state
    const chip = (selector, attr, path) => {
        const el = root.querySelector(selector);
        if (el) el.dataset[attr] = pick(payload, path) ?? '';
    };
    chip('.chip--rain', 'intensity', 'rain.intensity');
    chip('.chip--uv', 'risk', 'uv.risk');
    chip('.chip--air', 'band', 'air.pm25');

    // Compass needle (CSS transform, animated)
    const needle = root.querySelector('[data-compass-needle]');
    const direction = payload.values?.wind_direction;
    if (needle) {
        needle.hidden = direction === null || direction === undefined;
        if (!needle.hidden) {
            const current = Number(needle.dataset.angle ?? direction);
            // Rotate the short way round.
            let target = direction;
            const delta = ((direction - (current % 360) + 540) % 360) - 180;
            target = current + delta;
            needle.dataset.angle = String(target);
            needle.removeAttribute('transform');
            needle.style.transform = `rotate(${target}deg)`;
        }
    }

    // UV marker
    const marker = root.querySelector('[data-uv-marker]');
    const uv = payload.values?.uv_index;
    if (marker && uv !== null && uv !== undefined) {
        marker.setAttribute('x', String(Math.min(100, Math.max(0, (uv / 12) * 100)) - 0.8));
    }

    // Moon
    const moonPath = root.querySelector('[data-moon-path]');
    if (moonPath && payload.astronomy?.moon) moonPath.setAttribute('d', moonShape(payload.astronomy.moon.phase));

    // Condition icon and sky
    const conditionUse = root.querySelector('[data-condition-icon] use');
    const iconName = conditionIcon(payload.condition);
    if (conditionUse && conditionUse.getAttribute('href') !== ICON_HREF(iconName)) conditionUse.setAttribute('href', ICON_HREF(iconName));
    const sky = skyFor(payload.condition);
    document.body.classList.remove('sky--day', 'sky--night', 'sky--rain', 'sky--cloudy');
    document.body.classList.add(`sky--${sky}`);

    updateFreshness(payload);
}

/** Re-evaluates data age locally between fetches. */
function updateFreshness(payload = data) {
    if (!payload) return;
    const measured = payload.measured_at ? new Date(payload.measured_at).getTime() : null;
    const age = measured ? Math.max(0, (Date.now() - measured) / 1000) : null;
    const threshold = Number(payload.stale_threshold || config.staleThreshold || 900);
    const stale = age === null || age > threshold;
    let status = 'no_data';
    if (measured) {
        if (age > 3 * threshold) status = 'offline';
        else if (stale || !online || payload.status === 'stale') status = 'stale';
        else status = 'online';
    }

    const ageEl = document.querySelector('[data-bind="age_seconds"]');
    setText(ageEl, age === null ? '' : `(${fmt.age(age)})`);
    const statusEl = document.querySelector('[data-bind="status"]');
    setText(statusEl, t(`status.${status}`));
    const dot = document.querySelector('[data-status-dot]');
    if (dot) dot.className = `status-dot status-dot--${status}`;

    const staleAlert = document.getElementById('stale-alert');
    if (staleAlert) staleAlert.hidden = !(measured && stale);
    root?.classList.toggle('is-stale', Boolean(measured && stale));
}

/** SVG path for the lit part of the Moon (mirrors MoonShape.php). */
function moonShape(phase, cx = 50, cy = 50, r = 40) {
    const p = ((phase % 1) + 1) % 1;
    const k = Math.cos(2 * Math.PI * p);
    const rx = Math.abs(k) * r;
    const top = `${cx} ${cy - r}`;
    const bottom = `${cx} ${cy + r}`;
    if (p <= 0.5) {
        return `M ${top} A ${r} ${r} 0 0 1 ${bottom} A ${rx.toFixed(3)} ${r} 0 0 ${k > 0 ? 0 : 1} ${top} Z`;
    }
    return `M ${top} A ${r} ${r} 0 0 0 ${bottom} A ${rx.toFixed(3)} ${r} 0 0 ${k > 0 ? 1 : 0} ${top} Z`;
}

/* ------------------------------------------------------------------ */
/* Refresh loop                                                        */
/* ------------------------------------------------------------------ */

async function refresh({ manual = false } = {}) {
    if (inFlight) return inFlight;
    const button = document.getElementById('refresh-button');
    button?.classList.add('is-loading');
    button?.setAttribute('aria-busy', 'true');

    inFlight = (async () => {
        try {
            const payload = await api('/api/v1/weather/current');
            const connectionAlert = document.getElementById('connection-alert');
            if (payload?.__cached) {
                // Served by the service worker while offline: never present as live.
                if (connectionAlert) connectionAlert.hidden = false;
            } else if (connectionAlert) {
                connectionAlert.hidden = true;
            }
            const firstData = !data?.measured_at && payload?.measured_at;
            data = payload;
            lastFetch = Date.now();
            if (firstData) {
                window.location.reload();
                return;
            }
            render(data);
            if (manual || Date.now() - lastForecastFetch > FORECAST_REFRESH_MS) refreshForecast();
            if (manual || Date.now() - lastSeriesFetch > SERIES_REFRESH_MS) {
                refreshSparklines();
                if (chartsStarted) loadCharts();
            }
        } catch {
            const connectionAlert = document.getElementById('connection-alert');
            if (connectionAlert) connectionAlert.hidden = false;
            updateFreshness();
        } finally {
            button?.classList.remove('is-loading');
            button?.removeAttribute('aria-busy');
            inFlight = null;
        }
    })();
    return inFlight;
}

function schedule() {
    clearTimeout(timer);
    if (document.hidden) return;
    const wait = Math.max(1000, REFRESH_MS - (Date.now() - lastFetch));
    timer = setTimeout(async () => {
        await refresh();
        schedule();
    }, wait);
}

document.addEventListener('visibilitychange', () => {
    if (document.hidden) {
        clearTimeout(timer);
    } else {
        if (Date.now() - lastFetch >= REFRESH_MS) refresh().then(schedule);
        else schedule();
    }
});

/* ------------------------------------------------------------------ */
/* Forecast (Open-Meteo, through the internal API)                     */
/* ------------------------------------------------------------------ */

const forecastEl = document.getElementById('forecast');
let forecast = null;
let lastForecastFetch = Date.now();

/** Age and day names are derived here, so an open or offline page never shows an outdated "today". */
function renderForecast() {
    if (!forecastEl || !forecast) return;
    const age = forecast.fetched_at ? (Date.now() - new Date(forecast.fetched_at).getTime()) / 1000 : Infinity;
    const todayMs = Date.parse(localParts().date);
    const offset = (day) => Math.round((Date.parse(day.date) - todayMs) / 86400000);
    const days = age > forecast.expiry_threshold ? [] : forecast.days.filter((day) => offset(day) >= 0);

    forecastEl.hidden = days.length === 0;
    if (!days.length) return;
    const updated = forecastEl.querySelector('[data-forecast-updated]');
    if (updated.getAttribute('datetime') !== forecast.fetched_at) {
        setText(updated, fmt.dateTime(forecast.fetched_at));
        updated.setAttribute('datetime', forecast.fetched_at);
    }
    forecastEl.querySelector('[data-forecast-stale]').hidden = age <= forecast.stale_threshold;

    forecastEl.querySelectorAll('[data-forecast-day]').forEach((card, i) => {
        const day = days[i];
        card.hidden = !day;
        if (!day) return;
        const date = new Date(`${day.date}T00:00:00Z`);
        const fields = {
            name: [t('forecast.today'), t('forecast.tomorrow'), t('forecast.day_after')][offset(day)] ?? '',
            date: `${i18n.weekdays_short[date.getUTCDay()]} ${date.getUTCDate()} ${i18n.months_short[date.getUTCMonth()]}`,
            condition: t(`forecast_condition.${day.condition}`),
            min: num(day.temperature_min, 0),
            max: num(day.temperature_max, 0),
            probability: num(day.precipitation_probability, 0),
            rain: num(day.precipitation_sum, 1),
            wind: num(day.wind_speed_max, 0),
            direction: i18n.compass?.[day.compass_index] ?? '',
            gust: num(day.wind_gust_max, 0),
        };
        for (const [name, text] of Object.entries(fields)) setText(card.querySelector(`[data-field="${name}"]`), text);
        card.querySelector('[data-forecast-icon] use').setAttribute('href', ICON_HREF(day.icon));
    });
}

async function refreshForecast() {
    if (!forecastEl) return;
    lastForecastFetch = Date.now();
    try {
        forecast = await api('/api/v1/weather/forecast');
    } catch {
        /* keep the previous forecast; renderForecast() flags or hides it by age */
    }
    renderForecast();
}

/* ------------------------------------------------------------------ */
/* Sparklines                                                          */
/* ------------------------------------------------------------------ */

function sparkPaths(values, width = 120, height = 32, pad = 2) {
    const nums = values.filter((v) => v !== null && v !== undefined);
    if (nums.length < 2) return { line: '', area: '' };
    const min = Math.min(...nums);
    const max = Math.max(...nums);
    const span = max - min || 1;
    const step = values.length > 1 ? (width - 2 * pad) / (values.length - 1) : 0;
    let line = '';
    let area = '';
    let start = null;
    let lastX = null;
    let drawing = false;
    values.forEach((v, i) => {
        const x = +(pad + i * step).toFixed(2);
        if (v === null || v === undefined) {
            if (drawing) area += `L${lastX},${height} L${start},${height}Z `;
            drawing = false;
            return;
        }
        const y = +(height - pad - ((v - min) / span) * (height - 2 * pad)).toFixed(2);
        if (!drawing) {
            line += `M${x},${y} `;
            area += `M${x},${height} L${x},${y} `;
            start = x;
            drawing = true;
        } else {
            line += `L${x},${y} `;
            area += `L${x},${y} `;
        }
        lastX = x;
    });
    if (drawing) area += `L${lastX},${height} L${start},${height}Z`;
    return { line: line.trim(), area: area.trim() };
}

async function refreshSparklines() {
    const svgs = document.querySelectorAll('[data-sparkline]');
    if (!svgs.length) return;
    lastSeriesFetch = Date.now();
    try {
        const metrics = [...new Set([...svgs].map((s) => s.dataset.sparkline))];
        const series = await api('/api/v1/weather/history', { metrics: metrics.join(','), range: '24h', interval: '30m' });
        svgs.forEach((svg) => {
            const values = series.points.map((p) => p[svg.dataset.sparkline]);
            const { line, area } = sparkPaths(values);
            svg.querySelector('.sparkline__line')?.setAttribute('d', line);
            svg.querySelector('.sparkline__area')?.setAttribute('d', area);
        });
    } catch {
        /* keep previous sparklines */
    }
}

/* ------------------------------------------------------------------ */
/* Charts                                                              */
/* ------------------------------------------------------------------ */

const chartEls = Object.fromEntries([...document.querySelectorAll('[data-chart]')].map((el) => [el.dataset.chart, el]));
let chartData = null;

async function loadCharts() {
    const els = Object.values(chartEls);
    if (!els.length) return;
    lastSeriesFetch = Date.now();
    try {
        const points = window.innerWidth < 640 ? 200 : 500;
        const [a, b] = await Promise.all([
            api('/api/v1/weather/history', { metrics: 'outdoor_temperature,outdoor_humidity,pressure_relative,wind_speed,wind_gust,rainfall', range: chartRange, points }),
            api('/api/v1/weather/history', { metrics: 'solar_radiation,uv_index,rainfall_rate', range: chartRange, points }),
        ]);
        chartData = { a, b };
        await renderCharts();
    } catch (error) {
        els.forEach((el) => showMessage(el, t('charts.error')));
    }
}

const series = (points, key) => points.map((p) => [new Date(p.t).getTime(), p[key] ?? null]);

async function renderCharts() {
    if (!chartData) return;
    const p = palette();
    const { a, b } = chartData;
    const span = a.range.seconds;
    const empty = (resp, keys) => !resp.points.some((pt) => keys.some((k) => pt[k] !== null && pt[k] !== undefined));
    const line = (name, data, color, extra = {}) => ({
        name, type: 'line', data, showSymbol: false, connectNulls: false, smooth: 0.25, sampling: 'lttb',
        lineStyle: { width: 2, color }, itemStyle: { color }, emphasis: { focus: 'series' }, ...extra,
    });
    const units = {};
    const decimals = {};
    const label = (metric, unit, d) => {
        const n = t(`metric.${metric}`);
        units[n] = unit;
        decimals[n] = d;
        return n;
    };

    const configs = {
        temp_humidity: {
            keys: ['outdoor_temperature', 'outdoor_humidity'], resp: a,
            option: () => ({
                yAxis: [valueAxis(p, { name: '°C', color: metricColor('outdoor_temperature', p) }), valueAxis(p, { name: '%', position: 'right', color: metricColor('outdoor_humidity', p), min: 0, max: 100 })],
                series: [
                    line(label('outdoor_temperature', '°C', 1), series(a.points, 'outdoor_temperature'), metricColor('outdoor_temperature', p), { areaStyle: { opacity: 0.08 } }),
                    line(label('outdoor_humidity', '%', 0), series(a.points, 'outdoor_humidity'), metricColor('outdoor_humidity', p), { yAxisIndex: 1, lineStyle: { width: 1.5, color: metricColor('outdoor_humidity', p), type: 'dashed' } }),
                ],
            }),
        },
        pressure: {
            keys: ['pressure_relative'], resp: a,
            option: () => ({
                yAxis: [valueAxis(p, { name: 'hPa', color: metricColor('pressure_relative', p) })],
                series: [line(label('pressure_relative', 'hPa', 1), series(a.points, 'pressure_relative'), metricColor('pressure_relative', p), { areaStyle: { opacity: 0.06 } })],
            }),
        },
        wind: {
            keys: ['wind_speed', 'wind_gust'], resp: a,
            option: () => ({
                yAxis: [valueAxis(p, { name: 'km/h', min: 0 })],
                series: [
                    line(label('wind_speed', 'km/h', 1), series(a.points, 'wind_speed'), metricColor('wind_speed', p), { areaStyle: { opacity: 0.1 } }),
                    line(label('wind_gust', 'km/h', 1), series(a.points, 'wind_gust'), metricColor('wind_gust', p), { lineStyle: { width: 1.25, color: metricColor('wind_gust', p) } }),
                ],
            }),
        },
        rain: {
            keys: ['rainfall'], resp: a,
            option: () => ({
                yAxis: [valueAxis(p, { name: 'mm', min: 0, color: metricColor('rainfall', p) }), valueAxis(p, { name: 'mm/h', position: 'right', min: 0, color: metricColor('rainfall_rate', p) })],
                series: [
                    { name: label('rainfall', 'mm', 1), type: 'bar', data: series(a.points, 'rainfall'), itemStyle: { color: metricColor('rainfall', p), borderRadius: [3, 3, 0, 0] }, barMaxWidth: 14 },
                    line(label('rainfall_rate', 'mm/h', 1), series(b.points, 'rainfall_rate'), metricColor('rainfall_rate', p), { yAxisIndex: 1, smooth: false }),
                ],
            }),
        },
        solar_uv: {
            keys: ['solar_radiation', 'uv_index'], resp: b,
            option: () => ({
                yAxis: [valueAxis(p, { name: 'W/m²', min: 0, color: metricColor('solar_radiation', p) }), valueAxis(p, { name: 'UV', position: 'right', min: 0, color: metricColor('uv_index', p) })],
                series: [
                    line(label('solar_radiation', 'W/m²', 0), series(b.points, 'solar_radiation'), metricColor('solar_radiation', p), { areaStyle: { opacity: 0.15 } }),
                    line(label('uv_index', '', 1), series(b.points, 'uv_index'), metricColor('uv_index', p), { yAxisIndex: 1 }),
                ],
            }),
        },
    };

    for (const [id, cfg] of Object.entries(configs)) {
        const el = chartEls[id];
        if (!el) continue;
        if (empty(cfg.resp, cfg.keys)) {
            showMessage(el, t('charts.no_data'));
            continue;
        }
        const chart = await createChart(el);
        clearMessage(el);
        const draw = () => {
            const pal = palette();
            const option = {
                ...baseOption(pal),
                xAxis: timeAxis(pal, span),
                dataZoom: dataZoom(pal),
                ...cfg.option(),
            };
            option.grid.bottom = 36;
            option.tooltip.formatter = timeTooltip(units, decimals);
            chart.setOption(option, { notMerge: true });
        };
        draw();
        setRenderer(el, draw);
    }
}

function initChartRange() {
    const group = document.getElementById('chart-range');
    if (!group) return;
    const buttons = [...group.querySelectorAll('[data-range]')];
    const select = (button, focus = false) => {
        buttons.forEach((b) => {
            const active = b === button;
            b.setAttribute('aria-checked', active ? 'true' : 'false');
            b.tabIndex = active ? 0 : -1;
        });
        if (focus) button.focus();
        chartRange = button.dataset.range;
        if (chartsStarted) loadCharts();
    };
    group.addEventListener('click', (e) => {
        const button = e.target.closest('[data-range]');
        if (button) select(button);
    });
    group.addEventListener('keydown', (e) => {
        const index = buttons.findIndex((b) => b.getAttribute('aria-checked') === 'true');
        if (['ArrowRight', 'ArrowDown'].includes(e.key)) { e.preventDefault(); select(buttons[(index + 1) % buttons.length], true); }
        if (['ArrowLeft', 'ArrowUp'].includes(e.key)) { e.preventDefault(); select(buttons[(index - 1 + buttons.length) % buttons.length], true); }
    });
}

/* ------------------------------------------------------------------ */
/* Clock                                                               */
/* ------------------------------------------------------------------ */

function tickClock() {
    const el = document.getElementById('local-clock');
    if (el) {
        const now = new Date();
        setText(el, `${fmt.longDate(now)} · ${fmt.time(now.toISOString())}`);
        el.setAttribute('datetime', now.toISOString());
    }
    updateFreshness();
    renderForecast();
}

/* ------------------------------------------------------------------ */
/* Boot                                                                */
/* ------------------------------------------------------------------ */

initThemeToggle();
initPwa((isOnline) => {
    online = isOnline;
    updateFreshness();
    if (isOnline && data) refresh();
});

const initial = document.getElementById('initial-data');
try {
    data = initial ? JSON.parse(initial.textContent || 'null') : null;
} catch {
    data = null;
}
try {
    forecast = JSON.parse(document.getElementById('initial-forecast')?.textContent || 'null');
} catch {
    forecast = null;
}
lastFetch = Date.now();
lastSeriesFetch = Date.now();
if (data) updateFreshness(data);

document.getElementById('refresh-button')?.addEventListener('click', () => refresh({ manual: true }));
initChartRange();

const chartsSection = document.querySelector('.charts');
if (chartsSection) {
    whenVisible(chartsSection, () => {
        chartsStarted = true;
        loadCharts();
    });
}

setInterval(tickClock, 15000);
schedule();
