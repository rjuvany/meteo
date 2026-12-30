/**
 * Historical analysis page: filters, multi-axis charts, statistics, wind
 * rose, climatology, period comparison, records, paginated table, export.
 */
import { api, config, fmt, i18n, initPwa, initThemeToggle, localParts, num, t, whenVisible } from './lib/core.js';
import {
    baseOption, clearMessage, createChart, dataZoom, initChartToolbar, metricColor, palette, setRenderer,
    showMessage, timeAxis, timeTooltip, valueAxis,
} from './lib/charts.js';

const MAX_METRICS = 6;
const form = document.getElementById('filters');
const els = Object.fromEntries([...document.querySelectorAll('[data-hchart]')].map((el) => [el.dataset.hchart, el]));
const UNITS = {
    outdoor_temperature: '°C', indoor_temperature: '°C', feels_like: '°C', dew_point: '°C', heat_index: '°C', wind_chill: '°C',
    outdoor_humidity: '%', indoor_humidity: '%', pressure_relative: 'hPa', pressure_absolute: 'hPa',
    wind_speed: 'km/h', wind_gust: 'km/h', wind_direction: '°', rainfall: 'mm', rainfall_rate: 'mm/h',
    solar_radiation: 'W/m²', uv_index: '', pm1: 'µg/m³', pm25: 'µg/m³', pm10: 'µg/m³', co2: 'ppm',
};
const DECIMALS = {
    outdoor_humidity: 0, indoor_humidity: 0, wind_direction: 0, solar_radiation: 0, co2: 0,
};
const decimalsOf = (m) => DECIMALS[m] ?? 1;
const metricLabel = (m) => t(`metric.${m}`);

let state = readState();
let table = { page: 1, sort: 'measured_at', dir: 'desc', size: 50 };
let mainController = null;
const lazyLoaded = new Set();

/* ------------------------------------------------------------------ */
/* State <-> form <-> URL                                              */
/* ------------------------------------------------------------------ */

function readState() {
    const params = new URLSearchParams(window.location.search);
    const fromForm = formState();
    const metrics = (params.get('metrics') || '').split(',').filter((m) => m in UNITS).slice(0, MAX_METRICS);
    return {
        range: params.get('range') || fromForm.range,
        from: params.get('from') || fromForm.from,
        to: params.get('to') || fromForm.to,
        interval: params.get('interval') || fromForm.interval,
        type: params.get('type') || fromForm.type,
        metrics: metrics.length ? metrics : fromForm.metrics,
    };
}

function formState() {
    const data = new FormData(form);
    return {
        range: data.get('range') || '7d',
        from: data.get('from') || '',
        to: data.get('to') || '',
        interval: data.get('interval') || 'auto',
        type: data.get('type') || 'line',
        metrics: data.getAll('metrics'),
    };
}

function applyStateToForm(s) {
    form.elements.range.value = s.range;
    form.elements.interval.value = s.interval;
    form.elements.from.value = s.from;
    form.elements.to.value = s.to;
    form.querySelectorAll('input[name="type"]').forEach((input) => { input.checked = input.value === s.type; });
    form.querySelectorAll('input[name="metrics"]').forEach((input) => { input.checked = s.metrics.includes(input.value); });
    toggleCustom();
}

function writeUrl(s) {
    const params = new URLSearchParams({ range: s.range, interval: s.interval, type: s.type, metrics: s.metrics.join(',') });
    if (s.range === 'custom') {
        params.set('from', s.from);
        params.set('to', s.to);
    }
    history.replaceState(null, '', `${window.location.pathname}?${params}`);
}

function rangeParams(s = state) {
    return s.range === 'custom' ? { range: 'custom', from: s.from, to: s.to } : { range: s.range };
}

function toggleCustom() {
    const custom = form.elements.range.value === 'custom';
    form.querySelectorAll('[data-custom-range]').forEach((el) => { el.hidden = !custom; });
    if (custom && !form.elements.from.value) {
        const now = new Date();
        const weekAgo = new Date(now.getTime() - 7 * 86400000);
        form.elements.from.value = `${localParts(weekAgo).date}T00:00`;
        form.elements.to.value = `${localParts(now).date}T${localParts(now).time}`;
    }
}

function validate(s) {
    if (!s.metrics.length) return t('history.select_metric');
    if (s.metrics.length > MAX_METRICS) return t('history.too_many');
    if (s.range === 'custom' && (!s.from || !s.to || s.from >= s.to)) return `${t('history.from')} / ${t('history.to')}`;
    return null;
}

/* ------------------------------------------------------------------ */
/* Main chart                                                          */
/* ------------------------------------------------------------------ */

function pointsForScreen() {
    return Math.max(150, Math.min(1500, Math.round(window.innerWidth / 1.5)));
}

