import { useCallback, useState } from 'react'
import { api } from '../../shared/api'
import { formatDateTime } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, PageHeader, Status } from '../../shared/ui'
import SecretOnce from './SecretOnce'
import { scopeLabels, type ApiKeyRow } from './integrationsShared'

/** Public API keys (apikeys.manage): read-only scopes, shown once. */
export default function ApiKeysPage() {
  const list = useLoad(useCallback(() => api<{ scopes: string[]; keys: ApiKeyRow[] }>('/api-keys'), []))
  const [creating, setCreating] = useState(false)
  const [shown, setShown] = useState<{ name: string; key: string } | null>(null)
  const [confirm, setConfirm] = useState<{ kind: 'rotate' | 'revoke'; key: ApiKeyRow } | null>(null)
  const act = useSubmit()
  const doConfirm = async () => {
    if (!confirm) return
    const { kind, key } = confirm
    const ok = await act.run(async () => {
      const r = await api<ApiKeyRow>(`/api-keys/${key.id}/${kind}`, { method: 'POST' })
      if (kind === 'rotate') setShown({ name: r.name, key: r.key ?? '' })
    })
    if (ok) { setConfirm(null); list.reload() }
  }
  return (
    <>
      <PageHeader title="API keys"><Button onClick={() => setCreating(true)}>Create key</Button></PageHeader>
      <div className="mb-4 rounded-md bg-slate-100 p-3 text-sm text-slate-700">
        Keys give read-only access to <code>/api/public/v1</code>. Send <code>Authorization: Bearer &lt;key&gt;</code> and <code>X-Tenant</code>.
        Limits per key: 60 requests a minute, and 1,000 a day on the Starter plan or 10,000 a day on Standard.
      </div>
      {shown && <div className="mb-4"><p className="mb-2 text-sm">Key for <strong>{shown.name}</strong>:</p><SecretOnce label="API key" value={shown.key} /><button className="mt-2 text-sm underline" onClick={() => setShown(null)}>I’ve saved it, hide</button></div>}
      <Status loading={list.loading} error={list.error} empty={list.data?.keys.length === 0} onRetry={list.reload} />
      {!!list.data?.keys.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600"><tr><th className="p-3">Name</th><th className="p-3">Key starts</th><th className="p-3">Access</th><th className="p-3">Status</th><th className="p-3">Last used</th><th className="p-3"><span className="sr-only">Actions</span></th></tr></thead>
            <tbody>
              {list.data.keys.map((k) => (
                <tr key={k.id} className="border-t border-slate-100">
                  <td className="p-3">{k.name}<span className="block text-xs text-slate-500">Created {formatDateTime(k.created_at)}</span></td>
                  <td className="p-3 font-mono">rms_{k.prefix}_…</td>
                  <td className="p-3">{k.scopes.map((s) => scopeLabels[s] ?? s).join(', ')}</td>
                  <td className="p-3">{k.status === 'active' ? <Badge tone="green">Active</Badge> : <Badge tone="grey">Revoked</Badge>}{k.revoked_at && <span className="block text-xs text-slate-500">{formatDateTime(k.revoked_at)}</span>}</td>
                  <td className="p-3">{k.last_used_at ? formatDateTime(k.last_used_at) : 'Never'}</td>
                  <td className="whitespace-nowrap p-3 text-right">
                    {k.status === 'active' && <><Button variant="secondary" onClick={() => { act.clear(); setConfirm({ kind: 'rotate', key: k }) }}>Replace</Button> <Button variant="danger" onClick={() => { act.clear(); setConfirm({ kind: 'revoke', key: k }) }}>Revoke</Button></>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {creating && <CreateModal scopes={list.data?.scopes ?? []} onClose={() => setCreating(false)} onCreated={(k) => { setCreating(false); setShown({ name: k.name, key: k.key ?? '' }); list.reload() }} />}
      {confirm && (
        <ConfirmModal
          title={confirm.kind === 'rotate' ? `Replace ${confirm.key.name}?` : `Revoke ${confirm.key.name}?`}
          body={confirm.kind === 'rotate' ? 'We issue a new key with the same access. The old key stops working at once.' : 'Anything using this key loses access at once. This can’t be undone.'}
          confirmLabel={confirm.kind === 'rotate' ? 'Replace key' : 'Revoke'} danger busy={act.busy} error={act.error}
          onConfirm={() => void doConfirm()} onClose={() => setConfirm(null)}
        />
      )}
    </>
  )
}

function CreateModal({ scopes, onClose, onCreated }: { scopes: string[]; onClose: () => void; onCreated: (k: ApiKeyRow) => void }) {
  const [name, setName] = useState('')
  const [picked, setPicked] = useState<string[]>([])
  const save = useSubmit()
  return (
    <Modal title="Create API key" onClose={onClose}>
      <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); void save.run(async () => onCreated(await api<ApiKeyRow>('/api-keys', { method: 'POST', body: { name, scopes: picked } }))) }}>
        <FormError error={save.error} />
        <Field label="Name" error={save.fields.name}><Input value={name} onChange={(e) => setName(e.target.value)} maxLength={80} placeholder="e.g. Accounting sync" required /></Field>
        <fieldset>
          <legend className="mb-1 text-sm font-medium">Access (read only)</legend>
          {scopes.map((s) => <label key={s} className="flex items-center gap-2 text-sm"><input type="checkbox" checked={picked.includes(s)} onChange={(e) => setPicked(e.target.checked ? [...picked, s] : picked.filter((p) => p !== s))} /> {scopeLabels[s] ?? s}</label>)}
        </fieldset>
        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={onClose}>Cancel</Button><Button type="submit" disabled={save.busy || picked.length === 0}>{save.busy ? 'Creating…' : 'Create key'}</Button></div>
      </form>
    </Modal>
  )
}
