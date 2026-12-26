import { useState } from 'react'
import { Button } from '../../shared/ui'

/** A secret shown once: copy button plus the warning that it will not be shown again. */
export default function SecretOnce({ label, value }: { label: string; value: string }) {
  const [copied, setCopied] = useState(false)
  return (
    <div className="space-y-2 rounded-md border border-amber-300 bg-amber-50 p-3" role="alert">
      <p className="text-sm font-semibold text-amber-900">Copy this {label} now. It won’t be shown again.</p>
      <div className="flex flex-wrap items-center gap-2">
        <code className="min-w-0 flex-1 break-all rounded bg-white px-2 py-1 font-mono text-sm" aria-label={label}>{value}</code>
        <Button variant="secondary" onClick={() => { void navigator.clipboard?.writeText(value).then(() => setCopied(true)) }}>{copied ? 'Copied' : 'Copy'}</Button>
      </div>
    </div>
  )
}
