import { useCallback, useEffect, useState } from 'react'
import { ApiError, type FieldErrors } from './api'

export function useLoad<T>(load: () => Promise<T>) {
  const [data, setData] = useState<T | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)

  const [attempt, setAttempt] = useState(0)
  const [prevKey, setPrevKey] = useState({ load, attempt })

  // Reset during render when the request changes, instead of inside the effect.
  if (prevKey.load !== load || prevKey.attempt !== attempt) {
    setPrevKey({ load, attempt })
    setLoading(true)
    setError(null)
  }

  useEffect(() => {
    let live = true
    load()
      .then((value) => { if (live) setData(value) })
      .catch((e: Error) => { if (live) setError(e.message) })
      .finally(() => { if (live) setLoading(false) })
    return () => { live = false }
  }, [load, attempt])

  const reload = useCallback(() => setAttempt((n) => n + 1), [])

  return { data, error, loading, reload }
}

/** Tracks a form submit: busy flag, a general error and per-field validation errors. */
export function useSubmit() {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [fields, setFields] = useState<FieldErrors>({})

  const run = useCallback(async (action: () => Promise<unknown>) => {
    setBusy(true)
    setError(null)
    setFields({})
    try {
      await action()
      return true
    } catch (e) {
      if (e instanceof ApiError) {
        setFields(e.fields)
        setError(e.status === 403 ? 'You do not have permission to do this.' : e.message)
      } else setError('Something went wrong.')
      return false
    } finally {
      setBusy(false)
    }
  }, [])

  return { busy, error, fields, run }
}

