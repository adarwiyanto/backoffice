document.querySelectorAll('[data-pd-dialog]').forEach(button => {
    button.addEventListener('click', () => document.getElementById(button.dataset.pdDialog).showModal());
});

const formatInput = input => {
    const [integer, ...fraction] = input.value.replace(/[^0-9,]/g, '').split(',');
    const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    input.value = grouped + (fraction.length ? ',' + fraction.join('').slice(0, 2) : '');
};

document.addEventListener('input', event => {
    if (event.target.matches('[data-pd-money]')) formatInput(event.target);
}, true);

const currency = new Intl.NumberFormat('id-ID', {minimumFractionDigits: 2, maximumFractionDigits: 2});
const money = cents => 'Rp ' + currency.format(cents / 100);
const read = input => Math.round(100 * Number(input.value.replaceAll('.', '').replace(',', '.')));
const category = document.getElementById('pd-category');
if (category) {
    const options = [...category.options];
    const search = document.getElementById('pd-category-search');
    search.addEventListener('input', () => {
        const current = category.value;
        const query = search.value.trim().toLowerCase();
        const filtered = options.filter(option => !option.value || option.text.toLowerCase().includes(query));
        category.replaceChildren(...filtered);
        category.value = filtered.some(option => option.value === current) ? current : '';
    });
}
const workerRows = document.getElementById('pd-worker-rows');
const addWorker = document.getElementById('pd-add-worker');
if (addWorker) {
    const template = document.getElementById('pd-worker-blank').cloneNode(true);
    template.removeAttribute('id');
    addWorker.addEventListener('click', () => {
        const row = template.cloneNode(true);
        workerRows.append(row);
        row.querySelector('input').focus();
    });
    const showWorkerTotal = () => {
        let cents = 0;
        workerRows.querySelectorAll('[data-pd-money]').forEach(input => {
            if (!input.closest('tr').querySelector('[type="checkbox"]')?.checked) cents += read(input);
        });
        document.getElementById('pd-worker-total').textContent = money(cents);
    };
    workerRows.addEventListener('input', showWorkerTotal);
}
const admin = document.getElementById('pd-admin');
if (admin) {
    const recipients = [...admin.querySelectorAll('input[type="checkbox"]')];
    const update = () => {
        const count = recipients.filter(input => input.checked).length;
        const budget = Number(admin.dataset.budget);
        let remainder = count ? budget % count : 0;
        recipients.forEach(input => {
            const row = input.closest('tr');
            const amount = input.checked ? Math.floor(budget / count) + (remainder-- > 0 ? 1 : 0) : 0;
            row.querySelector('[data-admin-share]').textContent = currency.format(input.checked ? 100 / count : 0) + '%';
            row.querySelector('[data-admin-amount]').textContent = money(amount);
        });
    };
    admin.addEventListener('change', update);
    update();
}

const form = document.getElementById('pd-salaries');
if (form) {
    const show = (key, cents) => {
        document.querySelector('[data-pd-total="' + key + '"]').textContent = money(cents);
    };
    const rows = [...form.querySelectorAll('[data-pd-row]')];
    const update = () => {
        const totals = {base: 0, overtime: 0};
        const amounts = rows.map(row => {
            const values = Object.fromEntries([...row.querySelectorAll('[data-pd-component]')].map(input =>
                [input.dataset.pdComponent, read(input)]));
            Object.keys(totals).forEach(key => { totals[key] += values[key]; });
            return values;
        });
        Object.entries(totals).forEach(([key, value]) => show(key, value));
        if (form.dataset.budget === '') return;
        const remaining = Number(form.dataset.budget) - Number(form.dataset.daily) - totals.base - totals.overtime;
        show('remaining', Math.max(0, remaining));
        show('pool', Math.max(0, remaining));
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
            const takeHome = value.base + Number(row.dataset.fixed) + value.overtime + incentive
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
