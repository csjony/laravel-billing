// Lumen Notes billing console: the web app on top of the billing API. Plain JavaScript, no build step.
const $ = (id) => document.getElementById(id);
const view = $('view');
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const usd = (cents, digits = 2) => new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD', maximumFractionDigits: digits, minimumFractionDigits: digits }).format((cents ?? 0) / 100);
const usd0 = (cents) => usd(cents, 0);
const short = (cents) => (Math.abs(cents) >= 100000_00 ? `$${(cents / 100000).toFixed(0)}k` : Math.abs(cents) >= 1000_00 ? `$${(cents / 100000).toFixed(1)}k` : usd0(cents));
const num = (n) => Number(n ?? 0).toLocaleString('en-US');
const date = (v, opts = { day: 'numeric', month: 'short', year: 'numeric' }) => (v ? new Date(v).toLocaleDateString('en-GB', opts) : '');
const day = (v) => date(v, { day: 'numeric', month: 'short' });
const time = (v) => new Date(v).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
const month = (ym, opts = { month: 'short' }) => new Date(`${ym}-01T00:00:00`).toLocaleDateString('en-GB', opts);
const plural = (n, one, many = `${one}s`) => `${num(n)} ${n === 1 ? one : many}`;
const signed = (cents) => (cents > 0 ? `+${usd0(cents)}` : cents < 0 ? `−${usd0(-cents)}` : '—');
function ago(v) {
  const s = (Date.now() - new Date(v)) / 1000;
  if (s < 0) return `in ${Math.ceil(-s / 86400)} days`;
  if (s < 60) return 'just now';
  if (s < 3600) return `${Math.floor(s / 60)} min ago`;
  if (s < 86400) return `${Math.floor(s / 3600)} h ago`;
  // From here on people count calendar days, not blocks of 24 hours.
  const days = Math.round((new Date().setHours(0, 0, 0, 0) - new Date(v).setHours(0, 0, 0, 0)) / 86400000);
  if (days === 1) return 'yesterday';
  if (days < 30) return `${days} days ago`;
  return day(v);
}
const inDays = (v) => {
  const d = Math.ceil((new Date(v) - Date.now()) / 86400000);
  return d <= 0 ? 'today' : d === 1 ? 'tomorrow' : `in ${d} days`;
};

