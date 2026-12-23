// /masuk, /lupa-password, /aktivasi-akun, /reset-password, /siapkan-owner — sign-in handled by the portal's own API.
// The password goes over HTTPS to the API, which keeps only a hash. The session lives in an HttpOnly cookie.
import { html, useState, useEffect, config, session, api, finishSignIn, signOut, errorFields, formatDateTime, ApiError } from '../lib.js';
import { Icon, Button, Field, Input, Alert } from '../ui.js';

const LOGO = '/assets/logo.png';
const MIN = config.password_min || 8;
const PASSWORD_HINT = `Minimal ${MIN} karakter. Paling mudah: beberapa kata yang Anda ingat, mis. “roti bakar pagi 25”.`;

export function AuthCard({ title, description, footer, children }) {
  return html`<main class="auth-page"><div class="auth-wrap">
    <div class="auth-card">
      <img class="auth-logo" src=${LOGO} alt="Van Damik" width="72" height="72" />
      <h1>${title}</h1>
      ${description ? html`<p class="auth-desc">${description}</p>` : null}
      <div class="auth-body">${children}</div>
    </div>
    ${footer ? html`<p class="auth-footer">${footer}</p>` : null}
  </div></main>`;
}

function PasswordInput({ label = 'Password', value, onInput, autocomplete, autofocus, id, error }) {
  const [show, setShow] = useState(false);
  return html`<${Field} label=${label} id=${id} error=${error}>
    <div class="input-group">
      <input id=${id} class=${'input' + (error ? ' invalid' : '')} type=${show ? 'text' : 'password'} value=${value} onInput=${(e) => onInput(e.currentTarget.value)} autocomplete=${autocomplete} autofocus=${autofocus} required maxlength="72" />
      <button type="button" class="addon" style="cursor:pointer" onClick=${() => setShow(!show)} aria-label=${show ? 'Sembunyikan password' : 'Tampilkan password'}><${Icon} name="eye" size="20" /></button>
    </div>
  <//>`;
}

/** Message for the top of a form; field problems are shown next to their field instead. */
function topMessage(err) {
  if (!err) return null;
  const fields = errorFields(err);
  return Object.keys(fields).length ? null : err.message;
}

// ================================================================ sign in

export function SignInPage() {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const fields = errorFields(err);

  const submit = async (e) => {
    e.preventDefault();
    setErr(null);
    if (!email.trim() || !password) { setErr(new ApiError(422, 'missing', 'Email dan password wajib diisi.')); return; }
    setBusy(true);
    try {
      await api('/v1/auth/login', { method: 'POST', body: { email: email.trim(), password } });
      await finishSignIn();
    } catch (e2) {
      setErr(e2);
      setPassword('');
      setBusy(false);
    }
  };

  return html`<${AuthCard} title="Welcome to Van Damik OS" description="Masuk untuk mengakses aplikasi operasional Anda."
      footer="Belum punya akun? Akun dibuat oleh Owner atau Admin usaha Anda.">
    <form onSubmit=${submit} class="stack" novalidate>
      ${topMessage(err) ? html`<${Alert} kind="danger">${topMessage(err)}<//>` : null}
      <${Field} label="Email" id="email" error=${fields.email}><input id="email" class="input" type="email" inputmode="email" autocomplete="username" placeholder="nama@usaha.com" value=${email} onInput=${(e) => setEmail(e.currentTarget.value)} autofocus required /><//>
      <div class="stack-sm">
        <div class="between"><label for="password" class="label">Password</label><a href="/lupa-password" class="link-btn">Lupa password?</a></div>
        <${PasswordInput} id="password" label="" value=${password} onInput=${setPassword} autocomplete="current-password" error=${fields.password} />
      </div>
      <${Button} kind="primary" size="lg" block loading=${busy} type="submit">${busy ? 'Sedang masuk…' : 'Masuk'}<//>
    </form>
  <//>`;
}

// ================================================================ forgot password

