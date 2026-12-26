import { Fragment, useCallback, useState } from 'react'
import { api, apiWithMeta } from '../../shared/api'
import { formatDateTime } from '../../shared/format'
import { useLoad, useSubmit } from '../../shared/hooks'
import { useAuth } from '../../shared/use-auth'
import { Badge, Button, ConfirmModal, Field, FormError, Input, Modal, Notice, PageHeader, Pagination, Select, Status } from '../../shared/ui'
import SecretOnce from './SecretOnce'
import { eventLabels, type Delivery, type Webhook } from './integrationsShared'

/** Outgoing webhooks (integrations.manage). */
export default function WebhooksPage() {
  const list = useLoad(useCallback(() => api<{ events: string[]; endpoints: Webhook[] }>('/webhooks'), []))
  const [editing, setEditing] = useState<Webhook | 'new' | null>(null)
  const [secret, setSecret] = useState<{ name: string; value: string } | null>(null)
  const [confirm, setConfirm] = useState<{ kind: 'delete' | 'rotate'; hook: Webhook } | null>(null)
  const [open, setOpen] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const act = useSubmit()
  const events = (list.data?.events ?? []).filter((e) => e !== 'ping')

  const test = (h: Webhook) => void act.run(async () => { await api(`/webhooks/${h.id}/test`, { method: 'POST' }); setNotice(`Test sent to ${h.name}. Check its deliveries below.`); setOpen(h.id) })
  const doConfirm = async () => {
    if (!confirm) return
    const { kind, hook } = confirm
    const ok = await act.run(async () => {
      if (kind === 'delete') { await api(`/webhooks/${hook.id}`, { method: 'DELETE' }); setNotice(`${hook.name} removed.`) }
      else { const r = await api<Webhook>(`/webhooks/${hook.id}/rotate-secret`, { method: 'POST' }); setSecret({ name: hook.name, value: r.secret ?? '' }) }
    })
    if (ok) { setConfirm(null); list.reload() }
  }

  return (
    <>
      <PageHeader title="Webhooks"><Button onClick={() => setEditing('new')}>Add webhook</Button></PageHeader>
      <p className="mb-4 text-sm text-slate-600">We send a signed POST to your https address when these events happen. Each request carries an <code>X-RMS-Signature</code> header made with the signing secret. Failed sends are retried 5 times.</p>
      {notice && <Notice tone="success">{notice}</Notice>}
      {secret && <div className="mb-4"><p className="mb-2 text-sm">Signing secret for <strong>{secret.name}</strong>:</p><SecretOnce label="signing secret" value={secret.value} /><button className="mt-2 text-sm underline" onClick={() => setSecret(null)}>I’ve saved it, hide</button></div>}
      {!confirm && <FormError error={act.error} />}
      <Status loading={list.loading} error={list.error} empty={list.data?.endpoints.length === 0} onRetry={list.reload} />
      <div className="space-y-3">
        {list.data?.endpoints.map((h) => (
          <section key={h.id} className="rounded-lg border border-slate-200 bg-white p-4">
            <div className="flex flex-wrap items-start gap-3">
              <div className="min-w-0 flex-1">
                <h2 className="font-semibold">{h.name} {h.is_active ? <Badge tone="green">On</Badge> : <Badge tone="grey">Off</Badge>} {h.consecutive_failures > 0 && <Badge tone="red">{h.consecutive_failures} failed in a row</Badge>}</h2>
                <p className="break-all text-sm text-slate-600">{h.url}</p>
                <p className="text-xs text-slate-500">{h.events.map((e) => eventLabels[e] ?? e).join(' · ')} · Last success: {h.last_success_at ? formatDateTime(h.last_success_at) : 'never'}</p>
              </div>
              <div className="flex flex-wrap gap-2">
                <Button variant="secondary" disabled={!h.is_active || act.busy} title={h.is_active ? undefined : 'Turn the webhook on to send a test'} onClick={() => test(h)}>Send test</Button>
                <Button variant="secondary" onClick={() => setEditing(h)}>Edit</Button>
                <Button variant="secondary" onClick={() => { act.clear(); setConfirm({ kind: 'rotate', hook: h }) }}>New secret</Button>
                <Button variant="danger" onClick={() => { act.clear(); setConfirm({ kind: 'delete', hook: h }) }}>Delete</Button>
              </div>
            </div>
            <button className="mt-2 text-sm underline" aria-expanded={open === h.id} onClick={() => setOpen(open === h.id ? null : h.id)}>{open === h.id ? 'Hide deliveries' : 'Deliveries'}</button>
            {open === h.id && <Deliveries hook={h} />}
          </section>
        ))}
      </div>
      {editing && <EditModal hook={editing === 'new' ? null : editing} events={events} onClose={() => setEditing(null)} onSaved={(h, isNew) => { setEditing(null); list.reload(); if (isNew && h.secret) setSecret({ name: h.name, value: h.secret }); else setNotice(`${h.name} saved.`) }} />}
      {confirm && (
        <ConfirmModal
          title={confirm.kind === 'delete' ? `Delete ${confirm.hook.name}?` : `New signing secret for ${confirm.hook.name}?`}
          body={confirm.kind === 'delete' ? 'We stop sending to this address and its delivery log is removed.' : 'The old secret stops working at once. Update your receiving system with the new one.'}
          confirmLabel={confirm.kind === 'delete' ? 'Delete' : 'Make new secret'} danger={confirm.kind === 'delete'}
          busy={act.busy} error={act.error} onConfirm={() => void doConfirm()} onClose={() => setConfirm(null)}
        />
      )}
    </>
  )
}

