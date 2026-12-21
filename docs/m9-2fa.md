# M9: platform 2FA (TOTP and recovery codes)

Platform operators only. Tenant logins are unchanged. Decision: `docs/m9-spec.md` section 9, answer 5.
All paths are under `/api/v1/platform`, with the usual `success, message, data, meta` and `error.code, error.details` wrapper.

## States

```
password ok ─┬─ next = "enroll" → POST /auth/2fa/enroll → scan → POST /auth/2fa/confirm → token + recovery codes
             └─ next = "verify" → POST /auth/2fa/verify (app code or recovery code)     → token
```

- `POST /auth/login` **never returns a token**. It returns a challenge, which opens only the endpoints below.
- The challenge goes in the request **body**, not in `Authorization`. Keep it in memory only. A page reload starts again at the password.
- A challenge works for one successful sign-in. It lasts 5 minutes for `verify` and 15 for `enroll`, and ends after 5 wrong codes.
- An operator without 2FA can do nothing but enrol.

## Endpoints

### `POST /auth/login` (no token)
Request: `{ email, password }`
```
200 data: { challenge: string, next: "verify"|"enroll", expires_at: ISO }
```
401 `invalid_credentials`, 422 `validation_failed`, 429 `too_many_requests`, as before.

### `POST /auth/2fa/enroll` (no token; `next` = `enroll`)
Request: `{ challenge }`
```
200 data: { secret: string, otpauth_uri: string }
```
- `secret` is the manual key: 32 base32 characters without spaces. Show it in groups of 4.
- `otpauth_uri` is for a QR code. Draw it in the browser; never send it to an outside QR service.
- Calling it again with the same challenge returns the same key. A new challenge gives a new key.

### `POST /auth/2fa/confirm` (no token; `next` = `enroll`)
Request: `{ challenge, code }`, where `code` is a **string** of 6 digits (leading zeros matter).
```
200 data: { token: string, expires_at: ISO, recovery_codes: string[10] }
```
This signs the operator in and turns 2FA on. **The recovery codes are never shown again**: make the operator say they saved them before moving on.
Example code: `k3vq-7mza-p2xd-h6tw`.

### `POST /auth/2fa/verify` (no token; `next` = `verify`)
Request: `{ challenge, code }` **or** `{ challenge, recovery_code }`, never both. Recovery codes ignore case, spaces and dashes.
```
200 data: { token: string, expires_at: ISO, recovery_codes_left: int }
```
Warn when `recovery_codes_left` is low (3 or fewer).

### `POST /auth/2fa/recovery-codes` (signed in)
Request: `{ password, code }`. Needs an app code; a recovery code is not accepted.
```
200 data: { recovery_codes: string[10] }
```
All older codes stop working at once. The operator stays signed in.

### `GET /auth/me` (signed in)
Adds `two_factor: { recovery_codes_left: int }`.

## Error codes

| Status | `error.code` | Where | Screen |
|---|---|---|---|
| 401 | `challenge_invalid` | enroll, confirm, verify | Expired, used, ended by wrong codes, or the account is disabled. Go back to the password with the message |
| 422 | `code_invalid` | confirm, verify | Wrong or already used. `error.details.attempts_left` says how many tries this challenge has. Stay on the page |
| 422 | `confirmation_failed` | recovery-codes | Password or code is wrong; the server does not say which. The operator stays signed in |
| 422 | `validation_failed` | all | Wrong format. Does not use up an attempt |
| 429 | `too_many_requests` | all | `Retry-After` header in seconds. A new password login does not lift it |
| 401 | `unauthenticated` | signed-in routes | As before: back to login |

**Each app code works once.** Someone who signs in and immediately regenerates recovery codes must wait for the next code, up to 30 seconds. Say so next to the field.

## Rules

- RFC 6238: SHA-1, 6 digits, 30 seconds, one step of drift each way. A step at or below the last used one is refused.
- Code attempts, right or wrong: 10 per 15 minutes and 50 per day per operator, and 30 per 15 minutes per IP address at login. Regenerating recovery codes counts towards the operator's limit.
- Tokens last 8 hours. Tokens issued before 2FA are refused.
- The key is encrypted with `APP_KEY`. Recovery codes (80 random bits) and challenges are stored only as SHA-256 hashes.
- Audit actions: `platform.login` (with `method`), `platform.2fa_enrolled`, `platform.2fa_failed`, `platform.2fa_recovery_used`, `platform.2fa_recovery_regenerated`, `platform.2fa_reset`. Once a limit is reached, one row per limit and window. Never a code, key or URI.

## Lost phone

1. Sign in with a recovery code.
2. Without one, check by another channel that it really is the operator, then on the server run:
   ```
   php artisan rms:platform:2fa-reset <email>
   ```
   It removes the key and recovery codes, ends the operator's sessions and challenges, and lifts the operator's code limit. They enrol again at the next login.

After a reset, and for a new operator, **the password alone is enough to enrol**. Enrol straight away. If the password may be known to others, change it first with `rms:platform:user <email>`.

There is no way to move 2FA to a new phone from the console: use the reset command.

## Going live

`platform_access_tokens` gets a new column, so the control migration must run before this code serves the console:
`php artisan migrate --path=database/migrations/control`. Every operator is signed out and enrols at the next login.
