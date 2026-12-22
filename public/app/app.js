// A small billing portal on top of the billing API. No build step, no framework.
const $ = (id) => document.getElementById(id);
const state = { key: '', payments: false, customers: [], plans: [], customerId: null, freshInvoice: null };
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const usd = (c) => new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' }).format(c / 100);
const day = (t) => (t ? new Date(t).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '');
const REASONS = { subscription_create: 'First period', subscription_cycle: 'Renewal', subscription_update: 'Plan change' };

async function api(path, { method = 'GET', body } = {}) {
  const r = await fetch(`/api${path}`, {
    method, headers: { Authorization: `Bearer ${state.key}`, Accept: 'application/json', 'Content-Type': 'application/json' },
    body: body ? JSON.stringify(body) : undefined,
  });
  const data = await r.json().catch(() => ({}));
  if (!r.ok) throw new Error(data.message || `Request failed (${r.status})`);
  return data;
}

const customer = () => state.customers.find((c) => c.id === state.customerId);
const liveSub = (c) => (c?.subscriptions ?? []).find((s) => s.status !== 'canceled') ?? (c?.subscriptions ?? []).at(-1);

async function loadCustomers(selectId) {
  state.customers = (await api('/customers')).data;
  state.customerId = selectId ?? state.customerId ?? state.customers[0]?.id;
  $('customer').innerHTML = state.customers.map((c) => `<option value="${c.id}">${esc(c.name)}</option>`).join('');
  $('customer').value = String(state.customerId);
  await render();
}

async function render() {
  const c = customer();
  const sub = liveSub(c);
  if (!sub) {
    $('sub').innerHTML = `<p class="big">No subscription</p><p class="muted">${esc(c.email)}. Pick a plan to start one; the first period is invoiced straight away.</p>`;
  } else {
    const pending = sub.pending_plan ? `<dt>Changes to</dt><dd>${esc(sub.pending_plan.name)} at renewal</dd>` : '';
    const ends = sub.cancel_at_period_end ? `<dt>Ends</dt><dd>${day(sub.current_period_end)}, at the end of the paid period</dd>` : '';
    $('sub').innerHTML = `<p class="big">${esc(sub.plan.name)} <span class="badge ${sub.status}">${sub.status.replace('_', ' ')}</span></p>
      <p class="muted">${esc(c.email)}</p>
      <dl class="facts"><dt>Period</dt><dd>${day(sub.current_period_start)} to ${day(sub.current_period_end)}</dd>${pending}${ends}</dl>
      <div class="row">${sub.status === 'canceled' ? '' : sub.cancel_at_period_end
        ? '<button data-act="resume" type="button">Keep the subscription</button>'
        : '<button data-act="cancel" type="button">Cancel at period end</button>'}</div>`;
  }
  $('plans').innerHTML = state.plans.map((p) => {
    const current = sub && sub.status !== 'canceled' && sub.plan.code === p.code;
    const label = !sub || sub.status === 'canceled' ? 'Subscribe' : current ? 'Current plan' : p.price_cents > sub.plan.price_cents && p.interval === sub.plan.interval ? 'Upgrade now' : 'Switch at renewal';
    return `<div class="plan ${current ? 'current' : ''}"><div><strong>${esc(p.name)}</strong><span>${usd(p.price_cents)} a ${p.interval}</span></div>
      <button class="${current ? '' : 'primary'}" data-plan="${p.code}" type="button" ${current ? 'disabled' : ''}>${label}</button></div>`;
  }).join('');
  await renderInvoices();
}

async function renderInvoices() {
  const list = (await api(`/customers/${state.customerId}/invoices`)).data;
  $('invoices').innerHTML = list.map((i) => `<div class="inv ${i.id === state.freshInvoice ? 'fresh' : ''}"><div class="head">
      <strong>${esc(i.number)} <span class="badge ${i.status}">${i.status}</span></strong>
      <span class="muted">${REASONS[i.reason] ?? esc(i.reason)} · ${day(i.period_start)} to ${day(i.period_end)}${i.status === 'open' ? ` · due ${day(i.due_at)}` : ''}</span></div>
      <table>${i.lines.map((l) => `<tr><td>${esc(l.description)}</td><td class="num ${l.amount_cents < 0 ? 'neg' : ''}">${usd(l.amount_cents)}</td></tr>`).join('')}
      <tr><td class="muted">Tax</td><td class="num">${usd(i.tax_cents)}</td></tr><tr class="total"><td>Total</td><td class="num">${usd(i.total_cents)}</td></tr></table></div>`).join('')
    || '<p class="muted">No invoices yet.</p>';
}

function message(text, bad = false) { $('sub-msg').hidden = false; $('sub-msg').className = `msg ${bad ? 'bad' : ''}`; $('sub-msg').textContent = text; }

$('plans').addEventListener('click', async (e) => {
  const code = e.target.dataset?.plan;
  if (!code) return;
  const sub = liveSub(customer());
  try {
    if (!sub || sub.status === 'canceled') {
      await api(`/customers/${state.customerId}/subscriptions`, { method: 'POST', body: { plan: code } });
      message('Subscribed. The first period is invoiced below.');
    } else {
      const r = await api(`/subscriptions/${sub.id}/change-plan`, { method: 'POST', body: { plan: code } });
      state.freshInvoice = r.invoice?.id ?? null;
      message(r.invoice
        ? `Upgraded now. The invoice credits the unused time on ${sub.plan.name} and charges the same time on the new plan.`
        : `Scheduled: the plan changes at renewal on ${day(sub.current_period_end)}, so nothing already paid for is lost.`);
    }
  } catch (err) { message(err.message, true); }
  await loadCustomers();
});

$('sub').addEventListener('click', async (e) => {
  const act = e.target.dataset?.act;
  if (!act) return;
  const sub = liveSub(customer());
  try {
    if (act === 'cancel') { await api(`/subscriptions/${sub.id}/cancel`, { method: 'POST', body: { at_period_end: true } }); message('Canceled at the end of the paid period. The customer keeps access until then.'); }
    else { await api(`/subscriptions/${sub.id}/resume`, { method: 'POST' }); message('The subscription carries on as before.'); }
  } catch (err) { message(err.message, true); }
  await loadCustomers();
});

$('customer').addEventListener('change', () => { state.customerId = Number($('customer').value); state.freshInvoice = null; $('sub-msg').hidden = true; render(); });

$('new-customer').addEventListener('submit', async (e) => {
  e.preventDefault();
  try {
    const c = (await api('/customers', { method: 'POST', body: { name: $('c-name').value, email: $('c-email').value } })).data;
    $('c-name').value = ''; $('c-email').value = '';
    await loadCustomers(c.id);
  } catch (err) { message(err.message, true); }
});

(async () => {
  const cfg = await (await fetch('/demo/config')).json();
  state.key = cfg.api_key; state.payments = cfg.payments;
  state.plans = (await api('/plans')).data;
  await loadCustomers();
})();
