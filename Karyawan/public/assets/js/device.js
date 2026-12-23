// Which kind of device is this? Only used for attendance, which is meant for a phone or a tablet.
// A browser can always pretend to be something else, so this is a rule of use, not a security control:
// the place check and the selfie stay the proof. The server checks the same rule (src/Core/Device.php).
import { html } from './lib.js';
import { Icon } from './ui.js';

export const MOBILE_ONLY = 'Absensi hanya dapat diakses melalui HP atau tablet. Silakan buka halaman ini dari perangkat mobile.';

/** 'phone' | 'tablet' | null (computer). Never decided by the width of the window alone. */
export function detectDevice(nav = navigator, media = (q) => window.matchMedia(q).matches) {
  const ua = nav.userAgent || '';
  const touch = nav.maxTouchPoints || 0;
  if (/iPad|Tablet|Silk\/|Kindle/i.test(ua)) return 'tablet';
  if (/iPhone|iPod|Opera Mini/i.test(ua) || nav.userAgentData?.mobile === true) return 'phone';
  if (/Android|HarmonyOS/i.test(ua)) return /Mobile/i.test(ua) ? 'phone' : 'tablet';
  if (/Mobile/i.test(ua)) return 'phone';
  // An iPad calls itself a Mac; no Mac has a touch screen.
  if (/Macintosh/i.test(ua) && touch > 1) return 'tablet';
  // An Android phone or tablet that asked for the "desktop site".
  if (/Linux|X11/i.test(ua) && !/CrOS/i.test(ua) && touch > 1 && media('(pointer: coarse)') && !media('(any-pointer: fine)')) return 'tablet';
  // Windows tablet used with the fingers only: no mouse, no touchpad. A laptop with a touch screen is a computer.
  if (/Windows|CrOS/i.test(ua) && touch > 1 && media('(pointer: coarse)') && !media('(any-pointer: fine)') && !media('(any-hover: hover)')) return 'tablet';
  return null;
}

export function MobileOnly({ page }) {
  return html`<div class=${'mobile-only' + (page ? ' card' : '')} role="note"><span class="mo-dot"><${Icon} name="phone" /></span><p>${MOBILE_ONLY}</p></div>`;
}
