(() => {
  'use strict';
  const root = document.getElementById('pu');
  if (!root) return;
  document.body.classList.add('payroll-page');
  const button = document.getElementById('hamb');
  if (button) {
    button.textContent = '☰';
    button.addEventListener('click', () => {
      if (innerWidth > 960) document.body.classList.toggle('payroll-menu-hidden');
    });
  }
  root.querySelectorAll('details.responsive').forEach(panel => {
    panel.open = !matchMedia('(max-width: 700px)').matches;
  });
  const period = root.querySelector('#pu-period');
  period.addEventListener('submit', () => {
    period.elements.month.value = root.querySelector('#pu-year').value + '-' + root.querySelector('#pu-month').value;
  });
  const payload = document.getElementById('pu-data');
  if (!payload) return;
  const data = JSON.parse(payload.textContent);
  const money = n => 'Rp ' + Number(n).toLocaleString('id-ID');
  const dialogs = root.querySelectorAll('dialog');
  let changed = false;
  const discard = () => !changed || confirm('Buang perubahan yang belum disimpan?');
  addEventListener('beforeunload', event => {
    if (changed) { event.preventDefault(); event.returnValue = ''; }
  });
  dialogs.forEach(d => {
    d.addEventListener('input', () => { changed = true; });
    d.addEventListener('close', () => { changed = false; });
    d.addEventListener('cancel', event => { if (!discard()) event.preventDefault(); });
    d.querySelectorAll('[data-close]').forEach(b => b.addEventListener('click', () => { if (discard()) d.close(); }));
  });
  root.querySelectorAll('form[method="post"]').forEach(form => form.addEventListener('submit', () => { changed = false; }));
  const sales = [...root.querySelectorAll('.sales-amount')];
  if (sales.length) {
    const form = document.getElementById('pu-sales');
    const pct = (amount, rate) => Math.floor((amount * Math.round(Number(rate)*100)+5000)/10000);
    const show = (key, value) => root.querySelectorAll(`[data-live-key="${key}"]`).forEach(el => el.textContent = value === null ? '—' : money(value));
    function preview() {
      let sum = 0, special = 0, complete = true, valid = true;
      sales.forEach(input => {
        const raw = input.value;
        const n = Number(raw.replace(/\./g, ''));
        const ok = /^(?:[0-9]+|[0-9]{1,3}(?:\.[0-9]{3})+)$/.test(raw) && Number.isSafeInteger(n) && n <= 1e12;
        if (raw !== '' && !ok) valid = false;
        if (!ok) complete = false;
        const amount = ok ? pct(n,input.dataset.rate) : null;
        input.closest('tr').querySelector('[data-line-incentive]').textContent = amount === null ? '—' : money(amount);
        if (ok) { sum += n; special += amount; }
      });
      const b = data.budgetPreview, gross = b.gross;
      const excess = gross != null && sum > gross;
      const basis = complete && !excess && gross != null ? gross - sum : null;
      const budget = basis === null ? null : pct(basis,data.budgetRates.rate);
      const balance = budget !== null && b.base != null && b.overtime != null ? budget-b.base-b.overtime : null;
      show('basis',basis); show('budget',budget); show('admin',basis === null ? null : pct(basis,data.budgetRates.admin));
      show('special',complete && !excess ? special : null); show('pool',balance === null ? null : Math.max(0,balance)); show('deficit',balance === null ? null : Math.max(0,-balance));
      form.querySelector('[data-sales-total]').textContent = complete ? money(sum) : '—';
      form.querySelector('button.primary').disabled = !valid || excess || gross == null;
    }
    sales.forEach(input => input.addEventListener('input', () => {
      if (/^[0-9.]*$/.test(input.value)) {
        const raw = input.value.replace(/\./g, '');
        input.value = raw.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
      }
      changed = true; preview();
    }));
    preview();
  }
  function employee(d) {
    const form = d.querySelector('form');
    const key = form.elements.employee.value;
    if (d.id === 'components') {
      const r = data.all[key];
      if (!r) return;
      for (const f of Object.keys(data.fields)) form.elements[f].value = r[f];
      form.elements.eligible.checked = !!r.eligible;
    } else {
      d.querySelectorAll('[data-day]').forEach(s => { s.value = data.presence[key]?.[s.dataset.day] || ''; });
    }
    form.elements.employee.dataset.previous = key;
  }
  root.querySelectorAll('select[name="employee"]').forEach(s => s.addEventListener('change', () => {
    if (!discard()) { s.value = s.dataset.previous; return; }
    employee(s.closest('dialog')); changed = false;
  }));
  root.querySelectorAll('select[name="employee"]').forEach(s => s.addEventListener('input', e => e.stopPropagation()));
  const rule = document.getElementById('product-rule');
  if (rule) {
    const rate = () => { rule.form.elements.rate.value = rule.selectedOptions[0]?.dataset.rate || 0; };
    rule.addEventListener('change', rate);
    document.getElementById('product-search').addEventListener('input', event => {
      const word = event.target.value.toLocaleLowerCase();
      [...rule.options].forEach(o => { o.hidden = !o.text.toLocaleLowerCase().includes(word); });
      const next = [...rule.options].find(o => !o.hidden);
      rule.value = next?.value || ''; rate();
    });
  }
  function initAllocation(d) {
    const rawCap = (data.locked ? data.totals : data.budgetPreview)[d.id === 'admin_split' ? 'admin' : 'pool'];
    const available = rawCap !== null && rawCap !== undefined;
    const cap = available ? rawCap : 0;
    const fixedEqual = data.unit === 'belitung' && d.id === 'admin_split' && !data.locked;
    const saved = fixedEqual ? null : data.alloc[d.id];
    let mode = saved?.mode || 'equal';
    const form = d.querySelector('form');
    const rows = [...d.querySelectorAll('tr[data-id]')].map(tr => ({
      id: tr.dataset.id, pick: tr.querySelector('[data-pick]'), amt: tr.querySelector('[data-amt]'), pct: tr.querySelector('[data-pct]')
    })).sort((a,b) => a.id < b.id ? -1 : a.id > b.id ? 1 : 0);
    const selected = () => rows.filter(r => r.pick.checked);
    const all = d.querySelector('[data-all]');
    function equal() {
      const picked = selected();
      const each = picked.length ? Math.floor(cap / picked.length) : 0;
      let left = cap - each * picked.length;
      rows.forEach(r => { r.amt.value = r.pick.checked ? each + (left-- > 0 ? 1 : 0) : 0; });
    }
    function render(active) {
      let sum = 0; let valid = true;
      const values = [];
      rows.forEach(r => {
        if (!r.pick.checked) r.amt.value = 0;
        const amount = Number(r.amt.value);
        const percentage = cap ? amount * 100 / cap : 0;
        if (active !== r.pct) r.pct.value = Number(percentage.toFixed(6));
        r.pick.disabled = data.locked || fixedEqual;
        r.amt.disabled = r.pct.disabled = data.locked || fixedEqual || !r.pick.checked;
        if (r.pick.checked) {
          valid &&= r.amt.value !== '' && Number.isSafeInteger(amount) && amount >= 0 && r.pct.checkValidity() && r.pct.value!=='';
          values.push({id:r.id,amount,percentage});
          sum += amount;
        }
      });
      all.disabled = data.locked || fixedEqual;
      d.querySelector('[data-equal]').disabled = data.locked || fixedEqual;
      all.checked = rows.length > 0 && selected().length === rows.length;
      all.indeterminate = selected().length > 0 && !all.checked;
      const left = cap - sum;
      d.querySelector('[data-cap]').textContent = available ? money(cap) : 'Belum tersedia';
      d.querySelector('[data-used]').textContent = d.querySelector('[data-total-amt]').textContent = money(sum);
      d.querySelector('[data-left]').textContent = money(left);
      d.querySelector('[data-total-pct]').textContent = (cap ? sum * 100 / cap : 0).toLocaleString('id-ID',{maximumFractionDigits:2}) + ' %';
      d.classList.toggle('over', left < 0 || !valid);
      form.querySelector('footer .primary').disabled = data.locked || !available || !rows.length || !valid || left < 0;
      form.elements.allocation.value = JSON.stringify({mode,rows:values});
    }
    rows.forEach(r => {
      r.pick.checked = saved ? Object.hasOwn(saved.rows,r.id) : (d.id === 'incentive_split' || fixedEqual);
      r.amt.value = saved?.rows[r.id] || 0;
      r.pick.onchange = () => { if (mode === 'equal') equal(); render(); };
      r.amt.oninput = () => { mode = 'manual'; render(); };
      r.pct.oninput = () => { mode = 'manual'; r.amt.value = Math.round(cap * Number(r.pct.value) / 100); render(r.pct); };
    });
    all.onchange = () => { rows.forEach(r => {r.pick.checked=all.checked;}); if(mode==='equal') equal(); render(); };
    d.querySelector('[data-equal]').onclick = () => { mode='equal'; equal(); render(); changed=true; };
    if (mode==='equal') equal();
    if (data.locked && data.unit==='belitung' && d.id==='admin_split') rows.forEach(r => { r.pick.checked=true; r.amt.value=data.rows[r.id]?.admin ?? 0; });
    render();
  }
  function detail(id) {
    const r=data.displayRows[id]; const d=document.getElementById('detail'); const box=d.querySelector('[data-content]');
    box.replaceChildren();
    const title=document.createElement('h3');title.textContent=r.name+' · '+r.role;box.append(title);
    const dl=document.createElement('dl');
    const labels={...data.fields,points:'KPI',regular:'Insentif reguler',special:'Insentif produk khusus',incentive:'Total insentif',admin:'Bagian admin',lost_sales:'Omset pengurang',effective_sales:'Omset efektif',thp:'Take home pay'};
    Object.entries(labels).forEach(([key,label])=>{
      if(r[key]===undefined || r[key]===null) return;
      const a=document.createElement('dt'),b=document.createElement('dd');a.textContent=label;b.textContent=key==='points'?r[key]:money(r[key]);dl.append(a,b);
    });
    box.append(dl);
    Object.entries(r.daily || {}).forEach(([date,v])=>{
      const line=document.createElement('details'),summary=document.createElement('summary'),p=document.createElement('p');
      summary.textContent=date+' · '+v.status;
      const items=['Omset reguler '+money(v.regular_sales),'Omset khusus '+money(v.special_sales),'Omset pengurang '+money(v.lost_sales)];
      for(const [key,name] of [['regular','Reguler'],['special','Khusus']]) {
        const a=v[key];items.push(name+' · Awal '+money(a.awal)+' · Potongan '+money(a.potongan)+' · Redistribusi '+money(a.redistribusi)+' · Akhir '+money(a.akhir));
      }
      p.textContent=items.join('\n');p.style.whiteSpace='pre-line';line.append(summary,p);box.append(line);
    });d.showModal();
  }
  root.querySelectorAll('[data-detail]').forEach(b=>b.addEventListener('click',()=>detail(b.dataset.detail)));
  root.querySelectorAll('[data-open]').forEach(b => b.addEventListener('click', () => {
    const d = document.getElementById(b.dataset.open);
    d.querySelectorAll('form').forEach(f => f.reset());
    if(d.classList.contains('allocation')) initAllocation(d);
    if(['components','presence'].includes(d.id)) employee(d);
    changed=false; d.showModal();
  }));
})();

