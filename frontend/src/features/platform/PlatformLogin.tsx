import { useEffect, useState, type FormEvent } from 'react'
import { Link, Navigate, useLocation } from 'react-router-dom'
import { useSubmit } from '../../shared/hooks'
import { Button, Field, FormError, Input, Notice } from '../../shared/ui'
import { usePlatform } from './platformContext'
import { sixDigits, twoFactorMessage, retryUntil, useCountdown } from './twoFactor'
import { RecoveryCodeList } from './twoFactorShared'

/** Platform sign-in: password, then an app code or enrolment (docs/m9-2fa.md). */
export default function PlatformLogin() {
  const { me, challenge, pendingRecovery } = usePlatform()
  const location = useLocation()
  if (pendingRecovery) return <Shell title="Save your recovery codes"><SaveCodes /></Shell>
  if (me) return <Navigate to={(location.state as { from?: string } | null)?.from ?? '/platform/tenants'} replace />
  if (challenge?.next === 'verify') return <Shell title="Two-step check"><Verify /></Shell>
  if (challenge?.next === 'enroll') return <Shell title="Set up two-step sign-in"><Enroll /></Shell>
  return <Shell title="Platform console" intro><Password /></Shell>
}

function Shell({ title, intro, children }: { title: string; intro?: boolean; children: React.ReactNode }) {
  return (
    <main className="mx-auto mt-16 max-w-md px-4 pb-16">
      <h1 className="text-2xl font-semibold">{title}</h1>
      {intro && <p className="mb-6 text-sm text-slate-500">For platform operators. Restaurant staff sign in <Link className="underline" to="/login">here</Link>.</p>}
      <div className={`${intro ? '' : 'mt-4 '}space-y-3 rounded-lg border border-slate-200 bg-white p-6`}>{children}</div>
    </main>
  )
}

function useStepSubmit() {
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState<unknown>(null)
  const [until, setUntil] = useState(0)
  const wait = useCountdown(until)
  const run = async (fn: () => Promise<void>) => {
    setBusy(true); setFailure(null)
    try { await fn() } catch (e) { setFailure(e); setUntil(retryUntil(e)) } finally { setBusy(false) }
  }
  return { busy, wait, error: failure ? twoFactorMessage(failure) : null, run }
}

function Password() {
  const { login, challengeEnded } = usePlatform()
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const { busy, error, run } = useSubmit()
  return (
    <form className="space-y-3" onSubmit={(e: FormEvent) => { e.preventDefault(); void run(() => login(email.trim(), password)) }}>
      {challengeEnded && !error && <p role="alert" className="rounded-md bg-amber-50 p-3 text-sm text-amber-900">{challengeEnded}</p>}
      <FormError error={error} />
      <Field label="Email"><Input type="email" required autoComplete="username" value={email} onChange={(e) => setEmail(e.target.value)} autoFocus /></Field>
      <Field label="Password"><Input type="password" required autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} /></Field>
      <Button type="submit" className="w-full" disabled={busy}>{busy ? 'Signing in…' : 'Continue'}</Button>
    </form>
  )
}

