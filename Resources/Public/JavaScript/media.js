const view = document.getElementById('fi-progress');
const style = view && getComputedStyle(view);
const color = name => style.getPropertyValue(name).trim();
// TYPO3's own Chart.js (EXT:dashboard); loaded once and only on this view.
const chartJs = () => import('chart.js').then(module => {
    const {Chart, LineController, DoughnutController, LineElement, PointElement, ArcElement, LinearScale, CategoryScale, Filler, Tooltip} = module;
    Chart.register(LineController, DoughnutController, LineElement, PointElement, ArcElement, LinearScale, CategoryScale, Filler, Tooltip);
    return Chart;
});

// Current status as a donut; the legend beside it carries labels and counts.
const status = view?.querySelector('#fi-status');
let statusChart = null;
const statusData = () => {
    const parts = JSON.parse(status.dataset.status);
    return {labels: parts.map(part => part.label), datasets: [{
        data: parts.map(part => part.count), backgroundColor: parts.map(part => color(`--fi-status-${part.key}`)),
        borderColor: color('--fi-card'), borderWidth: 2, hoverOffset: 4,
    }]};
};
if (status) chartJs().then(Chart => {
    statusChart = new Chart(status.querySelector('[data-status-chart]'), {
        type: 'doughnut', data: statusData(),
        options: {cutout: '72%', animation: {duration: 600}, plugins: {legend: {display: false}, tooltip: {displayColors: false}}},
    });
}).catch(() => status.querySelector('.fitypo-status__chart canvas').remove());

// Image details open through invoker commands; browsers without them get the same through one listener.
if (view && !('commandForElement' in HTMLButtonElement.prototype)) {
    view.addEventListener('click', event => {
        const opener = event.target.closest('[command="show-modal"]');
        if (opener) document.getElementById(opener.getAttribute('commandfor'))?.showModal();
    });
}

// While images are still being processed, refresh the parts the server changed.
// The image elements stay in place, so a finished description fades from grayscale to colour,
// and an opened basis or a chosen filter stays as it is until its content changes.
const served = new WeakMap();
for (const slot of view?.querySelectorAll('[data-live]:not([data-live="state"])') ?? []) served.set(slot, slot.innerHTML);
const refresh = async () => {
    if (document.hidden) return setTimeout(refresh, 10000);
    const response = await fetch(location.href, {credentials: 'same-origin'}).catch(() => null);
    const next = response?.ok && new DOMParser().parseFromString(await response.text(), 'text/html').getElementById('fi-progress');
    if (next) {
        for (const fresh of next.querySelectorAll('[data-live]')) {
            const current = document.getElementById(fresh.id);
            if (!current) continue;
            if (fresh.dataset.live === 'state') {
                Object.assign(current.dataset, fresh.dataset);
            } else if (served.get(current) !== fresh.innerHTML) {
                served.set(current, fresh.innerHTML);
                const filter = current.querySelector('input:checked')?.value;
                current.innerHTML = fresh.innerHTML;
                const keep = filter && current.querySelector(`input[value="${filter}"]`);
                if (keep) keep.checked = true;
            }
        }
        if (statusChart) {
            // The same dataset object stays, so the ring moves on from its current values instead of being drawn anew.
            const {labels, datasets: [dataset]} = statusData();
            statusChart.data.labels = labels;
            Object.assign(statusChart.data.datasets[0], dataset);
            statusChart.update();
        }
        view.dataset.busy = next.dataset.busy;
    }
    if (view.dataset.busy === 'yes') setTimeout(refresh, 10000);
};
if (view?.dataset.busy === 'yes') setTimeout(refresh, 10000);

// Time course: one chart per measure. Without Chart.js the table shows the same values.
const charts = view?.querySelector('[data-charts]:has([data-chart])');
if (charts) {
    const days = JSON.parse(charts.dataset.charts);
    const bytes = value => value >= 1e6
        ? `${(value / 1e6).toLocaleString('de-DE', {maximumFractionDigits: 1})} MB`
        : `${Math.round(value / 1e3).toLocaleString('de-DE')} KB`;
    const series = {
        described: {values: days.map(day => day.described), format: value => `${value} Bilder`, tick: value => value},
        saved: {values: days.map(day => day.saved), format: bytes, tick: bytes},
    };
    chartJs().then(Chart => {
        for (const canvas of charts.querySelectorAll('[data-chart]')) {
            const {values, format, tick} = series[canvas.dataset.chart];
            new Chart(canvas, {
                type: 'line',
                data: {labels: days.map(day => day.label), datasets: [{
                    data: values, borderColor: color('--fi-orange'), backgroundColor: color('--fi-orange-fill'), fill: 'origin',
                    borderWidth: 2, tension: 0, pointRadius: days.length > 14 ? 0 : 4, pointHoverRadius: 6,
                    pointBackgroundColor: color('--fi-orange'), pointBorderColor: color('--fi-card'), pointBorderWidth: 2,
                }]},
                options: {
                    responsive: true, maintainAspectRatio: false, animation: false,
                    interaction: {mode: 'index', intersect: false},
                    plugins: {legend: {display: false}, tooltip: {displayColors: false, callbacks: {label: item => format(item.parsed.y)}}},
                    scales: {
                        x: {grid: {display: false}, border: {color: color('--fi-grid')}, ticks: {color: color('--fi-muted'), maxTicksLimit: 7, maxRotation: 0}},
                        y: {beginAtZero: true, grid: {color: color('--fi-grid')}, border: {display: false},
                            ticks: {color: color('--fi-muted'), maxTicksLimit: 4, precision: 0, callback: tick}},
                    },
                },
            });
        }
    }).catch(() => {
        for (const canvas of charts.querySelectorAll('[data-chart]')) canvas.closest('.fitypo-panel').hidden = true;
        charts.querySelector('[data-chart-table]').classList.remove('visually-hidden');
    });
}
