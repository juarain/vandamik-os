// Copies the shared design system and components to every app (there is no build step, so each app
// carries its own copy).  node shared/sync.mjs           copy
//                         node shared/sync.mjs --check   only report differences (exit 1)
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '..');
const modules = ['POS', 'Inventory-Purchase', 'Cashflow', 'Karyawan', 'Stock-Input', 'Panduan', 'Kontrak'].map((d) => path.join(d, 'public/assets'));
const portal = path.join('Portal Login', 'portal-web/public/assets');
const plan = [
  ['app.css', [...modules, portal].map((d) => path.join(d, 'app.css'))],
  ['js/kit.js', [...modules, portal].map((d) => path.join(d, 'js/kit.js'))],
  ['js/lib.js', modules.map((d) => path.join(d, 'js/lib.js'))],
  ['js/upload.js', modules.map((d) => path.join(d, 'js/upload.js'))],
  ['js/ui.js', modules.map((d) => path.join(d, 'js/ui.js'))],
];
// PHP helpers: the same file in every app, only the namespace differs.
const php = { POS: 'Pos', 'Inventory-Purchase': 'Inventory', Cashflow: 'Cashflow', Karyawan: 'Karyawan', 'Stock-Input': 'StockInput', Kontrak: 'Kontrak' };
const phpPlan = Object.entries(php).flatMap(([dir, ns]) => ['Outlet.php', 'Support.php'].map((f) => [`php/${f}`, path.join(dir, 'src/Core', f), ns]));
const check = process.argv.includes('--check');
let changed = 0;
for (const [src, targets, ns] of [...plan, ...phpPlan.map(([a, b, n]) => [a, [b], n])]) {
  let text = readFileSync(path.join(here, src), 'utf8');
  if (ns) text = text.replaceAll('VanDamik\\Shared\\', `VanDamik\\${ns}\\`);
  for (const t of targets) {
    const file = path.join(root, t);
    if (!existsSync(path.dirname(file))) continue;
    if (existsSync(file) && readFileSync(file, 'utf8') === text) continue;
    changed += 1;
    console.log((check ? 'beda: ' : 'salin: ') + t);
    if (!check) writeFileSync(file, text);
  }
}
console.log(changed ? `${changed} file ${check ? 'berbeda dari shared/' : 'diperbarui'}.` : 'Semua salinan sudah sama.');
if (check && changed) process.exit(1);
