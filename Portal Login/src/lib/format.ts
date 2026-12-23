// Display helpers. All API times are UTC; they are shown in the business's
// time zone (NEXT_PUBLIC_TIMEZONE, default Asia/Makassar = WITA).

export const TIME_ZONE = process.env.NEXT_PUBLIC_TIMEZONE || "Asia/Makassar";

const dateTimeFormat = new Intl.DateTimeFormat("id-ID", {
  timeZone: TIME_ZONE,
  day: "numeric",
  month: "short",
  year: "numeric",
  hour: "2-digit",
  minute: "2-digit",
  timeZoneName: "short",
});

const dateFormat = new Intl.DateTimeFormat("id-ID", {
  timeZone: TIME_ZONE,
  day: "numeric",
  month: "short",
  year: "numeric",
});

const longDateFormat = new Intl.DateTimeFormat("id-ID", {
  timeZone: TIME_ZONE,
  weekday: "long",
  day: "numeric",
  month: "long",
  year: "numeric",
});

const relativeFormat = new Intl.RelativeTimeFormat("id-ID", { numeric: "auto" });

export function formatDateTime(iso: string | null | undefined): string {
  return iso ? dateTimeFormat.format(new Date(iso)) : "—";
}

export function formatDate(iso: string | null | undefined): string {
  return iso ? dateFormat.format(new Date(iso)) : "—";
}

export function formatLongDate(date: Date): string {
  return longDateFormat.format(date);
}

export function formatRelative(iso: string | null | undefined, now: Date): string {
  if (!iso) return "Belum pernah";
  const seconds = Math.round((new Date(iso).getTime() - now.getTime()) / 1000);
  const abs = Math.abs(seconds);
  if (abs < 60) return "Baru saja";
  if (abs < 3600) return relativeFormat.format(Math.round(seconds / 60), "minute");
  if (abs < 86400) return relativeFormat.format(Math.round(seconds / 3600), "hour");
  if (abs < 86400 * 30) return relativeFormat.format(Math.round(seconds / 86400), "day");
  return formatDate(iso);
}

export function firstName(fullName: string): string {
  return fullName.trim().split(/\s+/)[0] ?? fullName;
}

export function initials(fullName: string): string {
  const parts = fullName.trim().split(/\s+/).filter(Boolean);
  const letters = (parts[0]?.[0] ?? "") + (parts.length > 1 ? parts[parts.length - 1][0] : "");
  return letters.toUpperCase() || "?";
}

/** "Budi Santoso <budi@x.com>" → "Budi Santoso" */
export function nameFromLabel(label: string | null | undefined): string {
  if (!label) return "Sistem";
  return label.replace(/\s*<[^>]*>\s*$/, "").trim() || label;
}
