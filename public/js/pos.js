/* SmartBiz POS - cart, barcode lookup, split payment, service block, IndexedDB offline queue */
(function ($) {
  const csrf = $('meta[name=csrf-token]').attr('content');
  const cart = [];
  const money = n => (Math.round(n * 100) / 100).toFixed(2);
  const uuid = () => crypto.randomUUID();

  /* ---------- IndexedDB ---------- */
  const dbp = new Promise((res, rej) => {
    const r = indexedDB.open('smartbiz-pos', 1);
    r.onupgradeneeded = () => { const d = r.result; d.createObjectStore('queue', {keyPath: 'client_uuid'}); d.createObjectStore('held', {autoIncrement: true}); d.createObjectStore('products', {keyPath: 'variation_id'}); };
    r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error);
  });
  const tx = async (store, mode, fn) => { const d = await dbp; return new Promise((res, rej) => { const t = d.transaction(store, mode); const o = fn(t.objectStore(store)); t.oncomplete = () => res(o && o.result); t.onerror = () => rej(t.error); }); };
  const refreshPending = async () => $('#pending').text((await tx('queue', 'readonly', s => s.count())) || 0);

  /* ---------- search ---------- */
  let timer;
  $('#q').on('input', function () {
    clearTimeout(timer); const q = this.value.trim(); if (!q) return $('#results').empty();
    timer = setTimeout(() => search(q), 150);
  }).on('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); const f = $('#results .list-group-item:first'); if (f.length) f.click(); } });

  async function search(q) {
    let rows;
    try { rows = await $.getJSON('/pos/search', {q}); rows.forEach(r => tx('products', 'readwrite', s => s.put(r))); }
    catch (e) { rows = ((await tx('products', 'readonly', s => s.getAll())) || []).filter(p => (p.name + p.sku).toLowerCase().includes(q.toLowerCase())).slice(0, 20); }
    const box = $('#results').empty();
    rows.forEach(p => $('<a class="list-group-item list-group-item-action"></a>').text(`${p.name}  —  ${money(p.price)}`).data('p', p).appendTo(box));
    if (rows.length === 1 && rows[0].sku === q) { add(rows[0]); }   // exact scan => add straight away
  }
  $('#results').on('click', '.list-group-item', function () { add($(this).data('p')); });

  function add(p) {
    const line = cart.find(l => l.variation_id === p.variation_id && !l.service.required);
    if (line) line.qty++; else cart.push({variation_id: p.variation_id, name: p.name, qty: 1, unit_price: +p.price, tax_rate: +p.tax_rate || 0,
      service: {required: !!p.service_default, duration: p.service_days || 365, unit: 'days', starts_on: new Date().toISOString().slice(0, 10), terms: p.service_terms || ''}});
    $('#q').val('').focus(); $('#results').empty(); draw();
  }

  function totals() {
    const gross = cart.reduce((a, l) => a + l.qty * l.unit_price, 0), disc = Math.min(+$('#discount').val() || 0, gross);
    const f = gross ? (gross - disc) / gross : 1;
    const tax = cart.reduce((a, l) => a + l.qty * l.unit_price * f * l.tax_rate / 100, 0);
    const svc = cart.reduce((a, l) => a + (l.service.required ? +l.service.charge || 0 : 0), 0);
    return {gross, disc, tax, svc, net: gross - disc + tax + svc};
  }

  function draw() {
    const tb = $('#cart tbody').empty();
    cart.forEach((l, i) => {
      const tr = $('<tr>').append($('<td>').text(l.name),
        $('<td>').append($('<input type="number" min="0.001" step="any" class="form-control form-control-sm">').val(l.qty).on('change', function () { l.qty = +this.value || 1; draw(); })),
        $('<td>').append($('<input type="number" min="0" step="any" class="form-control form-control-sm">').val(l.unit_price).on('change', function () { l.unit_price = +this.value || 0; draw(); })),
        $('<td>').text(money(l.qty * l.unit_price)),
        $('<td>').append($('<button class="btn btn-sm">').addClass(l.service.required ? 'btn-info' : 'btn-outline-secondary').text(l.service.required ? 'Yes' : 'No').on('click', () => serviceDialog(l))),
        $('<td>').append($('<button class="btn btn-sm btn-outline-danger">×</button>').on('click', () => { cart.splice(i, 1); draw(); })));
      tb.append(tr);
    });
    $('#grand').text(money(totals().net));
  }

  function serviceDialog(l) {
    const s = l.service;
    const yes = confirm(`Service required for "${l.name}"?\nOK = Yes, Cancel = No`);
    s.required = yes; if (!yes) return draw();
    s.starts_on = prompt('Service start date (YYYY-MM-DD)', s.starts_on) || s.starts_on;
    s.duration = +prompt('Duration', s.duration) || s.duration;
    s.unit = (prompt('Unit: days or months', s.unit) || s.unit).toLowerCase() === 'months' ? 'months' : 'days';
    s.charge = +prompt('Service charge (0 = free)', s.charge || 0) || 0;
    s.description = prompt('Service description', s.description || '') || '';
    s.serials = (prompt('Serial numbers (comma separated, optional)', (s.serials || []).join(',')) || '').split(',').map(x => x.trim()).filter(Boolean);
    const d = new Date(s.starts_on); s.unit === 'months' ? d.setMonth(d.getMonth() + s.duration) : d.setDate(d.getDate() + s.duration);
    alert('Service expires on ' + d.toISOString().slice(0, 10)); draw();
  }

  /* ---------- payments ---------- */
  function payRow() {
    const sel = $('<select class="form-select form-select-sm">').append(POS.accounts.map(a => $('<option>').val(a.id).text(a.name)));
    const amt = $('<input type="number" min="0" step="0.01" class="form-control form-control-sm pay-amt" placeholder="Amount">');
    $('#pays').append($('<div class="input-group input-group-sm mb-1 pay-row">').append(sel, amt));
  }
  $('#addPay').on('click', e => { e.preventDefault(); payRow(); });
  $('#discount,#advance').on('input', draw);
  POS.customers.forEach(c => $('#customer').append($('<option>').val(c.id).text(`${c.name} ${c.phone || ''}`)));
  payRow();

  /* ---------- EMI ---------- */
  const paidNow = () => $('.pay-amt').map(function () { return +this.value || 0; }).get().reduce((a, b) => a + b, 0) + (+$('#advance').val() || 0);
  const dueNow = () => Math.max(totals().net - paidNow(), 0);
  const d0 = new Date(); d0.setMonth(d0.getMonth() + 1); $('#emiFirst').val(d0.toISOString().slice(0, 10));
  POS.accounts.forEach(a => $('#emiBank').append($('<option>').val(a.id).text(a.name)));
  $('#emiOn').on('change', function () { $('#emiBox').toggleClass('d-none', !this.checked); });
  $('#emiPreview').on('click', async function () {
    const principal = dueNow(); if (principal <= 0) return $('#emiSummary').text('No due amount - reduce the payment to leave a due for EMI.');
    try {
      const r = await $.ajax({url: '/emi/preview', method: 'POST', contentType: 'application/json', headers: {'X-CSRF-TOKEN': csrf},
        data: JSON.stringify({principal, installments: +$('#emiN').val(), annual_rate: +$('#emiRate').val(), type: $('#emiType').val(), interval_months: +$('#emiGap').val(), first_due: $('#emiFirst').val()})});
      $('#emiSummary').text(`Due ${money(principal)} + interest ${money(r.interest)} = ${money(r.total)} payable`);
      const rows = r.rows.map(x => `<tr><td>${x.no}</td><td>${x.due_date}</td><td>${money(x.principal)}</td><td>${money(x.interest)}</td><td><b>${money(x.amount)}</b></td></tr>`).join('');
      $('#emiTable').html(`<table class="table table-sm table-bordered mb-0"><thead><tr><th>#</th><th>Due date</th><th>Principal</th><th>Interest</th><th>Installment</th></tr></thead><tbody>${rows}</tbody></table>`);
    } catch (x) { $('#emiSummary').text((x.responseJSON && x.responseJSON.message) || 'Check EMI fields'); }
  });

  function buildCart() {
    return {client_uuid: uuid(), customer_id: $('#customer').val() || null, warehouse_id: POS.warehouse_id, doc_date: new Date().toISOString().slice(0, 10),
      discount: +$('#discount').val() || 0, use_advance: +$('#advance').val() || 0,
      payments: $('.pay-row').map(function () { const a = +$(this).find('.pay-amt').val(); return a > 0 ? {account: +$(this).find('select').val(), method: 'cash', amount: a} : null; }).get(),
      emi: $('#emiOn').is(':checked') ? {enabled: true, installments: +$('#emiN').val(), annual_rate: +$('#emiRate').val(), type: $('#emiType').val(),
        interval_months: +$('#emiGap').val() || 1, first_due: $('#emiFirst').val(), bank_account_id: +$('#emiBank').val()} : {enabled: false},
      lines: cart.map(l => ({variation_id: l.variation_id, qty: l.qty, unit_price: l.unit_price, tax_rate: l.tax_rate, service: l.service.required ? l.service : {required: false}}))};
  }

  $('#pay').on('click', async function () {
    if (!cart.length) return; const payload = buildCart(); $('#msg').text('');
    if (!navigator.onLine) return queueOffline(payload);
    try {
      const r = await $.ajax({url: '/pos/checkout', method: 'POST', contentType: 'application/json', data: JSON.stringify(payload), headers: {'X-CSRF-TOKEN': csrf}});
      window.open(r.print + '?width=80', '_blank'); reset();
    } catch (x) {
      if (x.status === 422) $('#msg').text(x.responseJSON.message || 'Validation failed'); else queueOffline(payload);   // network/5xx => keep the sale safely
    }
  });

  async function queueOffline(p) { await tx('queue', 'readwrite', s => s.put(p)); await refreshPending(); $('#msg').removeClass('text-danger').text('Saved offline - will sync automatically.'); reset(); }
  function reset() { cart.length = 0; $('#discount,#advance').val(''); $('#pays').empty(); payRow(); draw(); }

  /* ---------- sync ---------- */
  async function sync() {
    const items = (await tx('queue', 'readonly', s => s.getAll())) || []; if (!items.length || !navigator.onLine) return;
    try {
      const r = await $.ajax({url: '/pos/sync', method: 'POST', contentType: 'application/json', data: JSON.stringify({carts: items}), headers: {'X-CSRF-TOKEN': csrf}});
      for (const x of r.results) if (x.status !== 'conflict') await tx('queue', 'readwrite', s => s.delete(x.client_uuid));
      const bad = r.results.filter(x => x.status === 'conflict'); if (bad.length) $('#msg').text(bad.length + ' sale(s) need attention: ' + bad[0].message);
    } catch (e) { /* stay queued */ }
    refreshPending();
  }
  $('#syncBtn').on('click', e => { e.preventDefault(); sync(); });
  const net = () => $('#net').toggleClass('bg-success', navigator.onLine).toggleClass('bg-danger', !navigator.onLine).text(navigator.onLine ? 'online' : 'offline');
  addEventListener('online', () => { net(); sync(); }); addEventListener('offline', net); net(); refreshPending(); setInterval(sync, 30000);

  /* ---------- hold / resume ---------- */
  $('#hold').on('click', async () => { if (!cart.length) return; await tx('held', 'readwrite', s => s.add(JSON.parse(JSON.stringify(cart)))); reset(); });
  $('#resume').on('click', async () => { const all = (await tx('held', 'readonly', s => s.getAll())) || []; if (!all.length) return alert('No held cart');
    const keys = await tx('held', 'readonly', s => s.getAllKeys()); cart.splice(0, cart.length, ...all[all.length - 1]); await tx('held', 'readwrite', s => s.delete(keys[keys.length - 1])); draw(); });

  if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js');
})(jQuery);
