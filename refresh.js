(() => {
    'use strict';

    const printButton = document.querySelector('[data-ta-print-report]');
    if (printButton) {
        printButton.hidden = false;
        printButton.addEventListener('click', () => window.print());
    }

    const filter = document.querySelector('[data-ta-priority-filter]');
    if (filter) {
        const select = filter.querySelector('select');
        const newOnly = filter.querySelector('[data-ta-new-only]');
        const count = filter.querySelector('[data-ta-priority-count]');
        const rows = Array.from(document.querySelectorAll('#ta-infracheck-security [data-ta-priority]'));
        function applyFilters() {
            let visible = 0;
            for (const row of rows) {
                const matchesPriority = select.value === '' || row.dataset.taPriority === select.value;
                const matchesNew = !newOnly || !newOnly.checked || row.hasAttribute('data-ta-new-finding');
                row.hidden = !matchesPriority || !matchesNew;
                if (!row.hidden) visible++;
            }
            count.textContent = visible === 0
                ? 'Aucun constat pour ces filtres.'
                : visible + ' / ' + rows.length + ' constats affichés';
        }
        select.addEventListener('change', applyFilters);
        if (newOnly) newOnly.addEventListener('change', applyFilters);
        filter.hidden = false;
    }

    const attempt = document.querySelector('input[data-ta-next-attempt]');
    if (!attempt || !attempt.form) return;

    const form = attempt.form;
    let submitting = false;
    form.addEventListener('submit', () => {
        submitting = true;
    });

    function refresh() {
        if (submitting || !form.isConnected) return;
        if (document.hidden) {
            document.addEventListener('visibilitychange', refresh, { once: true });
            return;
        }

        attempt.value = attempt.dataset.taNextAttempt;
        form.requestSubmit();
    }

    window.setTimeout(refresh, 6000);
})();