async function loadMain() {
    const el = els.main;
    mainController?.abort();
    mainController = new AbortController();
    showMessage(el, t('charts.loading'));
    try {
        const resp = await api('/api/v1/weather/history', {
            metrics: state.metrics.join(','), ...rangeParams(), interval: state.interval, points: pointsForScreen(),
        }, { signal: mainController.signal });
        const meta = document.getElementById('main-chart-meta');
        if (meta) meta.textContent = `· ${t(`interval.${resp.interval}`)} · ${fmt.dateTime(resp.range.from)} – ${fmt.dateTime(resp.range.to)}`;

        const hasData = resp.points.some((p) => state.metrics.some((m) => p[m] !== null && p[m] !== undefined));
        if (!hasData) {
            showMessage(el, t('history.no_data'));
            return;
        }
        const chart = await createChart(el);
        clearMessage(el);
        const draw = () => chart.setOption(mainOption(resp), { notMerge: true });
        draw();
        setRenderer(el, draw);
    } catch (error) {
        if (error.name === 'AbortError') return;
        showMessage(el, error.message || t('history.error'));
    }
}

function mainOption(resp) {
    const p = palette();
    const units = [];
    const unitNames = {};
    const unitDecimals = {};
    for (const m of state.metrics) {
        const u = UNITS[m];
        if (!units.includes(u)) units.push(u);
    }
    const yAxis = units.map((u, i) => {
        const position = i % 2 === 0 ? 'left' : 'right';
        const offset = Math.floor(i / 2) * 52;
        const firstMetric = state.metrics.find((m) => UNITS[m] === u);
        const extra = u === '%' ? { min: 0, max: 100 } : u === '°' ? { min: 0, max: 360 } : ['mm', 'mm/h', 'W/m²', 'km/h', ''].includes(u) ? { min: 0 } : {};
        return valueAxis(p, { name: u || 'UV', position, offset, color: units.length > 1 ? metricColor(firstMetric, p) : undefined, ...extra });
    });

    const series = [];
    const single = state.metrics.length === 1;
    for (const m of state.metrics) {
        const color = metricColor(m, p);
        const name = metricLabel(m);
        unitNames[name] = UNITS[m];
        unitDecimals[name] = decimalsOf(m);
        const yAxisIndex = units.indexOf(UNITS[m]);
        const data = resp.points.map((pt) => [new Date(pt.t).getTime(), pt[m] ?? null]);

        if (m === 'wind_direction') {
            series.push({ name, type: 'scatter', yAxisIndex, data, symbolSize: 4, itemStyle: { color, opacity: 0.7 } });
            continue;
        }
        if (m === 'rainfall' || state.type === 'bar') {
            series.push({ name, type: 'bar', yAxisIndex, data, itemStyle: { color, borderRadius: [2, 2, 0, 0] }, barMaxWidth: 16, large: true });
            continue;
        }
        // Min/max band for a single averaged metric at hourly or coarser resolution.
        if (single && resp.points.some((pt) => pt[`${m}_min`] !== undefined) && !['raw', '5m', '15m', '30m'].includes(resp.interval)) {
            const minData = resp.points.map((pt) => [new Date(pt.t).getTime(), pt[`${m}_min`] ?? null]);
            const spread = resp.points.map((pt) => [new Date(pt.t).getTime(), pt[`${m}_max`] != null && pt[`${m}_min`] != null ? +(pt[`${m}_max`] - pt[`${m}_min`]).toFixed(2) : null]);
            series.push({ name: `${name} (${t('history.minimum').toLowerCase()})`, type: 'line', yAxisIndex, data: minData, stack: 'band', symbol: 'none', lineStyle: { opacity: 0 }, tooltip: { show: false }, silent: true });
            series.push({ name: `${name} (${t('history.minimum').toLowerCase()}–${t('history.maximum').toLowerCase()})`, type: 'line', yAxisIndex, data: spread, stack: 'band', symbol: 'none', lineStyle: { opacity: 0 }, areaStyle: { color, opacity: 0.15 }, tooltip: { show: false }, silent: true });
        }
        series.push({
            name, type: 'line', yAxisIndex, data, showSymbol: false, connectNulls: false, smooth: 0.2, sampling: 'lttb',
            lineStyle: { width: 2, color }, itemStyle: { color },
            areaStyle: state.type === 'area' ? { color, opacity: 0.18 } : undefined,
        });
    }

    const option = {
        ...baseOption(p),
        grid: { left: 8 + Math.floor((units.length - 1) / 2) * 52, right: 8 + Math.floor(units.length / 2) * 52, top: 44, bottom: 44, containLabel: true },
        xAxis: timeAxis(p, resp.range.seconds),
        yAxis,
        dataZoom: dataZoom(p),
        series,
    };
    option.legend.data = state.metrics.map(metricLabel);
    option.tooltip.formatter = timeTooltip(unitNames, unitDecimals);
    return option;
}

