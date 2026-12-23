import { html, useState, useApi, rupiah } from '../lib.js';
import { Loading, ErrorBox, Empty, Select, SearchBox, Pager, Button, PageHead } from '../ui.js';
import { resolvePeriod, PeriodFilter, setQuery, periodText, LedgerList, EntrySheet, RecordSheet, useRefs, canRecord } from '../cf.js';

const DIRECTIONS = [{ value: 'in', label: 'Uang masuk' }, { value: 'out', label: 'Uang keluar' }];
const SOURCES = [{ value: 'pos', label: 'POS' }, { value: 'purchase', label: 'Pembelian' }, { value: 'manual', label: 'Manual' }, { value: 'stock', label: 'Food Waste' }];

export function Entries({ query }) {
  const period = resolvePeriod({ p: query.p || 'month', ...query });
  const refs = useRefs();
  const [open, setOpen] = useState(null);
  const [record, setRecord] = useState(false);
  const page = Number(query.page || 1);
  const filters = {
    from: period.from, to: period.to, page, per_page: 30,
    direction: query.direction, category_id: query.category_id, source: query.source, search: query.search,
  };
  const { data, error, loading, reload } = useApi('entries', filters);
  const go = (changes) => setQuery('/riwayat', { ...query, p: period.preset }, { page: undefined, ...changes });
  const cats = refs.categories || [];
  const catOptions = [
    ...cats.filter((c) => c.kind === 'income').map((c) => ({ value: c.id, label: 'Masuk · ' + c.name + (c.active ? '' : ' (nonaktif)') })),
    ...cats.filter((c) => c.kind === 'expense').map((c) => ({ value: c.id, label: 'Keluar · ' + c.name + (c.active ? '' : ' (nonaktif)') })),
  ];
  const active = ['direction', 'category_id', 'source', 'search'].filter((k) => query[k]).length;
  const [more, setMore] = useState(!!(query.direction || query.source || query.category_id));

  return html`<div>
    <${PageHead} title="Riwayat Transaksi" subtitle="Semua pergerakan uang, termasuk dari POS dan pembelian."
      actions=${canRecord() ? html`<${Button} kind="primary" icon="plus" onClick=${() => setRecord(true)}>Catat<//>` : null} />
    <div class="toolbar">
      <${PeriodFilter} period=${period} onChange=${(c) => go(c)} />
      <${SearchBox} value=${query.search || ''} placeholder="Cari deskripsi, nomor, referensi…" onInput=${(v) => go({ search: v })} />
      ${more ? html`<div class="grid-3 collapse">
        <${Select} aria-label="Arah" value=${query.direction || ''} placeholder="Masuk & keluar" options=${DIRECTIONS} onChange=${(v) => go({ direction: v })} />
        <${Select} aria-label="Sumber" value=${query.source || ''} placeholder="Semua sumber" options=${SOURCES} onChange=${(v) => go({ source: v })} />
        <${Select} aria-label="Kategori" value=${query.category_id || ''} placeholder="Semua kategori" options=${catOptions} onChange=${(v) => go({ category_id: v })} />
      </div>` : html`<div><${Button} size="sm" kind="ghost" icon="sliders" onClick=${() => setMore(true)}>Filter lain<//></div>`}
      ${active ? html`<div><${Button} size="sm" kind="ghost" icon="x" onClick=${() => setQuery('/riwayat', { p: period.preset, from: query.from, to: query.to }, {})}>Hapus filter (${active})<//></div>` : null}
    </div>

    ${loading && !data ? html`<${Loading} rows="6" />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : html`
      <div class="grid-2" style="margin-bottom:12px">
        <div class="card stat"><div class="label">Uang masuk</div><div class="value money in" style="font-size:16px">${rupiah(data.total_in)}</div></div>
        <div class="card stat"><div class="label">Uang keluar</div><div class="value money out" style="font-size:16px">${rupiah(data.total_out)}</div></div>
      </div>
      <p class="subtle" style="margin:-4px 0 8px">${data.total} transaksi · ${periodText(period)} · termasuk koreksi.${data.total_waste ? ` Food Waste ${rupiah(data.total_waste)} tidak dihitung sebagai uang keluar.` : ''}</p>
      ${data.items.length === 0 ? html`<${Empty} icon="search" title="Tidak ada transaksi">Ubah periode atau filter.<//>` : html`
        <section class="card"><${LedgerList} items=${data.items} onOpen=${setOpen} /></section>
        <${Pager} page=${data.page} perPage=${data.per_page} total=${data.total} onPage=${(p) => go({ page: p })} />`}
    `}
    ${open ? html`<${EntrySheet} id=${open} onClose=${() => setOpen(null)} onChanged=${reload} />` : null}
    ${record ? html`<${RecordSheet} onClose=${() => setRecord(false)} onDone=${reload} />` : null}
  </div>`;
}
