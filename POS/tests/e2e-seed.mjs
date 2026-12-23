// Seeds an EMPTY local database through the apps' own API (DEV_AUTH, local dev servers only).
//   node tests/e2e-seed.mjs        (Inventory on :8091, POS on :8092 — see e2e-flow.mjs)
// Creates the same kind of data the business uses, plus "difficult" rows for layout checks:
// a very long name, a large decimal stock, an item that is out of stock and one that is low.
const INV = process.env.INV_URL || 'http://127.0.0.1:8091/';
const POS = process.env.POS_URL || 'http://127.0.0.1:8092/';

async function call(base, method, path, body, user = 'owner') {
  const r = await fetch(base + 'api/' + path, { method, headers: { 'X-Dev-User': user, 'X-Outlet': '1', 'Content-Type': 'application/json', Accept: 'application/json' }, body: body ? JSON.stringify(body) : undefined });
  const j = await r.json();
  if (!j.ok) throw new Error(`${method} ${path}: ${r.status} ${JSON.stringify(j.error)}`);
  return j.data;
}
const key = () => crypto.randomUUID();

const existing = await call(INV, 'GET', 'items?include_inactive=1');
if (existing.length) {
  console.log('Database sudah berisi data — seed dilewati.');
  process.exit(0);
}
const units = Object.fromEntries((await call(INV, 'GET', 'units')).map((u) => [u.code, u.id]));
const cat = await call(INV, 'POST', 'categories', { name: 'Bahan kering' });
const cat2 = await call(INV, 'POST', 'categories', { name: 'Bahan basah' });
const items = {};
for (const [name, code, min, stock, c] of [
  ['Roti tawar', 'pcs', '10', '60', cat.id], ['Margarin', 'g', '100', '2000', cat2.id], ['Cokelat', 'g', '200', '2500', cat.id],
  ['Keju', 'g', '100', '2000', cat2.id], ['Kemasan', 'pcs', '20', '100', cat.id], ['Susu', 'ml', '500', '1500', cat2.id],
  ['Gula Pasir Kristal Putih Premium Kemasan Besar Ukuran Lima Kilogram', 'g', '5000', '123456.789', cat.id],
  ['Beng Beng', 'pcs', '10', '0', cat.id], ['Meses', 'g', '500', '350', cat.id],
]) {
  const it = await call(INV, 'POST', 'items', { name, base_unit_id: units[code], min_stock: min, category_id: c });
  items[name] = it.id;
  if (Number(stock) > 0) await call(INV, 'POST', 'adjustments', { item_id: it.id, mode: 'count', qty: stock, reason_code: 'opening', reason: 'Stok awal', idempotency_key: key() });
}
await call(INV, 'POST', `items/${items['Roti tawar']}/units`, { name: 'Pack isi 20', factor: '20' });
const makmur = await call(INV, 'POST', 'suppliers', { name: 'Toko Makmur', phone: '081234567890' });
// A supplier only offers the goods on its own list (with a standard price per unit).
await call(INV, 'PUT', `suppliers/${makmur.id}/items`, { items: [['Roti tawar', 'pcs', '2500'], ['Keju', 'g', '90'], ['Susu', 'ml', '20'], ['Beng Beng', 'pcs', null]].map(([n, u, price]) => ({ item_id: items[n], unit_ref: 'u:' + units[u], price })) });
await call(INV, 'POST', 'suppliers', { name: 'CV Sumber Rejeki Abadi Jaya Sentosa Distributor Bahan Kue' });

const rb = await call(POS, 'POST', 'admin/categories', { name: 'Roti Bakar' });
const mn = await call(POS, 'POST', 'admin/categories', { name: 'Minuman' });
const prod = await call(POS, 'POST', 'admin/products', { name: 'Roti Bakar Cokelat', category_id: rb.id, has_variants: true, variants: [{ name: 'Small', price: '10000' }, { name: 'Medium', price: '13000' }, { name: 'Large', price: '16000' }] });
const v = Object.fromEntries(prod.variants.map((x) => [x.name, x.id]));
const bom = (rows) => ({ items: rows.map(([n, q, u]) => ({ inventory_item_id: items[n], qty: q, ...(u ? { unit_id: units[u] } : {}) })) });
await call(POS, 'PUT', `admin/recipes/variant/${v.Small}`, bom([['Roti tawar', '0.5'], ['Margarin', '5'], ['Cokelat', '10'], ['Kemasan', '1']]));
await call(POS, 'PUT', `admin/recipes/variant/${v.Medium}`, bom([['Roti tawar', '0.75'], ['Margarin', '7.5'], ['Cokelat', '15'], ['Kemasan', '1']]));
await call(POS, 'PUT', `admin/recipes/variant/${v.Large}`, bom([['Roti tawar', '1'], ['Margarin', '10'], ['Cokelat', '20'], ['Kemasan', '1']]));
const susu = await call(POS, 'POST', 'admin/products', { name: 'Susu Hangat', category_id: mn.id, price: '8000' });
await call(POS, 'PUT', `admin/recipes/product/${susu.id}`, bom([['Susu', '0.2', 'l']]));
const keju = await call(POS, 'POST', 'admin/products', { name: 'Roti Bakar Keju Spesial Dengan Nama Produk Yang Sangat Panjang Sekali', category_id: rb.id, price: '18000' });
await call(POS, 'PUT', `admin/recipes/product/${keju.id}`, bom([['Roti tawar', '1'], ['Keju', '30'], ['Kemasan', '1']]));
const g1 = await call(POS, 'POST', 'admin/addon-groups', { name: 'Tambahan Topping', selection: 'multiple', max_select: 2 });
const kejuX = await call(POS, 'POST', `admin/addon-groups/${g1.id}/addons`, { name: 'Keju Ekstra', price: '3000', max_qty: 2 });
await call(POS, 'PUT', `admin/recipes/addon/${kejuX.id}`, bom([['Keju', '15']]));
const g2 = await call(POS, 'POST', 'admin/addon-groups', { name: 'Pilih Saus', selection: 'single', is_required: true });
await call(POS, 'POST', `admin/addon-groups/${g2.id}/addons`, { name: 'Saus Cokelat', price: '0' });
await call(POS, 'PUT', `admin/addon-groups/${g1.id}/categories`, { category_ids: [rb.id] });
await call(POS, 'PUT', `admin/addon-groups/${g2.id}/categories`, { category_ids: [rb.id] });
await call(POS, 'PUT', `admin/products/${prod.id}`, { name: 'Roti Bakar Cokelat', category_id: rb.id, has_variants: true, is_featured: true, sort_order: 0 });
// Out of stock because of ONE ingredient (Beng Beng = 0): the cashier must see which one.
const bb = await call(POS, 'POST', 'admin/products', { name: 'Roti Bakar Beng Beng', category_id: mn.id, price: '15000' });
await call(POS, 'PUT', `admin/recipes/product/${bb.id}`, bom([['Roti tawar', '1'], ['Beng Beng', '1'], ['Kemasan', '1']]));
console.log('Seed selesai:', Object.keys(items).length, 'bahan, 4 produk.');