/* ------------------------------------------------------------------ */
/* Summary                                                             */
/* ------------------------------------------------------------------ */

async function loadSummary() {
    const grid = document.getElementById('summary-grid');
    const extra = ['rainfall', 'wind_gust', 'wind_direction'];
    const metrics = [...new Set([...state.metrics, ...extra])].slice(0, 12);
    grid.setAttribute('aria-busy', 'true');
    try {
        const s = await api('/api/v1/weather/summary', { metrics: metrics.join(','), ...rangeParams() });
        const meta = document.getElementById('summary-meta');
        if (meta) meta.textContent = `${fmt.dateTime(s.range.from)} – ${fmt.dateTime(s.range.to)}`;
        grid.replaceChildren(summaryMetaCard(s), ...metrics.map((m) => summaryCard(m, s.stats[m])).filter(Boolean));
    } catch (error) {
        grid.replaceChildren(textEl('p', error.message || t('history.error'), 'muted'));
    } finally {
        grid.removeAttribute('aria-busy');
    }
}

function textEl(tag, text, className) {
    const el = document.createElement(tag);
    if (className) el.className = className;
    el.textContent = text;
    return el;
}

function kvRow(label, value, sub) {
    const row = document.createElement('div');
    row.append(textEl('dt', label));
    const dd = textEl('dd', value);
    if (sub) dd.append(textEl('small', sub));
    row.append(dd);
    return row;
}

function summaryMetaCard(s) {
    const card = document.createElement('div');
    card.className = 'card stat-card stat-card--meta';
    const dl = document.createElement('dl');
    dl.className = 'stat-card--meta';
    const item = (label, value, child) => {
        const div = document.createElement('div');
        div.append(textEl('dt', label), textEl('dd', value));
        if (child) div.append(child);
        return div;
    };
    const bar = document.createElement('div');
    bar.className = 'availability';
    const fill = document.createElement('div');
    fill.className = 'availability__bar';
    fill.style.width = `${Math.max(0, Math.min(100, s.availability_pct))}%`;
    bar.append(fill);
    dl.append(
        item(t('history.measurements'), num(s.measurement_count, 0)),
        item(t('history.availability'), `${num(s.availability_pct, 1)} %`, bar),
    );
    if (s.stats.rainfall?.total !== undefined) dl.append(item(t('history.total_rain'), `${num(s.stats.rainfall.total, 1)} mm`));
    if (s.stats.wind_gust?.max !== undefined) dl.append(item(t('history.max_gust'), `${num(s.stats.wind_gust.max, 1)} km/h`));
    if (s.stats.wind_direction) {
        const idx = s.stats.wind_direction.prevailing_sector;
        dl.append(item(t('history.prevailing'), idx === null ? '—' : `${i18n.compass?.[idx] ?? ''} (${num(s.stats.wind_direction.prevailing_degrees, 0)}°)`));
    }
    card.append(dl);
    return card;
}

function summaryCard(metric, stats) {
    if (!stats || metric === 'wind_direction' || (!state.metrics.includes(metric) && metric !== 'rainfall')) return null;
    if (metric === 'rainfall' && !state.metrics.includes('rainfall')) return null;
    const unit = UNITS[metric] ? ` ${UNITS[metric]}` : '';
    const d = decimalsOf(metric);
    const card = document.createElement('div');
    card.className = 'card stat-card';
    card.append(textEl('h3', metricLabel(metric)));
    const dl = document.createElement('dl');
    dl.className = 'kv';
    if (stats.count === 0) {
        dl.append(kvRow(t('history.measurements'), '0'));
    } else {
        dl.append(kvRow(t('history.minimum'), `${num(stats.min, d)}${unit}`, fmt.dateTime(stats.min_at)));
        dl.append(kvRow(t('history.maximum'), `${num(stats.max, d)}${unit}`, fmt.dateTime(stats.max_at)));
        if (stats.total !== undefined) dl.append(kvRow(t('history.total'), `${num(stats.total, d)}${unit}`));
        if (stats.avg !== undefined) dl.append(kvRow(t('history.average'), `${num(stats.avg, d + 1)}${unit}`));
        if (stats.median !== undefined && stats.median !== null) dl.append(kvRow(t('history.median'), `${num(stats.median, d)}${unit}`));
        dl.append(kvRow(t('history.measurements'), num(stats.count, 0)));
    }
    card.append(dl);
    return card;
}

/* ------------------------------------------------------------------ */
/* Wind rose                                                           */
/* ------------------------------------------------------------------ */

