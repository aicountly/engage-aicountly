// Token conversion rates (docs/TOKEN_CONVERSIONS.md). Role gates mirror server-php Routes.php —
// the API enforces the same sets, these only decide what is worth rendering.
export const TOKEN_VIEW = ['super_admin', 'sales_manager', 'seller_manager']
export const TOKEN_ADMIN = ['super_admin', 'sales_manager']

export const RATE_STATUSES = ['draft', 'active', 'retired']
export const RATE_TONES = { draft: 'warning', active: 'success', retired: 'neutral' }

export const ONE_X = 10000

/** 25000 → "2.5x", 1000 → "0.1x". Mirrors TokenRateCard::describe so both sides read alike. */
export function multiplierText(bp) {
  if (bp === null || bp === undefined || bp === '') return ''
  const n = Number(bp)
  if (!Number.isFinite(n)) return ''
  if (n % ONE_X === 0) return `${n / ONE_X}x`
  return `${String(Number((n / ONE_X).toFixed(4)))}x`
}

/** "2.5" → 25000. Staff type a multiplier; the API stores basis points. */
export function bpFromMultiplier(value) {
  const n = Number(value)
  return Number.isFinite(n) ? Math.round(n * ONE_X) : null
}

/** Where a model's multiplier came from, in words a human can act on. */
export function sourceText(source) {
  if (!source) return ''
  if (source === 'model') return 'Rate set for this model'
  if (source === 'provider') return 'Provider default'
  if (source === 'unclassified') return 'No rate, no tier — charged at the fallback'
  if (source.startsWith('tier:')) return `No rate — ${source.slice(5)} tier fallback`
  return source
}

/** Console's tiers, cheapest first, with what each weighs unless Pricing & fallbacks says otherwise. */
export const TIERS = ['low', 'medium', 'high', 'ultra']
export const TIER_DEFAULT_BP = { low: 1000, medium: 10000, high: 25000, ultra: 100000 }
export const TIER_LABELS = {
  low: 'Low — economical', medium: 'Medium — general purpose', high: 'High — frontier / reasoning', ultra: 'Ultra — the largest models',
}

/** Rupees from paise, for display only. */
export function rupees(paise) {
  const n = Number(paise)
  return Number.isFinite(n) ? (n / 100).toLocaleString('en-IN', { style: 'currency', currency: 'INR' }) : ''
}

// Gift credits (docs/TOKEN_CONVERSIONS.md §10.5): AI credits given free to a customer's workspace or one company.
// AI Pulse spends them after paid credits and before the free daily quota.
export const GIFT_STATES = {
  queued: { label: 'Queued', tone: 'info' },
  retrying: { label: 'Retrying', tone: 'warning' },
  delivered: { label: 'Delivered', tone: 'success' },
  stopped: { label: 'Stopped', tone: 'danger' },
}

const IST = { timeZone: 'Asia/Kolkata' }

/** "9 Dec, 11:22 am" in IST; the date is left out when it is today (in IST). */
export function istTime(iso, now = new Date()) {
  const d = new Date(iso)
  if (!iso || Number.isNaN(d.getTime())) return ''
  const time = d.toLocaleTimeString('en-IN', { ...IST, hour: 'numeric', minute: '2-digit', hour12: true })
  const day = (x) => x.toLocaleDateString('en-IN', { ...IST, day: 'numeric', month: 'short' })
  return day(d) === day(now) ? time : `${day(d)}, ${time}`
}

/** "in 3 min", "in 1 h 20 min", or "due now" for a time already past (the job runs every minute). */
export function fromNow(iso, now = new Date()) {
  const ms = new Date(iso).getTime() - now.getTime()
  if (!Number.isFinite(ms)) return ''
  if (ms <= 60000) return 'due now'
  const min = Math.round(ms / 60000)
  if (min < 60) return `in ${min} min`
  const h = Math.floor(min / 60)
  return min % 60 ? `in ${h} h ${min % 60} min` : `in ${h} h`
}

/**
 * The lines under a gift's status that say how its delivery is going, all times in IST:
 * retrying → "3 tries failed since 11:06 am" · "Last try 11:14 am · next try 11:22 am (in 3 min)";
 * stopped → "Stopped after 12 tries; failing since 9 Dec, 11:06 am" · "Last try …".
 */
export function giftRetryLines(g, now = new Date()) {
  const n = Number(g.attempts) || 0
  const tries = `${n} ${n === 1 ? 'try' : 'tries'}`
  const lines = []
  if (g.state === 'retrying') {
    if (g.failing_since) lines.push(`${tries} failed since ${istTime(g.failing_since, now)} IST`)
    const parts = []
    if (g.last_attempt_at) parts.push(`Last try ${istTime(g.last_attempt_at, now)}`)
    if (g.next_attempt_at) parts.push(`next try ${istTime(g.next_attempt_at, now)} (${fromNow(g.next_attempt_at, now)})`)
    if (parts.length) lines.push(parts.join(' · '))
  } else if (g.state === 'stopped') {
    lines.push(`Stopped after ${tries}${g.failing_since ? `; failing since ${istTime(g.failing_since, now)} IST` : ''}`)
    if (g.last_attempt_at) lines.push(`Last try ${istTime(g.last_attempt_at, now)} · no more tries until Retry`)
  } else if (g.state === 'queued' && g.next_attempt_at) {
    lines.push(`First try ${fromNow(g.next_attempt_at, now) === 'due now' ? 'within a minute' : fromNow(g.next_attempt_at, now)}`)
  }
  return lines
}

/** A few common gifts, in tokens. */
export const GIFT_PRESETS = [100000, 1000000, 10000000]

/** 1000000 → "10,00,000" (Indian grouping, as staff and customers read it). */
export function indianNumber(n) {
  const v = Number(n)
  return Number.isFinite(v) ? v.toLocaleString('en-IN') : ''
}

/** "10,00,000" / "1 000 000" → 1000000; anything that is not a whole number → null. */
export function tokensFromText(text) {
  const s = String(text ?? '').replace(/[\s,_]/g, '')
  return /^\d{1,12}$/.test(s) ? Number(s) : null
}
