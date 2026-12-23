// End-to-end test: the real portal + the real API + a real database + a Clerk
// DEVELOPMENT instance, driven through a real browser. See tests/e2e/README.md.
// Never point this at production: it creates users and changes passwords.
import { mkdirSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { chromium } from "playwright-core";

const BASE = (process.env.E2E_BASE_URL || "http://localhost:3000").replace(/\/+$/, "");
const publishable = process.env.NEXT_PUBLIC_CLERK_PUBLISHABLE_KEY ?? "";
const secret = process.env.CLERK_SECRET_KEY ?? "";
if (!publishable.startsWith("pk_test_") || !secret.startsWith("sk_test_")) {
  console.error("Butuh kunci Clerk DEVELOPMENT (pk_test_ dan sk_test_) di environment. Jangan pakai kunci production.");
  process.exit(2);
}
const keys = {
  secret,
  issuer: "https://" + Buffer.from(publishable.slice("pk_test_".length), "base64").toString("utf8").replace(/\$$/, ""),
};
const PASSWORD = process.env.E2E_OWNER_PASSWORD || "VanDamik-Uji-2026!";
const NEW_PASSWORD = "VanDamik-Baru-2026!";
const STAFF_PASSWORD = "Staff-Uji-2026!";
const OWNER = process.env.E2E_OWNER_EMAIL || "owner+clerk_test@example.com";
const STAFF = `budi+clerk_test${Date.now() % 100000}@example.com`;
const SHOTS = fileURLToPath(new URL("../../test-results/e2e-shots/", import.meta.url));
mkdirSync(SHOTS, { recursive: true });

const results = [];
function check(ok, name, detail = "") {
  results.push({ ok, name, detail });
  console.log(`${ok ? "  PASS" : "  FAIL"}  ${name}${detail && !ok ? " — " + detail : ""}`);
}
const section = (title) => console.log(`\n== ${title} ==`);

async function clerkApi(method, path, body) {
  const res = await fetch("https://api.clerk.com/v1" + path, {
    method,
    headers: { Authorization: `Bearer ${keys.secret}`, "Content-Type": "application/json" },
    body: body ? JSON.stringify(body) : undefined,
  });
  return { status: res.status, json: await res.json().catch(() => null) };
}

async function shot(page, name) {
  await page.screenshot({ path: `${SHOTS}${name}.png`, fullPage: true });
}

async function noHorizontalScroll(page) {
  return page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1);
}

async function logoLoaded(page) {
  return page.evaluate(() => {
    const img = document.querySelector('img[alt="Van Damik"]');
    return Boolean(img && img.complete && img.naturalWidth > 0);
  });
}

/** Signs in through the custom form; handles Clerk's new-device code (424242 for +clerk_test). */
async function signIn(page, email, password) {
  await page.goto(BASE + "/masuk");
  await page.getByLabel("Email", { exact: true }).fill(email);
  await page.getByLabel("Password", { exact: true }).fill(password);
  await page.getByRole("button", { name: "Masuk", exact: true }).click();
  const outcome = await Promise.race([
    page.waitForURL(/\/dashboard/, { timeout: 30000 }).then(() => "dashboard"),
    page.getByLabel("Kode verifikasi").waitFor({ timeout: 30000 }).then(() => "code"),
    page.locator("form [role=alert]").first().waitFor({ timeout: 30000 }).then(() => "error"),
  ]).catch(() => "timeout");
  if (outcome === "code") {
    await page.getByLabel("Kode verifikasi").fill("424242");
    await page.getByRole("button", { name: "Verifikasi" }).click();
    const afterCode = await Promise.race([
      page.waitForURL(/\/dashboard/, { timeout: 30000 }).then(() => "dashboard (dengan kode verifikasi perangkat baru)"),
      page.locator("form [role=alert]").first().waitFor({ timeout: 30000 }).then(() => "error"),
    ]).catch(() => "timeout");
    return afterCode;
  }
  return outcome;
}

// The forgot-password test changes the owner's password; start every run from the known one.
const ownerLookup = await clerkApi("GET", `/users?email_address=${encodeURIComponent(OWNER)}`);
const ownerClerkId = Array.isArray(ownerLookup.json) ? ownerLookup.json[0]?.id : undefined;
if (ownerClerkId) {
  const reset = await clerkApi("PATCH", `/users/${ownerClerkId}`, { password: PASSWORD, skip_password_checks: true, sign_out_of_other_sessions: true });
  console.log("Password Owner uji dikembalikan:", reset.status);
} else {
  const created = await clerkApi("POST", "/users", { email_address: [OWNER], password: PASSWORD, first_name: "Adithya", last_name: "Owner", skip_password_checks: true });
  console.log("Owner uji dibuat di Clerk:", created.status);
}