let KEY = '';
// True when the user has moved on since a page started loading, so a late answer doesn't draw over the new page.
const moved = (page, id) => { const [, p = '', i] = location.hash.replace(/^#/, '').split('/'); return p !== page || (id !== undefined && String(i) !== String(id)); };
async function api(path, { method = 'GET', body } = {}) {
  const r = await fetch(`/api${path}`, {
    method, body: body ? JSON.stringify(body) : undefined,
    headers: { Authorization: `Bearer ${KEY}`, Accept: 'application/json', 'Content-Type': 'application/json' },
  });
  const data = await r.json().catch(() => ({}));
  if (!r.ok) throw Object.assign(new Error(data.message || `HTTP ${r.status}`), { status: r.status, data });
  return data;
}

function toast(text) {
  const t = $('toast');
  t.textContent = text;
  t.hidden = false;
  clearTimeout(toast.timer);
  toast.timer = setTimeout(() => (t.hidden = true), 3400);
}

function modal(html, onOpen) {
  const m = $('modal');
  const card = m.querySelector('.modal-card');
  card.innerHTML = html;
  m.hidden = false;
  onOpen?.(card);
  card.querySelector('input:not([type=radio]),select,textarea')?.focus();
  return new Promise((resolve) => {
    const close = (v) => { m.hidden = true; card.innerHTML = ''; resolve(v); };
    card.querySelector('[data-cancel]')?.addEventListener('click', () => close(null));
    m.onclick = (e) => { if (e.target === m) close(null); };
    card.querySelector('form')?.addEventListener('submit', (e) => { e.preventDefault(); close(new FormData(e.target)); });
  });
}

function drawer(html) {
  const d = $('drawer');
  const card = d.querySelector('.drawer-card');
  card.innerHTML = html;
  d.hidden = false;
  d.onclick = (e) => { if (e.target === d) closeDrawer(); };
  card.querySelector('.x')?.addEventListener('click', closeDrawer);
  return card;
}
function closeDrawer() {
  $('drawer').hidden = true;
  if (location.hash.split('/').length > 2) history.replaceState(null, '', `#/${location.hash.split('/')[1]}`);
}
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') { $('drawer').hidden = true; $('modal').hidden = true; } });

// ---------- words for codes ----------
const SUB = { trialing: ['Trial', 'blue'], active: ['Active', 'ok'], past_due: ['Past due', 'bad'], canceled: ['Canceled', ''] };
const subBadge = (s) => {
  if (!s) return '<span class="badge">No plan</span>';
  if (s.status === 'active' && s.cancel_at_period_end) return '<span class="badge warn">Canceling</span>';
  return `<span class="badge ${SUB[s.status]?.[1] ?? ''}">${SUB[s.status]?.[0] ?? esc(s.status)}</span>`;
};
function invBadge(i) {
  if (i.status === 'open' && i.attempt_count > 0) return `<span class="badge bad">Retrying · ${i.attempt_count} of ${1 + RETRIES} failed</span>`;
  if (i.status === 'paid' && i.amount_refunded_cents >= i.total_cents && i.total_cents > 0) return '<span class="badge">Refunded</span>';
  if (i.status === 'paid' && i.amount_refunded_cents > 0) return '<span class="badge warn">Part refunded</span>';
  return { open: '<span class="badge blue">Open</span>', paid: '<span class="badge ok">Paid</span>', void: '<span class="badge">Void</span>', uncollectible: '<span class="badge bad">Written off</span>' }[i.status] ?? esc(i.status);
}
const RETRIES = 3;
const REASON = {
  too_expensive: 'Too expensive', not_using: 'Not using it', switched_tool: 'Switched to another tool', missing_feature: 'Missing a feature',
  company_closed: 'Company closed', payment_failed: 'Payments kept failing', trial_canceled: 'Canceled the trial', other: 'Other',
};
const FAILURE = { card_declined: 'Card declined', insufficient_funds: 'Insufficient funds', expired_card: 'Card expired', no_card: 'No card on file', authentication_required: 'The bank wants the customer to confirm', provider_refused: 'Not sent: the provider refused the request', being_paid_by_customer: 'Not sent: the customer is paying it' };
const REFUND = { requested_by_customer: 'Asked by the customer', duplicate: 'Charged twice', service_issue: 'Service problem', goodwill: 'Goodwill' };
const INVOICE_REASON = { subscription_create: 'First invoice', subscription_cycle: 'Renewal', subscription_update: 'Upgrade', seats_added: 'Seats added' };
function eventWords(e) {
  const d = e.detail || {};
  const plan = (code) => PLAN_NAMES[code] || code;
  const map = {
    new: d.from_trial ? ['Trial converted to paying', 'ok'] : ['Started paying', 'ok'],
    reactivation: ['Came back and started paying again', 'ok'],
    upgrade: [d.interval === 'year' ? `Switched to ${plan(d.to)}` : d.to ? `Upgraded to ${plan(d.to)}` : 'Upgraded', 'brand'],
    downgrade: [d.interval === 'year' ? `Switched to ${plan(d.to)}` : d.to ? `Moved down to ${plan(d.to)}` : 'Moved down a plan', 'warn'],
    seats_added: [`Seats ${d.from} → ${d.to}`, 'brand'],
    seats_removed: [`Seats ${d.from} → ${d.to}`, 'warn'],
    discount_added: [`Coupon ${d.coupon ?? ''} applied`, 'blue'],
    discount_ended: [`Discount ${d.coupon ?? ''} ended`, 'brand'],
    churn: [d.reason === 'payment_failed' ? 'Canceled after failed payments' : `Canceled${d.reason ? `: ${(REASON[d.reason] ?? d.reason).toLowerCase()}` : ''}`, 'bad'],
    trial_started: [`Started a ${d.trial_days ?? 14}-day trial of ${plan(d.plan)}`, 'blue'],
    trial_expired: ['Trial ended without paying', ''],
    cancel_scheduled: [`Will cancel at period end${d.reason ? `: ${(REASON[d.reason] ?? d.reason).toLowerCase()}` : ''}`, 'warn'],
    cancel_undone: ['Decided to stay', 'ok'],
    payment_failed: [`Payment failed on ${d.invoice ?? 'an invoice'}${d.code ? `: ${(FAILURE[d.code] ?? d.code).toLowerCase()}` : ''}`, 'bad'],
    payment_recovered: [`Payment recovered on ${d.invoice ?? 'an invoice'}`, 'ok'],
    refunded: [`Refunded ${usd(d.amount_cents)} on ${d.invoice ?? 'an invoice'}`, ''],
  };
  return map[e.type] ?? [e.type, ''];
}
const deltaTag = (c) => (c ? `<span class="delta ${c > 0 ? 'up' : 'down'}">${signed(c)}</span>` : '');

let PLANS = [];
let PLAN_NAMES = {};
let COUPONS = [];
const planLine = (s) => {
  if (!s?.plan) return '<span class="muted">—</span>';
  return `${esc(s.plan.name)}${s.plan.per_seat ? ` <span class="muted">· ${plural(s.quantity, 'seat')}</span>` : ''}`;
};

// ---------- charts (plain SVG) ----------
// The width the chart's panel will have: two thirds of the page beside a side panel on wide screens.
function chartWidth(share = 0.64) { const v = (document.getElementById('view')?.clientWidth || 800) - 56; return Math.max(300, Math.round((innerWidth > 1250 ? v * share : v) - 40)); }
const everyOther = (bw, i) => bw >= 34 || i % 2 === 0;
function mrrChart(months, share) {
  const W = chartWidth(share), H = W < 500 ? 210 : 250, pad = 46, top = 10, bottom = 22;
  const bw = (W - pad) / months.length;
  const maxM = Math.max(1, ...months.map((m) => m.mrr_cents)) * 1.08;
  const y = (v) => top + (H - top - bottom) * (1 - v / maxM);
  const grid = [0, 0.25, 0.5, 0.75, 1].map((f) => `<line x1="${pad}" x2="${W}" y1="${y(maxM * f)}" y2="${y(maxM * f)}" stroke="#eef0f5"/><text x="0" y="${y(maxM * f) + 4}">${esc(short(maxM * f))}</text>`).join('');
  // Movements per month as small bars at the foot, scaled to their own maximum.
  const moveMax = Math.max(1, ...months.map((m) => Math.max(m.movements.new + m.movements.expansion + m.movements.reactivation, -(m.movements.churn + m.movements.contraction))));
  const mh = 46, base = H - bottom - 2;
  const bars = months.map((m, i) => {
    const x = pad + i * bw + bw * 0.18, w = bw * 0.64;
    const mv = m.movements;
    const parts = [['new', '#4f46e5'], ['expansion', '#818cf8'], ['reactivation', '#a5b4fc']];
    let acc = 0;
    const up = parts.map(([k, c]) => { const h = (mh * mv[k]) / moveMax; acc += h; return `<rect x="${x}" y="${base - acc}" width="${w / 2 - 1}" height="${h}" fill="${c}"/>`; }).join('');
    let acc2 = 0;
    const down = [['churn', '#f87171'], ['contraction', '#fca5a5']].map(([k, c]) => { const h = (mh * -mv[k]) / moveMax; acc2 += h; return `<rect x="${x + w / 2 + 1}" y="${base - acc2}" width="${w / 2 - 1}" height="${h}" fill="${c}"/>`; }).join('');
    const tip = `${month(m.month, { month: 'long', year: 'numeric' })}: MRR ${usd0(m.mrr_cents)}, ${m.paying_customers} paying\nNew ${usd0(mv.new)} · expansion ${usd0(mv.expansion)} · reactivation ${usd0(mv.reactivation)}\nContraction ${usd0(-mv.contraction)} · churn ${usd0(-mv.churn)}`;
    return `<g><title>${esc(tip)}</title><rect x="${pad + i * bw}" y="${top}" width="${bw}" height="${H - top - bottom}" fill="transparent"/>${up}${down}${everyOther(bw, i) ? `<text x="${pad + i * bw + bw / 2}" y="${H - 4}" text-anchor="middle">${esc(month(m.month))}</text>` : ''}</g>`;
  }).join('');
  const pts = months.map((m, i) => [pad + i * bw + bw / 2, y(m.mrr_cents)]);
  const area = `M${pts[0][0]},${y(0) - bottom + bottom} ${pts.map((p) => `L${p[0]},${p[1]}`).join(' ')} L${pts.at(-1)[0]},${y(0)} Z`;
  const line = `<path d="${area}" fill="#eef2ff" opacity=".8"/><polyline points="${pts.map((p) => p.join(',')).join(' ')}" fill="none" stroke="#4f46e5" stroke-width="2.5"/>`
    + pts.map((p) => `<circle cx="${p[0]}" cy="${p[1]}" r="3" fill="#fff" stroke="#4f46e5" stroke-width="2"/>`).join('');
  return `<svg class="chart" viewBox="0 0 ${W} ${H}" role="img" aria-label="MRR over the last 12 months">${grid}${line}${bars}</svg>
    <div class="legend"><span><i style="background:#4f46e5"></i>MRR</span><span><i style="background:#818cf8"></i>New and expansion</span><span><i style="background:#f87171"></i>Churn and contraction</span></div>`;
}

function cashChart(months, share) {
  const W = chartWidth(share), H = 170, pad = 46;
  const bw = (W - pad) / months.length;
  const max = Math.max(1, ...months.map((m) => Math.max(m.collected_cents, m.mrr_cents))) * 1.1;
  const y = (v) => H - 22 - (H - 30) * (v / max);
  const grid = [0, 0.5, 1].map((f) => `<line x1="${pad}" x2="${W}" y1="${y(max * f)}" y2="${y(max * f)}" stroke="#eef0f5"/><text x="0" y="${y(max * f) + 4}">${esc(short(max * f))}</text>`).join('');
  const bars = months.map((m, i) => `<g><title>${esc(`${month(m.month, { month: 'long', year: 'numeric' })}: collected ${usd0(m.collected_cents)}, MRR ${usd0(m.mrr_cents)}`)}</title>
    <rect x="${pad + i * bw + bw * 0.2}" y="${y(m.collected_cents)}" width="${bw * 0.6}" height="${H - 22 - y(m.collected_cents)}" rx="3" fill="#a5b4fc"/>
    ${everyOther(bw, i) ? `<text x="${pad + i * bw + bw / 2}" y="${H - 4}" text-anchor="middle">${esc(month(m.month))}</text>` : ''}</g>`).join('');
  const line = `<polyline fill="none" stroke="#111827" stroke-width="1.5" stroke-dasharray="4 3" points="${months.map((m, i) => `${pad + i * bw + bw / 2},${y(m.mrr_cents)}`).join(' ')}"/>`;
  return `<svg class="chart" viewBox="0 0 ${W} ${H}" role="img" aria-label="Cash collected and MRR over the last 12 months">${grid}${bars}${line}</svg>
    <div class="legend"><span><i style="background:#a5b4fc"></i>Cash collected</span><span><i style="background:#111827"></i>MRR</span></div>`;
}

// ---------- overview ----------
async function home() {
  const d = await api('/dashboard');
  if (moved('')) return;
  const o = d.overview;
  updateRetryPill(o.in_retry);
  $('subtitle').textContent = `As of ${time(d.as_of)}`;
  const att = d.attention;
  const items = [
    ...att.retrying.map((r) => ({ icon: 'circle-alert', tone: 'bad', title: `${r.customer.name}: payment of ${usd(r.total_cents)} failed`, meta: `${FAILURE[r.last_failure] ?? 'Failed'} · ${plural(r.attempts, 'try', 'tries')} so far · next try ${inDays(r.next_attempt_at)}`, go: `#/invoices/${r.invoice_id}` })),
    ...att.trials.map((t) => ({ icon: 'hourglass', tone: 'blue', title: `${possessive(t.customer.name)} trial ends ${inDays(t.ends_at)}`, meta: `${t.plan}${t.seats > 1 ? ` · ${t.seats} seats` : ''} · worth ${usd0(t.value_cents)} a month`, go: `#/customers/${t.customer.id}` })),
    ...att.canceling.map((c) => ({ icon: 'circle-arrow-down', tone: 'warn', title: `${c.customer.name} cancels ${inDays(c.ends_at)}`, meta: `${c.plan} · ${usd0(c.mrr_cents)} MRR${c.reason ? ` · ${REASON[c.reason] ?? c.reason}` : ''}`, go: `#/customers/${c.customer.id}` })),
  ];
  const planMax = Math.max(1, ...d.plans.map((p) => p.mrr_cents));
  const ag = d.aging;
  view.innerHTML = `
    <div class="cards">
      <div class="kpi"><div class="label">Monthly recurring revenue</div><div class="value">${usd0(o.mrr_cents)}</div><div class="sub">${o.mrr_change_pct === null ? '' : `<span class="${o.mrr_change_cents >= 0 ? 'up' : 'down'}">${o.mrr_change_cents >= 0 ? '▲' : '▼'} ${Math.abs(o.mrr_change_pct)}%</span> in 30 days`}</div></div>
      <div class="kpi"><div class="label">Annual run rate</div><div class="value">${short(o.arr_cents)}</div><div class="sub">MRR × 12</div></div>
      <div class="kpi"><div class="label">Paying customers</div><div class="value">${num(o.paying_customers)}</div><div class="sub"><span class="${o.paying_change >= 0 ? 'up' : 'down'}">${o.paying_change >= 0 ? '+' : ''}${o.paying_change}</span> in 30 days · ${usd0(o.arpa_cents)} average</div></div>
      <div class="kpi"><div class="label">On a free trial</div><div class="value">${num(o.trialing)}</div><div class="sub">${o.trial_conversion_pct ?? '—'}% of trials convert (90 days)</div></div>
      <div class="kpi"><div class="label">Churn, last 30 days</div><div class="value">${o.customer_churn_pct ?? '—'}%</div><div class="sub">of customers · ${o.revenue_churn_pct ?? '—'}% of MRR</div></div>
      <div class="kpi ${o.in_retry ? 'alert' : ''}"><div class="label">Failed payments</div><div class="value">${num(o.in_retry)}</div><div class="sub">${usd0(o.in_retry_cents)} being retried · ${usd0(o.recovered_30d_cents)} recovered</div></div>
    </div>
    <div class="grid2 stacks">
      <div class="stack">
      <div class="panel"><h2>MRR and what moved it <small>last 12 months · hover a month</small></h2>${mrrChart(d.months)}</div>
      <div class="panel"><h2>MRR by plan</h2><div class="bars">${d.plans.map((p) => `<div class="bar-row"><span>${esc(p.name)}</span><div class="bar-track"><div class="bar-fill" style="width:${(100 * p.mrr_cents) / planMax}%"></div></div><span class="num">${usd0(p.mrr_cents)}</span></div>`).join('')}</div>
        <p class="muted small" style="margin:12px 0 0">Yearly plans count as a twelfth of their price each month.</p></div>
      </div>
      <div class="stack">
      <div class="panel"><h2>Needs attention <small>${items.length}</small></h2>
        <div class="list">${items.slice(0, 5).map((i) => `<a class="item" href="${i.go}" style="color:inherit"><span class="icon ${i.tone}"><svg class="ii" aria-hidden="true"><use href="#i-${i.icon}"/></svg></span><div><b>${esc(i.title)}</b><div class="meta">${esc(i.meta)}</div></div><span class="muted">›</span></a>`).join('') || '<div class="empty">Nothing needs you today.</div>'}</div>
        ${items.length > 5 ? `<p class="small" style="margin:10px 0 0"><a href="#/invoices">${items.length - 5} more</a> <span class="muted">· failed payments are under Invoices, trials and cancellations under Customers</span></p>` : ''}</div>
      <div class="panel"><h2>Cash, last 30 days</h2>
        <div class="split"><span>Collected</span><b>${usd0(o.collected_30d_cents)}</b></div>
        <div class="split"><span>Recovered after a failed try</span><b>${usd0(o.recovered_30d_cents)}</b></div>
        <div class="split"><span>Refunded</span><b>${usd0(o.refunded_30d_cents)}</b></div>
        <div class="split"><span>Written off</span><b>${usd0(o.written_off_30d_cents)}</b></div>
        <div class="split"><span>Still owed</span><b>${usd0(o.outstanding_cents)}</b></div>
        <div class="aging">${[['current', 'Not due'], ['1_30', '1–30 days late'], ['31_60', '31–60'], ['over_60', 'Over 60']].map(([k, l]) => `<div><span>${l}</span><b>${usd0(ag[k].cents)}</b></div>`).join('')}</div></div>
      </div>
    </div>
    <div class="panel"><h2>Latest changes <a class="small" href="#/activity">All activity</a></h2>
        <div class="timeline">${d.activity.data ? '' : ''}${(d.activity.data ?? d.activity).slice(0, 8).map(eventRow).join('')}</div>
  </div>`;
}

// Lumen Labs' trial, not Lumen Labs's trial.
const possessive = (n) => (/s$/i.test(n) ? `${n}'` : `${n}'s`);

function eventRow(e, { customer = true } = {}) {
  const [words, tone] = eventWords(e);
  return `<div class="tl"><span class="dot ${tone}"></span><div>${customer && e.customer ? `<a href="#/customers/${e.customer.id}"><b>${esc(e.customer.name)}</b></a><br>` : ''}<span>${esc(words)}</span> ${deltaTag(e.mrr_delta_cents)}</div><span class="muted small" title="${esc(time(e.occurred_at))}">${esc(ago(e.occurred_at))}</span></div>`;
}

function updateRetryPill(n) {
  const p = $('nav-retry');
  p.hidden = !n;
  p.textContent = n;
}

// ---------- customers ----------
const custState = { status: '', q: '', sort: 'mrr', page: 1 };
async function customers(id) {
  $('actions').innerHTML = '<button class="btn primary" id="new-customer">New customer</button>';
  $('new-customer').onclick = newCustomer;
  const qs = new URLSearchParams({ sort: custState.sort, page: custState.page });
  if (custState.status) qs.set('status', custState.status);
  if (custState.q) qs.set('q', custState.q);
  const res = await api(`/customers?${qs}`);
  if (moved('customers')) return;
  const c = res.counts;
  $('subtitle').textContent = `${num(c.all)} customers · ${num(c.active + c.past_due)} paying · ${num(c.trialing)} on a trial`;
  const chips = [['', 'All', c.all], ['active', 'Active', c.active], ['trialing', 'Trial', c.trialing], ['past_due', 'Past due', c.past_due], ['canceled', 'Canceled', c.canceled]];
  view.innerHTML = `
    <div class="toolbar">
      <div class="chips">${chips.map(([k, l, n]) => `<button class="chip ${custState.status === k ? 'on' : ''}" data-status="${k}">${l}<b>${num(n)}</b></button>`).join('')}</div>
      <span class="spacer"></span>
      <input type="search" id="q" placeholder="Search name or email" value="${esc(custState.q)}">
      <select id="sort" class="btn" aria-label="Sort customers"><option value="mrr">Highest MRR</option><option value="newest">Newest</option><option value="name">Name</option></select>
    </div>
    <div class="panel" style="padding:4px 8px"><table tabindex="0" class="t">
      <thead><tr><th>Customer</th><th>Plan</th><th>Status</th><th class="num">MRR</th><th>Customer since</th><th>Next</th></tr></thead>
      <tbody>${res.data.map((cu) => { const s = cu.subscription; return `<tr class="click" data-id="${cu.id}">
        <td class="who"><b>${esc(cu.name)}</b><span>${esc(cu.email)}</span></td>
        <td>${planLine(s)}${s?.coupon ? ` <span class="badge blue">${esc(s.coupon.code)}</span>` : ''}</td>
        <td>${subBadge(s)}</td>
        <td class="num">${s?.mrr_cents ? usd0(s.mrr_cents) : '<span class="muted">—</span>'}</td>
        <td class="muted">${date(cu.created_at)}</td>
        <td class="small">${nextLine(s)}</td></tr>`; }).join('') || '<tr><td colspan="6" class="empty">No customers match.</td></tr>'}</tbody></table>
      ${pager(res.meta, (p) => { custState.page = p; customers(); })}</div>`;
  $('sort').value = custState.sort;
  view.querySelectorAll('[data-status]').forEach((b) => (b.onclick = () => { custState.status = b.dataset.status; custState.page = 1; customers(); }));
  $('sort').onchange = (e) => { custState.sort = e.target.value; custState.page = 1; customers(); };
  let t;
  $('q').oninput = (e) => { clearTimeout(t); t = setTimeout(() => { custState.q = e.target.value; custState.page = 1; customers().then(() => { $('q').focus(); $('q').setSelectionRange(99, 99); }); }, 250); };
  view.querySelectorAll('tr[data-id]').forEach((tr) => (tr.onclick = () => (location.hash = `#/customers/${tr.dataset.id}`)));
  if (id) await showCustomer(id);
}

function nextLine(s) {
  if (!s) return '';
  if (s.status === 'canceled') return `<span class="muted">Ended ${day(s.canceled_at)}</span>`;
  if (s.status === 'trialing') return `Trial ends ${inDays(s.trial_ends_at)}`;
  if (s.cancel_at_period_end) return `<span style="color:var(--warn)">Ends ${day(s.current_period_end)}</span>`;
  if (s.status === 'past_due') return '<span style="color:var(--bad)">Payment being retried</span>';
  if (s.pending_plan) return `Moves to ${esc(s.pending_plan.name)} ${day(s.current_period_end)}`;
  return `Renews ${day(s.current_period_end)}`;
}

function pager(meta, go) {
  if (!meta || meta.last_page <= 1) return '';
  const el = `<div class="toolbar" style="justify-content:space-between;padding:10px 6px 4px;margin:0"><span class="muted small">Page ${meta.current_page} of ${meta.last_page} · ${num(meta.total)} in all</span>
    <span><button class="btn sm" data-page="${meta.current_page - 1}" ${meta.current_page <= 1 ? 'disabled' : ''}>Previous</button> <button class="btn sm" data-page="${meta.current_page + 1}" ${meta.current_page >= meta.last_page ? 'disabled' : ''}>Next</button></span></div>`;
  setTimeout(() => view.querySelectorAll('[data-page]').forEach((b) => (b.onclick = () => go(Number(b.dataset.page)))));
  return el;
}

async function showCustomer(id) {
  const res = await api(`/customers/${id}`);
  if (moved('customers', id)) return;
  const c = res.data;
  const s = c.subscription;
  const live = s && s.status !== 'canceled';
  const card = drawer(`
    <div class="drawer-head"><div><h2>${esc(c.name)}</h2><div class="muted">${esc(c.email)} · ${esc(c.country ?? '')} · customer since ${date(c.created_at)}</div></div><button class="btn ghost x" aria-label="Close">✕</button></div>
    <div class="facts">
      <div><span>MRR</span><b>${usd0(s?.mrr_cents)}</b></div>
      <div><span>Paid so far</span><b>${usd0(res.lifetime_paid_cents)}</b></div>
      <div><span>Invoices</span><b>${num(res.invoices.length)}</b></div>
      <div><span>Card</span><b>${c.card ? `${esc(cap(c.card.brand))} ·· ${esc(c.card.last4)}` : '—'}</b></div>
    </div>
    ${s ? subCard(s) : '<div class="sub-card"><b>No subscription</b></div>'}
    <div class="row" style="justify-content:flex-start;margin-bottom:14px;flex-wrap:wrap">
      ${live ? `<button class="btn" data-act="plan">Change plan</button>${s.plan.per_seat ? '<button class="btn" data-act="seats">Change seats</button>' : ''}<button class="btn" data-act="coupon">Add coupon</button>` : `<button class="btn primary" data-act="restart">Start a new subscription</button>`}
      <button class="btn" data-act="card">Update card</button>
      ${live && s.cancel_at_period_end ? '<button class="btn" data-act="resume">Keep subscription</button>' : ''}
      ${live && !s.cancel_at_period_end ? '<button class="btn danger" data-act="cancel">Cancel</button>' : ''}
    </div>
    <div class="panel"><h2>Invoices</h2>${invoiceTable(res.invoices.data ?? res.invoices, false)}</div>
    <div class="panel"><h2>History</h2><div class="timeline">${(res.events.data ?? res.events).map((e) => eventRow(e, { customer: false })).join('') || '<div class="empty">No history yet.</div>'}</div></div>`);
  card.querySelectorAll('tr[data-inv]').forEach((tr) => (tr.onclick = () => (location.hash = `#/invoices/${tr.dataset.inv}`)));
  const act = (name, fn) => card.querySelector(`[data-act="${name}"]`)?.addEventListener('click', fn);
  const done = async (msg) => { toast(msg); await route(); };
  act('plan', () => changePlan(s).then((m) => m && done(m)));
  act('seats', () => changeSeats(s).then((m) => m && done(m)));
  act('coupon', () => addCoupon(s).then((m) => m && done(m)));
  act('cancel', () => cancelSub(s).then((m) => m && done(m)));
  act('resume', async () => { await api(`/subscriptions/${s.id}/resume`, { method: 'POST' }); done(`${c.name} stays on ${s.plan.name}`); });
  act('card', () => updateCard(c).then((m) => m && done(m)));
  act('restart', () => startSubscription(c).then((m) => m && done(m)));
}
const cap = (s) => (s ? s[0].toUpperCase() + s.slice(1) : '');

function subCard(s) {
  const notes = [];
  if (s.status === 'trialing') notes.push(`<div class="note blue">Free trial until ${date(s.trial_ends_at)}. The first invoice of ${usd0(s.plan.price_cents * (s.plan.per_seat ? s.quantity : 1))} goes out then.</div>`);
  if (s.status === 'past_due') notes.push('<div class="note bad">The last payment failed and is being retried. Updating the card and retrying the invoice settles it.</div>');
  if (s.cancel_at_period_end) notes.push(`<div class="note">Cancels on ${date(s.current_period_end)}${s.cancel_reason ? ` · ${esc(REASON[s.cancel_reason] ?? s.cancel_reason)}` : ''}. Nothing more will be charged.</div>`);
  if (s.pending_plan) notes.push(`<div class="note blue">Moves to ${esc(s.pending_plan.name)} on ${date(s.current_period_end)}, when the paid period ends.</div>`);
  if (s.pending_quantity) notes.push(`<div class="note blue">Goes down to ${plural(s.pending_quantity, 'seat')} on ${date(s.current_period_end)}.</div>`);
  if (s.status === 'canceled') notes.push(`<div class="note">Ended on ${date(s.canceled_at)}${s.cancel_reason ? ` · ${esc(REASON[s.cancel_reason] ?? s.cancel_reason)}` : ''}.</div>`);
  const price = s.plan.per_seat ? `${usd(s.plan.price_cents)} a seat a ${s.plan.interval}` : `${usd(s.plan.price_cents)} a ${s.plan.interval}`;
  return `<div class="sub-card">
    <div class="head"><h3>${esc(s.plan.name)}</h3>${subBadge(s)}${s.coupon ? `<span class="badge blue">${esc(s.coupon.code)} · ${esc(s.coupon.label)}</span>` : ''}<span class="spacer"></span><span class="muted small">${price}</span></div>
    <div class="facts" style="grid-template-columns:repeat(3,1fr);margin:0">
      <div><span>${s.plan.per_seat ? 'Seats' : 'Plan'}</span><b>${s.plan.per_seat ? num(s.quantity) : esc(s.plan.name)}</b></div>
      <div><span>Current period</span><b style="font-size:14px">${day(s.current_period_start)} – ${day(s.current_period_end)}</b></div>
      <div><span>Started</span><b style="font-size:14px">${date(s.created_at)}</b></div>
    </div>${notes.join('')}</div>`;
}

function invoiceTable(rows, withCustomer = true) {
  if (!rows.length) return '<div class="empty">No invoices yet.</div>';
  return `<table tabindex="0" class="t"><thead><tr><th>Invoice</th>${withCustomer ? '<th>Customer</th>' : ''}<th>For</th><th>Status</th><th class="num">Amount</th><th>Date</th></tr></thead><tbody>
    ${rows.map((i) => `<tr class="click" data-inv="${i.id}"><td class="mono">${esc(i.number)}</td>${withCustomer ? `<td class="who"><b>${esc(i.customer?.name)}</b></td>` : ''}
      <td class="small">${esc(INVOICE_REASON[i.reason] ?? i.reason)}</td><td>${invBadge(i)}</td><td class="num">${usd(i.total_cents)}</td>
      <td class="small muted">${i.status === 'open' && i.next_attempt_at ? `Next try ${inDays(i.next_attempt_at)}` : date(i.created_at)}</td></tr>`).join('')}</tbody></table>`;
}

// ---------- subscription actions ----------
const planOptions = (current) => PLANS.map((p) => `<option value="${p.code}" ${p.code === current ? 'selected' : ''}>${esc(p.name)} · ${usd0(p.price_cents)}${p.per_seat ? ' a seat' : ''} a ${p.interval}</option>`).join('');

async function changePlan(s) {
  const f = await modal(`<form><h3>Change plan</h3>
    <p class="muted small" style="margin:0">Moving up takes effect now, with a prorated invoice for the rest of the period. Moving down, or between monthly and yearly, waits for the renewal so nothing paid is lost.</p>
    <label class="f">Plan<select name="plan">${planOptions(s.plan.code)}</select></label>
    <label class="f" id="seat-field">Seats<input name="seats" type="number" min="1" max="10000" value="${s.quantity}"></label>
    <div class="row"><button type="button" class="btn" data-cancel>Back</button><button class="btn primary">Change plan</button></div></form>`, (card) => {
    const sel = card.querySelector('[name=plan]');
    const sync = () => (card.querySelector('#seat-field').hidden = !PLANS.find((p) => p.code === sel.value)?.per_seat);
    sel.onchange = sync;
    sync();
  });
  if (!f) return null;
  const body = { plan: f.get('plan') };
  if (PLANS.find((p) => p.code === body.plan)?.per_seat) body.seats = Number(f.get('seats'));
  try {
    const r = await api(`/subscriptions/${s.id}/change-plan`, { method: 'POST', body });
    return r.invoice ? `Upgraded now · invoice ${r.invoice.number} for ${usd(r.invoice.total_cents)}` : `Moves to ${PLAN_NAMES[body.plan]} at the next renewal`;
  } catch (e) { toast(e.message); return null; }
}

async function changeSeats(s) {
  const f = await modal(`<form><h3>Change seats</h3>
    <p class="muted small" style="margin:0">Added seats are billed now for the rest of the period. Removed seats come off at the next renewal.</p>
    <label class="f">Seats<input name="seats" type="number" min="1" max="10000" value="${s.quantity}"></label>
    <div class="row"><button type="button" class="btn" data-cancel>Back</button><button class="btn primary">Save</button></div></form>`);
  if (!f) return null;
  try {
    const r = await api(`/subscriptions/${s.id}/seats`, { method: 'POST', body: { seats: Number(f.get('seats')) } });
    return r.invoice ? `Seats added · invoice ${r.invoice.number} for ${usd(r.invoice.total_cents)}` : r.subscription.pending_quantity ? `Goes down to ${r.subscription.pending_quantity} seats at renewal` : 'Seats saved';
  } catch (e) { toast(e.message); return null; }
}

async function addCoupon(s) {
  const f = await modal(`<form><h3>Add a coupon</h3>
    <p class="muted small" style="margin:0">The discount starts with the next invoice.</p>
    <label class="f">Coupon<select name="coupon">${COUPONS.filter((c) => c.active).map((c) => `<option value="${c.code}">${esc(c.code)} · ${esc(c.label)}</option>`).join('')}</select></label>
    <div class="row"><button type="button" class="btn" data-cancel>Back</button><button class="btn primary">Add coupon</button></div></form>`);
  if (!f) return null;
  try { await api(`/subscriptions/${s.id}/coupon`, { method: 'POST', body: { coupon: f.get('coupon') } }); return `Coupon ${f.get('coupon')} added`; } catch (e) { toast(e.message); return null; }
}

async function cancelSub(s) {
  const f = await modal(`<form><h3>Cancel ${esc(s.plan.name)}</h3>
    <div class="card-pick">
      ${s.status === 'trialing' ? '' : `<label><input type="radio" name="when" value="end" checked> At the end of the period, on ${date(s.current_period_end)}. Nothing is refunded.</label>`}
      <label><input type="radio" name="when" value="now" ${s.status === 'trialing' ? 'checked' : ''}> Now. Open invoices are voided.</label>
    </div>
    <label class="f">Reason<select name="reason">${Object.entries(REASON).filter(([k]) => !['payment_failed', 'trial_canceled'].includes(k)).map(([k, v]) => `<option value="${k}">${v}</option>`).join('')}</select></label>
    <div class="row"><button type="button" class="btn" data-cancel>Back</button><button class="btn primary" style="background:var(--bad);border-color:var(--bad)">Cancel subscription</button></div></form>`);
  if (!f) return null;
  try {
    await api(`/subscriptions/${s.id}/cancel`, { method: 'POST', body: { at_period_end: f.get('when') === 'end', reason: f.get('reason') } });
    return f.get('when') === 'end' ? `Cancels on ${date(s.current_period_end)}` : 'Canceled';
  } catch (e) { toast(e.message); return null; }
}

const CARDS = [['4242', 'Visa ·· 4242', 'works'], ['9995', 'Visa ·· 9995', 'insufficient funds twice, then works'], ['0069', 'Visa ·· 0069', 'expired'], ['0002', 'Visa ·· 0002', 'always declined']];
const cardPick = (checked = '4242') => `<div class="card-pick">${CARDS.map(([v, l, d]) => `<label><input type="radio" name="last4" value="${v}" ${v === checked ? 'checked' : ''}> <b>${l}</b> <span class="muted">${d}</span></label>`).join('')}</div>`;

async function updateCard(c) {
  const f = await modal(`<form><h3>Update card</h3>
    <p class="muted small" style="margin:0">Cards here are simulated, like a payment provider's test cards. With a real provider this would be its card form.</p>
    ${cardPick()}
    <div class="row"><button type="button" class="btn" data-cancel>Back</button><button class="btn primary">Save card</button></div></form>`);
  if (!f) return null;
  await api(`/customers/${c.id}/card`, { method: 'PUT', body: { brand: 'visa', last4: f.get('last4') } });
  return 'Card saved. Retry any failed invoice to charge it.';
}

async function startSubscription(c) {
  const f = await modal(`<form><h3>New subscription for ${esc(c.name)}</h3>${subscriptionFields(false)}
    <div class="row"><button type="button" class="btn" data-cancel>Back</button><button class="btn primary">Start</button></div></form>`, seatToggle);
  if (!f) return null;
  return subscribeFrom(c.id, f);
}

function subscriptionFields(trial = true) {
  return `<div class="fields"><label class="f">Plan<select name="plan">${planOptions('team-monthly')}</select></label>
    <label class="f" id="seat-field">Seats<input name="seats" type="number" min="1" max="10000" value="5"></label></div>
    <label class="f">Coupon<select name="coupon"><option value="">None</option>${COUPONS.filter((c) => c.active).map((c) => `<option value="${c.code}">${esc(c.code)} · ${esc(c.label)}</option>`).join('')}</select></label>
    ${trial ? '<label class="f" style="display:flex;gap:8px;font-weight:400"><input type="checkbox" name="trial" checked> Start with the plan\'s free trial, if it has one</label>' : ''}`;
}
function seatToggle(card) {
  const sel = card.querySelector('[name=plan]');
  const sync = () => (card.querySelector('#seat-field').hidden = !PLANS.find((p) => p.code === sel.value)?.per_seat);
  sel.onchange = sync;
  sync();
}
async function subscribeFrom(customerId, f) {
  const body = { plan: f.get('plan'), trial: f.get('trial') === 'on' };
  if (PLANS.find((p) => p.code === body.plan)?.per_seat) body.seats = Number(f.get('seats'));
  if (f.get('coupon')) body.coupon = f.get('coupon');
  try {
    const s = (await api(`/customers/${customerId}/subscriptions`, { method: 'POST', body })).data;
    return s.status === 'trialing' ? `Trial started, ends ${date(s.trial_ends_at)}` : s.status === 'past_due' ? 'Subscribed, but the first payment failed. It will be retried.' : 'Subscribed and charged';
  } catch (e) { toast(e.message); return null; }
}

async function newCustomer() {
  const f = await modal(`<form><h3>New customer</h3>
    <div class="fields"><label class="f">Name<input name="name" required maxlength="200" placeholder="Acme Design"></label>
    <label class="f">Email<input name="email" type="email" required placeholder="billing@acme.example"></label></div>
    ${subscriptionFields(true)}
    <label class="f">Card</label>${cardPick()}
    <div class="row"><button type="button" class="btn" data-cancel>Back</button><button class="btn primary">Create</button></div></form>`, seatToggle);
  if (!f) return;
  try {
    const c = (await api('/customers', { method: 'POST', body: { name: f.get('name'), email: f.get('email') } })).data;
    await api(`/customers/${c.id}/card`, { method: 'PUT', body: { brand: 'visa', last4: f.get('last4') } });
    const msg = await subscribeFrom(c.id, f);
    if (msg) toast(msg);
    location.hash = `#/customers/${c.id}`;
  } catch (e) { toast(e.data?.errors ? Object.values(e.data.errors)[0][0] : e.message); }
}

// ---------- invoices ----------
const invState = { view: '', q: '', page: 1 };
async function invoices(id) {
  const qs = new URLSearchParams({ page: invState.page });
  if (invState.view) qs.set('view', invState.view);
  if (invState.q) qs.set('q', invState.q);
  const res = await api(`/invoices?${qs}`);
  if (moved('invoices')) return;
  const c = res.counts;
  updateRetryPill(c.retrying);
  $('subtitle').textContent = `${num(c.all)} invoices · ${num(c.open)} open · ${num(c.retrying)} with a failed payment`;
  const chips = [['', 'All', c.all], ['retrying', 'Failed, retrying', c.retrying], ['open', 'Open', c.open], ['paid', 'Paid', c.paid], ['refunded', 'Refunded', c.refunded], ['uncollectible', 'Written off', c.uncollectible], ['void', 'Void', c.void]];
  view.innerHTML = `
    <div class="toolbar"><div class="chips">${chips.map(([k, l, n]) => `<button class="chip ${invState.view === k ? 'on' : ''}" data-view="${k}">${l}<b>${num(n)}</b></button>`).join('')}</div>
      <span class="spacer"></span><input type="search" id="q" placeholder="Invoice number or customer" value="${esc(invState.q)}"></div>
    <div class="panel" style="padding:4px 8px">${invoiceTable(res.data)}${pager(res.meta, (p) => { invState.page = p; invoices(); })}</div>`;
  view.querySelectorAll('[data-view]').forEach((b) => (b.onclick = () => { invState.view = b.dataset.view; invState.page = 1; invoices(); }));
  let t;
  $('q').oninput = (e) => { clearTimeout(t); t = setTimeout(() => { invState.q = e.target.value; invState.page = 1; invoices().then(() => { $('q').focus(); $('q').setSelectionRange(99, 99); }); }, 250); };
  view.querySelectorAll('tr[data-inv]').forEach((tr) => (tr.onclick = () => (location.hash = `#/invoices/${tr.dataset.inv}`)));
  if (id) await showInvoice(id);
}

async function showInvoice(id) {
  const i = (await api(`/invoices/${id}`)).data;
  if (moved('invoices', id)) return;
  const left = i.total_cents - i.amount_refunded_cents;
  const card = drawer(`
    <div class="drawer-head"><div><h2 class="mono" style="font-size:18px">${esc(i.number)}</h2><div class="muted">${esc(INVOICE_REASON[i.reason] ?? i.reason)} for <a href="#/customers/${i.customer.id}">${esc(i.customer.name)}</a> · ${date(i.created_at)}</div></div><button class="btn ghost x" aria-label="Close">✕</button></div>
    <div class="row" style="justify-content:flex-start;margin-bottom:12px">${invBadge(i)}
      ${i.status === 'open' ? '<span class="spacer"></span><button class="btn primary" data-act="retry">Charge card now</button>' : ''}
      ${i.status === 'paid' && left > 0 ? '<span class="spacer"></span><button class="btn" data-act="refund">Refund</button>' : ''}</div>
    ${i.status === 'open' && i.attempt_count ? `<div class="note bad" style="margin-bottom:12px">${plural(i.attempt_count, 'try', 'tries')} failed. ${i.next_attempt_at ? `The next automatic try is ${inDays(i.next_attempt_at)}, on ${date(i.next_attempt_at)}.` : ''} After ${RETRIES + 1} failed tries the invoice is written off and the subscription ends.</div>` : ''}
    <div class="panel"><table tabindex="0" class="t"><thead><tr><th>Description</th><th class="num">Amount</th></tr></thead><tbody>
      ${i.lines.map((l) => `<tr><td>${esc(l.description)}</td><td class="num">${usd(l.amount_cents)}</td></tr>`).join('')}</tbody></table>
      <div class="totals">
        <div class="split"><span>Subtotal</span><b>${usd(i.subtotal_cents)}</b></div>
        ${i.discount_cents ? `<div class="split"><span class="muted">Includes discount</span><span class="muted">−${usd(i.discount_cents)}</span></div>` : ''}
        <div class="split"><span>Tax</span><b>${usd(i.tax_cents)}</b></div>
        <div class="split grand"><span>Total</span><b>${usd(i.total_cents)}</b></div>
        ${i.amount_refunded_cents ? `<div class="split"><span>Refunded</span><b>−${usd(i.amount_refunded_cents)}</b></div>` : ''}
      </div></div>
    <div class="grid2e">
      <div class="panel"><h2>Payment tries</h2><div class="attempts">${i.attempts.map((a) => `<div class="attempt"><span class="dot ${a.status === 'succeeded' ? 'ok' : 'bad'}"></span><span>${a.status === 'succeeded' ? 'Paid' : a.status === 'processing' ? 'Waiting for the bank’s answer' : a.status === 'unknown' ? 'Answer lost: check at the provider' : esc(FAILURE[a.failure_code] ?? a.failure_code)}</span><span class="muted small">${esc(a.source)} · ${time(a.attempted_at)}</span></div>`).join('') || '<span class="muted">No tries yet.</span>'}</div></div>
      <div class="panel"><h2>Credit notes</h2>${i.credit_notes.map((n) => `<div class="split"><span><span class="mono">${esc(n.number)}</span><br><span class="muted small">${esc(REFUND[n.reason] ?? n.reason)}${n.memo ? ` · ${esc(n.memo)}` : ''}${n.status === 'succeeded' ? '' : ` · ${esc(n.status)}`}</span></span><b>${usd(n.amount_cents)}</b></div>`).join('') || '<span class="muted">No refunds.</span>'}</div>
    </div>
    <p class="muted small">Period ${date(i.period_start)} to ${date(i.period_end)} · due ${date(i.due_at)}${i.paid_at ? ` · paid ${time(i.paid_at)}` : ''}</p>`);
  card.querySelector('[data-act="retry"]')?.addEventListener('click', async (e) => {
    e.target.disabled = true;
    try {
      const r = (await api(`/invoices/${i.id}/retry`, { method: 'POST' })).data;
      toast(r.status === 'paid' ? `${r.number} is paid` : `Declined: ${(FAILURE[r.attempts.at(-1)?.failure_code] ?? 'card failed').toLowerCase()}`);
    } catch (err) { toast(err.message); }
    await route();
  });
  card.querySelector('[data-act="refund"]')?.addEventListener('click', async () => {
    const f = await modal(`<form><h3>Refund ${esc(i.number)}</h3>
      <label class="f">Amount, up to ${usd(left)}<input name="amount" type="number" min="0.01" step="0.01" max="${(left / 100).toFixed(2)}" value="${(left / 100).toFixed(2)}"></label>
      <label class="f">Reason<select name="reason">${Object.entries(REFUND).map(([k, v]) => `<option value="${k}">${v}</option>`).join('')}</select></label>
      <label class="f">Note on the credit note<input name="memo" maxlength="200" placeholder="Optional"></label>
      <div class="row"><button type="button" class="btn" data-cancel>Back</button><button class="btn primary">Refund</button></div></form>`);
    if (!f) return;
    try {
      await api(`/invoices/${i.id}/refund`, { method: 'POST', body: { amount_cents: Math.round(Number(f.get('amount')) * 100), reason: f.get('reason'), memo: f.get('memo') } });
      toast(`Refunded ${usd(Math.round(Number(f.get('amount')) * 100))}`);
    } catch (err) { toast(err.message); }
    await route();
  });
}

// ---------- revenue ----------
async function revenue() {
  const d = await api('/dashboard');
  const o = d.overview;
  $('subtitle').textContent = 'Rebuilt from the subscription event log: every change stores how much it moved MRR.';
  const rows = [...d.months].reverse();
  const total = (k) => d.months.reduce((s, m) => s + m.movements[k], 0);
  const cell = (c) => `<td class="num ${c > 0 ? 'pos' : c < 0 ? 'neg' : ''}">${c ? signed(c) : '—'}</td>`;
  view.innerHTML = `
    <div class="cards" style="grid-template-columns:repeat(4,1fr)">
      <div class="kpi"><div class="label">MRR now</div><div class="value">${usd0(o.mrr_cents)}</div><div class="sub">${usd0(o.arr_cents)} a year</div></div>
      <div class="kpi"><div class="label">Net new MRR, 30 days</div><div class="value">${signed(o.net_new_mrr_cents)}</div><div class="sub">${signed(o.movements_30d.new + o.movements_30d.reactivation)} new · ${signed(o.movements_30d.expansion)} expansion</div></div>
      <div class="kpi"><div class="label">Average per customer</div><div class="value">${usd0(o.arpa_cents)}</div><div class="sub">a month</div></div>
      <div class="kpi"><div class="label">Revenue churn, 30 days</div><div class="value">${o.revenue_churn_pct ?? '—'}%</div><div class="sub">${signed(o.movements_30d.churn)} churn · ${signed(o.movements_30d.contraction)} contraction</div></div>
    </div>
    <div class="grid2e">
      <div class="panel"><h2>MRR <small>12 months</small></h2>${mrrChart(d.months, 0.5)}</div>
      <div class="panel"><h2>Cash collected and MRR <small>yearly plans pay up front</small></h2>${cashChart(d.months, 0.5)}</div>
    </div>
    <div class="panel"><h2>MRR movements by month</h2><table tabindex="0" class="t mv">
      <thead><tr><th>Month</th><th class="num">New</th><th class="num">Expansion</th><th class="num">Reactivation</th><th class="num">Contraction</th><th class="num">Churn</th><th class="num">Net</th><th class="num">MRR at month end</th><th class="num">Paying</th></tr></thead>
      <tbody>${rows.map((m) => { const mv = m.movements; const net = mv.new + mv.expansion + mv.reactivation + mv.contraction + mv.churn; return `<tr><td>${month(m.month, { month: 'long', year: 'numeric' })}</td>${cell(mv.new)}${cell(mv.expansion)}${cell(mv.reactivation)}${cell(mv.contraction)}${cell(mv.churn)}<td class="num"><b>${signed(net)}</b></td><td class="num"><b>${usd0(m.mrr_cents)}</b></td><td class="num">${num(m.paying_customers)}</td></tr>`; }).join('')}</tbody>
      <tfoot><tr><td>12 months</td>${cell(total('new'))}${cell(total('expansion'))}${cell(total('reactivation'))}${cell(total('contraction'))}${cell(total('churn'))}<td class="num">${signed(['new', 'expansion', 'reactivation', 'contraction', 'churn'].reduce((s, k) => s + total(k), 0))}</td><td></td><td></td></tr></tfoot></table></div>
    <div class="panel"><h2>Plans</h2><table tabindex="0" class="t"><thead><tr><th>Plan</th><th class="num">Paying</th><th class="num">On trial</th><th class="num">Seats</th><th class="num">MRR</th><th class="num">Share</th></tr></thead><tbody>
      ${d.plans.map((p) => `<tr><td>${esc(p.name)}</td><td class="num">${num(p.subscriptions)}</td><td class="num">${num(p.trialing)}</td><td class="num">${num(p.seats)}</td><td class="num">${usd0(p.mrr_cents)}</td><td class="num">${o.mrr_cents ? Math.round((100 * p.mrr_cents) / o.mrr_cents) : 0}%</td></tr>`).join('')}</tbody></table></div>`;
}

// ---------- plans and coupons ----------
async function plans() {
  const d = await api('/dashboard');
  const mix = Object.fromEntries(d.plans.map((p) => [p.code, p]));
  $('subtitle').textContent = `${PLANS.length} plans · ${COUPONS.length} coupons`;
  view.innerHTML = `
    <div class="plan-cards">${PLANS.map((p) => { const m = mix[p.code] ?? {}; return `<div class="plan-card"><span class="tier">${['', 'Starter', 'Team', 'Business'][p.tier] ?? ''}${p.interval === 'year' ? ' · yearly' : ''}</span>
      <b style="font-size:16px">${esc(p.name)}</b><div class="price">${usd0(p.price_cents)} <small>${p.per_seat ? 'a seat ' : ''}a ${p.interval}</small></div>
      <div class="muted small">${esc(p.description ?? '')}</div>
      <div class="small">${p.trial_days ? `${p.trial_days}-day free trial` : 'No trial'}</div>
      <div class="split"><span>Paying</span><b>${num(m.subscriptions)}${m.trialing ? ` <span class="muted">+ ${m.trialing} on trial</span>` : ''}</b></div>
      <div class="split"><span>MRR</span><b>${usd0(m.mrr_cents)}</b></div></div>`; }).join('')}</div>
    <div class="panel"><h2>Coupons</h2><table tabindex="0" class="t"><thead><tr><th>Code</th><th>Discount</th><th class="num">Used</th><th>Limit</th></tr></thead><tbody>
      ${COUPONS.map((c) => `<tr><td class="mono"><b>${esc(c.code)}</b><br><span class="muted small">${esc(c.name)}</span></td><td>${esc(c.label)}</td><td class="num">${num(c.times_redeemed)}</td>
        <td>${c.max_redemptions ? `<span class="progress"><i style="width:${Math.min(100, (100 * c.times_redeemed) / c.max_redemptions)}%"></i></span> <span class="small muted">${c.times_redeemed} of ${c.max_redemptions}</span>` : '<span class="muted">No limit</span>'}</td></tr>`).join('')}</tbody></table></div>`;
}

// ---------- activity ----------
const actState = { type: '', page: 1, rows: [] };
async function activity() {
  const types = [['', 'Everything'], ['new', 'Started paying'], ['upgrade', 'Upgrades'], ['seats_added', 'Seats added'], ['downgrade', 'Downgrades'], ['churn', 'Churn'], ['payment_failed', 'Failed payments'], ['payment_recovered', 'Recovered'], ['refunded', 'Refunds'], ['trial_started', 'Trials']];
  const qs = new URLSearchParams({ page: actState.page });
  if (actState.type) qs.set('type', actState.type);
  const res = await api(`/events?${qs}`);
  actState.rows = actState.page === 1 ? res.data : [...actState.rows, ...res.data];
  $('subtitle').textContent = `${num(res.meta.total)} changes${actState.type ? ` of this kind` : ''}`;
  view.innerHTML = `
    <div class="toolbar"><div class="chips">${types.map(([k, l]) => `<button class="chip ${actState.type === k ? 'on' : ''}" data-type="${k}">${l}</button>`).join('')}</div></div>
    <div class="panel"><div class="timeline">${actState.rows.map((e) => eventRow(e)).join('') || '<div class="empty">Nothing yet.</div>'}</div>
    ${res.meta.current_page < res.meta.last_page ? '<div class="more"><button class="btn" id="more">Show more</button></div>' : ''}</div>`;
  view.querySelectorAll('[data-type]').forEach((b) => (b.onclick = () => { actState.type = b.dataset.type; actState.page = 1; activity(); }));
  $('more')?.addEventListener('click', () => { actState.page++; activity(); });
}

// ---------- routing ----------
const ROUTES = {
  '': ['home', 'Overview', home],
  customers: ['customers', 'Customers', customers],
  invoices: ['invoices', 'Invoices', invoices],
  revenue: ['revenue', 'Revenue', revenue],
  plans: ['plans', 'Plans and coupons', plans],
  activity: ['activity', 'Activity', activity],
};
let lastPage = null;
async function route() {
  const [, page = '', id] = location.hash.replace(/^#/, '').split('/');
  const [key, title, fn] = ROUTES[page] ?? ROUTES[''];
  document.querySelectorAll('#nav a').forEach((a) => { a.classList.toggle('on', a.dataset.view === key); if (a.dataset.view === key) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current'); });
  $('title').textContent = title;
  if (lastPage !== key) { $('toast').hidden = true; $('subtitle').textContent = ''; $('actions').innerHTML = ''; window.scrollTo(0, 0); }
  if (!id) $('drawer').hidden = true;
  if (lastPage !== key) view.innerHTML = '<div class="loading" aria-label="Loading"><i></i><i></i><i></i></div>';
  lastPage = key;
  try {
    await fn(id);
  } catch (e) {
    view.innerHTML = `<div class="panel empty">Something went wrong: ${esc(e.message)}</div>`;
  }
}

async function start() {
  const cfg = await (await fetch('/demo/config')).json().catch(() => ({}));
  KEY = cfg.api_key || sessionStorage.getItem('billing-key') || prompt('Billing API key') || '';
  sessionStorage.setItem('billing-key', KEY);
  if (cfg.api_key) $('banner').hidden = false;
  const [p, c] = await Promise.all([api('/plans'), api('/coupons')]);
  PLANS = p.data;
  COUPONS = c.data;
  PLAN_NAMES = Object.fromEntries(PLANS.map((x) => [x.code, x.name]));
  window.addEventListener('hashchange', route);
  // Charts are drawn at the width they're shown at; draw them again when that changes a lot.
  let lastW = innerWidth, rt;
  window.addEventListener('resize', () => { clearTimeout(rt); rt = setTimeout(() => { if (Math.abs(innerWidth - lastW) > 80 && $('drawer').hidden && $('modal').hidden) { lastW = innerWidth; route(); } }, 250); });
  await route();
}
start().catch((e) => {
  view.innerHTML = `<div class="panel empty" role="alert">The demo server didn't answer (${esc(e.message)}). It may still be waking up. <button class="btn" type="button" onclick="location.reload()">Try again</button></div>`;
});
