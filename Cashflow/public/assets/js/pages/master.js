import { html, useState, useApi, api, toast, can, errorFields } from '../lib.js';
import { Loading, ErrorBox, Empty, Button, PageHead, Sheet, Field, Input, Segmented, MoreMenu, Badge } from '../ui.js';

function CategorySheet({ category, kind, onClose, onDone }) {
  const [name, setName] = useState(category?.name || '');
  const [k, setK] = useState(category?.kind || kind);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState(null);
  const fields = errorFields(err);
  const save = async () => {
    setBusy(true);
    setErr(null);
    try {
      await api(category ? 'categories/' + category.id : 'categories', { method: category ? 'PUT' : 'POST', body: { name, kind: k } });
      toast('Kategori disimpan.', 'success');
      onDone();
      onClose();
    } catch (e) { setErr(e); setBusy(false); }
  };
  return html`<${Sheet} title=${category ? 'Ubah nama kategori' : 'Tambah kategori'} onClose=${onClose} footer=${html`
      <${Button} onClick=${onClose} disabled=${busy}>Batal<//><${Button} kind="primary" loading=${busy} onClick=${save}>Simpan<//>`}>
    <div class="stack">
      ${category ? null : html`<${Field} label="Jenis"><${Segmented} value=${k} onChange=${setK} options=${[{ value: 'income', label: 'Pemasukan' }, { value: 'expense', label: 'Pengeluaran' }]} /><//>`}
      <${Field} label="Nama kategori" error=${fields.name}><${Input} value=${name} onInput=${setName} maxlength="60" invalid=${!!fields.name} /><//>
      ${category?.used ? html`<p class="subtle">Nama baru berlaku untuk transaksi berikutnya. Transaksi lama tetap menyimpan nama saat dicatat.</p>` : null}
      <${ErrorBox} error=${err && !Object.keys(fields).length ? err : null} />
    </div>
  <//>`;
}

export function Categories() {
  const { data, error, loading, reload } = useApi('categories');
  const [kind, setKind] = useState('expense');
  const [edit, setEdit] = useState(null);
  const [working, setWorking] = useState(null);
  const manage = can('cashflow.master');
  const act = async (c, action) => {
    setWorking(c.id);
    try {
      await api(`categories/${c.id}${action === 'delete' ? '' : '/' + action}`, { method: action === 'delete' ? 'DELETE' : 'POST' });
      toast('Kategori diperbarui.', 'success');
      await reload();
    } catch (e) { toast(e.message, 'error'); }
    setWorking(null);
  };
  const list = (data || []).filter((c) => c.kind === kind);
  return html`<div>
    <${PageHead} title="Kategori" subtitle="Kelompok pemasukan dan pengeluaran." actions=${manage ? html`<${Button} kind="primary" icon="plus" onClick=${() => setEdit('new')}>Kategori<//>` : null} />
    <div style="margin-bottom:12px"><${Segmented} value=${kind} onChange=${setKind} options=${[{ value: 'expense', label: 'Pengeluaran' }, { value: 'income', label: 'Pemasukan' }]} /></div>
    ${loading && !data ? html`<${Loading} rows="5" />` : error ? html`<${ErrorBox} error=${error} onRetry=${reload} />` : list.length === 0 ? html`<${Empty} title="Belum ada kategori" />` : html`
      <ul class="list card">
        ${list.map((c) => html`<li class="list-item static">
          <div class="grow"><div class="title">${c.name} ${c.active ? null : html`<${Badge} plain>Nonaktif<//>`}</div>
            <div class="meta">${c.system_note || (c.used ? `${c.used} transaksi` : 'Belum dipakai')}</div></div>
          ${working === c.id ? html`<span class="spinner" />` : manage ? html`<${MoreMenu} iconOnly label="Aksi kategori" down items=${[
            { label: 'Ubah nama', icon: 'edit', onClick: () => setEdit(c) },
            c.active ? { label: 'Nonaktifkan', icon: 'lock', hidden: c.system, onClick: () => act(c, 'deactivate') } : { label: 'Aktifkan', icon: 'check', onClick: () => act(c, 'activate') },
            { label: 'Hapus', icon: 'trash', danger: true, hidden: c.used > 0 || c.system, onClick: () => act(c, 'delete') },
          ]} />` : null}
        </li>`)}
      </ul>
      <p class="subtle" style="margin-top:8px">Kategori yang sudah dipakai tidak dapat dihapus, cukup dinonaktifkan. Kategori kas shift dari POS otomatis muncul di sini dengan nama yang sama.</p>
    `}
    ${edit ? html`<${CategorySheet} category=${edit === 'new' ? null : edit} kind=${kind} onClose=${() => setEdit(null)} onDone=${reload} />` : null}
  </div>`;
}
