// More demo data: employees, schedules, checklists, count list, orders.
const B = { inv: 8091, pos: 8092, cf: 8093, hr: 8094, st: 8095 };
// Attendance is only accepted from a phone or tablet, so the test phones must say that they are one.
export const PHONE_UA = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';
export async function call(app, user, method, p, body, outlet = '1') {
  const r = await fetch(`http://127.0.0.1:${B[app]}/api/${p}`, { method, headers: { 'X-Dev-User': user, 'X-Outlet': outlet, 'User-Agent': PHONE_UA, 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined });
  const j = await r.json();
  if (!j.ok) throw new Error(`${app} ${method} ${p}: ${r.status} ${JSON.stringify(j.error)}`);
  return j.data;
}
const tz = 'Asia/Makassar';
export const today = new Date().toLocaleDateString('en-CA', { timeZone: tz });
const hm = (d) => d.toLocaleTimeString('en-GB', { timeZone: tz, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
export const wd = (() => { const w = new Date(today + 'T12:00:00Z').getUTCDay(); return w === 0 ? 7 : w; })();
export const id = () => crypto.randomUUID();
if (process.argv[1].endsWith('seed.mjs')) {
  const past = new Date(Date.now() - 86400000 * 25).toLocaleDateString('en-CA', { timeZone: tz });
  const a = await call('hr', 'admin', 'POST', 'employees', { user_id: 3, position: 'Kasir', start_date: past, pay_type: 'daily', pay_amount: '100000', late_deduction_mode: 'per_late', late_deduction_amount: '5000' });
  // With CABANG=2 the second employee works in the second outlet.
  const second = (await call('hr', 'owner', 'GET', 'me')).outlet.items[1]?.id;
  const b = await call('hr', 'admin', 'POST', 'employees', { user_id: 4, position: 'Barista', start_date: past, pay_type: 'monthly', pay_amount: '3000000', uses_cashier: false }, String(second || 1));
  const start = new Date(Date.now() - 2 * 60000), end = new Date(Date.now() + 5 * 3600000);
  const days = [1, 2, 3, 4, 5, 6, 7].map((w) => ({ weekday: w, start_time: '08:00', end_time: '16:00', opening_duty: true, closing_duty: true }));
  for (const e of [a, b]) {
    await call('hr', 'admin', 'PUT', `employees/${e.id}/schedule`, { days: days.slice(0, 6).concat(wd === 7 ? days.slice(6) : []) }, e === b && second ? String(second) : '1');
    await call('hr', 'admin', 'POST', `employees/${e.id}/schedule-overrides`, { work_date: today, is_off: false, start_time: hm(start), end_time: hm(end), opening_duty: e === a, closing_duty: e === a || !!second }, e === b && second ? String(second) : '1');
  }
  for (const c of [
    { kind: 'opening', title: 'Nyalakan lampu dan AC', category: 'Ruangan' },
    { kind: 'opening', title: 'Foto etalase roti', category: 'Etalase', photo_required: true, photo_min: 1, instructions: 'Foto dari depan, semua rak terlihat' },
    { kind: 'opening', title: 'Cek wifi kasir', category: 'Ruangan', is_required: false },
    { kind: 'closing', title: 'Bersihkan meja dan lantai' },
    { kind: 'closing', title: 'Cuci kulkas bahan', is_required: false, freq: 'weekly', freq_days: [wd === 7 ? 1 : wd + 1] },
    { kind: 'closing', title: 'Kunci pintu', photo_required: true, photo_min: 1 }]) await call('hr', 'admin', 'POST', 'checklists', { is_required: true, photo_required: false, ...c });
  const items = Object.fromEntries((await call('inv', 'admin', 'GET', 'items')).map((i) => [i.name, i.id]));
  const units = Object.fromEntries((await call('inv', 'admin', 'GET', 'units')).map((u) => [u.code, u.id]));
  await call('st', 'admin', 'POST', 'check-items', { inventory_item_ids: [items['Roti tawar'], items['Susu'], items['Keju']], weekdays: '1234567', photo_required: false });
  const suppliers = await call('inv', 'admin', 'GET', 'suppliers');
  const sup = suppliers[0];
  // What each supplier sells, with the standard price
  const sells = (n, u, price) => ({ item_id: items[n], unit_ref: 'u:' + units[u], price });
  await call('inv', 'admin', 'PUT', `suppliers/${sup.id}/items`, { items: [sells('Roti tawar', 'pcs', '1500'), sells('Susu', 'l', '18000'), sells('Keju', 'kg', '90000')] });
  if (suppliers[1]) await call('inv', 'admin', 'PUT', `suppliers/${suppliers[1].id}/items`, { items: [sells('Kemasan', 'pcs', '500'), sells('Beng Beng', 'pcs', null)] });
  const line = (n, u, qty, price) => ({ item_id: items[n], unit_ref: 'u:' + units[u], qty, unit_price: price });
  await call('inv', 'admin', 'POST', 'purchases', { action: 'submit', idempotency_key: id(), purchase_date: today, supplier_id: sup.id, invoice_no: 'TM-001', lines: [line('Roti tawar', 'pcs', '40', '1500'), line('Susu', 'l', '5', '18000'), line('Kemasan', 'pcs', '100', '500'), line('Keju', 'kg', '2', '90000')] });
  await call('inv', 'admin', 'POST', 'purchases', { action: 'submit', idempotency_key: id(), purchase_date: today, store_name: 'Pasar Terong', lines: [line('Meses', 'kg', '2', '40000')] });
  if (second) {
    const at = String(second);
    await call('inv', 'admin', 'POST', 'purchases', { action: 'submit', idempotency_key: id(), purchase_date: today, supplier_id: sup.id, invoice_no: 'SD-001', lines: [line('Roti tawar', 'pcs', '30', '1600'), line('Susu', 'l', '4', '18500')] }, at);
    await call('st', 'admin', 'POST', 'check-items', { inventory_item_ids: [items['Roti tawar'], items['Meses']], weekdays: '1234567', photo_required: false }, at);
  }
  console.log('Data contoh selesai.');
}