async function loadWindRose() {
    const el = els.windrose;
    try {
        const rose = await api('/api/v1/weather/wind-rose', rangeParams());
        const meta = document.getElementById('windrose-meta');
        if (meta) meta.textContent = rose.total ? `· ${t('history.calm_pct', { value: num(rose.calm_percent, 1) })}` : '';
        if (!rose.total) {
            showMessage(el, t('history.no_data'));
            return;
        }
        const chart = await createChart(el);
        clearMessage(el);
        const draw = () => {
            const p = palette();
            const bins = rose.speed_bins;
            const labels = bins.map((b, i) => (i === 0 ? `< ${b}` : `${bins[i - 1]}–${b}`)).concat([`≥ ${bins[bins.length - 1]}`]);
            const colors = ['#9ad0f5', '#4fb3f6', '#1f84c9', '#0e8f86', '#e0882b', '#c62f2f'];
            const option = {
                ...baseOption(p),
                tooltip: { trigger: 'item', renderMode: 'richText', confine: true, backgroundColor: p.surface, borderColor: p.border, textStyle: { color: p.text },
                    formatter: (prm) => `${i18n.compass?.[prm.dataIndex] ?? ''} · ${prm.seriesName} km/h: ${num(prm.value, 1)} %` },
                legend: { ...baseOption(p).legend, data: labels.map((l) => `${l}`), bottom: 0, top: 'auto' },
                polar: { radius: ['6%', '72%'], center: ['50%', '48%'] },
                angleAxis: {
                    type: 'category', data: i18n.compass || [], startAngle: 90 + 11.25, clockwise: true, boundaryGap: true,
                    axisLabel: { color: p.muted, fontSize: 11, interval: 1 }, axisLine: { lineStyle: { color: p.border } }, splitLine: { show: true, lineStyle: { color: p.border } },
                },
                radiusAxis: { axisLabel: { color: p.soft, fontSize: 10, formatter: (v) => `${num(v, 0)} %` }, splitLine: { lineStyle: { color: p.border } }, axisLine: { show: false } },
                series: labels.map((label, bin) => ({
                    type: 'bar', coordinateSystem: 'polar', stack: 'rose', name: label,
                    data: rose.percent.map((sector) => sector[bin]), itemStyle: { color: colors[bin] },
                })),
            };
            chart.setOption(option, { notMerge: true });
        };
        draw();
        setRenderer(el, draw);
    } catch (error) {
        showMessage(el, error.message || t('history.error'));
    }
}

/* ------------------------------------------------------------------ */
/* Climatology: daily range, heatmap, monthly rain, annual comparison  */
/* ------------------------------------------------------------------ */

let climate = null;

function climateParams() {
    // Short ranges are not meaningful for climatology: use the last 365 days.
    const longRanges = ['30d', 'this_month', 'last_month', 'this_year', 'last_year', 'all'];
    if (longRanges.includes(state.range)) return { range: state.range };
    if (state.range === 'custom' && state.from && state.to && (new Date(state.to) - new Date(state.from)) >= 28 * 86400000) {
        return { range: 'custom', from: state.from, to: state.to };
    }
    const now = new Date();
    return { range: 'custom', from: localParts(new Date(now.getTime() - 365 * 86400000)).date, to: localParts(now).date };
}

async function loadClimate() {
    try {
        climate = await api('/api/v1/weather/daily', climateParams());
    } catch (error) {
        ['range', 'heatmap', 'monthly', 'annual'].forEach((id) => showMessage(els[id], error.message || t('history.error')));
        return;
    }
    await Promise.all([drawDailyRange(), drawHeatmap(), drawMonthlyRain(), drawAnnual()]);
}

async function drawDailyRange() {
    const el = els.range;
    const days = climate.days.filter((d) => d.temperature_min !== null);
    if (!days.length) return showMessage(el, t('history.no_data'));
    const chart = await createChart(el);
    clearMessage(el);
    const draw = () => {
        const p = palette();
        const x = climate.days.map((d) => d.date);
        const option = {
            ...baseOption(p),
            xAxis: { type: 'category', data: x, axisLabel: { color: p.soft, fontSize: 11, formatter: (v) => fmt.shortDate(`${v}T12:00:00`) }, axisLine: { lineStyle: { color: p.border } }, axisTick: { show: false } },
            yAxis: valueAxis(p, { name: '°C' }),
            dataZoom: [{ type: 'inside' }],
            series: [
                { name: t('history.minimum'), type: 'line', data: climate.days.map((d) => d.temperature_min), stack: 'r', symbol: 'none', lineStyle: { opacity: 0 }, silent: true, tooltip: { show: false } },
                { name: `${t('history.minimum')}–${t('history.maximum')}`, type: 'line', data: climate.days.map((d) => (d.temperature_max !== null && d.temperature_min !== null ? +(d.temperature_max - d.temperature_min).toFixed(1) : null)), stack: 'r', symbol: 'none', lineStyle: { opacity: 0 }, areaStyle: { color: p.temp, opacity: 0.2 }, silent: true, tooltip: { show: false } },
                { name: t('history.maximum'), type: 'line', data: climate.days.map((d) => d.temperature_max), symbol: 'none', lineStyle: { color: p.temp, width: 1.5 }, itemStyle: { color: p.temp }, connectNulls: false },
                { name: t('history.minimum'), type: 'line', data: climate.days.map((d) => d.temperature_min), symbol: 'none', lineStyle: { color: p.temp2, width: 1.5 }, itemStyle: { color: p.temp2 }, connectNulls: false },
                { name: t('history.average'), type: 'line', data: climate.days.map((d) => d.temperature_avg), symbol: 'none', lineStyle: { color: p.muted, width: 1, type: 'dashed' }, itemStyle: { color: p.muted }, connectNulls: false },
            ],
        };
        option.legend.data = [t('history.maximum'), t('history.average'), t('history.minimum')];
        option.tooltip.formatter = (params) => {
            const list = (Array.isArray(params) ? params : [params]).filter((q) => q.seriesIndex >= 2);
            if (!list.length) return '';
            return [fmt.day(`${list[0].axisValue}T12:00:00`), ...list.map((q) => `${q.marker}${q.seriesName}: ${q.value === null ? t('charts.missing') : `${num(q.value, 1)} °C`}`)].join('\n');
        };
        chart.setOption(option, { notMerge: true });
    };
    draw();
    setRenderer(el, draw);
}

