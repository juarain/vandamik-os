import { html, useState, useRef, useEffect, useApi, useMedia, PHONE, rupiah, dateOnly, session, allOutlets } from '../lib.js';
import { Icon, Loading, ErrorBox, Empty, Alert, Button, LinkButton, outletLabel } from '../ui.js';
import { Fold } from '../kit.js';
import { resolvePeriod, PeriodFilter, setQuery, periodText, LedgerList, EntrySheet, RecordSheet, canRecord } from '../cf.js';

const short = (n) => {
  const a = Math.abs(n);
  const s = a >= 1e9 ? (a / 1e9).toFixed(a >= 1e10 ? 0 : 1) + ' M' : a >= 1e6 ? (a / 1e6).toFixed(a >= 1e7 ? 0 : 1) + ' jt' : a >= 1e3 ? Math.round(a / 1e3) + ' rb' : String(a);
  return (n < 0 ? '−' : '') + s.replace('.', ',');
};

function bucketLabel(b, group) {
  const [y, m, d] = b.key.split('-').map(Number);
  const dt = new Date(Date.UTC(y, m - 1, d, 12));
  if (group === 'month') return dt.toLocaleDateString('id-ID', { timeZone: 'UTC', month: 'short' });
  return dt.toLocaleDateString('id-ID', { timeZone: 'UTC', day: 'numeric', month: 'short' });
}

function bucketTitle(b, group) {
  if (group === 'day') return dateOnly(b.from);
  if (group === 'month') {
    const [y, m] = b.key.split('-').map(Number);
    return new Date(Date.UTC(y, m - 1, 15)).toLocaleDateString('id-ID', { timeZone: 'UTC', month: 'long', year: 'numeric' });
  }
  return `${dateOnly(b.from)} – ${dateOnly(b.to)}`;
}

