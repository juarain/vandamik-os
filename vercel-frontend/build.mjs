// Builds the static frontends of Van Damik OS for Vercel (no framework, no build step in Vercel).
//
//   PROXY_SECRET=<rahasia> node vercel-frontend/build.mjs <outDir> [--stage]
//
// For every app it writes <outDir>/<project>/:
//   vercel.json   rewrites /api (or /v1) to the PHP backend on cPanel through the secret path
//                 /_vp/<PROXY_SECRET>/..., plus the same security headers the PHP shell sends
//   public/       index.html (rendered from the app's index.php) + assets/ copied from the repo
//
// vercel.json holds the secret, so <outDir> must NOT be inside this project folder, and only
// public/ is served (outputDirectory = "public"). See vercel-frontend/README.md.
import { mkdirSync, rmSync, cpSync, writeFileSync, existsSync, readdirSync, statSync } from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(here, '..');
const APPS = JSON.parse((await import('node:fs')).readFileSync(path.join(here, 'apps.json'), 'utf8'));

const out = process.argv[2];
const stage = process.argv.includes('--stage');
const secret = process.env.PROXY_SECRET || '';
if (!out) throw new Error('Pakai: node build.mjs <outDir> [--stage]');
if (path.resolve(out).startsWith(ROOT)) throw new Error('outDir tidak boleh di dalam folder proyek (vercel.json berisi rahasia).');
if (!/^[A-Za-z0-9_-]{24,128}$/.test(secret)) throw new Error('PROXY_SECRET harus 24–128 karakter A-Z a-z 0-9 _ -');

// Headers the PHP shells send (kept identical, so the move to Vercel does not weaken anything).
function shellHeaders(app) {
  const csp = [
    "default-src 'self'", "script-src 'self'", "connect-src 'self'",
    "img-src 'self' data: blob: https://res.cloudinary.com", "style-src 'self' 'unsafe-inline'",
    `frame-src ${app.frameSrc || "'self'"}`, "worker-src 'self' blob:", "font-src 'self' data:",
    "frame-ancestors 'none'", "base-uri 'self'", "form-action 'self'", "object-src 'none'",
  ].join('; ');
  return [
    { key: 'Content-Security-Policy', value: csp },
    { key: 'Cache-Control', value: app.shellCache || 'no-cache' },
    { key: 'X-Frame-Options', value: 'DENY' },
    { key: 'Permissions-Policy', value: app.permissions || 'camera=(), microphone=(), geolocation=(), payment=(), usb=()' },
  ];
}
const common = [
  { key: 'X-Content-Type-Options', value: 'nosniff' },
  { key: 'Referrer-Policy', value: 'strict-origin-when-cross-origin' },
  { key: 'Strict-Transport-Security', value: 'max-age=31536000' },
];

for (const app of APPS) {
  const origin = stage ? app.stageOrigin : app.origin;
  const dir = path.join(out, app.project);
  rmSync(dir, { recursive: true, force: true });
  mkdirSync(path.join(dir, 'public'), { recursive: true });

  // 1. static files from the repo (never PHP, .htaccess or uploads)
  const pub = path.join(ROOT, app.dir, 'public');
  cpSync(path.join(pub, 'assets'), path.join(dir, 'public', 'assets'), { recursive: true });
  for (const f of readdirSync(pub)) {
    const p = path.join(pub, f);
    if (statSync(p).isFile() && /\.(png|ico|svg|webp|txt)$/.test(f)) cpSync(p, path.join(dir, 'public', f));
  }

  // 2. index.html = the shell rendered by the app's own index.php (PHP CLI; header() calls are ignored)
  let html = execFileSync('php', ['-d', 'display_errors=0', 'index.php'], { cwd: pub, encoding: 'utf8' });
  if (!html.includes('<div id="app">')) throw new Error(`${app.project}: index.php tidak menghasilkan shell`);
  if (app.configFromHealth) {
    // The Portal shell carries one server setting (is e-mail set up?). Take it from the live API.
    const h = await (await fetch(`https://${app.configFromHealth}/v1/health`)).json();
    if (!h.ok) throw new Error(`${app.project}: health ${app.configFromHealth} gagal`);
    html = html.replace('"mail_enabled":false', `"mail_enabled":${h.data.mail === 'configured'}`);
  }
  writeFileSync(path.join(dir, 'public', 'index.html'), html);

  // Extra shells for one part of the address, e.g. /kontrak/... = the page of a candidate (no login).
  const pages = Object.entries(app.pages || {});
  for (const [, file] of pages) {
    const page = execFileSync('php', ['-d', 'display_errors=0', file], { cwd: pub, encoding: 'utf8' });
    if (!page.includes('<div id="app">')) throw new Error(`${app.project}: ${file} tidak menghasilkan shell`);
    writeFileSync(path.join(dir, 'public', file.replace('.php', '.html')), page);
  }

  // 3. vercel.json
  const rewrites = app.proxy.map((p) => ({ source: `/${p}/:path*`, destination: `https://${origin}/_vp/${secret}/${p}/:path*` }));
  for (const p of app.passthrough || []) rewrites.push({ source: `/${p}/:path*`, destination: `https://${origin}/${p}/:path*` });
  for (const [part, file] of pages) rewrites.push({ source: `/${part}/:path*`, destination: '/' + file.replace('.php', '.html') });
  rewrites.push({ source: `/((?!${[...app.proxy, ...(app.passthrough || []), 'assets'].join('/|')}/).*)`, destination: '/index.html' });
  const shell = shellHeaders(app);
  const config = {
    $schema: 'https://openapi.vercel.sh/vercel.json',
    framework: null,
    buildCommand: '',
    installCommand: '',
    outputDirectory: 'public',
    cleanUrls: false,
    trailingSlash: false,
    regions: ['sin1'],
    rewrites,
    headers: [
      { source: '/(.*)', headers: common },
      { source: '/', headers: shell },
      { source: '/index.html', headers: shell },
      { source: `/((?!${[...app.proxy, ...(app.passthrough || []), 'assets'].join('/|')}/).*)`, headers: shell },
      { source: '/assets/(.*)', headers: [{ key: 'Cache-Control', value: 'no-cache' }] },
    ],
  };
  writeFileSync(path.join(dir, 'vercel.json'), JSON.stringify(config, null, 2));
  const n = (d) => readdirSync(d, { withFileTypes: true }).reduce((s, e) => s + (e.isDirectory() ? n(path.join(d, e.name)) : 1), 0);
  console.log(`${app.project}: ${n(path.join(dir, 'public'))} file, backend ${origin}`);
}
if (!existsSync(out)) throw new Error('build gagal');
