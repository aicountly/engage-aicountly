import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import clsx from 'clsx'
import api from '../../lib/api.js'
import PageHeader from '../../components/PageHeader.jsx'
import DataTable from '../../components/DataTable.jsx'
import Drawer from '../../components/Drawer.jsx'
import { ErrorNote, describeError } from '../../components/LicensingBits.jsx'
import { useAuth } from '../../lib/auth.jsx'
import { TONE_CLASSES } from '../../lib/licensing.js'
import { GIFT_PRESETS, GIFT_STATES, TOKEN_ADMIN, giftRetryLines, indianNumber, tokensFromText } from '../../lib/tokens.js'

const pickRows = (r) => r.data?.data?.items || r.data?.data || []

function GiftStateBadge({ state }) {
  const s = GIFT_STATES[state] || { label: state, tone: 'neutral' }
  return <span className={clsx('engage-pill', TONE_CLASSES[s.tone] || TONE_CLASSES.neutral)}>{s.label}</span>
}

/**
 * Credits → Gift credits (docs/TOKEN_CONVERSIONS.md §10.5).
 *
 * AI credits given free to a customer — for their whole workspace or for one of their companies. AI Pulse spends a
 * customer's paid credits first, then their gift credits, then the free daily quota. A gift is queued here and
 * delivered to AI Pulse within a minute by engage:token-grants-push; the table says when it has arrived.
 */
export default function GiftCredits() {
  const qc = useQueryClient()
  const { hasRole } = useAuth()
  const canGive = hasRole(TOKEN_ADMIN)
  const [giving, setGiving] = useState(false)
  const [error, setError] = useState(null)

  const gifts = useQuery({
    queryKey: ['gift-credits'],
    queryFn: () => api.get('/v1/gift-credits').then(pickRows),
    // While a gift is on its way, look again every 30 seconds so staff see it arrive.
    refetchInterval: (q) => ((q.state.data || []).some((g) => g.state === 'queued' || g.state === 'retrying') ? 30000 : false),
  })
  const requeue = useMutation({
    mutationFn: (id) => api.post(`/v1/gift-credits/${id}/requeue`).then((r) => r.data?.data),
    onSuccess: () => { setError(null); qc.invalidateQueries({ queryKey: ['gift-credits'] }) },
    onError: (e) => setError(describeError(e)),
  })

  return (
    <>
      <PageHeader
        title="Gift credits"
        subtitle="AI credits given free to a customer's workspace or one of their companies. Spent after their paid credits, before the free daily quota."
        actions={canGive ? <button className="engage-btn-primary" onClick={() => setGiving(true)}>+ Give credits</button> : null}
      />

      <ErrorNote error={error} />

      <DataTable
        loading={gifts.isLoading}
        rows={gifts.data || []}
        emptyMessage="No gift credits given yet."
        columns={[
          { key: 'created_at', header: 'Given', render: (g) => <div><div className="text-xs">{String(g.created_at || '').slice(0, 16).replace('T', ' ')}</div><div className="text-xs text-neutral-500">{g.created_by_email || ''}</div></div> },
          { key: 'holder', header: 'Account owner', render: (g) => <div><div className="font-medium">{g.holder_email || g.holder_name || '—'}</div><div className="text-xs text-neutral-500 font-mono">{g.holder_uuid}</div></div> },
          { key: 'scope', header: 'For', render: (g) => g.scope === 'company' ? <span className="text-xs">Company <span className="font-mono">{g.cmp_id}</span></span> : <span className="text-xs">Whole workspace</span> },
          { key: 'tokens', header: 'Tokens', align: 'right', render: (g) => <span className="font-medium">{indianNumber(g.tokens)}</span> },
          { key: 'reason', header: 'Reason', render: (g) => <span className="text-xs">{g.reason}</span> },
          { key: 'state', header: 'Status', render: (g) => <div>
            <GiftStateBadge state={g.state} />
            {giftRetryLines(g).map((line) => <div key={line} className="text-xs text-neutral-600 mt-0.5">{line}</div>)}
            {g.state === 'retrying' || g.state === 'stopped' ? <div className="text-xs text-neutral-500 mt-0.5" title={g.last_error || ''}>Last error: {(g.last_error || '').slice(0, 80)}</div> : null}
          </div> },
          ...(canGive ? [{ key: 'actions', header: '', align: 'right', render: (g) => g.state === 'stopped' ? (
            <button className="engage-btn-secondary text-xs" disabled={requeue.isPending} onClick={() => requeue.mutate(g.id)}>Retry</button>
          ) : null }] : []),
        ]}
      />
      <p className="mt-2 text-xs text-neutral-500">
        Queued gifts reach AI Pulse within a minute. If Pulse refuses or cannot be reached the gift is retried, less often
        each time (1, 2, 4, 8 … minutes, then about every 4 hours); the Status column shows the failed tries, the last try
        and the next one, in IST. After about a day of failures it stops and can be sent again with Retry once the cause
        is fixed. This page refreshes itself every 30 seconds while a gift is on its way.
      </p>

      {giving ? <GiveCreditsDrawer open onClose={() => setGiving(false)} onGiven={() => { setGiving(false); qc.invalidateQueries({ queryKey: ['gift-credits'] }) }} /> : null}
    </>
  )
}

