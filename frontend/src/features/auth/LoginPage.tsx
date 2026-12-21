import { useState, type FormEvent } from 'react'
import { Navigate, useLocation } from 'react-router-dom'
import { landingPath, type LoginFrom } from '../../shared/landing'
import { useAuth } from '../../shared/use-auth'
import { useSubmit } from '../../shared/hooks'
import { Button, Field, FormError, Input } from '../../shared/ui'

const LAST_TENANT = 'rms.lastTenant'

export default function LoginPage() {
  const { me, error: accountError, login } = useAuth()
  const state = useLocation().state as LoginFrom
  const [tenant, setTenant] = useState(() => localStorage.getItem(LAST_TENANT) ?? '')
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const { busy, error, fields, run } = useSubmit()

  if (me) return <Navigate to={landingPath(me, state)} replace />
  // Signed in but the account didn't load: RequireAuth shows why, with a way back here.
  if (accountError) return <Navigate to="/admin" replace />

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    const code = tenant.trim().toLowerCase()
    const ok = await run(() => login(code, email.trim(), password))
    if (ok) localStorage.setItem(LAST_TENANT, code)
    else setPassword('')
  }

  return (
    <main className="flex min-h-screen items-center justify-center p-4">
      <form onSubmit={submit} className="w-full max-w-sm space-y-4 rounded-lg border border-slate-200 bg-white p-8 shadow-sm" noValidate={false}>
        <div>
          <h1 className="text-xl font-semibold">Sign in</h1>
          <p className="mt-1 text-sm text-slate-500">Universal RMS</p>
        </div>
        <FormError error={error} />
        <Field label="Restaurant code">
          <Input value={tenant} onChange={(e) => setTenant(e.target.value)} required autoComplete="organization" autoCapitalize="none" spellCheck={false} placeholder="e.g. demo" />
        </Field>
        <Field label="Email" error={fields.email}>
          <Input type="email" value={email} onChange={(e) => setEmail(e.target.value)} required autoComplete="username" />
        </Field>
        <Field label="Password" error={fields.password}>
          <Input type="password" value={password} onChange={(e) => setPassword(e.target.value)} required autoComplete="current-password" />
        </Field>
        <Button type="submit" className="w-full py-2" disabled={busy}>{busy ? 'Signing in…' : 'Sign in'}</Button>
      </form>
    </main>
  )
}
