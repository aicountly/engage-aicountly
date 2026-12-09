// Token conversion rates (docs/TOKEN_CONVERSIONS.md). Role gates mirror server-php Routes.php —
// the API enforces the same sets, these only decide what is worth rendering.
export const TOKEN_VIEW = ['super_admin', 'sales_manager', 'seller_manager']
export const TOKEN_ADMIN = ['super_admin', 'sales_manager']

export const RATE_STATUSES = ['draft', 'active', 'retired']
export const RATE_TONES = { draft: 'warning', active: 'success', retired: 'neutral' }

export const ONE_X = 10000

/** 250000 → "25x", 15000 → "1.5x". Mirrors TokenRateCard::describe so both sides read alike. */
export function multiplierText(bp) {
  if (bp === null || bp === undefined || bp === '') return ''
  const n = Number(bp)
  if (!Number.isFinite(n)) return ''
  if (n % ONE_X === 0) return `${n / ONE_X}x`
  return `${String(Number((n / ONE_X).toFixed(4)))}x`
}

/** "25" → 250000. Staff type a multiplier; the API stores basis points. */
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

export const TIER_LABELS = { low: 'Low — economical', medium: 'Medium — general purpose', high: 'High — frontier / reasoning' }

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