export function ForgotPasswordPage() {
  const [email, setEmail] = useState('');
  const [err, setErr] = useState(null);
  const [sent, setSent] = useState(false);
  const [busy, setBusy] = useState(false);

  if (!config.mail_enabled) {
    return html`<${AuthCard} title="Lupa password" description="Buat password baru untuk akun Van Damik OS Anda.">
      <div class="stack">
        <${Alert} kind="info"><b>Minta link reset ke Owner atau Admin.</b> Mereka bisa membuat link reset password dari menu Manajemen Pengguna, lalu mengirimkannya ke WhatsApp Anda.<//>
        <a class="btn btn-block" href="/masuk">Kembali ke halaman masuk</a>
      </div>
    <//>`;
  }

  const submit = async (e) => {
    e.preventDefault();
    setErr(null);
    if (!email.trim()) { setErr(new ApiError(422, 'missing', 'Masukkan email akun Anda.')); return; }
    setBusy(true);
    try {
      await api('/v1/auth/forgot', { method: 'POST', body: { email: email.trim() } });
      setSent(true);
    } catch (e2) { setErr(e2); }
    setBusy(false);
  };

  return html`<${AuthCard} title="Lupa password" description="Buat password baru untuk akun Van Damik OS Anda.">
    ${sent ? html`<div class="stack">
      <${Alert} kind="success"><b>Cek email Anda.</b> Jika ${email.trim()} terdaftar dan aktif, link untuk membuat password baru sudah dikirim (berlaku 1 jam). Cek juga folder Spam atau Promosi.<//>
      <p class="muted" style="font-size:14px">Tidak menerima email dalam beberapa menit? Minta Owner atau Admin membuat link reset password untuk Anda.</p>
      <a class="btn btn-block" href="/masuk">Kembali ke halaman masuk</a>
    </div>` : html`<form onSubmit=${submit} class="stack" novalidate>
      <div class="row" style="align-items:flex-start"><span class="icon-chip"><${Icon} name="lock" /></span><p class="muted" style="font-size:14px">Masukkan email akun Anda. Kami akan mengirim link untuk membuat password baru.</p></div>
      ${err ? html`<${Alert} kind="danger">${errorFields(err).email || err.message}<//>` : null}
      <${Field} label="Email" id="email"><input id="email" class="input" type="email" inputmode="email" autocomplete="username" placeholder="nama@usaha.com" value=${email} onInput=${(e) => setEmail(e.currentTarget.value)} autofocus required /><//>
      <${Button} kind="primary" size="lg" block loading=${busy} type="submit">${busy ? 'Mengirim…' : 'Kirim link reset'}<//>
      <p style="text-align:center;font-size:14px"><a href="/masuk" class="link-btn">Kembali ke halaman masuk</a></p>
    </form>`}
  <//>`;
}

// ================================================================ one-time links (activation, reset, first Owner)

const LINK_COPY = {
  activation: { title: 'Aktivasi akun', description: 'Selamat bergabung di Van Damik OS.', bad: 'Link aktivasi tidak valid' },
  password_reset: { title: 'Buat password baru', description: 'Untuk akun Van Damik OS Anda.', bad: 'Link reset password tidak valid' },
  owner_setup: { title: 'Siapkan akun Owner', description: 'Langkah pertama memakai Van Damik OS.', bad: 'Link penyiapan tidak valid' },
};

/** Loads what a one-time link is for, and shows the right message when it no longer works. */
function useLink(purpose, token) {
  const [state, setState] = useState({ loading: !!token, info: null, error: token ? null : new ApiError(404, 'link_invalid', '') });
  useEffect(() => {
    if (!token) return;
    api('/v1/auth/link', { query: { purpose, token } })
      .then((info) => setState({ loading: false, info, error: null }))
      .catch((error) => setState({ loading: false, info: null, error }));
  }, []);
  return state;
}

function LinkProblem({ purpose, error }) {
  const copy = LINK_COPY[purpose];
  const ownerExists = error?.code === 'owner_exists';
  return html`<${AuthCard} title=${copy.title} description=${copy.description}>
    <div class="stack">
      <${Alert} kind=${ownerExists ? 'info' : 'danger'}><b>${ownerExists ? 'Owner sudah dibuat.' : copy.bad + '.'}</b> ${ownerExists ? 'Silakan masuk dengan email dan password Owner.' : (error?.message || 'Link ini tidak lengkap. Buka lagi link yang Anda terima, atau minta Owner atau Admin membuat link baru.')}<//>
      <a class="btn btn-primary btn-block" href="/masuk">Ke halaman masuk</a>
    </div>
  <//>`;
}

