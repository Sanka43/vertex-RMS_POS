import { useState } from 'react'
import { Button } from '../../shared/ui'

/** Shows recovery codes once with copy and download. The codes live only in component memory. */
export function RecoveryCodeList({ codes }: { codes: string[] }) {
  const [copied, setCopied] = useState<'ok' | 'failed' | null>(null)
  const text = `Universal RMS platform console recovery codes\nEach code works once.\n\n${codes.join('\n')}\n`
  const copy = () => navigator.clipboard.writeText(text).then(() => setCopied('ok'), () => setCopied('failed'))
  const download = () => {
    const url = URL.createObjectURL(new Blob([text], { type: 'text/plain' }))
    const a = document.createElement('a')
    a.href = url; a.download = 'rms-platform-recovery-codes.txt'; a.click()
    URL.revokeObjectURL(url)
  }
  return (
    <div className="space-y-3">
      <ol className="grid grid-cols-1 gap-1 rounded-md bg-slate-50 p-3 font-mono text-sm sm:grid-cols-2" aria-label="Recovery codes">
        {codes.map((c) => <li key={c}>{c}</li>)}
      </ol>
      <div className="flex flex-wrap gap-2">
        <Button type="button" variant="secondary" onClick={() => void copy()}>Copy</Button>
        <Button type="button" variant="secondary" onClick={download}>Download as text</Button>
        <span role="status" className="self-center text-sm text-slate-600">{copied === 'ok' ? 'Copied.' : copied === 'failed' ? 'Could not copy. Use Download instead.' : ''}</span>
      </div>
    </div>
  )
}
