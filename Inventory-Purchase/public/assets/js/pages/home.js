import { html, useApi, session, can, relative } from '../lib.js';
import { Icon, Loading, ErrorBox, StockBadge, LinkButton, Empty, Qty, MoveRow } from '../ui.js';
import { movementTitle } from './stock.js';

const MINE = [
  ['returned', 'Perlu revisi', 'warning'],
  ['draft', 'Draft', ''],
  ['submitted', 'Menunggu dicek Admin', 'info'],
  ['approved', 'Menunggu barang datang', 'success'],
  ['partially_received', 'Diterima sebagian', 'success'],
];

export function Home() {
  const { data, error, loading, reload } = useApi('summary');
  const first = session.me.user.name.split(' ')[0];

  return html`<div class="stack-lg">
    <h1>Halo, ${first}</h1>

    ${can('purchase.create') ? html`<div class="grid-2">
      <${LinkButton} size="lg" icon="clipboard" href="#/ro/baru">Request Order<//>
      <${LinkButton} kind="primary" size="lg" icon="plus" href="#/beli/baru">Input Pembelian<//>
    </div>` : null}

    ${loading && !data ? html`<${Loading} rows="3" />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`
      ${data.queue && (data.queue.submitted || data.queue.approved + data.queue.partially_received) ? html`<div class="grid-2">
        <a class=${'card stat ' + (data.queue.submitted ? 'warn' : '')} href="#/beli?status=submitted"><div class="label">Perlu dicek</div><div class="value">${data.queue.submitted}</div></a>
        <a class="card stat" href="#/beli?status=approved,partially_received"><div class="label">Menunggu barang</div><div class="value">${data.queue.approved + data.queue.partially_received}</div></a>
      </div>` : null}

      <div class="grid-3">
        <a class="card stat good" href="#/stok?status=safe"><div class="label">Aman</div><div class="value">${data.stock.safe}</div></a>
        <a class=${'card stat ' + (data.stock.low ? 'warn' : '')} href="#/stok?status=low"><div class="label">Menipis</div><div class="value">${data.stock.low}</div></a>
        <a class=${'card stat ' + (data.stock.out ? 'bad' : '')} href="#/stok?status=out"><div class="label">Habis</div><div class="value">${data.stock.out}</div></a>
      </div>

      ${data.urgent.length ? html`<section class="card">
        <div class="card-head"><h3>Segera dibeli</h3>${can('purchase.create') ? html`<a href="#/ro/baru?dari=stok-menipis" class="btn btn-sm">Buat Request Order</a>` : html`<a href="#/stok" class="subtle">Semua</a>`}</div>
        <ul class="list">
          ${data.urgent.map((s) => html`<li><a class="list-item" href=${'#/stok/' + s.id}>
            <div class="grow"><div class="title">${s.name}</div><div class="meta">Minimum <${Qty} value=${s.min_stock} unit=${s.unit} /></div></div>
            <div class="right"><b class="amount"><${Qty} value=${s.on_hand} unit=${s.unit} /></b><${StockBadge} status=${s.status} /></div>
          </a></li>`)}
        </ul>
      </section>` : null}

      ${can('purchase.create') && Object.keys(data.my_purchases).length ? html`<section class="card">
        <div class="card-head"><h3>Pembelian saya</h3><a href="#/beli?mine=1" class="subtle">Semua</a></div>
        <ul class="list">
          ${MINE.filter(([k]) => data.my_purchases[k]).map(([k, label, kind]) => html`<li><a class="list-item" href=${'#/beli?mine=1&status=' + k}>
            <div class="grow title">${label}</div><span class=${'badge plain ' + (kind ? 'badge-' + kind : '')}>${data.my_purchases[k]}</span><${Icon} name="chevR" class="chev" /></a></li>`)}
        </ul>
      </section>` : null}

      ${data.recent_movements ? html`<section class="card">
        <div class="card-head"><h3>Pergerakan stok terbaru</h3></div>
        ${data.recent_movements.length === 0 ? html`<${Empty} icon="box" title="Belum ada pergerakan stok" />` : data.recent_movements.slice(0, 5).map((m) => html`<${MoveRow}
          href=${'#/stok/' + m.item_id} title=${m.item_name} change=${m.qty_change} unit=${m.unit} after=${m.balance_after}
          meta=${[movementTitle(m) + ' · ' + relative(m.at)]} />`)}
      </section>` : null}
    `}
  </div>`;
}