/** Bars: uang masuk (blue) and uang keluar (orange) per bucket; line: net. One rupiah axis. */
function CashChart({ chart }) {
  const [hover, setHover] = useState(null);
  const [table, setTable] = useState(false);
  const wrap = useRef(null);
  const [W, setW] = useState(640);
  // Draw at the real pixel width, so labels keep their size on a phone.
  useEffect(() => {
    if (!wrap.current) return undefined;
    const measure = () => setW(Math.max(260, Math.round(wrap.current?.clientWidth || 640)));
    measure();
    const ro = typeof ResizeObserver === 'function' ? new ResizeObserver(measure) : null;
    ro?.observe(wrap.current);
    return () => ro?.disconnect();
  }, [table]);
  const { buckets, group } = chart;
  const H = W < 500 ? 200 : 240;
  const pad = { l: 44, r: 6, t: 10, b: 26 };
  const max = Math.max(1, ...buckets.map((b) => Math.max(b.income, b.expense, b.net)));
  const min = Math.min(0, ...buckets.map((b) => Math.min(b.net, b.income, -0)));
  const span = max - min || 1;
  const y = (v) => pad.t + (H - pad.t - pad.b) * (1 - (v - min) / span);
  const n = buckets.length;
  const slot = (W - pad.l - pad.r) / n;
  const gap = 2;
  const barW = Math.max(2, Math.min(18, (slot - 6) / 2 - gap / 2));
  const cx = (i) => pad.l + slot * i + slot / 2;
  const ticks = [min, min + span / 2, max].map((v) => Math.round(v));
  const every = Math.ceil(n / Math.max(3, Math.floor(W / 64)));
  const r = 4;
  // Bar with rounded data end (top for positive values), anchored to the zero line.
  const bar = (x, v, cls) => {
    if (v === 0) return null;
    const y0 = y(0);
    const y1 = y(v);
    const h = Math.abs(y0 - y1);
    const top = Math.min(y0, y1);
    const rr = Math.min(r, h, barW / 2);
    const d = v > 0
      ? `M${x},${y0} V${top + rr} Q${x},${top} ${x + rr},${top} H${x + barW - rr} Q${x + barW},${top} ${x + barW},${top + rr} V${y0} Z`
      : `M${x},${y0} V${y1 - rr} Q${x},${y1} ${x + rr},${y1} H${x + barW - rr} Q${x + barW},${y1} ${x + barW},${y1 - rr} V${y0} Z`;
    return html`<path class=${cls} d=${d} />`;
  };
  const line = buckets.map((b, i) => `${i ? 'L' : 'M'}${cx(i)},${y(b.net)}`).join(' ');
  const hb = hover !== null ? buckets[hover] : null;
  const tipLeft = hover !== null && wrap.current ? Math.max(0, Math.min(cx(hover) - 90, W - 220)) : 0;

  return html`<div class="stack-sm">
    <div class="between">
      <div class="legend" aria-hidden="true">
        <span><i style="background:var(--series-in)" />Uang masuk</span>
        <span><i style="background:var(--series-out)" />Uang keluar</span>
        <span><i class="line" style="background:var(--series-net)" />Net</span>
      </div>
      <${Button} size="sm" kind="ghost" icon=${table ? 'chart' : 'list'} onClick=${() => setTable(!table)}>${table ? 'Grafik' : 'Tabel'}<//>
    </div>
    ${table ? html`<div class="table-scroll"><table class="table-view">
      <thead><tr><th>${group === 'day' ? 'Tanggal' : group === 'week' ? 'Minggu' : 'Bulan'}</th><th>Masuk</th><th>Keluar</th><th>Net</th></tr></thead>
      <tbody>${buckets.map((b) => html`<tr><td>${bucketTitle(b, group)}</td><td>${rupiah(b.income)}</td><td>${rupiah(b.expense)}</td><td>${rupiah(b.net)}</td></tr>`)}</tbody>
    </table></div>` : html`<div class="chart-wrap" ref=${wrap} onMouseLeave=${() => setHover(null)}>
      <svg viewBox=${`0 0 ${W} ${H}`} role="img" aria-label=${`Grafik arus kas ${group === 'day' ? 'harian' : group === 'week' ? 'mingguan' : 'bulanan'}: uang masuk, uang keluar, dan net`}>
        <g class="grid">${ticks.map((t) => html`<line x1=${pad.l} x2=${W - pad.r} y1=${y(t)} y2=${y(t)} />`)}</g>
        <g class="axis">${ticks.map((t) => html`<text x=${pad.l - 6} y=${y(t) + 4} text-anchor="end">${short(t)}</text>`)}</g>
        ${hover !== null ? html`<rect class="hover-band" x=${pad.l + slot * hover} y=${pad.t} width=${slot} height=${H - pad.t - pad.b} rx="4" />` : null}
        <line class="zero" x1=${pad.l} x2=${W - pad.r} y1=${y(0)} y2=${y(0)} />
        ${buckets.map((b, i) => html`<g>
          ${bar(cx(i) - barW - gap / 2, b.income, 'bar-in')}
          ${bar(cx(i) + gap / 2, b.expense, 'bar-out')}
        </g>`)}
        ${n > 1 ? html`<path class="net-line" d=${line} />` : null}
        ${buckets.map((b, i) => (n <= 31 || i === hover) ? html`<circle class="net-dot" cx=${cx(i)} cy=${y(b.net)} r=${i === hover ? 5 : 4} />` : null)}
        <g class="axis">${buckets.map((b, i) => i % every === 0 ? html`<text x=${cx(i)} y=${H - 8} text-anchor="middle">${bucketLabel(b, group)}</text>` : null)}</g>
        ${buckets.map((b, i) => html`<rect class="hit" x=${pad.l + slot * i} y="0" width=${slot} height=${H} onMouseEnter=${() => setHover(i)} onClick=${() => setHover(i)} />`)}
      </svg>
      ${hb ? html`<div class="chart-tip" style=${`left:${tipLeft}px`}>
        <b>${bucketTitle(hb, group)}</b>
        <div class="r"><span>Uang masuk</span><span>${rupiah(hb.income)}</span></div>
        <div class="r"><span>Uang keluar</span><span>${rupiah(hb.expense)}</span></div>
        <div class="r"><span>Net</span><span>${rupiah(hb.net)}</span></div>
      </div>` : null}
    </div>`}
  </div>`;
}

function Breakdown({ rows, color, empty }) {
  if (!rows.length) return html`<p class="subtle">${empty}</p>`;
  const top = rows.slice(0, 6);
  const rest = rows.slice(6).reduce((s, r) => s + r.total, 0);
  const list = rest ? [...top, { name: 'Lainnya', total: rest }] : top;
  const max = Math.max(...list.map((r) => r.total), 1);
  return html`<div class="breakdown">${list.map((r) => html`<div class="b-row">
    <span class="b-name">${r.name || r.label}</span><b class="money">${rupiah(r.total)}</b>
    <div class="b-track"><div class="b-fill" style=${`width:${Math.max(2, (r.total / max) * 100)}%;background:${color}`} /></div>
  </div>`)}</div>`;
}

