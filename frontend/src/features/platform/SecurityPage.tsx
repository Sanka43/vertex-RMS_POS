import { useState, type FormEvent } from 'react'
import { Button, Card, Field, FormError, Input, Notice, PageHeader } from '../../shared/ui'
import { usePlatform } from './platformContext'
import { sixDigits, twoFactorMessage, retryUntil, useCountdown } from './twoFactor'
import { RecoveryCodeList } from './twoFactorShared'

/** Signed-in 2FA: recovery codes left and regeneration (docs/m9-2fa.md POST /auth/2fa/recovery-codes). */
export default function SecurityPage() {
  const { me, regenerateRecovery } = usePlatform()
  const left = me?.two_factor?.recovery_codes_left
  const [password, setPassword] = useState('')
  const [code, setCode] = useState('')
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState<unknown>(null)
  const [codes, setCodes] = useState<string[] | null>(null)
  const [until, setUntil] = useState(0)
  const wait = useCountdown(until)

  const submit = async (e: FormEvent) => {
    e.preventDefault()
    setBusy(true); setFailure(null)
    try { setCodes(await regenerateRecovery(password, code)); setPassword(''); setCode('') }
    catch (err) { setFailure(err); setUntil(retryUntil(err)); setCode('') }
    finally { setBusy(false) }
  }

  return (
    <div className="max-w-xl space-y-4">
      <PageHeader title="Sign-in security" />
      <Card title="Recovery codes">
        {left === undefined
          ? <p className="text-sm text-slate-500">Recovery code count is not available.</p>
          : <p className={`text-sm ${left <= 3 ? 'font-medium text-amber-800' : ''}`}>{left} of 10 recovery codes left{left <= 3 ? '. Make new ones soon.' : '.'}</p>}
      </Card>
      {codes ? (
        <Card title="Your new recovery codes">
          <div className="space-y-3">
            <Notice tone="success">New codes made. All older codes stopped working.</Notice>
            <p className="text-sm"><strong>They will not be shown again.</strong> Save them now.</p>
            <RecoveryCodeList codes={codes} />
            <Button type="button" variant="secondary" onClick={() => setCodes(null)}>I saved them</Button>
          </div>
        </Card>
      ) : (
        <Card title="Make new recovery codes">
          <form className="space-y-3" onSubmit={(e) => void submit(e)}>
            <p className="text-sm text-slate-600">All your older recovery codes stop working. You stay signed in.</p>
            <FormError error={failure ? twoFactorMessage(failure) : null} />
            <Field label="Password"><Input type="password" required autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} /></Field>
            <Field label="Current 6-digit app code"><Input inputMode="numeric" autoComplete="one-time-code" pattern="\d{6}" maxLength={6} required value={code} onChange={(e) => setCode(sixDigits(e.target.value))} /></Field>
            <p className="text-xs text-slate-500">Each app code works once. If you just signed in, wait for the app to show a new code (up to 30 seconds).</p>
            <Button type="submit" disabled={busy || wait > 0}>{busy ? 'Making codes…' : wait > 0 ? `Wait ${wait} s` : 'Make new codes'}</Button>
          </form>
        </Card>
      )}
    </div>
  )
}