async function drawHeatmap() {
    const el = els.heatmap;
    const days = climate.days.filter((d) => d.temperature_avg !== null);
    if (!days.length) return showMessage(el, t('history.no_data'));
    const chart = await createChart(el);
    clearMessage(el);
    const last = days[days.length - 1].date;
    const firstAllowed = new Date(new Date(`${last}T12:00:00Z`).getTime() - 364 * 86400000).toISOString().slice(0, 10);
    const first = days[0].date > firstAllowed ? days[0].date : firstAllowed;
    const data = days.filter((d) => d.date >= first).map((d) => [d.date, d.temperature_avg]);
    const values = data.map((d) => d[1]);
    const draw = () => {
        const p = palette();
        const narrow = el.clientWidth < 600;
        const option = {
            ...baseOption(p),
            tooltip: { trigger: 'item', renderMode: 'richText', confine: true, backgroundColor: p.surface, borderColor: p.border, textStyle: { color: p.text },
                formatter: (q) => `${fmt.day(`${q.value[0]}T12:00:00`)}: ${num(q.value[1], 1)} °C` },
            visualMap: {
                min: Math.floor(Math.min(...values)), max: Math.ceil(Math.max(...values)), calculable: false, orient: 'horizontal', left: 'center', bottom: 0,
                itemHeight: 120, itemWidth: 10, textStyle: { color: p.soft, fontSize: 10 },
                inRange: { color: ['#2c4bd6', '#4fb3f6', '#9be3c8', '#ffe27a', '#ff9a52', '#d7301f'] },
            },
            calendar: {
                range: [first, last], orient: narrow ? 'vertical' : 'horizontal',
                top: narrow ? 30 : 28, left: narrow ? 40 : 36, right: 16, bottom: 48,
                cellSize: narrow ? ['auto', 'auto'] : ['auto', 'auto'],
                splitLine: { lineStyle: { color: p.border } },
                itemStyle: { borderColor: p.surface, borderWidth: 1, color: p.border },
                dayLabel: { firstDay: 1, nameMap: (i18n.weekdays_short || []).map((d) => d.replace('.', '')), color: p.soft, fontSize: 9 },
                monthLabel: { nameMap: (i18n.months_short || []).map((m) => m.replace('.', '')), color: p.soft, fontSize: 10 },
                yearLabel: { show: false },
            },
            series: [{ type: 'heatmap', coordinateSystem: 'calendar', data }],
        };
        delete option.legend;
        chart.setOption(option, { notMerge: true });
    };
    draw();
    setRenderer(el, draw);
}

async function drawMonthlyRain() {
    const el = els.monthly;
    const months = climate.monthly_rainfall;
    if (!months.length || months.every((m) => m.total === null)) return showMessage(el, t('history.no_data'));
    const chart = await createChart(el);
    clearMessage(el);
    const monthName = (ym) => {
        const [y, m] = ym.split('-');
        return `${(i18n.months_short || [])[Number(m) - 1] ?? m} ${y.slice(2)}`;
    };
    const draw = () => {
        const p = palette();
        const option = {
            ...baseOption(p),
            xAxis: { type: 'category', data: months.map((m) => monthName(m.month)), axisLabel: { color: p.soft, fontSize: 11 }, axisLine: { lineStyle: { color: p.border } }, axisTick: { show: false } },
            yAxis: valueAxis(p, { name: 'mm', min: 0 }),
            series: [{ name: t('metric.rainfall'), type: 'bar', data: months.map((m) => m.total), itemStyle: { color: p.rain, borderRadius: [4, 4, 0, 0] }, barMaxWidth: 28,
                label: { show: months.length <= 14, position: 'top', color: p.muted, fontSize: 10, formatter: (q) => (q.value ? num(q.value, 0) : '') } }],
        };
        option.tooltip.formatter = (params) => {
            const q = Array.isArray(params) ? params[0] : params;
            const m = months[q.dataIndex];
            return `${q.name}\n${q.marker}${num(m.total, 1)} mm · ${m.rain_days} d ≥ 1 mm`;
        };
        delete option.legend;
        chart.setOption(option, { notMerge: true });
    };
    draw();
    setRenderer(el, draw);
}

