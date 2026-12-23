// Receipt & QRIS printing via the browser's print dialog (works with any thermal printer
// that has a normal OS driver, 58 mm or 80 mm). Direct ESC/POS (WebUSB/Web Serial/bridge)
// is NOT used: see docs/PRINTER.md for device requirements.
import { rupiah, dateTime, session } from './lib.js';

const LOGO = new URL('assets/logo.png', document.baseURI).href;

function esc(s) {
  return String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function frameDoc(inner, width) {
  const paper = Number(width) === 80 ? 80 : 58;
  const content = paper === 80 ? 72 : 48;
  return `<!doctype html><html><head><meta charset="utf-8"><title>Cetak</title><style>
    @page { size: ${paper}mm auto; margin: 0; }
    * { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; background: #fff; color: #000; }
    body { width: ${content}mm; margin: 0 auto; padding: 3mm 0 6mm; font: ${paper === 80 ? 12 : 11}px/1.35 "Courier New", ui-monospace, monospace; }
    .c { text-align: center; } .r { text-align: right; } .b { font-weight: 700; }
    .big { font-size: ${paper === 80 ? 18 : 15}px; font-weight: 700; }
    hr { border: 0; border-top: 1px dashed #000; margin: 5px 0; }
    table { width: 100%; border-collapse: collapse; } td { vertical-align: top; padding: 1px 0; }
    .logo { display: block; margin: 0 auto 4px; width: ${paper === 80 ? 26 : 20}mm; height: auto; filter: grayscale(1) contrast(1.4); }
    .sub { padding-left: 3mm; }
  </style></head><body>${inner}</body></html>`;
}

/** Prints in a hidden iframe; resolves after the dialog closes (or a timeout). */
function printHtml(doc) {
  return new Promise((resolve) => {
    const iframe = document.createElement('iframe');
    iframe.className = 'print-frame';
    iframe.setAttribute('aria-hidden', 'true');
    document.body.appendChild(iframe);
    const d = iframe.contentDocument;
    d.open();
    d.write(doc);
    d.close();
    const go = () => {
      try {
        iframe.contentWindow.focus();
        iframe.contentWindow.print();
      } finally {
        setTimeout(() => { iframe.remove(); resolve(); }, 1500);
      }
    };
    const imgs = Array.from(d.images);
    if (imgs.length === 0) { setTimeout(go, 50); return; }
    let left = imgs.length;
    const done = () => { if (--left <= 0) go(); };
    imgs.forEach((img) => { if (img.complete) done(); else { img.onload = done; img.onerror = done; } });
    setTimeout(() => { if (left > 0) { left = 0; go(); } }, 3000);
  });
}

export function receiptHtml(t, s) {
  const lines = t.items.map((i) => {
    const name = esc(i.product_name) + (i.variant_name ? ' - ' + esc(i.variant_name) : '');
    const addons = i.addons.map((a) => `<tr><td class="sub" colspan="2">+ ${esc(a.name)}${a.qty > 1 ? ' x' + a.qty : ''}</td><td class="r">${Number(a.unit_price) ? rupiah(Number(a.unit_price) * a.qty) : ''}</td></tr>`).join('');
    const note = i.note ? `<tr><td class="sub" colspan="3">* ${esc(i.note)}</td></tr>` : '';
    return `<tr><td colspan="3" class="b">${name}</td></tr>
      <tr><td>${i.qty} x ${rupiah(Number(i.unit_price) + Number(i.addons_per_unit))}</td><td></td><td class="r">${rupiah(i.line_total)}</td></tr>${addons}${note}`;
  }).join('');
  const method = t.payment_method_name || (t.payment_method === 'cash' ? 'Tunai' : t.payment_method === 'qris' ? 'QRIS' : t.payment_method);
  const paidLine = t.payment_method === 'cash'
    ? `<tr><td>${esc(method)}</td><td class="r">${rupiah(t.amount_tendered)}</td></tr><tr><td>Kembali</td><td class="r">${rupiah(t.change_amount)}</td></tr>`
    : `<tr><td>${esc(method)}</td><td class="r">${rupiah(t.total)}</td></tr>`;
  return `
    ${s.receipt_show_logo ? `<img class="logo" src="${LOGO}" alt="">` : ''}
    <div class="c big">${esc(s.store_name)}</div>
    ${s.store_address ? `<div class="c">${esc(s.store_address)}</div>` : ''}
    ${s.store_phone ? `<div class="c">${esc(s.store_phone)}</div>` : ''}
    <hr>
    ${t.order_type_label ? `<div class="c big">${esc(t.order_type_label).toUpperCase()}</div><hr>` : ''}
    <table><tr><td>No</td><td class="r">${esc(t.number)}</td></tr>
      <tr><td>Waktu</td><td class="r">${esc(dateTime(t.paid_at || t.created_at))}</td></tr>
      <tr><td>Kasir</td><td class="r">${esc(t.cashier_name)}</td></tr>
      ${t.customer_name ? `<tr><td>Pelanggan</td><td class="r">${esc(t.customer_name)}</td></tr>` : ''}
    </table>
    <hr><table>${lines}</table><hr>
    <table>
      <tr><td>Subtotal</td><td class="r">${rupiah(t.subtotal)}</td></tr>
      ${Number(t.discount_amount) > 0 ? `<tr><td>Diskon</td><td class="r">-${rupiah(t.discount_amount)}</td></tr>` : ''}
      <tr class="b"><td class="big">TOTAL</td><td class="r big">${rupiah(t.total)}</td></tr>
      ${paidLine}
    </table>
    ${t.order_note ? `<hr><div>Catatan: ${esc(t.order_note)}</div>` : ''}
    <hr>
    ${t.print_count > 0 ? '<div class="c">-- CETAK ULANG --</div>' : ''}
    ${t.status === 'voided' ? '<div class="c b">*** DIBATALKAN ***</div>' : ''}
    <div class="c">${esc(s.receipt_footer)}</div>`;
}

/** A made-up sale, only to show the Owner what the receipt looks like. */
export const SAMPLE_SALE = () => ({
  number: 'TRX-CONTOH-0001', order_type_label: 'Dine In', cashier_name: session.me?.user?.name || 'Kasir',
  paid_at: new Date().toISOString().slice(0, 19).replace('T', ' '), payment_method: 'cash', payment_method_name: 'Tunai',
  subtotal: '43000', discount_amount: '3000', total: '40000', amount_tendered: '50000', change_amount: '10000', print_count: 0, status: 'paid',
  items: [
    { product_name: 'Roti Bakar Cokelat', variant_name: 'Besar', qty: 1, unit_price: '20000', addons_per_unit: '5000', line_total: '25000', note: 'dipotong 4', addons: [{ name: 'Keju', qty: 1, unit_price: '5000' }] },
    { product_name: 'Es Teh Manis', variant_name: null, qty: 2, unit_price: '9000', addons_per_unit: '0', line_total: '18000', note: null, addons: [] },
  ],
});

/** The same document the printer gets, for the preview in Pengaturan (shown in a sandboxed frame). */
export function receiptPreviewDoc(settings, sale = SAMPLE_SALE()) {
  return frameDoc(receiptHtml(sale, settings), settings.paper_width);
}
export const paperContentMm = (width) => (Number(width) === 80 ? 72 : 48);

export function printReceipt(t, settings) {
  const s = settings || session.me.settings;
  return printHtml(frameDoc(receiptHtml(t, s), s.paper_width));
}