function GiveCreditsDrawer({ open, onClose, onGiven }) {
  const [f, setF] = useState({ holderQ: '', holder_uuid: '', scope: 'workspace', cmp_id: '', tokens: '', reason: '' })
  const [error, setError] = useState(null)
  const set = (patch) => setF((x) => ({ ...x, ...patch }))

  const holders = useQuery({
    queryKey: ['holders', f.holderQ],
    enabled: open && f.holderQ.trim().length >= 2,
    queryFn: () => api.get('/v1/holders', { params: { q: f.holderQ.trim() } }).then(pickRows),
  })
  const known = (holders.data || []).find((h) => h.holder_uuid === f.holder_uuid.trim())

  const tokens = tokensFromText(f.tokens)
  const cmpOk = f.scope === 'workspace' || /^[1-9]\d{0,17}$/.test(f.cmp_id.trim())
  const valid = /^[A-Za-z0-9._:-]{1,64}$/.test(f.holder_uuid.trim()) && tokens !== null && tokens >= 1 && tokens <= 100000000000
    && cmpOk && f.reason.trim().length >= 3 && f.reason.trim().length <= 500

  const give = useMutation({
    mutationFn: () => api.post('/v1/gift-credits', {
      holder_uuid: f.holder_uuid.trim(),
      tokens,
      scope: f.scope,
      ...(f.scope === 'company' ? { cmp_id: f.cmp_id.trim() } : {}),
      reason: f.reason.trim(),
    }).then((r) => r.data?.data),
    onSuccess: (d) => { setError(null); onGiven(d) },
    onError: (e) => setError(describeError(e)),
  })

  const who = known ? (known.email || known.name || known.holder_uuid) : f.holder_uuid.trim()
  const forWhat = f.scope === 'company' ? `company ${f.cmp_id.trim()}` : 'their whole workspace (every company they own)'
  const confirmAndGive = () => {
    if (window.confirm(`Give ${indianNumber(tokens)} gift tokens to ${who}, for ${forWhat}?\n\nReason shown to the customer: ${f.reason.trim()}\n\nThey reach AI Pulse within a minute and cannot be taken back from here.`)) give.mutate()
  }

  return (
    <Drawer open={open} size="lg" title="Give gift credits" onClose={onClose}
      footer={<>
        <button className="engage-btn" onClick={onClose}>Cancel</button>
        <button className="engage-btn-primary" disabled={!valid || give.isPending} onClick={confirmAndGive}>{give.isPending ? 'Giving…' : 'Give credits'}</button>
      </>}>
      <ErrorNote error={error} />

      <div className="text-xs text-sky-900 bg-sky-50 border border-sky-200 rounded-md px-3 py-2">
        Credits belong to the <strong>account owner</strong> (the my.aicountly holder). Their staff use the owner&rsquo;s
        credits in the owner&rsquo;s companies, so for a company choose that company&rsquo;s owner, not an employee. AI Pulse
        spends paid credits first, then these gift credits, then the free daily quota.
      </div>

      <div>
        <div className="engage-label">Find the account owner (e-mail, name or my.aicountly uuid)</div>
        <input className="engage-input" placeholder="asha@example.com" value={f.holderQ} onChange={(e) => set({ holderQ: e.target.value })} />
        {(holders.data || []).length ? (
          <div className="mt-1 border border-neutral-200 rounded-md divide-y max-h-40 overflow-auto">
            {holders.data.map((h) => (
              <button type="button" key={h.holder_uuid} className={'w-full text-left px-2 py-1 text-sm hover:bg-neutral-50 ' + (h.holder_uuid === f.holder_uuid ? 'bg-aicountly-50' : '')} onClick={() => set({ holder_uuid: h.holder_uuid })}>
                <span className="font-mono text-xs">{h.holder_uuid}</span> · {h.email || '—'} {h.name ? `· ${h.name}` : ''}
              </button>
            ))}
          </div>
        ) : f.holderQ.trim().length >= 2 && holders.isFetched ? <div className="text-xs text-neutral-500 mt-1">No account owner found — Engage knows owners once they sign up. You can paste their uuid below.</div> : null}
      </div>
      <div><div className="engage-label">Account owner uuid</div>
        <input className="engage-input font-mono" value={f.holder_uuid} onChange={(e) => set({ holder_uuid: e.target.value })} />
      </div>
      {f.holder_uuid.trim() && !known ? <p className="text-xs text-amber-800">Not in Engage&rsquo;s list of owners: check the uuid with the customer before giving.</p> : null}

      <div>
        <div className="engage-label">Credits for</div>
        <div className="flex flex-col gap-1 text-sm">
          <label className="flex items-center gap-2"><input type="radio" checked={f.scope === 'workspace'} onChange={() => set({ scope: 'workspace', cmp_id: '' })} /> Their workspace (all their companies)</label>
          <label className="flex items-center gap-2"><input type="radio" checked={f.scope === 'company'} onChange={() => set({ scope: 'company' })} /> One company</label>
        </div>
      </div>
      {f.scope === 'company' ? (
        <div><div className="engage-label">Company id</div>
          <input className="engage-input font-mono" inputMode="numeric" value={f.cmp_id} onChange={(e) => set({ cmp_id: e.target.value })} placeholder="e.g. 4242" />
          <p className="text-xs text-neutral-500 mt-1">The Manage company id. Only AI used in that company spends these credits.</p>
        </div>
      ) : null}

      <div>
        <div className="engage-label">Tokens</div>
        <input className="engage-input" inputMode="numeric" value={f.tokens} onChange={(e) => set({ tokens: e.target.value })} placeholder="10,00,000" />
        <div className="flex gap-1.5 mt-1">
          {GIFT_PRESETS.map((n) => <button type="button" key={n} className="engage-btn-secondary text-xs" onClick={() => set({ tokens: indianNumber(n) })}>{indianNumber(n)}</button>)}
        </div>
        {f.tokens !== '' ? <p className="text-xs text-neutral-500 mt-1">{tokens !== null ? <>That is <strong>{indianNumber(tokens)}</strong> tokens.</> : 'Type a whole number of tokens.'}</p> : null}
      </div>

      <div><div className="engage-label">Reason (the customer sees this on their statement)</div>
        <textarea className="engage-input" rows={3} maxLength={500} value={f.reason} onChange={(e) => set({ reason: e.target.value })} placeholder="Until online payment is live" />
      </div>
    </Drawer>
  )
}
