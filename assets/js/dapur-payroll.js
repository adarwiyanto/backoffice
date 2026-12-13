document.querySelectorAll('[data-pd-dialog]').forEach(button => {
    button.addEventListener('click', () => document.getElementById(button.dataset.pdDialog).showModal());
});

const formatInput = input => {
    const [integer, ...fraction] = input.value.replace(/[^0-9,]/g, '').split(',');
    const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    input.value = grouped + (fraction.length ? ',' + fraction.join('').slice(0, 2) : '');
};

document.querySelectorAll('[data-pd-money]').forEach(input => {
    input.addEventListener('input', () => formatInput(input));
});

const form = document.getElementById('pd-salaries');
if (form) {
    const currency = new Intl.NumberFormat('id-ID', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const money = cents => 'Rp ' + currency.format(cents / 100);
    const read = input => Math.round(100 * Number(input.value.replaceAll('.', '').replace(',', '.')));
    const show = (key, cents) => {
        document.querySelector('[data-pd-total="' + key + '"]').textContent = money(cents);
    };
    const rows = [...form.querySelectorAll('[data-pd-row]')];
    const update = () => {
        const totals = {base: 0, daily_worker: 0, overtime: 0};
        const amounts = rows.map(row => {
            const values = Object.fromEntries([...row.querySelectorAll('[data-pd-component]')].map(input =>
                [input.dataset.pdComponent, read(input)]));
            Object.keys(totals).forEach(key => { totals[key] += values[key]; });
            return values;
        });
        Object.entries(totals).forEach(([key, value]) => show(key, value));
        if (form.dataset.budget === '') return;
        const remaining = Number(form.dataset.budget) - Object.values(totals).reduce((total, value) => total + value, 0);
        show('remaining', remaining);
        if (rows.some(row => row.dataset.score === '')) return;
        const pool = Math.max(0, remaining);
        const scoreTotal = rows.reduce((total, row) => total + Number(row.dataset.score), 0);
        let paid = 0;
        rows.forEach((row, index) => {
            const incentive = scoreTotal > 0
                ? Math.min(pool - paid, Math.floor(pool * Number(row.dataset.effective) / scoreTotal + 1e-7))
                : 0;
            paid += incentive;
            const value = amounts[index];
            const takeHome = value.base + value.daily_worker + value.overtime + incentive
                - value.penalty - value.loan - value.bpjs - value.bpjs_tk - value.tax;
            row.querySelector('[data-pd-incentive]').textContent = money(incentive);
            row.querySelector('[data-pd-thp]').textContent = money(takeHome);
        });
        show('unallocated', pool - paid);
    };
    form.addEventListener('input', () => {
        update();
        document.getElementById('pd-preview-note').hidden = false;
        document.querySelectorAll('[data-pd-final]').forEach(button => { button.disabled = true; });
    });
}