function SignedInWarning({ purpose }) {
  const copy = LINK_COPY[purpose];
  return html`<${AuthCard} title=${copy.title} description=${copy.description}>
    <div class="stack">
      <${Alert} kind="warning"><b>Anda sedang masuk sebagai ${session.me.user.full_name}.</b> Keluar terlebih dahulu, lalu buka kembali link ini.<//>
      <${Button} block onClick=${async () => { const back = location.pathname + location.search; await signOut(); location.href = back; }}>Keluar lalu lanjutkan<//>
    </div>
  <//>`;
}

function PasswordPair({ password, setPassword, confirm, setConfirm, error, autofocus }) {
  return html`
    <${PasswordInput} id="password" label="Password baru" value=${password} onInput=${setPassword} autocomplete="new-password" autofocus=${autofocus} error=${error} />
    <${PasswordInput} id="confirm" label="Ulangi password" value=${confirm} onInput=${setConfirm} autocomplete="new-password" />
    <p class="subtle">${PASSWORD_HINT}</p>`;
}

function checkPair(password, confirm) {
  if (password.length < MIN) return `Password minimal ${MIN} karakter.`;
  if (password !== confirm) return 'Konfirmasi password belum sama.';
  return null;
}

export function ActivatePage({ query }) {
  const link = useLink('activation', query.token);
  const [name, setName] = useState(null);
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  if (session.me) return html`<${SignedInWarning} purpose="activation" />`;
  if (link.loading) return html`<${AuthCard} title="Aktivasi akun"><p class="muted" style="text-align:center;padding:24px 0">Memeriksa link aktivasi…</p><//>`;
  if (link.error) return html`<${LinkProblem} purpose="activation" error=${link.error} />`;
  const info = link.info;
  const fields = errorFields(err);
  const submit = async (e) => {
    e.preventDefault();
    setErr(null);
    const problem = checkPair(password, confirm);
    if (problem) { setErr(new ApiError(422, 'validation_failed', problem, { fields: { password: problem } })); return; }
    setBusy(true);
    try {
      await api('/v1/auth/activate', { method: 'POST', body: { token: query.token, password, full_name: (name ?? info.full_name).trim() } });
      await finishSignIn();
    } catch (e2) { setErr(e2); setBusy(false); }
  };
  return html`<${AuthCard} title="Aktivasi akun" description="Selamat bergabung di Van Damik OS.">
    <form onSubmit=${submit} class="stack" novalidate>
      <div class="row" style="align-items:flex-start"><span class="icon-chip"><${Icon} name="star" /></span>
        <p class="muted" style="font-size:14px">Akun <b>${info.email}</b> dibuat sebagai <b>${info.role}</b>. Buat password Anda — hak akses sudah diatur oleh Admin.</p></div>
      ${topMessage(err) ? html`<${Alert} kind="danger">${topMessage(err)}<//>` : null}
      <${Field} label="Nama lengkap" id="name" error=${fields.full_name}><${Input} id="name" value=${name ?? info.full_name} onInput=${setName} autocomplete="name" /><//>
      <${PasswordPair} password=${password} setPassword=${setPassword} confirm=${confirm} setConfirm=${setConfirm} error=${fields.password} />
      <${Button} kind="primary" size="lg" block loading=${busy} type="submit">${busy ? 'Mengaktifkan…' : 'Aktifkan akun'}<//>
      <p class="subtle" style="text-align:center">Link berlaku sampai ${formatDateTime(info.expires_at)}.</p>
    </form>
  <//>`;
}

