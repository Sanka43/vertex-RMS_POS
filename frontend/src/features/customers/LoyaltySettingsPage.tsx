import { useCallback, useState } from 'react'
import { api } from '../../shared/api'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Button, Card, Field, FormError, Input, MoneyInput, Notice, PageHeader, Status, Toggle } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import type { LoyaltyProgram, LoyaltyTier } from './customersShared'

/** /admin/loyalty (m12-spec §a decision 2): programme rules and tiers. Saving replaces all tiers. */
export default function LoyaltySettingsPage() {
  const loaded = useLoad(useCallback(() => api<LoyaltyProgram>('/loyalty/program'), []))
  return (
    <div>
      <PageHeader title="Loyalty programme" />
      {loaded.data ? <ProgramForm key={loaded.data.business_id} program={loaded.data} onSaved={loaded.reload} /> : <Status loading={loaded.loading} error={loaded.error} onRetry={loaded.reload} />}
    </div>
  )
}

function ProgramForm({ program, onSaved }: { program: LoyaltyProgram; onSaved: () => void }) {
  const { can } = useAuth()
  const editable = can('loyalty.manage')
  const [p, setP] = useState(program)
  const [saved, setSaved] = useState(false)
  const { busy, error, fields, run } = useSubmit()
  const set = <K extends keyof LoyaltyProgram>(k: K, v: LoyaltyProgram[K]) => { setSaved(false); setP((x) => ({ ...x, [k]: v })) }
  const setTier = (i: number, patch: Partial<LoyaltyTier>) => set('tiers', p.tiers.map((t, j) => (j === i ? { ...t, ...patch } : t)))
  const err = (k: string) => fields[k]

  async function save() {
    const body = { ...p, min_redeem_points: Number(p.min_redeem_points), tiers: p.tiers.map(({ name, min_spend, multiplier }) => ({ name: name.trim(), min_spend, multiplier })) }
    if (await run(() => api('/loyalty/program', { method: 'PUT', body }))) { setSaved(true); onSaved() }
  }

  return (
    <div className="max-w-3xl">
      {saved && <Notice tone="success">Loyalty programme saved.</Notice>}
      {!editable && <Notice>You can view these settings. Changing them needs the loyalty manage permission.</Notice>}
      <FormError error={error} />
      <Card title="Rules">
        <fieldset disabled={!editable} className="grid gap-3 sm:grid-cols-2">
          <div className="sm:col-span-2"><Toggle label="Programme is on" checked={p.is_enabled} onChange={(v) => set('is_enabled', v)} /></div>
          <Field label="Spend for 1 point (LKR)" error={err('earn_per_lkr')}><MoneyInput value={p.earn_per_lkr} onChange={(e) => set('earn_per_lkr', e.target.value)} /></Field>
          <Field label="Value of 1 point (LKR)" error={err('point_value_lkr')}><MoneyInput value={p.point_value_lkr} onChange={(e) => set('point_value_lkr', e.target.value)} /></Field>
          <Field label="Most of a bill payable with points (%)" error={err('max_redeem_percent')}><Input inputMode="decimal" value={p.max_redeem_percent} onChange={(e) => set('max_redeem_percent', e.target.value)} /></Field>
          <Field label="Minimum balance to redeem (points)" error={err('min_redeem_points')}><Input inputMode="numeric" value={String(p.min_redeem_points)} onChange={(e) => set('min_redeem_points', Number(e.target.value.replace(/\D/g, '')))} /></Field>
        </fieldset>
        <p className="mt-2 text-xs text-slate-500">Points are earned on the paid total after discounts, rounded down, once per order.</p>
      </Card>
      <Card title="Tiers">
        <p className="mb-2 text-xs text-slate-500">A customer's tier comes from their spend over the last 12 months. The multiplier (1–10) applies to points earned.</p>
        {p.tiers.length === 0 && <p className="text-sm text-slate-500">No tiers. Everyone earns at the base rate.</p>}
        <fieldset disabled={!editable} className="space-y-2">
          {p.tiers.map((t, i) => (
            <div key={t.id ?? `new-${i}`} className="grid items-end gap-2 sm:grid-cols-[1fr_10rem_7rem_auto]">
              <Field label="Name" error={err(`tiers.${i}.name`)}><Input maxLength={40} value={t.name} onChange={(e) => setTier(i, { name: e.target.value })} /></Field>
              <Field label="12-month spend from" error={err(`tiers.${i}.min_spend`)}><MoneyInput value={t.min_spend} onChange={(e) => setTier(i, { min_spend: e.target.value })} /></Field>
              <Field label="Multiplier" error={err(`tiers.${i}.multiplier`)}><Input inputMode="decimal" value={t.multiplier} onChange={(e) => setTier(i, { multiplier: e.target.value })} /></Field>
              <Button variant="danger" aria-label={`Remove tier ${t.name}`} onClick={() => set('tiers', p.tiers.filter((_, j) => j !== i))}>Remove</Button>
            </div>
          ))}
          {p.tiers.length < 10 && <Button variant="secondary" onClick={() => set('tiers', [...p.tiers, { name: '', min_spend: '0', multiplier: '1' }])}>Add tier</Button>}
        </fieldset>
      </Card>
      {editable && <Button disabled={busy} onClick={() => void save()}>{busy ? 'Saving…' : 'Save'}</Button>}
    </div>
  )
}