function Verify() {
  const { verify, restart } = usePlatform()
  const [mode, setMode] = useState<'app' | 'recovery'>('app')
  const [value, setValue] = useState('')
  const { busy, wait, error, run } = useStepSubmit()
  const submit = (e: FormEvent) => {
    e.preventDefault()
    void run(() => verify(mode === 'app' ? { code: value } : { recovery_code: value.trim() })).then(() => setValue(''))
  }
  const switchMode = () => { setMode(mode === 'app' ? 'recovery' : 'app'); setValue('') }
  return (
    <form className="space-y-3" onSubmit={submit}>
      <FormError error={error} />
      {mode === 'app'
        ? <Field label="6-digit code from your authenticator app"><Input inputMode="numeric" autoComplete="one-time-code" pattern="\d{6}" maxLength={6} required value={value} onChange={(e) => setValue(sixDigits(e.target.value))} autoFocus /></Field>
        : <Field label="Recovery code"><Input autoComplete="off" spellCheck={false} required value={value} onChange={(e) => setValue(e.target.value)} placeholder="xxxx-xxxx-xxxx-xxxx" autoFocus /></Field>}
      {mode === 'recovery' && <p className="text-xs text-slate-500">Each recovery code works once.</p>}
      <Button type="submit" className="w-full" disabled={busy || wait > 0}>{busy ? 'Checking…' : wait > 0 ? `Wait ${wait} s` : 'Sign in'}</Button>
      <div className="flex justify-between text-sm">
        <button type="button" className="underline" onClick={switchMode}>{mode === 'app' ? 'Use a recovery code' : 'Use the app code'}</button>
        <button type="button" className="underline" onClick={() => restart()}>Start again</button>
      </div>
    </form>
  )
}

function Enroll() {
  const { enroll, confirm, restart } = usePlatform()
  const [key, setKey] = useState<{ secret: string; otpauth_uri: string } | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [code, setCode] = useState('')
  const { busy, wait, error, run } = useStepSubmit()

  useEffect(() => {
    let live = true
    enroll().then((k) => { if (live) setKey(k) }, (e) => { if (live) setLoadError(twoFactorMessage(e)) })
    return () => { live = false }
  }, [enroll])

  if (loadError) return <><FormError error={loadError} /><Button type="button" variant="secondary" onClick={() => restart()}>Back to sign in</Button></>
  if (!key) return <p role="status" className="text-sm text-slate-500">Preparing your key…</p>
  return (
    <form className="space-y-4" onSubmit={(e: FormEvent) => { e.preventDefault(); void run(() => confirm(code)) }}>
      <p className="text-sm">Two-step sign-in is required for the platform console. In your authenticator app (Google Authenticator, Microsoft Authenticator or similar), add an account with this key:</p>
      <div>
        <p className="text-xs text-slate-500">Setup key (time-based)</p>
        <p className="select-all break-all font-mono text-lg tracking-wider" aria-label="Setup key">{key.secret.match(/.{1,4}/g)?.join(' ')}</p>
      </div>
      <p className="text-sm">On a phone with the app installed you can also <a className="underline" href={key.otpauth_uri}>open the key in the app</a>.</p>
      <p className="text-xs text-slate-500">No QR code yet: this build has no QR library, so type the key by hand.</p>
      <FormError error={error} />
      <Field label="Enter the 6-digit code the app shows"><Input inputMode="numeric" autoComplete="one-time-code" pattern="\d{6}" maxLength={6} required value={code} onChange={(e) => setCode(sixDigits(e.target.value))} /></Field>
      <Button type="submit" className="w-full" disabled={busy || wait > 0}>{busy ? 'Checking…' : wait > 0 ? `Wait ${wait} s` : 'Turn on two-step sign-in'}</Button>
      <button type="button" className="text-sm underline" onClick={() => restart()}>Cancel</button>
    </form>
  )
}

function SaveCodes() {
  const { pendingRecovery, acknowledgeRecovery } = usePlatform()
  const [saved, setSaved] = useState(false)
  if (!pendingRecovery) return null
  return (
    <div className="space-y-4">
      <Notice tone="success">Two-step sign-in is on.</Notice>
      <p className="text-sm">If you lose your phone, each of these codes lets you sign in once. <strong>They will not be shown again.</strong> Keep them somewhere safe, away from this computer.</p>
      <RecoveryCodeList codes={pendingRecovery.codes} />
      <label className="flex items-start gap-2 text-sm"><input type="checkbox" className="mt-1" checked={saved} onChange={(e) => setSaved(e.target.checked)} />I saved my recovery codes</label>
      <Button type="button" className="w-full" disabled={!saved} onClick={() => void acknowledgeRecovery()}>Go to the console</Button>
    </div>
  )
}
