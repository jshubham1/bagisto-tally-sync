@pushOnce('scripts')
    <script
        type="text/x-template"
        id="v-opentally-chart-template"
    >
        <div class="w-full min-w-0">
            <div
                v-if="labels.length"
                ref="chartWrap"
                class="relative w-full"
                :style="{ height: height + 'px' }"
            >
                <canvas
                    ref="canvas"
                    :id="canvasId"
                ></canvas>
            </div>

            <div
                v-else
                class="flex items-center justify-center rounded-xl border border-dashed border-gray-300 px-4 text-center text-xs text-gray-500 dark:border-gray-700 dark:text-gray-400"
                :style="{ height: Math.min(height, 200) + 'px' }"
            >
                @{{ emptyText }}
            </div>
        </div>
    </script>

    <script type="module">
        const OPENTALLY_CHART_URL = @json(bagisto_asset('js/chart.js'));
        const OPENTALLY_CHARTS = new Map();
        let opentallyChartPromise = null;

        app.component('v-opentally-chart', {
            template: '#v-opentally-chart-template',

            props: {
                canvasId: { type: String, required: true },
                chartType: { type: String, default: 'bar' },
                labels: { type: Array, default: () => [] },
                datasets: { type: Array, default: () => [] },
                height: { type: Number, default: 280 },
                emptyText: { type: String, default: 'No chart data available for this period.' },
            },

            data() {
                return {
                    retryTimer: null,
                };
            },

            mounted() {
                this.$nextTick(() => {
                    this.loadAndMountChart(0);
                });
            },

            beforeUnmount() {
                if (this.retryTimer) {
                    clearTimeout(this.retryTimer);
                }

                this.destroyChart();
            },

            methods: {
                async resolveChartCtor() {
                    if (typeof window.Chart === 'function') {
                        return window.Chart;
                    }

                    try {
                        if (! opentallyChartPromise) {
                            opentallyChartPromise = import(OPENTALLY_CHART_URL);
                        }

                        const mod = await opentallyChartPromise;
                        const ctor = mod?.default || mod?.Chart || window.Chart;

                        if (typeof ctor === 'function') {
                            window.Chart = ctor;

                            return ctor;
                        }
                    } catch (error) {
                        opentallyChartPromise = null;
                    }

                    return typeof window.Chart === 'function' ? window.Chart : null;
                },

                async loadAndMountChart(attempt) {
                    if (! this.labels.length) {
                        return;
                    }

                    const ChartCtor = await this.resolveChartCtor();

                    if (! ChartCtor) {
                        if (attempt < 20) {
                            this.retryTimer = setTimeout(() => {
                                this.loadAndMountChart(attempt + 1);
                            }, 120);
                        }

                        return;
                    }

                    const canvas = this.$refs.canvas || document.getElementById(this.canvasId);

                    if (! canvas) {
                        return;
                    }

                    this.destroyChart();

                    const existing = typeof ChartCtor.getChart === 'function'
                        ? ChartCtor.getChart(canvas)
                        : null;

                    if (existing) {
                        existing.destroy();
                    }

                    const isDark = document.documentElement.classList.contains('dark');
                    const tickColor = isDark ? '#CBD5E1' : '#334155';
                    const gridColor = isDark ? 'rgba(148, 163, 184, 0.14)' : 'rgba(15, 23, 42, 0.08)';

                    const plainLabels = Array.from(this.labels, (label) => String(label));
                    const plainDatasets = Array.from(this.datasets, (ds) => ({
                        label: String(ds.label || ''),
                        data: Array.from(ds.data || [], (val) => Number(val || 0)),
                        backgroundColor: String(ds.backgroundColor || '#2563EB'),
                        borderColor: String(ds.borderColor || ds.backgroundColor || '#2563EB'),
                        borderWidth: Number(ds.borderWidth ?? 2),
                        borderRadius: this.chartType === 'bar' ? 6 : 0,
                        tension: 0.3,
                        fill: Boolean(ds.fill ?? false),
                    }));

                    const instance = new ChartCtor(canvas, {
                        type: String(this.chartType),
                        data: {
                            labels: plainLabels,
                            datasets: plainDatasets,
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            animation: { duration: 220 },
                            plugins: {
                                legend: {
                                    display: plainDatasets.length > 1,
                                    labels: { color: tickColor, boxWidth: 12, font: { size: 11 } },
                                },
                            },
                            scales: {
                                x: {
                                    ticks: { color: tickColor, font: { size: 11 } },
                                    grid: { color: gridColor },
                                },
                                y: {
                                    beginAtZero: true,
                                    ticks: { color: tickColor, font: { size: 11 } },
                                    grid: { color: gridColor },
                                },
                            },
                        },
                    });

                    OPENTALLY_CHARTS.set(this.canvasId, instance);
                },

                destroyChart() {
                    const instance = OPENTALLY_CHARTS.get(this.canvasId);

                    if (instance) {
                        instance.destroy();
                        OPENTALLY_CHARTS.delete(this.canvasId);
                    }
                },
            },
        });
    </script>
@endPushOnce