const browser = await chromium.launch({ channel: process.env.E2E_BROWSER_CHANNEL || "msedge", headless: true });

// Clerk Testing Token: lets automated tests pass Clerk's bot protection on this
// temporary dev instance — the same situation as production with bot
// protection switched off (sign-up there is invitation-only).
const testingToken = (await clerkApi("POST", "/testing_tokens")).json?.token;
const fapiHost = new URL(keys.issuer).host;
const rawNewContext = browser.newContext.bind(browser);
browser.newContext = async (options) => {
  const context = await rawNewContext(options);
  if (testingToken) {
    await context.route(`https://${fapiHost}/v1/**`, async (route) => {
      // Page navigations (e.g. the invitation link redirect) must pass through untouched.
      if (route.request().isNavigationRequest()) return route.continue();
      const url = new URL(route.request().url());
      url.searchParams.set("__clerk_testing_token", testingToken);
      try {
        const response = await route.fetch({ url: url.toString() });
        const json = await response.json().catch(() => null);
        if (json?.response?.captcha_bypass === false) json.response.captcha_bypass = true;
        if (json?.client?.captcha_bypass === false) json.client.captcha_bypass = true;
        await (json ? route.fulfill({ response, json }) : route.fulfill({ response }));
      } catch {
        await route.continue({ url: url.toString() });
      }
    });
  }
  return context;
};
console.log(testingToken ? "Clerk testing token aktif (tanpa CAPTCHA)" : "PERINGATAN: testing token tidak didapat");
const desktop = { viewport: { width: 1366, height: 860 }, locale: "id-ID" };
const tablet = { viewport: { width: 820, height: 1180 }, locale: "id-ID" };
const phone = { viewport: { width: 390, height: 844 }, locale: "id-ID", isMobile: true, hasTouch: true, deviceScaleFactor: 2 };