async function drawAnnual() {
    const el = els.annual;
    const rows = climate.annual_temperature;
    if (!rows.length) return showMessage(el, t('history.no_data'));
    const chart = await createChart(el);
    clearMessage(el);
    const years = [...new Set(rows.map((r) => r.year))];
    const draw = () => {
        const p = palette();
        const yearColors = [p.soft, p.press, p.wind, p.hum, p.temp];
        const option = {
            ...baseOption(p),
            xAxis: { type: 'category', data: (i18n.months_short || []), axisLabel: { color: p.soft, fontSize: 11 }, axisLine: { lineStyle: { color: p.border } }, axisTick: { show: false } },
            yAxis: valueAxis(p, { name: '°C' }),
            series: years.map((year, i) => ({
                name: String(year), type: 'line', smooth: 0.3, connectNulls: false, symbolSize: 5,
                data: Array.from({ length: 12 }, (_, m) => rows.find((r) => r.year === year && r.month === m + 1)?.avg ?? null),
                lineStyle: { width: year === years[years.length - 1] ? 3 : 1.5, color: yearColors[(yearColors.length - years.length + i + yearColors.length) % yearColors.length] },
                itemStyle: { color: yearColors[(yearColors.length - years.length + i + yearColors.length) % yearColors.length] },
            })),
        };
        option.tooltip.formatter = (params) => {
            const list = Array.isArray(params) ? params : [params];
            return [list[0]?.name ?? '', ...list.map((q) => `${q.marker}${q.seriesName}: ${q.value === null || q.value === undefined ? t('charts.missing') : `${num(q.value, 1)} °C`}`)].join('\n');
        };
        chart.setOption(option, { notMerge: true });
    };
    draw();
    setRenderer(el, draw);
}

/* ------------------------------------------------------------------ */
/* Comparison                                                          */
/* ------------------------------------------------------------------ */

const compareForm = document.getElementById('compare-form');

async function loadCompare() {
    const el = els.compare;
    const data = new FormData(compareForm);
    const metric = data.get('metric');
    const preset = data.get('preset');
    const params = { metric, preset, points: Math.min(800, pointsForScreen()) };
    if (preset === 'custom') {
        for (const key of ['a_from', 'a_to', 'b_from', 'b_to']) {
            if (!data.get(key)) return showMessage(el, `${t('history.period_a')} / ${t('history.period_b')}`);
            params[key] = data.get(key);
        }
    }
    showMessage(el, t('charts.loading'));
    try {
        const c = await api('/api/v1/weather/compare', params);
        const summary = document.getElementById('compare-summary');
        const unit = c.metric.unit ? ` ${c.metric.unit}` : '';
        const d = c.metric.decimals;
        const key = c.metric.aggregation === 'sum' ? 'total' : 'avg';
        const va = c.a.summary?.[key];
        const vb = c.b.summary?.[key];
        if (summary) {
            summary.textContent = va !== null && va !== undefined && vb !== null && vb !== undefined
                ? `A: ${num(va, d)}${unit} · B: ${num(vb, d)}${unit} · ${t('history.difference')}: ${va - vb >= 0 ? '+' : '−'}${num(Math.abs(va - vb), d)}${unit}`
                : '';
        }
        if (!c.a.points.some((q) => q.v !== null) && !c.b.points.some((q) => q.v !== null)) return showMessage(el, t('history.no_data'));

        const chart = await createChart(el);
        clearMessage(el);
        const span = Math.max(c.a.range.seconds, c.b.range.seconds);
        const unitSeconds = span > 3 * 86400 ? 86400 : 3600;
        const draw = () => {
            const p = palette();
            const label = (r) => `${fmt.day(r.from)} – ${fmt.day(new Date(new Date(r.to).getTime() - 1000).toISOString())}`;
            const nameA = `A · ${label(c.a.range)}`;
            const nameB = `B · ${label(c.b.range)}`;
            const option = {
                ...baseOption(p),
                xAxis: { type: 'value', min: 0, max: span / unitSeconds, axisLabel: { color: p.soft, fontSize: 11, formatter: (v) => (unitSeconds === 3600 ? `${num(v, 0)} h` : `${num(v + 1, 0)}`) }, splitLine: { show: false }, axisLine: { lineStyle: { color: p.border } } },
                yAxis: valueAxis(p, { name: c.metric.unit || '' }),
                dataZoom: [{ type: 'inside' }],
                series: [
                    { name: nameA, type: c.metric.aggregation === 'sum' ? 'bar' : 'line', data: c.a.points.map((q) => [q.offset / unitSeconds, q.v]), showSymbol: false, connectNulls: false, lineStyle: { color: p.temp, width: 2 }, itemStyle: { color: p.temp } },
                    { name: nameB, type: c.metric.aggregation === 'sum' ? 'bar' : 'line', data: c.b.points.map((q) => [q.offset / unitSeconds, q.v]), showSymbol: false, connectNulls: false, lineStyle: { color: p.temp2, width: 2, type: 'dashed' }, itemStyle: { color: p.temp2 } },
                ],
            };
            option.tooltip.formatter = (params) => {
                const list = Array.isArray(params) ? params : [params];
                return list.map((q) => `${q.marker}${q.seriesName.split(' · ')[0]}: ${q.value?.[1] === null || q.value?.[1] === undefined ? t('charts.missing') : `${num(q.value[1], d)}${unit}`}`).join('\n');
            };
            chart.setOption(option, { notMerge: true });
        };
        draw();
        setRenderer(el, draw);
    } catch (error) {
        showMessage(el, error.message || t('history.error'));
    }
}