const stockUrl = (path) => (session.config.stock_url || '') + '/#' + path;

export function Dashboard({ query }) {
  const period = resolvePeriod(query);
  const { data, error, loading, reload } = useApi('dashboard', { from: period.from, to: period.to });
  const [open, setOpen] = useState(null);
  const [record, setRecord] = useState(null);
  const phone = useMedia(PHONE);
  const first = session.me.user.name.split(' ')[0];

  return html`<div class="stack-lg">
    <div class="page-head" style="margin-bottom:0">
      <div class="grow"><h1>Arus Kas</h1><p>Halo ${first}, ini uang yang benar-benar masuk dan keluar.</p></div>
      ${canRecord() ? html`<div class="row no-print"><${Button} kind="primary" icon="plus" onClick=${() => setRecord('expense')}>Catat<//></div>` : null}
    </div>
    <${PeriodFilter} period=${period} onChange=${(c) => setQuery('/', query, c)} />

    ${loading && !data ? html`<${Loading} rows="4" />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`
      ${data.sync?.error ? html`<${Alert} kind="warning">${data.sync.error}<//>` : null}

      <a class="card kpi hero" href="#/riwayat?p=month" style="text-decoration:none"><span class="label"><${Icon} name="wallet" size="16" />Saldo Kas Saat Ini</span>
        <span class="value big">${rupiah(data.summary.balance)}</span>
        <span class="note">${allOutlets() ? 'Gabungan semua cabang' : 'Tunai, bank, dan e-wallet digabung'}</span></a>

      <div class="kpis">
        <div class="card kpi"><span class="label"><span class="dot" style="background:var(--series-in)" />Total Uang Masuk</span>
          <span class="value">${rupiah(data.summary.income)}</span>
          <span class="note">${data.summary.income_corrections ? `sudah dikurangi void/koreksi ${rupiah(data.summary.income_corrections)}` : 'POS + catatan manual'}</span></div>
        <div class="card kpi"><span class="label"><span class="dot" style="background:var(--series-out)" />Total Uang Keluar</span>
          <span class="value">${rupiah(data.summary.expense)}</span>
          <span class="note">${data.summary.expense_corrections ? `sudah dikurangi pengembalian/koreksi ${rupiah(data.summary.expense_corrections)}` : 'Pembayaran pembelian + manual'}</span></div>
        <div class="card kpi"><span class="label"><${Icon} name="trend" size="14" />Net Cashflow</span>
          <span class=${'value ' + (data.summary.net < 0 ? 'money out' : '')}>${rupiah(data.summary.net)}</span>
          <span class="note">${data.summary.net > 0 ? 'Lebih banyak uang masuk' : data.summary.net < 0 ? 'Lebih banyak uang keluar' : 'Seimbang'}</span></div>
        ${data.food_waste ? html`<a class="card kpi" href=${'#/riwayat?p=' + period.preset + (period.preset === 'custom' ? `&from=${period.from}&to=${period.to}` : '') + '&source=stock'} style="color:inherit;text-decoration:none"><span class="label"><${Icon} name="trash" size="14" />Food Waste</span>
          <span class="value">${rupiah(data.food_waste.total)}</span>
          <span class="note">${data.food_waste.count ? data.food_waste.count + ' bahan rusak, tidak memotong saldo' : 'Tidak ada bahan rusak'}</span></a>` : null}
      </div>

      ${data.food_waste?.needs_cost.length ? html`<section class="card">
        <div class="card-head"><h3>Bahan rusak belum ada harga</h3><span class="subtle">${data.food_waste.needs_cost.length}</span></div>
        <ul class="list">${data.food_waste.needs_cost.slice(0, 5).map((w) => html`<li><a class="list-item" href=${stockUrl('/laporan/' + w.id)} target="_blank" rel="noopener">
          <div class="grow"><div class="title">${w.item}</div><div class="meta">${[w.qty.replace('.', ',') + ' ' + (w.unit || ''), dateOnly(w.date), w.by, outletLabel(w.outlet_name)].filter(Boolean).join(' · ')}</div></div>
          <span class="subtle">Isi harga</span><${Icon} name="chevR" class="chev" /></a></li>`)}</ul>
        ${data.food_waste.needs_cost.length > 5 ? html`<a class="card-pad link-btn" href=${stockUrl('/lapor?status=need_cost')} target="_blank" rel="noopener">Lihat semua</a>` : null}
      </section>` : null}

      <section class="card">
        <div class="card-head"><h3>Grafik arus kas</h3><span class="subtle">${periodText(data.period)}</span></div>
        <div class="card-body">${data.chart.buckets.every((b) => !b.income && !b.expense) ? html`<${Empty} icon="chart" title="Belum ada uang masuk atau keluar pada periode ini" />` : html`<${CashChart} chart=${data.chart} />`}</div>
      </section>

      <div class="grid-2 collapse" style="align-items:start">
        <${Fold} title="Dari mana uang masuk" hint=${rupiah(data.summary.income)} open=${!phone}>
          <div class="stack">
            <${Breakdown} rows=${data.by_category.income} color="var(--series-in)" empty="Belum ada uang masuk." />
            ${data.by_source.income.length ? html`<p class="subtle">Sumber: ${data.by_source.income.map((s) => `${s.label} ${rupiah(s.total)}`).join(' · ')}</p>` : null}
          </div><//>
        <${Fold} title="Untuk apa uang keluar" hint=${rupiah(data.summary.expense)} open=${!phone}>
          <div class="stack">
            <${Breakdown} rows=${data.by_category.expense} color="var(--series-out)" empty="Belum ada uang keluar." />
            ${data.by_source.expense.length ? html`<p class="subtle">Sumber: ${data.by_source.expense.map((s) => `${s.label} ${rupiah(s.total)}`).join(' · ')}</p>` : null}
          </div><//>
      </div>

      ${data.purchases && (data.purchases.open_count || data.purchases.attention) ? html`<a class="card card-pad between" href="#/pembelian" style="color:inherit;text-decoration:none">
        <div class="grow"><b>Pembelian belum lunas</b><div class="subtle">${data.purchases.open_count} pembelian · sisa ${rupiah(data.purchases.open_remaining)}${data.purchases.attention ? ` · ${data.purchases.attention} perlu dicek` : ''}</div></div>
        <${Icon} name="chevR" class="chev" /></a>` : null}

      ${data.shifts && data.shifts.items.length ? html`<${Fold} title="Selisih uang laci kasir" hint=${data.shifts.items.length + ' shift'}>
        <div class="stack-sm">
          <p class="subtle">Selisih antara uang yang dihitung kasir dan yang seharusnya ada di laci. Tidak dicatat otomatis — bila perlu, catat koreksi manual setelah dicek.</p>
          ${data.shifts.items.map((s) => html`<div class="between"><div class="grow"><b>${s.shift_no}</b><div class="subtle">${outletLabel(s.outlet_name) ? s.outlet_name + ' · ' : ''}${s.cashier_name} · ditutup ${dateOnly(s.closed_at.slice(0, 10))} · seharusnya ${rupiah(s.expected)}, dihitung ${rupiah(s.counted)}</div></div>
            <b class=${'money ' + (s.difference < 0 ? 'out' : 'in')}>${s.difference > 0 ? '+' : ''}${rupiah(s.difference)}</b></div>`)}
        </div><//>` : null}

      <section class="card">
        <div class="card-head"><h3>Transaksi terbaru</h3><a href=${'#/riwayat?p=' + period.preset + (period.preset === 'custom' ? `&from=${period.from}&to=${period.to}` : '')} class="subtle">Semua</a></div>
        ${data.recent.length ? html`<${LedgerList} items=${data.recent} onOpen=${setOpen} showBalance=${false} />` : html`<${Empty} icon="wallet" title="Belum ada transaksi pada periode ini">${canRecord() ? html`<${LinkButton} size="sm" href="#/riwayat">Lihat riwayat<//>` : null}<//>`}
      </section>
    `}
    ${open ? html`<${EntrySheet} id=${open} onClose=${() => setOpen(null)} onChanged=${reload} />` : null}
    ${record ? html`<${RecordSheet} initialType=${record} onClose=${() => setRecord(null)} onDone=${reload} />` : null}
  </div>`;
}
