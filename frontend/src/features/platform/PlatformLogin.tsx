import { useState, type FormEvent } from 'react'
import { Link, Navigate, useLocation } from 'react-router-dom'
import { useSubmit } from '../../shared/hooks'
import { Button, Field, FormError, Input } from '../../shared/ui'
import { usePlatform } from './platformContext'

export default function PlatformLogin() {
  const { me, login } = usePlatform()
  const location = useLocation()
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const { busy, error, run } = useSubmit()
  if (me) return <Navigate to={(location.state as { from?: string } | null)?.from ?? '/platform/tenants'} replace />
  return (
    <main className="mx-auto mt-16 max-w-sm px-4">
      <h1 className="text-2xl font-semibold">Platform console</h1>
      <p className="mb-6 text-sm text-slate-500">For platform operators. Restaurant staff sign in <Link className="underline" to="/login">here</Link>.</p>
      <form className="space-y-3 rounded-lg border border-slate-200 bg-white p-6" onSubmit={(e: FormEvent) => { e.preventDefault(); void run(() => login(email.trim(), password)) }}>
        <FormError error={error} />
        <Field label="Email"><Input type="email" required autoComplete="username" value={email} onChange={(e) => setEmail(e.target.value)} autoFocus /></Field>
        <Field label="Password"><Input type="password" required autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} /></Field>
        <Button type="submit" className="w-full" disabled={busy}>{busy ? 'Signing in…' : 'Sign in'}</Button>
      </form>
    </main>
  )
}