/* ------------------------------------------------------------------ */
/* Records                                                             */
/* ------------------------------------------------------------------ */

async function loadRecords() {
    const container = document.getElementById('records');
    try {
        const r = await api('/api/v1/weather/records');
        const defs = [
            ['temperature_max', 'history.record_temp_max', '°C', 'thermometer-sun'],
            ['temperature_min', 'history.record_temp_min', '°C', 'thermometer-snowflake'],
            ['wind_gust_max', 'history.record_gust', 'km/h', 'wind'],
            ['rainfall_day_max', 'history.record_rain_day', 'mm', 'cloud-rain'],
            ['rainfall_month_max', 'history.record_rain_month', 'mm', 'umbrella'],
            ['pressure_max', 'history.record_pressure_max', 'hPa', 'gauge'],
            ['pressure_min', 'history.record_pressure_min', 'hPa', 'gauge'],
        ];
        const meta = document.getElementById('records-meta');
        if (meta && r.period?.first) meta.textContent = t('history.records_period', { from: fmt.day(`${r.period.first}T12:00:00`), to: fmt.day(`${r.period.last}T12:00:00`) });
        container.replaceChildren(...defs.map(([key, label, unit, icon]) => {
            const rec = r.records[key];
            const card = document.createElement('div');
            card.className = 'card record';
            const iconBox = document.createElement('div');
            iconBox.className = 'record__icon';
            iconBox.innerHTML = `<svg class="icon" aria-hidden="true"><use href="/assets/icons/sprite.svg#i-${icon}"></use></svg>`;
            const body = document.createElement('div');
            let when = '—';
            if (rec) {
                if (/^\d{4}-\d{2}$/.test(rec.at)) {
                    const [y, m] = rec.at.split('-');
                    when = `${(i18n.months || [])[Number(m) - 1] ?? m} ${y}`;
                } else if (/^\d{4}-\d{2}-\d{2}$/.test(rec.at)) {
                    when = fmt.day(`${rec.at}T12:00:00`);
                } else {
                    when = fmt.dateTime(rec.at);
                }
            }
            body.append(textEl('p', t(label), 'record__label'), textEl('p', rec ? `${num(rec.value, 1)} ${unit}` : '—', 'record__value'), textEl('p', when, 'record__date'));
            card.append(iconBox, body);
            return card;
        }));
    } catch (error) {
        container.replaceChildren(textEl('p', error.message || t('history.error'), 'muted'));
    }
}

/* ------------------------------------------------------------------ */
/* Data table                                                          */
/* ------------------------------------------------------------------ */

