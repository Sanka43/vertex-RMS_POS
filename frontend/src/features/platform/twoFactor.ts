import { useEffect, useState } from 'react'
import { ApiError } from '../../shared/api'

/** Plain words for 2FA refusals (docs/m9-2fa.md "Error codes"). Never echoes the code typed. */
export function twoFactorMessage(e: unknown): string {
  if (!(e instanceof ApiError)) return (e as Error).message
  if (e.code === 'code_invalid') {
    const left = Number(e.details.attempts_left)
    return Number.isFinite(left) ? `That code is wrong or was already used. ${left} ${left === 1 ? 'try' : 'tries'} left.` : 'That code is wrong or was already used.'
  }
  if (e.code === 'too_many_requests') {
    const s = Number(e.details.retry_after)
    return s > 0 ? `Too many attempts. Try again in ${s >= 120 ? `${Math.ceil(s / 60)} minutes` : `${s} seconds`}.` : 'Too many attempts. Try again later.'
  }
  if (e.code === 'confirmation_failed') return 'The password or the app code is wrong.'
  return e.message
}

/** Deadline (ms) after a 429, or 0. Call it where the error is caught, not during render. */
export function retryUntil(e: unknown): number {
  const s = e instanceof ApiError && e.code === 'too_many_requests' ? Number(e.details.retry_after) || 0 : 0
  return s > 0 ? Date.now() + s * 1000 : 0
}

/** Whole seconds left until `until`, ticking each second; 0 when free. */
export function useCountdown(until: number) {
  const [left, setLeft] = useState(0)
  useEffect(() => {
    const tick = () => { const v = Math.max(0, Math.ceil((until - Date.now()) / 1000)); setLeft(v); return v }
    const t = window.setInterval(() => { if (tick() === 0) window.clearInterval(t) }, 1000)
    const first = window.setTimeout(tick, 0)
    return () => { window.clearInterval(t); window.clearTimeout(first) }
  }, [until])
  return left
}

export const sixDigits = (v: string) => v.replace(/\D/g, '').slice(0, 6)