function EditModal({ hook, events, onClose, onSaved }: { hook: Webhook | null; events: string[]; onClose: () => void; onSaved: (h: Webhook, isNew: boolean) => void }) {
  const [name, setName] = useState(hook?.name ?? '')
  const [url, setUrl] = useState(hook?.url ?? 'https://')
  const [picked, setPicked] = useState<string[]>(hook?.events ?? [])
  const [active, setActive] = useState(hook?.is_active ?? true)
  const save = useSubmit()
  const submit = () => void save.run(async () => {
    const body = { name, url, events: picked, is_active: active }
    const h = hook ? await api<Webhook>(`/webhooks/${hook.id}`, { method: 'PATCH', body }) : await api<Webhook>('/webhooks', { method: 'POST', body })
    onSaved(h, !hook)
  })
  return (
    <Modal title={hook ? `Edit ${hook.name}` : 'Add webhook'} onClose={onClose}>
      <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); submit() }}>
        <FormError error={save.error} />
        <Field label="Name" error={save.fields.name}><Input value={name} onChange={(e) => setName(e.target.value)} maxLength={80} required /></Field>
        <Field label="Address (https only)" error={save.fields.url}><Input type="url" value={url} onChange={(e) => setUrl(e.target.value)} maxLength={500} required /></Field>
        <fieldset>
          <legend className="mb-1 text-sm font-medium">Events</legend>
          {events.map((e) => (
            <label key={e} className="flex items-center gap-2 text-sm"><input type="checkbox" checked={picked.includes(e)} onChange={(x) => setPicked(x.target.checked ? [...picked, e] : picked.filter((p) => p !== e))} /> {eventLabels[e] ?? e}</label>
          ))}
          {save.fields.events && <p className="text-sm text-red-700">{save.fields.events[0]}</p>}
        </fieldset>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={active} onChange={(e) => setActive(e.target.checked)} /> On</label>
        <div className="flex justify-end gap-2"><Button type="button" variant="secondary" onClick={onClose}>Cancel</Button><Button type="submit" disabled={save.busy || picked.length === 0}>{save.busy ? 'Saving…' : 'Save'}</Button></div>
      </form>
    </Modal>
  )
}

const statusTone = { pending: 'amber', succeeded: 'green', failed: 'red' } as const
const statusWord = { pending: 'Pending', succeeded: 'Delivered', failed: 'Failed' } as const

function Deliveries({ hook }: { hook: Webhook }) {
  const { can } = useAuth()
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const [shown, setShown] = useState<string | null>(null)
  const list = useLoad(useCallback(() => apiWithMeta<Delivery[]>(`/webhooks/${hook.id}/deliveries`, { query: { page, ...(status ? { status } : {}) } }), [hook.id, page, status]))
  const act = useSubmit()
  const total = Number((list.data?.meta as { total?: number } | undefined)?.total ?? 0)
  const replay = (d: Delivery) => void act.run(async () => { await api(`/webhooks/${hook.id}/deliveries/${d.id}/replay`, { method: 'POST' }); list.reload() })
  return (
    <div className="mt-3">
      <div className="mb-2 flex flex-wrap items-end gap-3">
        <div className="w-44"><Field label="Status"><Select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }}>
          <option value="">All</option><option value="pending">Pending</option><option value="succeeded">Delivered</option><option value="failed">Failed</option>
        </Select></Field></div>
        <Button variant="secondary" onClick={list.reload}>Refresh</Button>
      </div>
      <FormError error={act.error} />
      <Status loading={list.loading} error={list.error} empty={list.data?.data.length === 0} onRetry={list.reload} />
      {!!list.data?.data.length && (
        <div className="overflow-x-auto">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600"><tr><th className="p-2">When</th><th className="p-2">Event</th><th className="p-2">Status</th><th className="p-2">Tries</th><th className="p-2">Response</th><th className="p-2"><span className="sr-only">Actions</span></th></tr></thead>
            <tbody>
              {list.data.data.map((d) => (
                <Fragment key={d.id}>
                  <tr className="border-t border-slate-100">
                    <td className="whitespace-nowrap p-2">{formatDateTime(d.created_at)}{d.replay_of && <span className="ml-1 text-xs text-slate-500">(replay)</span>}</td>
                    <td className="p-2">{eventLabels[d.event] ?? d.event}</td>
                    <td className="p-2"><Badge tone={statusTone[d.status]}>{statusWord[d.status]}</Badge>{d.status === 'pending' && d.next_attempt_at && <span className="block text-xs text-slate-500">Next try {formatDateTime(d.next_attempt_at)}</span>}</td>
                    <td className="p-2 tabular-nums">{d.attempts} of 5</td>
                    <td className="p-2">{d.response_code ?? '—'}{d.last_error && <span className="block text-xs text-red-700">{d.last_error}</span>}</td>
                    <td className="whitespace-nowrap p-2 text-right">
                      <button className="mr-3 underline" aria-expanded={shown === d.id} onClick={() => setShown(shown === d.id ? null : d.id)}>Payload</button>
                      {can('integrations.manage') && d.status !== 'pending' && <Button variant="secondary" disabled={act.busy || !hook.is_active} onClick={() => replay(d)}>Replay</Button>}
                    </td>
                  </tr>
                  {shown === d.id && <tr><td colSpan={6} className="bg-slate-50 p-2"><pre className="max-h-64 overflow-auto text-xs">{JSON.stringify(d.payload, null, 2)}</pre></td></tr>}
                </Fragment>
              ))}
            </tbody>
          </table>
        </div>
      )}
      <Pagination page={page} total={total} perPage={50} onPage={setPage} />
    </div>
  )
}
