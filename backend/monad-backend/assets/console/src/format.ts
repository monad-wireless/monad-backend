// Every clock in the console is the stored instant shown in MONAD_ADMIN_TIMEZONE, 24-hour,
// with the zone abbreviation, as on the classic pages. Never the browser's own zone.
import { config } from './api'

const zone = () => config.timezone

const stamp = new Map<string, Intl.DateTimeFormat>()
function fmt(key: string, opts: Intl.DateTimeFormatOptions): Intl.DateTimeFormat {
  let f = stamp.get(key)
  if (!f) {
    f = new Intl.DateTimeFormat('en-GB', { timeZone: zone(), hourCycle: 'h23', ...opts })
    stamp.set(key, f)
  }
  return f
}

function parts(d: Date, f: Intl.DateTimeFormat): Record<string, string> {
  return Object.fromEntries(f.formatToParts(d).map((p) => [p.type, p.value]))
}

/** 2026-12-10 19:56 CET */
export function clock(iso: string | null | undefined, seconds = false): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return iso
  const p = parts(d, fmt('full', {
    year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', timeZoneName: 'short',
  }))
  return `${p.year}-${p.month}-${p.day} ${p.hour}:${p.minute}${seconds ? ':' + p.second : ''} ${p.timeZoneName ?? ''}`.trim()
}

/** 19:56 */
export function time(iso: string | null | undefined): string {
  if (!iso) return '—'
  const p = parts(new Date(iso), fmt('time', { hour: '2-digit', minute: '2-digit' }))
  return `${p.hour}:${p.minute}`
}

/** "3 min ago", "in 2 d" — always next to an absolute clock in a title attribute. */
export function ago(iso: string | null | undefined, now = Date.now()): string {
  if (!iso) return '—'
  const s = Math.round((now - new Date(iso).getTime()) / 1000)
  const a = Math.abs(s)
  const v = a < 60 ? `${a} s` : a < 3600 ? `${Math.round(a / 60)} min` : a < 86400 ? `${Math.round(a / 3600)} h` : `${Math.round(a / 86400)} d`
  return s >= 0 ? `${v} ago` : `in ${v}`
}

export function duration(seconds: number | null | undefined): string {
  if (seconds == null) return '—'
  const s = Math.round(seconds)
  if (s < 60) return `${s} s`
  const m = Math.floor(s / 60)
  return m < 60 ? `${m} min ${s % 60} s` : `${Math.floor(m / 60)} h ${m % 60} min`
}

export function bytes(n: number | null | undefined): string {
  if (n == null) return '—'
  const u = ['B', 'kB', 'MB', 'GB', 'TB']
  let i = 0
  let v = n
  while (v >= 1000 && i < u.length - 1) { v /= 1000; i++ }
  return `${v.toFixed(i === 0 ? 0 : 1)} ${u[i]}`
}

export function words(s: string | null | undefined): string {
  return (s ?? '').replace(/_/g, ' ')
}
