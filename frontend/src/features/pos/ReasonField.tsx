import { Field, Textarea } from '../../shared/ui'

export function ReasonField({ value, onChange, chips, error }: { value: string; onChange: (v: string) => void; chips: string[]; error?: string[] }) {
  return (
    <Field label="Reason" error={error}>
      <div className="mb-2 flex flex-wrap gap-2">
        {chips.map((c) => <button type="button" key={c} onClick={() => onChange(c)} className="rounded-full border border-slate-300 px-3 py-1.5 text-xs hover:bg-slate-100">{c}</button>)}
      </div>
      <Textarea rows={2} minLength={3} maxLength={255} required value={value} onChange={(e) => onChange(e.target.value)} />
    </Field>
  )
}