async function loadTable() {
    const tableEl = document.getElementById('data-table');
    const info = document.getElementById('t-info');
    tableEl.setAttribute('aria-busy', 'true');
    try {
        const res = await api('/api/v1/weather/observations', {
            metrics: state.metrics.join(','), ...rangeParams(), page: table.page, page_size: table.size, sort: table.sort, dir: table.dir,
        });
        const thead = document.createElement('thead');
        const headRow = document.createElement('tr');
        const columns = ['measured_at', ...state.metrics];
        for (const col of columns) {
            const th = document.createElement('th');
            th.scope = 'col';
            if (table.sort === col) th.setAttribute('aria-sort', table.dir === 'asc' ? 'ascending' : 'descending');
            const button = document.createElement('button');
            button.type = 'button';
            button.dataset.sort = col;
            const label = col === 'measured_at' ? t('history.table_date') : `${metricLabel(col)}${UNITS[col] ? ` (${UNITS[col]})` : ''}`;
            button.textContent = label;
            button.setAttribute('aria-label', t('history.sort_by', { column: label }));
            th.append(button);
            headRow.append(th);
        }
        thead.append(headRow);

        const tbody = document.createElement('tbody');
        if (!res.rows.length) {
            const tr = document.createElement('tr');
            const td = textEl('td', t('history.no_data'));
            td.colSpan = columns.length;
            tr.append(td);
            tbody.append(tr);
        }
        for (const row of res.rows) {
            const tr = document.createElement('tr');
            tr.append(textEl('td', fmt.dateTime(row.t)));
            for (const m of state.metrics) {
                const v = row[m];
                const td = textEl('td', v === null || v === undefined ? '—' : num(v, decimalsOf(m)));
                if (v === null || v === undefined) td.className = 'is-missing';
                if (row.flags?.[m]) {
                    td.className = 'is-flagged';
                    td.title = `${t('history.flagged')} (${row.flags[m]})`;
                }
                tr.append(td);
            }
            tbody.append(tr);
        }
        tableEl.replaceChildren(thead, tbody);
        const { page, pages, total } = res.pagination;
        info.textContent = `${t('history.page_of', { page: num(page, 0), pages: num(pages, 0) })} · ${t('history.rows_total', { n: num(total, 0) })}`;
        document.getElementById('t-prev').disabled = page <= 1;
        document.getElementById('t-next').disabled = page >= pages;
    } catch (error) {
        tableEl.replaceChildren(textEl('caption', error.message || t('history.error')));
    } finally {
        tableEl.removeAttribute('aria-busy');
    }
}

function updateExportLinks() {
    for (const format of ['csv', 'json']) {
        const link = document.getElementById(`export-${format}`);
        if (!link) continue;
        const params = new URLSearchParams({ format, metrics: state.metrics.join(','), ...rangeParams() });
        link.href = `/api/v1/weather/export?${params}`;
    }
}

/* ------------------------------------------------------------------ */
/* Wiring                                                              */
/* ------------------------------------------------------------------ */

function applyFilters() {
    const next = formState();
    const error = validate(next);
    const errorEl = document.getElementById('filters-error');
    if (error) {
        errorEl.textContent = error;
        errorEl.hidden = false;
        return;
    }
    errorEl.hidden = true;
    state = next;
    writeUrl(state);
    table.page = 1;
    if (!['measured_at', ...state.metrics].includes(table.sort)) table.sort = 'measured_at';
    loadMain();
    loadSummary();
    loadTable();
    updateExportLinks();
    // Range-dependent lazy sections refresh only if already loaded.
    if (lazyLoaded.has('windrose')) loadWindRose();
    if (lazyLoaded.has('climate')) loadClimate();
}

form.addEventListener('submit', (e) => {
    e.preventDefault();
    applyFilters();
});
form.elements.range.addEventListener('change', toggleCustom);
form.addEventListener('change', (e) => {
    if (e.target.name === 'metrics') {
        const checked = form.querySelectorAll('input[name="metrics"]:checked');
        if (checked.length > MAX_METRICS) {
            e.target.checked = false;
            const errorEl = document.getElementById('filters-error');
            errorEl.textContent = t('history.too_many');
            errorEl.hidden = false;
        }
    }
});

compareForm.addEventListener('submit', (e) => {
    e.preventDefault();
    loadCompare();
});
compareForm.elements.preset.addEventListener('change', () => {
    compareForm.querySelector('[data-compare-custom]').hidden = compareForm.elements.preset.value !== 'custom';
});

document.getElementById('data-table').addEventListener('click', (e) => {
    const button = e.target.closest('button[data-sort]');
    if (!button) return;
    const col = button.dataset.sort;
    if (table.sort === col) table.dir = table.dir === 'asc' ? 'desc' : 'asc';
    else {
        table.sort = col;
        table.dir = col === 'measured_at' ? 'desc' : 'desc';
    }
    table.page = 1;
    loadTable();
});
document.getElementById('t-prev').addEventListener('click', () => { table.page = Math.max(1, table.page - 1); loadTable(); });
document.getElementById('t-next').addEventListener('click', () => { table.page += 1; loadTable(); });
document.getElementById('t-size').addEventListener('change', (e) => { table.size = Number(e.target.value); table.page = 1; loadTable(); });

initThemeToggle();
initPwa();
initChartToolbar((id) => els[id]);

applyStateToForm(state);
writeUrl(state);
loadMain();
loadSummary();
loadTable();
updateExportLinks();

whenVisible(els.windrose, () => { lazyLoaded.add('windrose'); loadWindRose(); });
whenVisible(els.compare, () => loadCompare());
whenVisible(els.range, () => { lazyLoaded.add('climate'); loadClimate(); });
whenVisible(document.getElementById('records'), () => loadRecords());

// Unused import guard for bundlers/linters.
void config;