export function ResetPasswordPage({ query }) {
  const link = useLink('password_reset', query.token);
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  if (session.me) return html`<${SignedInWarning} purpose="password_reset" />`;
  if (link.loading) return html`<${AuthCard} title="Buat password baru"><p class="muted" style="text-align:center;padding:24px 0">Memeriksa link…</p><//>`;
  if (link.error) return html`<${LinkProblem} purpose="password_reset" error=${link.error} />`;
  const fields = errorFields(err);
  const submit = async (e) => {
    e.preventDefault();
    setErr(null);
    const problem = checkPair(password, confirm);
    if (problem) { setErr(new ApiError(422, 'validation_failed', problem, { fields: { password: problem } })); return; }
    setBusy(true);
    try {
      await api('/v1/auth/reset', { method: 'POST', body: { token: query.token, password } });
      await finishSignIn();
    } catch (e2) { setErr(e2); setBusy(false); }
  };
  return html`<${AuthCard} title="Buat password baru" description=${'Untuk akun ' + link.info.email + '.'}>
    <form onSubmit=${submit} class="stack" novalidate>
      ${topMessage(err) ? html`<${Alert} kind="danger">${topMessage(err)}<//>` : null}
      <${PasswordPair} password=${password} setPassword=${setPassword} confirm=${confirm} setConfirm=${setConfirm} error=${fields.password} autofocus />
      <p class="subtle">Setelah disimpan, semua perangkat lain otomatis keluar.</p>
      <${Button} kind="primary" size="lg" block loading=${busy} type="submit">${busy ? 'Menyimpan…' : 'Simpan password baru'}<//>
    </form>
  <//>`;
}

export function SetupOwnerPage({ query }) {
  const link = useLink('owner_setup', query.token);
  const [f, setF] = useState({ email: '', full_name: '' });
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  if (session.me) return html`<${SignedInWarning} purpose="owner_setup" />`;
  if (link.loading) return html`<${AuthCard} title="Siapkan akun Owner"><p class="muted" style="text-align:center;padding:24px 0">Memeriksa link…</p><//>`;
  if (link.error) return html`<${LinkProblem} purpose="owner_setup" error=${link.error} />`;
  const fields = errorFields(err);
  const submit = async (e) => {
    e.preventDefault();
    setErr(null);
    const problem = checkPair(password, confirm);
    if (problem) { setErr(new ApiError(422, 'validation_failed', problem, { fields: { password: problem } })); return; }
    setBusy(true);
    try {
      await api('/v1/auth/setup-owner', { method: 'POST', body: { token: query.token, email: f.email.trim(), full_name: f.full_name.trim(), password } });
      await finishSignIn();
    } catch (e2) { setErr(e2); setBusy(false); }
  };
  return html`<${AuthCard} title="Siapkan akun Owner" description="Langkah pertama memakai Van Damik OS.">
    <form onSubmit=${submit} class="stack" novalidate>
      <div class="row" style="align-items:flex-start"><span class="icon-chip"><${Icon} name="shield" /></span>
        <p class="muted" style="font-size:14px">Akun ini menjadi <b>Owner</b> dengan akses penuh. Link ini hanya bisa dipakai sekali. Pengguna lain nanti Anda undang dari menu Manajemen Pengguna.</p></div>
      ${topMessage(err) ? html`<${Alert} kind="danger">${topMessage(err)}<//>` : null}
      <${Field} label="Email" id="email" error=${fields.email}><input id="email" class=${'input' + (fields.email ? ' invalid' : '')} type="email" inputmode="email" autocomplete="username" placeholder="nama@usaha.com" value=${f.email} onInput=${(e) => setF({ ...f, email: e.currentTarget.value })} autofocus required /><//>
      <${Field} label="Nama lengkap" id="name" error=${fields.full_name}><${Input} id="name" value=${f.full_name} onInput=${(v) => setF({ ...f, full_name: v })} autocomplete="name" invalid=${!!fields.full_name} /><//>
      <${PasswordPair} password=${password} setPassword=${setPassword} confirm=${confirm} setConfirm=${setConfirm} error=${fields.password} />
      <${Button} kind="primary" size="lg" block loading=${busy} type="submit">${busy ? 'Menyimpan…' : 'Buat akun Owner'}<//>
      <p class="subtle" style="text-align:center">Link berlaku sampai ${formatDateTime(link.info.expires_at)}.</p>
    </form>
  <//>`;
}

export { signOut };
