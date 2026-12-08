(() => {
    'use strict';

    const chart = document.querySelector('[data-ta-score-chart]');
    if (!chart) return;

    const scores = JSON.parse(chart.dataset.taScoreChart);
    const series = [
        { scores: scores.map(row => row[0]), color: '#135e96', dash: [], filled: true },
        { scores: scores.map(row => row[1]), color: '#66359b', dash: [5, 4], filled: false }
    ];
    const isScore = value => Number.isInteger(value) && value >= 0 && value <= 100;
    if (!series.some(line => line.scores.some(isScore))) return;

    const canvas = chart.querySelector('canvas');
    const context = canvas.getContext('2d');
    if (!context) return;
    chart.hidden = false;

    function draw() {
        const { width, height } = canvas.getBoundingClientRect();
        if (!width || !height) return;

        const scale = window.devicePixelRatio || 1;
        canvas.width = Math.round(width * scale);
        canvas.height = Math.round(height * scale);
        context.scale(scale, scale);
        context.fillStyle = '#fff';
        context.fillRect(0, 0, width, height);

        const left = 38;
        const right = width - 16;
        const top = 14;
        const bottom = height - 33;
        const x = index => scores.length === 1
            ? (left + right) / 2
            : left + index / (scores.length - 1) * (right - left);
        const y = value => bottom - value / 100 * (bottom - top);

        context.font = '12px system-ui, sans-serif';
        context.fillStyle = '#2c3338';
        context.strokeStyle = '#dcdcde';
        context.textAlign = 'right';
        context.textBaseline = 'middle';
        for (const tick of [0, 25, 50, 75, 100]) {
            context.fillText(String(tick), left - 8, y(tick));
            context.beginPath();
            context.moveTo(left, y(tick));
            context.lineTo(right, y(tick));
            context.stroke();
        }
        if (scores.length === 1) {
            context.textAlign = 'center';
            context.fillText('Première analyse', x(0), height - 12);
        } else {
            context.textAlign = 'left';
            context.fillText('Plus ancienne', left, height - 12);
            context.textAlign = 'right';
            context.fillText('Plus récente', right, height - 12);
        }

        for (const line of series) {
            context.strokeStyle = line.color;
            context.fillStyle = line.color;
            context.lineWidth = 2;
            context.setLineDash(line.dash);
            context.beginPath();
            let connected = false;
            line.scores.forEach((score, index) => {
                if (!isScore(score)) {
                    connected = false;
                    return;
                }
                if (connected) {
                    context.lineTo(x(index), y(score));
                } else {
                    context.moveTo(x(index), y(score));
                }
                connected = true;
            });
            context.stroke();

            context.setLineDash([]);
            line.scores.forEach((score, index) => {
                if (!isScore(score)) return;
                context.beginPath();
                context.arc(x(index), y(score), line.filled ? 3 : 6, 0, Math.PI * 2);
                if (line.filled) {
                    context.fill();
                } else {
                    context.stroke();
                }
            });
        }
    }

    draw();
    if (typeof ResizeObserver === 'function') {
        new ResizeObserver(draw).observe(canvas);
    } else {
        window.addEventListener('resize', draw);
    }
})();