try {
  // ---------------------------------------------------------------------------
  section("Halaman login & proteksi dashboard");
  const anon = await browser.newContext(desktop);
  const anonPage = await anon.newPage();
  const t0 = Date.now();
  await anonPage.goto(BASE + "/dashboard");
  await anonPage.waitForURL(/\/masuk/, { timeout: 30000 }).catch(() => {});
  check(anonPage.url().includes("/masuk"), "Dashboard tanpa login dialihkan ke /masuk", anonPage.url());
  await anonPage.getByRole("heading", { name: "Welcome to Van Damik OS" }).waitFor();
  check(true, `Halaman login tampil (${Date.now() - t0} ms termasuk redirect)`);
  check(await logoLoaded(anonPage), "Logo resmi tampil di halaman login");
  check(await anonPage.getByText("Masuk untuk mengakses aplikasi operasional Anda.").isVisible(), "Deskripsi login sesuai");
  const pw = anonPage.getByLabel("Password", { exact: true });
  await pw.fill("rahasia");
  await anonPage.getByRole("button", { name: "Tampilkan password" }).click();
  check((await pw.getAttribute("type")) === "text", "Tombol tampilkan password bekerja");
  await anonPage.getByRole("button", { name: "Sembunyikan password" }).click();
  check((await pw.getAttribute("type")) === "password", "Tombol sembunyikan password bekerja");
  check(await anonPage.getByRole("link", { name: "Lupa password?" }).isVisible(), "Link lupa password tersedia");
  await pw.fill("");
  await shot(anonPage, "01-login-desktop");
  const status = await anonPage.request.get(BASE + "/api/health");
  const health = await status.json();
  check(health.api === "ok" && health.clerk === "configured", "Health portal: API & Clerk terhubung", JSON.stringify(health));

  for (const [label, options] of [["tablet", tablet], ["hp", phone]]) {
    const ctx = await browser.newContext(options);
    const p = await ctx.newPage();
    await p.goto(BASE + "/masuk");
    await p.getByRole("heading", { name: "Welcome to Van Damik OS" }).waitFor();
    check(await noHorizontalScroll(p), `Login ${label}: tanpa horizontal scroll`);
    await shot(p, `02-login-${label}`);
    await ctx.close();
  }

  // ---------------------------------------------------------------------------
  section("Login gagal");
  await anonPage.getByLabel("Email", { exact: true }).fill(OWNER);
  await anonPage.getByLabel("Password", { exact: true }).fill("password-salah-123");
  await anonPage.getByRole("button", { name: "Masuk", exact: true }).click();
  const wrong = anonPage.locator("form [role=alert]").first();
  await wrong.waitFor({ timeout: 30000 });
  const wrongText = await wrong.innerText();
  check(/password salah/i.test(wrongText), "Password salah → pesan jelas", wrongText);
  check(anonPage.url().includes("/masuk"), "Tetap di halaman login");
  await shot(anonPage, "03-login-gagal");

  await anonPage.goto(BASE + "/masuk");
  await anonPage.getByLabel("Email", { exact: true }).fill("tidak.ada+clerk_test@example.com");
  await anonPage.getByLabel("Password", { exact: true }).fill("apa-saja-123");
  await anonPage.getByRole("button", { name: "Masuk", exact: true }).click();
  const unknown = anonPage.locator("form [role=alert]").first();
  await unknown.waitFor({ timeout: 30000 });
  const unknownText = await unknown.innerText();
  check(/belum terdaftar|tidak/i.test(unknownText), "Email tidak terdaftar → pesan jelas", unknownText);
  await anon.close();

  // ---------------------------------------------------------------------------
  section("Login Owner pertama");
  const ownerCtx = await browser.newContext(desktop);
  const owner = await ownerCtx.newPage();
  const how = await signIn(owner, OWNER, PASSWORD);
  check(how.startsWith("dashboard"), `Login Owner berhasil: ${how}`, how);
  await owner.getByRole("heading", { name: /Selamat datang, Adithya/ }).waitFor({ timeout: 30000 });
  check(true, "Sapaan “Selamat datang, Adithya” tampil");
  const cards = owner.locator("article");
  await cards.first().waitFor();
  check((await cards.count()) === 5, "Owner melihat 5 kartu aplikasi", String(await cards.count()));
  check((await owner.getByText("Segera Hadir").count()) >= 5, "Aplikasi tanpa URL berstatus “Segera Hadir” (tanpa tombol palsu)");
  check((await owner.locator('a[href^="/buka/"]').count()) === 0, "Tidak ada link Buka Aplikasi untuk modul yang belum aktif");
  check(await logoLoaded(owner), "Logo tampil di sidebar/dashboard");
  check(await noHorizontalScroll(owner), "Dashboard desktop: tanpa horizontal scroll");
  await shot(owner, "04-dashboard-owner-desktop");

  await owner.reload();
  await owner.getByRole("heading", { name: /Selamat datang/ }).waitFor({ timeout: 30000 });
  check(owner.url().includes("/dashboard"), "Sesi tetap valid setelah refresh");

  // ---------------------------------------------------------------------------
  section("Pengaturan modul (Owner)");
  await owner.goto(BASE + "/modul");
  const posCard = owner.locator("details", { hasText: "Van Damik POS" });
  await posCard.locator("summary").click();
  await posCard.getByLabel("URL aplikasi").fill("http://contoh.test");
  await posCard.getByLabel("Status").selectOption("active");
  await posCard.getByRole("button", { name: "Simpan Pengaturan" }).click();
  await owner.getByText(/wajib diawali https/i).first().waitFor({ timeout: 20000 }).then(() => check(true, "URL http:// ditolak dengan pesan jelas")).catch(() => check(false, "URL http:// ditolak dengan pesan jelas"));
  await posCard.getByLabel("URL aplikasi").fill("https://example.com/pos");
  await posCard.getByRole("button", { name: "Simpan Pengaturan" }).click();
  await owner.getByText("Pengaturan modul disimpan.").waitFor({ timeout: 20000 }).then(() => check(true, "URL POS disimpan & modul diaktifkan")).catch(() => check(false, "URL POS disimpan & modul diaktifkan"));
  await shot(owner, "05-pengaturan-modul");

  await owner.goto(BASE + "/dashboard");
  const openPos = owner.locator('a[href="/buka/pos"]');
  await openPos.waitFor({ timeout: 20000 });
  check(await openPos.isVisible(), "Kartu POS kini punya tombol “Buka Aplikasi”");
  const launch = await owner.request.get(BASE + "/buka/pos", { maxRedirects: 0 });
  check(launch.status() === 303 && launch.headers().location === "https://example.com/pos", "Buka POS → server memeriksa izin lalu mengarahkan ke URL modul", `${launch.status()} ${launch.headers().location}`);

  // ---------------------------------------------------------------------------
  section("Undang Staff → aktivasi lewat link undangan Clerk");
  await owner.goto(BASE + "/pengguna/undang");
  await owner.getByLabel("Email").fill(STAFF);
  await owner.getByLabel("Nama lengkap").fill("Budi Santoso");
  await owner.getByLabel(/Jabatan/).fill("Kasir");
  await owner.getByText("Staff", { exact: true }).click();
  await owner.locator('input[name="modules"][value="pos"]').check();
  await owner.locator('input[name="modules"][value="stock_input"]').check();
  await shot(owner, "06-undang-pengguna");
  await owner.getByRole("button", { name: "Kirim Undangan" }).click();
  await owner.waitForURL(/\/pengguna\/\d+\?baru=invited/, { timeout: 30000 }).catch(() => {});
  check(/\/pengguna\/\d+\?baru=invited/.test(owner.url()), "Undangan terkirim, diarahkan ke detail pengguna", owner.url());
  const staffDetailUrl = owner.url().split("?")[0];
  await owner.getByText("Undangan terkirim").waitFor();
  await shot(owner, "07-detail-pengguna-diundang");

  const invitations = await clerkApi("GET", `/invitations?status=pending&query=${encodeURIComponent(STAFF)}`);
  const invitation = (invitations.json?.data ?? invitations.json ?? []).find?.((inv) => inv.email_address === STAFF);
  check(Boolean(invitation), "Clerk benar-benar membuat undangan untuk email Staff");
  check(Boolean(invitation?.url), "Undangan Clerk berisi link aktivasi", JSON.stringify(Object.keys(invitation ?? {})));

  const staffCtx = await browser.newContext(phone);
  const staff = await staffCtx.newPage();
  if (invitation?.url) {
    await staff.goto(invitation.url);
    await staff.waitForURL(/\/aktivasi-akun/, { timeout: 30000 }).catch(() => {});
    check(staff.url().includes("/aktivasi-akun") && staff.url().includes("__clerk_ticket"), "Link undangan membuka halaman Aktivasi Akun portal", staff.url().slice(0, 80));
    await staff.getByLabel("Buat password", { exact: true }).fill(STAFF_PASSWORD);
    await staff.getByLabel("Ulangi password", { exact: true }).fill(STAFF_PASSWORD);
    await shot(staff, "08-aktivasi-akun-hp");
    await staff.getByRole("button", { name: "Aktifkan akun" }).click();
    await staff.waitForURL(/\/dashboard/, { timeout: 40000 }).catch(() => {});
    check(staff.url().includes("/dashboard"), "Staff membuat password sendiri dan langsung masuk", staff.url());
  }
  await staff.getByRole("heading", { name: /Selamat datang, Budi/ }).waitFor({ timeout: 30000 });
  const staffCards = staff.locator("article");
  await staffCards.first().waitFor();
  const staffTitles = await staffCards.locator("h3").allInnerTexts();
  check(staffTitles.length === 2 && staffTitles.includes("Van Damik POS") && staffTitles.includes("Van Damik Stock Input"), "Staff hanya melihat aplikasi yang diberikan (POS & Stock Input)", staffTitles.join(", "));
  check(await noHorizontalScroll(staff), "Dashboard HP: tanpa horizontal scroll");
  await shot(staff, "09-dashboard-staff-hp");
  await staff.getByRole("button", { name: "Buka menu" }).click();
  await staff.getByRole("dialog", { name: "Menu navigasi" }).waitFor();
  const staffNav = await staff.getByRole("dialog", { name: "Menu navigasi" }).getByRole("link").allInnerTexts();
  check(!staffNav.some((t) => /Manajemen Pengguna|Log Aktivitas/.test(t)), "Menu Staff tidak berisi menu admin", staffNav.join(", "));
  await shot(staff, "10-menu-hp");
  await staff.keyboard.press("Escape");

  await staff.goto(BASE + "/pengguna");
  await staff.getByText("Anda tidak memiliki akses").waitFor({ timeout: 30000 }).then(() => check(true, "Staff membuka /pengguna langsung → ditolak")).catch(() => check(false, "Staff membuka /pengguna langsung → ditolak"));
  const deniedLaunch = await staff.request.get(BASE + "/buka/cashflow", { maxRedirects: 0 });
  check((deniedLaunch.headers().location ?? "").includes("pesan=akses-ditolak"), "Staff membuka Cashflow lewat URL langsung → ditolak server", deniedLaunch.headers().location);
  const staffLaunch = await staff.request.get(BASE + "/buka/pos", { maxRedirects: 0 });
  check(staffLaunch.headers().location === "https://example.com/pos", "Staff yang diberi akses POS bisa membuka POS");

  // ---------------------------------------------------------------------------
  section("Cabut izin → berlaku di permintaan berikutnya");
  await owner.goto(staffDetailUrl);
  await owner.getByRole("switch", { name: "Akses Van Damik POS" }).click();
  await owner.getByRole("button", { name: "Simpan Hak Akses" }).click();
  await owner.getByText("Hak akses disimpan dan langsung berlaku.").waitFor({ timeout: 20000 }).then(() => check(true, "Owner mencabut akses POS milik Staff")).catch(() => check(false, "Owner mencabut akses POS milik Staff"));
  await shot(owner, "11-atur-hak-akses");
  const afterRevoke = await staff.request.get(BASE + "/buka/pos", { maxRedirects: 0 });
  check((afterRevoke.headers().location ?? "").includes("akses-ditolak"), "Klik POS berikutnya langsung ditolak", afterRevoke.headers().location);
  await staff.goto(BASE + "/dashboard");
  await staff.locator("article").first().waitFor();
  const remaining = await staff.locator("article h3").allInnerTexts();
  check(remaining.length === 1 && remaining[0] === "Van Damik Stock Input", "Kartu POS hilang dari dashboard Staff", remaining.join(", "));

  // ---------------------------------------------------------------------------
  section("Nonaktifkan pengguna");
  await owner.goto(staffDetailUrl);
  await owner.getByRole("button", { name: "Nonaktifkan Pengguna" }).click();
  await owner.getByRole("button", { name: "Ya, nonaktifkan" }).click();
  await owner.getByText(/Pengguna dinonaktifkan/).waitFor({ timeout: 20000 }).then(() => check(true, "Owner menonaktifkan Staff")).catch(() => check(false, "Owner menonaktifkan Staff"));
  await staff.goto(BASE + "/dashboard");
  await staff.waitForLoadState("networkidle").catch(() => {});
  const blocked = staff.url().includes("/masuk") || (await staff.getByText(/dinonaktifkan|Akses ditolak/i).count()) > 0;
  check(blocked, "Staff nonaktif tidak bisa membuka portal lagi", staff.url());
  await shot(staff, "12-staff-nonaktif");
  const relogin = await browser.newContext(desktop);
  const reloginPage = await relogin.newPage();
  const reloginResult = await signIn(reloginPage, STAFF, STAFF_PASSWORD);
  const reloginAlert = reloginResult === "error" ? await reloginPage.locator("form [role=alert]").first().innerText() : reloginResult;
  check(reloginResult === "error" && /nonaktif|dikunci|tidak/i.test(reloginAlert), "Staff nonaktif ditolak saat login ulang", reloginAlert);
  await relogin.close();
  await owner.goto(staffDetailUrl);
  await owner.getByRole("button", { name: "Aktifkan Kembali" }).click();
  await owner.getByText("Pengguna diaktifkan kembali.").waitFor({ timeout: 20000 }).then(() => check(true, "Owner mengaktifkan kembali Staff")).catch(() => check(false, "Owner mengaktifkan kembali Staff"));

  // ---------------------------------------------------------------------------
  section("Halaman admin lain");
  await owner.goto(BASE + "/pengguna");
  await owner.getByText("Budi Santoso").waitFor({ timeout: 20000 });
  check(true, "Daftar pengguna menampilkan Staff baru");
  await owner.getByLabel("Cari pengguna").fill("budi");
  await owner.getByRole("button", { name: "Cari" }).click();
  await owner.waitForURL(/q=budi/);
  // Next.js keeps previously visited pages mounted but hidden (<Activity>), so count visible matches only.
  const visibleInContent = (text) => owner.locator("#konten").getByText(text).filter({ visible: true }).count();
  await owner.locator("#konten").getByText("Budi Santoso").filter({ visible: true }).first().waitFor({ timeout: 20000 }).catch(() => {});
  const budi = await visibleInContent("Budi Santoso");
  const adithya = await visibleInContent("Adithya Owner");
  check(budi === 1 && adithya === 0, "Pencarian pengguna bekerja", `Budi=${budi}, Adithya=${adithya}`);
  await shot(owner, "13-manajemen-pengguna");
  await owner.goto(BASE + "/log-aktivitas");
  await owner.getByText(/mencabut akses POS dari Budi Santoso/).waitFor({ timeout: 20000 }).then(() => check(true, "Log aktivitas mencatat pencabutan akses")).catch(() => check(false, "Log aktivitas mencatat pencabutan akses"));
  check((await owner.getByText(/masuk ke portal/).count()) > 0, "Log aktivitas mencatat login");
  await shot(owner, "14-log-aktivitas");
  await owner.goto(BASE + "/profil");
  await owner.getByRole("heading", { name: "Profil Saya" }).waitFor();
  check((await owner.getByText(OWNER).count()) > 0, "Halaman profil menampilkan email & role");
  await shot(owner, "15-profil");

  for (const [label, options] of [["tablet", tablet], ["hp", phone]]) {
    const ctx = await browser.newContext({ ...options, storageState: await ownerCtx.storageState() });
    const p = await ctx.newPage();
    for (const path of ["/dashboard", "/pengguna", "/modul", "/log-aktivitas", "/profil", staffDetailUrl.replace(BASE, "")]) {
      await p.goto(BASE + path);
      await p.locator("main h1, main h2").first().waitFor({ timeout: 30000 });
      await p.waitForLoadState("networkidle").catch(() => {});
      check(await noHorizontalScroll(p), `${label} ${path}: tanpa horizontal scroll`);
    }
    await shot(p, `16-detail-pengguna-${label}`);
    await ctx.close();
  }

  // ---------------------------------------------------------------------------
  section("Logout");
  await owner.goto(BASE + "/dashboard");
  await owner.getByRole("button", { name: /Menu akun/ }).click();
  await owner.getByRole("button", { name: "Keluar" }).click();
  await owner.waitForURL(/\/masuk/, { timeout: 30000 }).catch(() => {});
  check(owner.url().includes("/masuk"), "Logout mengarah ke halaman login", owner.url());
  await owner.goto(BASE + "/dashboard");
  await owner.waitForURL(/\/masuk/, { timeout: 30000 }).catch(() => {});
  check(owner.url().includes("/masuk"), "Setelah logout, dashboard tidak bisa dibuka");

  // ---------------------------------------------------------------------------
  section("Lupa password (alur resmi Clerk)");
  await owner.goto(BASE + "/lupa-password");
  await owner.getByLabel("Email").fill(OWNER);
  await owner.getByRole("button", { name: "Kirim kode reset" }).click();
  await owner.getByLabel("Kode dari email").waitFor({ timeout: 30000 }).then(() => check(true, "Kode reset dikirim Clerk")).catch(() => check(false, "Kode reset dikirim Clerk"));
  await owner.getByLabel("Kode dari email").fill("424242");
  await owner.getByLabel("Password baru", { exact: true }).fill(NEW_PASSWORD);
  await owner.getByLabel("Ulangi password baru", { exact: true }).fill(NEW_PASSWORD);
  await shot(owner, "17-lupa-password");
  await owner.getByRole("button", { name: "Simpan password baru" }).click();
  const resetOutcome = await Promise.race([
    owner.waitForURL(/\/dashboard/, { timeout: 30000 }).then(() => "dashboard"),
    owner.locator("form [role=alert]").first().waitFor({ timeout: 30000 }).then(async () => "alert: " + (await owner.locator("form [role=alert]").first().innerText())),
  ]).catch(() => "timeout");
  check(resetOutcome === "dashboard" || /berhasil diganti/.test(resetOutcome), "Password baru tersimpan lewat Clerk", resetOutcome);
  await ownerCtx.close();

  const verify = await browser.newContext(desktop);
  const verifyPage = await verify.newPage();
  const loginWithNew = await signIn(verifyPage, OWNER, NEW_PASSWORD);
  check(loginWithNew.startsWith("dashboard"), "Login dengan password baru berhasil", loginWithNew);
  await verify.close();
} catch (error) {
  check(false, "Skrip berhenti karena error", String(error?.stack ?? error).slice(0, 600));
} finally {
  await browser.close();
  const failed = results.filter((r) => !r.ok);
  console.log(`\n${"-".repeat(60)}\nHasil: ${results.length - failed.length} PASS, ${failed.length} FAIL`);
  for (const f of failed) console.log(`  ✗ ${f.name}${f.detail ? " — " + f.detail : ""}`);
  process.exit(failed.length ? 1 : 0);
}
