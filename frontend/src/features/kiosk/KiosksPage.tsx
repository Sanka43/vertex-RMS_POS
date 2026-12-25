import { useCallback, useState } from 'react'
import { api } from '../../shared/api'
import { formatDateTime } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Card, ConfirmModal, Field, FormError, Input, Modal, Notice, PageHeader, Select, Status } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import { useInventoryBranch } from '../inventory/inventoryShared'

/** m13-spec §c staff API shapes. The device token is never listed; pairing returns it once. */
type Kiosk = { id: string; kiosk_code: string; name: string; status: 'active' | 'disabled'; paired: boolean; paired_at: string | null; last_seen_at: string | null }
type KioskSettings = { configured?: boolean; send_to_kitchen: 'on_payment' | 'on_place'; unpaid_timeout_min: number }

/** /admin/kiosks (m13-spec §c decisions 1, 4): kiosks per branch, pairing, branch kiosk settings. */
export default function KiosksPage() {
  const { me } = useAuth()
  const { branches, branchId, setBranchId } = useInventoryBranch('kiosk.manage')
  const list = useLoad(useCallback(() => (branchId ? api<Kiosk[]>(`/branches/${branchId}/kiosks`) : Promise.resolve([] as Kiosk[])), [branchId]))
  const [modal, setModal] = useState<null | 'new' | { edit: Kiosk } | { pair: Kiosk }>(null)
  const [paired, setPaired] = useState<{ kiosk: Kiosk; token: string } | null>(null)
  const done = () => { setModal(null); list.reload() }
  const rows = list.data ?? []

  return (
    <div>
      <PageHeader title="Kiosks">{branchId && <Button onClick={() => setModal('new')}>Add kiosk</Button>}</PageHeader>
      {branches.length > 1 && <div className="mb-3 w-56"><Field label="Branch"><Select value={branchId} onChange={(e) => setBranchId(e.target.value)}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field></div>}
      <Card title="Devices">
        <Status loading={list.loading} error={list.error} empty={!list.loading && !rows.length} onRetry={list.reload} />
        {rows.length > 0 && (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead><tr className="border-b text-left text-slate-500"><th className="py-2">Code</th><th>Name</th><th>Status</th><th>Paired</th><th>Last seen</th><th /></tr></thead>
              <tbody>
                {rows.map((k) => (
                  <tr key={k.id} className="border-b last:border-0">
                    <td className="py-2 font-mono">{k.kiosk_code}</td>
                    <td>{k.name}</td>
                    <td><Badge tone={k.status === 'active' ? 'green' : 'grey'}>{k.status === 'active' ? 'Active' : 'Disabled'}</Badge></td>
                    <td>{k.paired ? (k.paired_at ? formatDateTime(k.paired_at) : 'Yes') : <span className="text-slate-500">Not paired</span>}</td>
                    <td>{k.last_seen_at ? formatDateTime(k.last_seen_at) : '—'}</td>
                    <td className="text-right">
                      <span className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setModal({ edit: k })}>Edit</Button>
                        <Button variant="secondary" disabled={k.status !== 'active'} onClick={() => setModal({ pair: k })}>{k.paired ? 'Re-pair' : 'Pair'}</Button>
                      </span>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
      {branchId && <SettingsForm key={branchId} branchId={branchId} />}
      {(modal === 'new' || (modal && typeof modal === 'object' && 'edit' in modal)) && <KioskForm branchId={branchId} k={modal === 'new' ? null : modal.edit} onClose={() => setModal(null)} onDone={done} />}
      {modal && typeof modal === 'object' && 'pair' in modal && <PairModal branchId={branchId} k={modal.pair} onClose={() => setModal(null)} onPaired={(token) => { setPaired({ kiosk: modal.pair, token }); done() }} />}
      {paired && <TokenModal tenant={me?.tenant.slug ?? ''} kiosk={paired.kiosk} token={paired.token} onClose={() => setPaired(null)} />}
    </div>
  )
}

function KioskForm({ branchId, k, onClose, onDone }: { branchId: string; k: Kiosk | null; onClose: () => void; onDone: () => void }) {
  const [f, setF] = useState({ kiosk_code: k?.kiosk_code ?? '', name: k?.name ?? '', status: k?.status ?? 'active' })
  const s = useSubmit()
  const codeOk = /^[A-Za-z0-9-]{1,20}$/.test(f.kiosk_code)
  const save = () => s.run(async () => {
    await api(k ? `/branches/${branchId}/kiosks/${k.id}` : `/branches/${branchId}/kiosks`, { method: k ? 'PATCH' : 'POST', body: k ? { name: f.name.trim(), status: f.status } : { kiosk_code: f.kiosk_code.trim(), name: f.name.trim() } })
    onDone()
  })
  return (
    <Modal title={k ? `Edit kiosk ${k.kiosk_code}` : 'Add kiosk'} onClose={onClose}>
      <div className="space-y-3">
        {!k && <Field label="Code (letters, numbers and -)" error={s.fields.kiosk_code}><Input maxLength={20} value={f.kiosk_code} onChange={(e) => setF({ ...f, kiosk_code: e.target.value })} placeholder="K1" /></Field>}
        <Field label="Name" error={s.fields.name}><Input maxLength={120} value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} placeholder="Front door kiosk" /></Field>
        {k && <Field label="Status" error={s.fields.status}><Select value={f.status} onChange={(e) => setF({ ...f, status: e.target.value as Kiosk['status'] })}><option value="active">Active</option><option value="disabled">Disabled (the device stops at once)</option></Select></Field>}
        <FormError error={s.error} />
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={onClose}>Cancel</Button><Button disabled={s.busy || !f.name.trim() || (!k && !codeOk)} onClick={() => void save()}>Save</Button></div>
      </div>
    </Modal>
  )
}

function PairModal({ branchId, k, onClose, onPaired }: { branchId: string; k: Kiosk; onClose: () => void; onPaired: (token: string) => void }) {
  const s = useSubmit()
  return (
    <ConfirmModal title={`${k.paired ? 'Re-pair' : 'Pair'} ${k.name}`} danger={k.paired} confirmLabel={k.paired ? 'Re-pair' : 'Pair'} busy={s.busy} error={s.error} onClose={onClose}
      body={<p>{k.paired ? 'The device paired now stops working until it is set up with the new code.' : 'You get a setup code to enter on the kiosk device.'} The code is shown once.</p>}
      onConfirm={() => void s.run(async () => {
        const r = await api<{ device_token: string }>(`/branches/${branchId}/kiosks/${k.id}/pair`, { method: 'POST' })
        onPaired(r.device_token)
      })} />
  )
}

function TokenModal({ tenant, kiosk, token, onClose }: { tenant: string; kiosk: Kiosk; token: string; onClose: () => void }) {
  const code = `${tenant}.${token}`
  const link = `${window.location.origin}/k/#pair=${encodeURIComponent(code)}`
  const [copied, setCopied] = useState(false)
  const copy = () => void navigator.clipboard?.writeText(link).then(() => setCopied(true), () => {})
  return (
    <Modal title={`Set up ${kiosk.name}`} onClose={onClose}>
      <div className="space-y-3 text-sm">
        <Notice>Shown once. Close this and you will need to re-pair to see a new code.</Notice>
        <p>On the kiosk device, open this link (it saves the code on the device):</p>
        <p className="break-all rounded bg-slate-100 p-2 font-mono text-xs">{link}</p>
        <p>Or open <span className="font-mono">/k/</span> and enter this setup code:</p>
        <p className="break-all rounded bg-slate-100 p-2 font-mono text-xs">{code}</p>
        <div className="flex justify-end gap-2"><Button variant="secondary" onClick={copy}>{copied ? 'Copied' : 'Copy link'}</Button><Button onClick={onClose}>Done</Button></div>
      </div>
    </Modal>
  )
}

function SettingsForm({ branchId }: { branchId: string }) {
  const loaded = useLoad(useCallback(() => api<KioskSettings>(`/branches/${branchId}/kiosk/settings`), [branchId]))
  return (
    <Card title="Kiosk settings">
      <Status loading={loaded.loading} error={loaded.error} onRetry={loaded.reload} />
      {loaded.data && <SettingsFields branchId={branchId} s={loaded.data} />}
    </Card>
  )
}

function SettingsFields({ branchId, s }: { branchId: string; s: KioskSettings }) {
  const [f, setF] = useState({ send_to_kitchen: s.send_to_kitchen, unpaid_timeout_min: String(s.unpaid_timeout_min) })
  const [saved, setSaved] = useState(false)
  const sub = useSubmit()
  const mins = Number(f.unpaid_timeout_min)
  const save = async () => {
    setSaved(false)
    if (await sub.run(() => api(`/branches/${branchId}/kiosk/settings`, { method: 'PUT', body: { send_to_kitchen: f.send_to_kitchen, unpaid_timeout_min: mins } }))) setSaved(true)
  }
  return (
    <div className="space-y-3">
      {saved && <Notice tone="success">Saved.</Notice>}
      {s.configured === false && !saved && <p className="text-xs text-slate-500">Using the defaults until you save.</p>}
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Send kiosk orders to the kitchen" error={sub.fields.send_to_kitchen}>
          <Select value={f.send_to_kitchen} onChange={(e) => setF({ ...f, send_to_kitchen: e.target.value as KioskSettings['send_to_kitchen'] })}>
            <option value="on_payment">When paid at the counter</option>
            <option value="on_place">As soon as the order is placed</option>
          </Select>
        </Field>
        <Field label="Cancel unpaid orders after (minutes, 5–240)" error={sub.fields.unpaid_timeout_min}>
          <Input type="number" min={5} max={240} value={f.unpaid_timeout_min} onChange={(e) => setF({ ...f, unpaid_timeout_min: e.target.value })} />
        </Field>
      </div>
      <FormError error={sub.error} />
      <div className="flex justify-end"><Button disabled={sub.busy || !(mins >= 5 && mins <= 240)} onClick={() => void save()}>{sub.busy ? 'Saving…' : 'Save'}</Button></div>
    </div>
  )
}
