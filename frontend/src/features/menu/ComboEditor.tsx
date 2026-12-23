import { useCallback, useState } from 'react'
import { api, apiPage } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import type { ComboGroup, MenuItem } from '../../shared/types'
import { Button, FormError, Input, MoneyInput, Select, Toggle } from '../../shared/ui'
import { markMenuForbidden, ruleText } from './menuShared'

/** M10d d4.10: "Combo" toggle and combo group editor (docs/m10d-spec.md d4). Groups save in one PUT that replaces all. */
type DraftChoice = { item_variant_id: string; price_delta: string; is_default: boolean }
type DraftGroup = { key: string; id?: string; name: string; min_select: string; max_select: string; choices: DraftChoice[] }

const toDraft = (gs: ComboGroup[] = []): DraftGroup[] => gs.map((g) => ({
  key: g.id, id: g.id, name: g.name, min_select: String(g.min_select), max_select: String(g.max_select),
  choices: g.choices.map((c) => ({ item_variant_id: c.item_variant_id, price_delta: c.price_delta, is_default: c.is_default })),
}))

const label = (c: { name: string; variant_name: string }) => (c.variant_name === 'Regular' ? c.name : `${c.name} (${c.variant_name})`)

export default function ComboEditor({ item, canEdit, reload }: { item: MenuItem; canEdit: boolean; reload: () => void }) {
  const isCombo = item.kind === 'combo'
  const kindSubmit = useSubmit(markMenuForbidden)
  const saveSubmit = useSubmit(markMenuForbidden)
  const [groups, setGroups] = useState(() => toDraft(item.combo_groups))
  const [saved, setSaved] = useState(false)
  const candidates = useLoad(useCallback(() => (canEdit && isCombo
    ? apiPage<MenuItem>('/menu-items', { query: { business_id: item.business_id, per_page: 100 } }).then((r) => r.items.filter((i) => i.id !== item.id && i.kind !== 'combo' && !i.archived_at))
    : Promise.resolve([] as MenuItem[])), [canEdit, isCombo, item.business_id, item.id]))
  const options = (candidates.data ?? []).flatMap((i) => i.variants.filter((v) => v.is_active).map((v) => ({ id: v.id, text: label({ name: i.name, variant_name: v.name }) })))
  const nameOf = (vid: string) => options.find((o) => o.id === vid)?.text
    ?? (item.combo_groups ?? []).flatMap((g) => g.choices).map((c) => (c.item_variant_id === vid ? label(c) : null)).find(Boolean) ?? 'Unknown item'

  const setKind = async (on: boolean) => {
    if (await kindSubmit.run(() => api(`/menu-items/${item.id}`, { method: 'PATCH', body: { kind: on ? 'combo' : 'item' } }))) reload()
  }
  const edit = (key: string, f: (g: DraftGroup) => DraftGroup) => { setSaved(false); setGroups((gs) => gs.map((g) => (g.key === key ? f(g) : g))) }
  const save = async () => {
    const body = { groups: groups.map((g) => ({ ...(g.id ? { id: g.id } : {}), name: g.name.trim(), min_select: Number(g.min_select), max_select: Number(g.max_select), choices: g.choices })) }
    if (await saveSubmit.run(() => api(`/menu-items/${item.id}/combo-groups`, { method: 'PUT', body }))) { setSaved(true); reload() }
  }
  const fieldErr = (path: string) => saveSubmit.fields[path]?.[0]

  if (!canEdit) {
    if (!isCombo) return <p className="text-sm text-slate-600">Not a combo.</p>
    return (
      <ul className="space-y-3 text-sm">
        {(item.combo_groups ?? []).map((g) => (
          <li key={g.id}><p className="font-medium">{g.name} <span className="font-normal text-slate-500">· {ruleText(g)}</span></p>
            <ul className="pl-4 text-slate-700">{g.choices.map((c) => <li key={c.item_variant_id}>{label(c)}{Number(c.price_delta) > 0 && ` + ${formatRs(c.price_delta)}`}{c.is_default && ' (default)'}</li>)}</ul>
          </li>
        ))}
        {!item.combo_groups?.length && <li className="text-slate-600">No groups yet.</li>}
      </ul>
    )
  }

  return (
    <div className="space-y-4">
      <FormError error={kindSubmit.error} />
      <Toggle checked={isCombo} disabled={kindSubmit.busy} onChange={(on) => void setKind(on)} label="Combo (a set of items sold together at the combo price)" />
      {isCombo && (
        <>
          <FormError error={saveSubmit.error} />
          {saved && !saveSubmit.error && <p className="text-sm text-emerald-700" role="status">Combo groups saved.</p>}
          {candidates.error && <p className="text-sm text-red-700">Couldn’t load items to choose from.</p>}
          {groups.map((g, gi) => (
            <fieldset key={g.key} className="space-y-2 rounded-md border border-slate-200 p-3">
              <div className="flex flex-wrap items-end gap-2">
                <label className="flex-1 text-sm">Group name<Input value={g.name} maxLength={100} placeholder="e.g. Main" onChange={(e) => edit(g.key, (x) => ({ ...x, name: e.target.value }))} /></label>
                <label className="w-20 text-sm">Min<Input inputMode="numeric" value={g.min_select} onChange={(e) => edit(g.key, (x) => ({ ...x, min_select: e.target.value.replace(/\D/g, '') }))} /></label>
                <label className="w-20 text-sm">Max<Input inputMode="numeric" value={g.max_select} onChange={(e) => edit(g.key, (x) => ({ ...x, max_select: e.target.value.replace(/\D/g, '') }))} /></label>
                <Button variant="secondary" onClick={() => { setSaved(false); setGroups((gs) => gs.filter((x) => x.key !== g.key)) }}>Remove group</Button>
              </div>
              {(fieldErr(`groups.${gi}.name`) || fieldErr(`groups.${gi}.min_select`) || fieldErr(`groups.${gi}.max_select`) || fieldErr(`groups.${gi}.choices`)) && (
                <p className="text-sm text-red-700">{fieldErr(`groups.${gi}.name`) ?? fieldErr(`groups.${gi}.min_select`) ?? fieldErr(`groups.${gi}.max_select`) ?? fieldErr(`groups.${gi}.choices`)}</p>
              )}
              <ul className="space-y-1">
                {g.choices.map((c, ci) => (
                  <li key={c.item_variant_id} className="flex flex-wrap items-center gap-2 text-sm">
                    <span className="flex-1">{nameOf(c.item_variant_id)}</span>
                    <span className="w-32"><MoneyInput aria-label={`Extra price for ${nameOf(c.item_variant_id)}`} value={c.price_delta}
                      onChange={(e) => edit(g.key, (x) => ({ ...x, choices: x.choices.map((y, j) => (j === ci ? { ...y, price_delta: e.target.value } : y)) }))} /></span>
                    <Toggle checked={c.is_default} label="Default" onChange={(on) => edit(g.key, (x) => ({ ...x, choices: x.choices.map((y, j) => (j === ci ? { ...y, is_default: on } : y)) }))} />
                    <button type="button" className="px-2 text-slate-500 hover:text-slate-900" aria-label={`Remove ${nameOf(c.item_variant_id)}`}
                      onClick={() => edit(g.key, (x) => ({ ...x, choices: x.choices.filter((_, j) => j !== ci) }))}>×</button>
                    {fieldErr(`groups.${gi}.choices.${ci}.price_delta`) && <span className="w-full text-red-700">{fieldErr(`groups.${gi}.choices.${ci}.price_delta`)}</span>}
                  </li>
                ))}
              </ul>
              <Select aria-label={`Add a choice to ${g.name || 'this group'}`} value="" disabled={candidates.loading}
                onChange={(e) => { const vid = e.target.value; if (vid) edit(g.key, (x) => ({ ...x, choices: [...x.choices, { item_variant_id: vid, price_delta: '0.00', is_default: false }] })) }}>
                <option value="">{candidates.loading ? 'Loading items…' : '+ Add a choice'}</option>
                {options.filter((o) => !g.choices.some((c) => c.item_variant_id === o.id)).map((o) => <option key={o.id} value={o.id}>{o.text}</option>)}
              </Select>
            </fieldset>
          ))}
          {!groups.length && <p className="text-sm text-slate-600">No groups yet. Add one, e.g. “Main” and “Drink”.</p>}
          <div className="flex justify-between gap-2">
            <Button variant="secondary" onClick={() => { setSaved(false); setGroups((gs) => [...gs, { key: crypto.randomUUID(), name: '', min_select: '1', max_select: '1', choices: [] }]) }}>Add group</Button>
            <Button disabled={saveSubmit.busy} onClick={() => void save()}>{saveSubmit.busy ? 'Saving…' : 'Save combo groups'}</Button>
          </div>
        </>
      )}
    </div>
  )
}
