import { useCallback, useState, type FormEvent } from 'react'
import { api, apiPage } from '../../shared/api'
import { useAuth } from '../../shared/use-auth'
import type { Role, StaffUser } from '../../shared/types'
import { useLoad, useSubmit } from '../../shared/hooks'
import { Badge, Button, Field, FormError, Input, Modal, PageHeader, Select, Status } from '../../shared/ui'

export default function UsersPage() {
  const { me, can } = useAuth()
  const [page, setPage] = useState(1)
  const users = useLoad(useCallback(() => apiPage<StaffUser>('/users', { query: { page } }), [page]))
  const roles = useLoad(useCallback(() => (can('roles.view') ? api<Role[]>('/roles') : Promise.resolve([] as Role[])), [can]))
  const [editing, setEditing] = useState<StaffUser | 'new' | null>(null)
  const toggle = useSubmit()
  const canManage = can('users.manage')
  const branchName = (id: string | null) => (id ? me?.branches.find((b) => b.id === id)?.name ?? 'Other branch' : 'All branches')
  const meta = users.data?.meta
  const pages = meta ? Math.max(1, Math.ceil(meta.total / meta.per_page)) : 1

  const setStatus = async (user: StaffUser, status: StaffUser['status']) => {
    if (status === 'disabled' && !window.confirm(`Disable ${user.name}? They will be signed out everywhere.`)) return
    if (await toggle.run(() => api(`/users/${user.id}`, { method: 'PATCH', body: { status } }))) users.reload()
  }

  return (
    <>
      <PageHeader title="Staff">
        {canManage && <Button onClick={() => setEditing('new')} disabled={!roles.data?.length}>Add staff member</Button>}
      </PageHeader>
      <FormError error={toggle.error} />
      <Status loading={users.loading} error={users.error} empty={users.data?.items.length === 0} onRetry={users.reload} />
      {!!users.data?.items.length && (
        <div className="overflow-x-auto rounded-lg border border-slate-200 bg-white">
          <table className="w-full text-left text-sm">
            <thead className="bg-slate-50 text-slate-600">
              <tr><th className="p-3">Name</th><th className="p-3">Email</th><th className="p-3">Roles</th><th className="p-3">Status</th><th className="p-3"><span className="sr-only">Actions</span></th></tr>
            </thead>
            <tbody>
              {users.data.items.map((u) => {
                const self = u.id === me?.user.id
                return (
                  <tr key={u.id} className="border-t border-slate-100">
                    <td className="p-3 font-medium">{u.name}{self && <span className="ml-1 text-xs text-slate-500">(you)</span>}</td>
                    <td className="p-3">{u.email}</td>
                    <td className="p-3">{u.assignments.map((a, i) => <div key={i}>{a.role?.name} <span className="text-slate-500">· {branchName(a.branch_id)}</span></div>)}</td>
                    <td className="p-3"><Badge tone={u.status === 'active' ? 'green' : 'grey'}>{u.status === 'active' ? 'Active' : 'Disabled'}</Badge></td>
                    <td className="space-x-2 whitespace-nowrap p-3 text-right">
                      {canManage && <Button variant="secondary" onClick={() => setEditing(u)}>Edit</Button>}
                      {canManage && !self && (u.status === 'active'
                        ? <Button variant="danger" disabled={toggle.busy} onClick={() => void setStatus(u, 'disabled')}>Disable</Button>
                        : <Button variant="secondary" disabled={toggle.busy} onClick={() => void setStatus(u, 'active')}>Enable</Button>)}
                    </td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      )}
      {pages > 1 && (
        <div className="mt-3 flex items-center gap-3 text-sm">
          <Button variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</Button>
          <span>Page {page} of {pages}</span>
          <Button variant="secondary" disabled={page >= pages} onClick={() => setPage(page + 1)}>Next</Button>
        </div>
      )}
      {editing && (
        <UserForm user={editing === 'new' ? null : editing} roles={roles.data ?? []} isSelf={editing !== 'new' && editing.id === me?.user.id}
          onClose={() => setEditing(null)} onSaved={() => { setEditing(null); users.reload() }} />
      )}
    </>
  )
}

type Assignment = { role_id: string; branch_id: string }

function UserForm({ user, roles, isSelf, onClose, onSaved }: { user: StaffUser | null; roles: Role[]; isSelf: boolean; onClose: () => void; onSaved: () => void }) {
  const { me, can } = useAuth()
  const [form, setForm] = useState({ name: user?.name ?? '', email: user?.email ?? '', phone: user?.phone ?? '', password: '' })
  const [assignments, setAssignments] = useState<Assignment[]>(
    user?.assignments.map((a) => ({ role_id: a.role_id, branch_id: a.branch_id ?? '' })) ?? [{ role_id: roles[0]?.id ?? '', branch_id: me?.branches[0]?.id ?? '' }],
  )
  const { busy, error, fields, run } = useSubmit()
  // Only offer roles whose permissions this user holds; the server enforces the same rule.
  const grantable = roles.filter((r) => r.name === 'Owner' ? can('roles.manage') && r.permissions.every((p) => can(p.permission_code)) : r.permissions.every((p) => can(p.permission_code)))
  const rolesEditable = !isSelf && grantable.length > 0

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const body: Record<string, unknown> = { name: form.name, email: form.email, phone: form.phone || null }
    if (form.password) body.password = form.password
    if (rolesEditable) body.roles = assignments.map((a) => ({ role_id: a.role_id, branch_id: a.branch_id || null }))
    const ok = await run(() => user ? api(`/users/${user.id}`, { method: 'PATCH', body }) : api('/users', { method: 'POST', body }))
    if (ok) onSaved()
  }

  const update = (i: number, patch: Partial<Assignment>) => setAssignments(assignments.map((a, j) => (j === i ? { ...a, ...patch } : a)))
  const roleError = Object.entries(fields).find(([k]) => k.startsWith('roles'))?.[1]

  return (
    <Modal title={user ? `Edit ${user.name}` : 'Add staff member'} onClose={onClose}>
      <form onSubmit={submit} className="space-y-3">
        <FormError error={error} />
        <Field label="Full name" error={fields.name}><Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required maxLength={150} /></Field>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Email" error={fields.email}><Input type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} required maxLength={255} autoComplete="off" /></Field>
          <Field label="Phone" error={fields.phone}><Input type="tel" value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} maxLength={30} placeholder="+94 …" /></Field>
        </div>
        <Field label={user ? 'New password (leave blank to keep)' : 'Password'} error={fields.password}>
          <Input type="password" value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })} required={!user} minLength={10} autoComplete="new-password" />
        </Field>
        <fieldset className="space-y-2">
          <legend className="text-sm font-medium text-slate-700">Roles</legend>
          {isSelf && <p className="text-xs text-slate-500">You cannot change your own roles.</p>}
          {!isSelf && !grantable.length && <p className="text-xs text-slate-500">You cannot assign roles.</p>}
          {rolesEditable && assignments.map((a, i) => (
            <div key={i} className="flex gap-2">
              <Select aria-label="Role" value={a.role_id} onChange={(e) => update(i, { role_id: e.target.value })} required>
                <option value="" disabled>Choose a role</option>
                {grantable.map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
              </Select>
              <Select aria-label="Branch" value={a.branch_id} onChange={(e) => update(i, { branch_id: e.target.value })}>
                {can('users.manage') && <option value="">All branches</option>}
                {me?.branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
              </Select>
              <Button variant="secondary" aria-label="Remove role" disabled={assignments.length === 1} onClick={() => setAssignments(assignments.filter((_, j) => j !== i))}>✕</Button>
            </div>
          ))}
          {rolesEditable && <Button variant="secondary" onClick={() => setAssignments([...assignments, { role_id: '', branch_id: me?.branches[0]?.id ?? '' }])}>Add another role</Button>}
          {roleError && <p className="text-xs text-red-700">{roleError[0]}</p>}
        </fieldset>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
        </div>
      </form>
    </Modal>
  )
}
