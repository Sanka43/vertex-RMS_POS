import { useEffect, type ButtonHTMLAttributes, type InputHTMLAttributes, type ReactNode, type SelectHTMLAttributes, type TextareaHTMLAttributes } from 'react'

export function PageHeader({ title, children }: { title: string; children?: ReactNode }) {
  return (
    <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
      <h1 className="text-xl font-semibold">{title}</h1>
      <div className="flex gap-2">{children}</div>
    </div>
  )
}

export function Button({ variant = 'primary', size = 'md', className = '', ...props }: ButtonHTMLAttributes<HTMLButtonElement> & { variant?: 'primary' | 'secondary' | 'danger'; size?: 'md' | 'lg' }) {
  const styles = {
    primary: 'bg-slate-900 text-white hover:bg-slate-700',
    secondary: 'border border-slate-300 bg-white hover:bg-slate-100',
    danger: 'border border-red-300 bg-white text-red-700 hover:bg-red-50',
  }[variant]
  return <button type="button" className={`rounded-md font-medium disabled:opacity-50 ${size === 'lg' ? 'px-4 py-3 text-base' : 'px-3 py-1.5 text-sm'} ${styles} ${className}`} {...props} />
}

export function Field({ label, error, children }: { label: string; error?: string[]; children: ReactNode }) {
  return (
    <label className="block text-sm">
      <span className="font-medium text-slate-700">{label}</span>
      <span className="mt-1 block">{children}</span>
      {error?.length ? <span className="mt-1 block text-xs text-red-700">{error[0]}</span> : null}
    </label>
  )
}

const control = 'w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm focus:border-slate-500 focus:outline-none focus:ring-2 focus:ring-slate-200'

export function Input(props: InputHTMLAttributes<HTMLInputElement>) {
  return <input className={control} {...props} />
}

export function Select(props: SelectHTMLAttributes<HTMLSelectElement>) {
  return <select className={control} {...props} />
}

export function Status({ loading, error, empty, onRetry }: { loading: boolean; error: string | null; empty?: boolean; onRetry?: () => void }) {
  if (loading) return <p className="py-6 text-sm text-slate-500" role="status">Loading…</p>
  if (error) {
    return (
      <div className="rounded-md border border-red-200 bg-red-50 p-4 text-sm text-red-800" role="alert">
        {error} {onRetry && <button className="ml-2 underline" onClick={onRetry}>Try again</button>}
      </div>
    )
  }
  if (empty) return <p className="rounded-md border border-dashed border-slate-300 p-6 text-center text-sm text-slate-500">Nothing here yet.</p>
  return null
}

export type BadgeTone = 'green' | 'grey' | 'amber' | 'red' | 'blue'

export function Badge({ tone, children }: { tone: BadgeTone; children: ReactNode }) {
  const styles = { green: 'bg-emerald-100 text-emerald-800', grey: 'bg-slate-200 text-slate-700', amber: 'bg-amber-100 text-amber-800', red: 'bg-red-100 text-red-800', blue: 'bg-sky-100 text-sky-800' }[tone]
  return <span className={`inline-block rounded px-2 py-0.5 text-xs font-medium ${styles}`}>{children}</span>
}

export function Modal({ title, onClose, children, wide = false }: { title: string; onClose: () => void; children: ReactNode; wide?: boolean }) {
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && onClose()
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [onClose])

  return (
    <div className="fixed inset-0 z-20 flex items-start justify-center overflow-y-auto bg-slate-900/40 p-4 sm:items-center" onMouseDown={(e) => e.target === e.currentTarget && onClose()}>
      <div role="dialog" aria-modal="true" aria-label={title} className={`w-full ${wide ? 'max-w-2xl' : 'max-w-lg'} rounded-lg bg-white p-6 shadow-xl`}>
        <div className="mb-4 flex items-center justify-between">
          <h2 className="text-lg font-semibold">{title}</h2>
          <button aria-label="Close" className="text-slate-500 hover:text-slate-900" onClick={onClose}>✕</button>
        </div>
        {children}
      </div>
    </div>
  )
}

export function FormError({ error }: { error: string | null }) {
  return error ? <p className="rounded-md bg-red-50 p-3 text-sm text-red-800" role="alert">{error}</p> : null
}


export function Textarea(props: TextareaHTMLAttributes<HTMLTextAreaElement>) {
  return <textarea className={control} rows={3} {...props} />
}

export function Toggle({ checked, onChange, label, disabled, srOnlyLabel = false }: { checked: boolean; onChange: (checked: boolean) => void; label: string; disabled?: boolean; srOnlyLabel?: boolean }) {
  return (
    <label className="flex items-center gap-2 text-sm">
      <input type="checkbox" checked={checked} disabled={disabled} onChange={(e) => onChange(e.target.checked)} />
      <span className={srOnlyLabel ? 'sr-only' : undefined}>{label}</span>
    </label>
  )
}

/** Money field with a "Rs" prefix. Sends the string as typed. */
export function MoneyInput({ invalid, ...props }: InputHTMLAttributes<HTMLInputElement> & { invalid?: boolean }) {
  return (
    <span className="relative block">
      <span aria-hidden="true" className="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-slate-500">Rs</span>
      <input
        type="text"
        inputMode="decimal"
        pattern={String.raw`\d+(\.\d{1,2})?`}
        title="Enter an amount like 1250 or 1250.50"
        className={`${control} pl-9 text-right tabular-nums ${invalid ? 'border-red-500 ring-2 ring-red-200' : ''}`}
        aria-invalid={invalid || undefined}
        {...props}
      />
    </span>
  )
}

export function ConfirmModal({ title, body, confirmLabel, danger = false, busy, error, extra, onConfirm, onClose }: {
  title: string; body: ReactNode; confirmLabel: string; danger?: boolean; busy?: boolean; error?: string | null; extra?: ReactNode; onConfirm: () => void; onClose: () => void
}) {
  return (
    <Modal title={title} onClose={onClose}>
      <div className="space-y-3">
        <FormError error={error ?? null} />
        {error && extra}
        <p className="text-sm text-slate-700">{body}</p>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button variant={danger ? 'danger' : 'primary'} disabled={busy} onClick={onConfirm}>{busy ? 'Saving…' : confirmLabel}</Button>
        </div>
      </div>
    </Modal>
  )
}

export function Pagination({ page, total, perPage, onPage }: { page: number; total: number; perPage: number; onPage: (page: number) => void }) {
  const pages = Math.max(1, Math.ceil(total / perPage))
  if (pages <= 1) return null
  return (
    <div className="mt-3 flex items-center gap-3 text-sm">
      <Button variant="secondary" disabled={page <= 1} onClick={() => onPage(page - 1)}>Previous</Button>
      <span>Page {page} of {pages}</span>
      <Button variant="secondary" disabled={page >= pages} onClick={() => onPage(page + 1)}>Next</Button>
    </div>
  )
}

export function Card({ title, children }: { title?: string; children: ReactNode }) {
  return (
    <section className="mb-4 rounded-lg border border-slate-200 bg-white p-4">
      {title && <h2 className="mb-3 text-base font-semibold">{title}</h2>}
      {children}
    </section>
  )
}

export function Notice({ children, tone = 'info' }: { children: ReactNode; tone?: 'info' | 'success' }) {
  return <div className={`mb-4 rounded-md p-3 text-sm ${tone === 'success' ? 'bg-emerald-50 text-emerald-800' : 'bg-slate-100 text-slate-700'}`} role="status">{children}</div>
}
