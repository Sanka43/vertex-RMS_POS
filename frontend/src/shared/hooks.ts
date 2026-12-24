import { useCallback, useEffect, useState } from 'react'
import { ApiError, type FieldErrors } from './api'
import { isRuleCode, ruleMessage } from './rules'

export function useLoad<T>(load: () => Promise<T>) {
  const [data, setData] = useState<T | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [status, setStatus] = useState<number | null>(null)
  const [loading, setLoading] = useState(true)

  const [attempt, setAttempt] = useState(0)
  const [prevKey, setPrevKey] = useState({ load, attempt })

  // Reset during render when the request changes, instead of inside the effect.
  if (prevKey.load !== load || prevKey.attempt !== attempt) {
    setPrevKey({ load, attempt })
    setLoading(true)
    setError(null)
    setStatus(null)
  }

  useEffect(() => {
    let live = true
    load()
      .then((value) => { if (live) setData(value) })
      .catch((e: Error & { status?: number }) => { if (live) { setError(e.message); setStatus(e.status ?? null) } })
      .finally(() => { if (live) setLoading(false) })
    return () => { live = false }
  }, [load, attempt])

  const reload = useCallback(() => setAttempt((n) => n + 1), [])

  return { data, error, status, loading, reload }
}

/** Tracks a form submit: busy flag, a general error and per-field validation errors. */
export function useSubmit(onForbidden?: () => void) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [fields, setFields] = useState<FieldErrors>({})
  const [code, setCode] = useState<string | null>(null)

  const run = useCallback(async (action: () => Promise<unknown>) => {
    setBusy(true)
    setError(null)
    setFields({})
    setCode(null)
    try {
      await action()
      return true
    } catch (e) {
      if (e instanceof ApiError) {
        setFields(e.fields)
        setCode(e.code)
        if (e.status === 403) onForbidden?.()
        setError(isRuleCode(e.code) ? ruleMessage(e) : e.status === 403 ? 'You do not have permission to do this.' : e.message)
      } else setError('Something went wrong.')
      return false
    } finally {
      setBusy(false)
    }
  }, [onForbidden])

  const clear = useCallback(() => { setError(null); setFields({}); setCode(null) }, [])

  return { busy, error, fields, code, run, clear, setError }
}

