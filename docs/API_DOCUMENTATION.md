# ShifaCare API

Single entry point: `api.php?action=<name>`. All requests and responses are JSON (`utf-8`).

## Conventions

**Success**
```json
{ "ok": true, "message": "optional human text", "data": { } }
```
**Error**
```json
{ "ok": false, "error": { "code": "SLOT_UNAVAILABLE", "message": "Human readable text" }, "data": { } }
```
`data` on errors is optional (used for `appointments` / `alternatives` on confirm errors).

**Headers**
| Header | When |
|---|---|
| `Content-Type: application/json` | every POST |
| `X-CSRF-Token: <token>` | every POST (including login/logout) |
| Cookie `SHIFASESSID` | sent automatically by the browser (`credentials: 'same-origin'`) |

**CSRF:** call `GET state` first. Its `data.csrf_token` (also returned by `login`/`logout`) goes into `X-CSRF-Token`. The token changes after login, so always store the newest one. `api.js` does all of this for you.

**Auth:** PHP session cookie (HttpOnly, Secure on HTTPS, SameSite=Lax, 120 min idle expiry). The patient and role always come from the server session: never send `patient_id` or `role`.

## Endpoints

| Method | Action | Who | Purpose |
|---|---|---|---|
| POST | `login` | anyone | Log in |
| POST | `logout` | anyone | Log out |
| GET | `state` | anyone | Session + everything to draw the UI (call on page load) |
| POST | `chat` | PATIENT | Send a chat message |
| POST | `interpret` | PATIENT | Fast loading-message preview (no AI, no changes) |
| POST | `confirm` | PATIENT | Confirm or reject a proposal |
| GET | `doctors` | logged in | Doctor list |
| GET | `appointments` | logged in | Patient: own. Reception: all (+filters) |
| GET | `history` | RECEPTION | Change history |
| POST | `reset` | RECEPTION | Reset demo data |
| GET | `health` | anyone | Status check (no secrets) |

### POST login
Request: `{ "email": "bilal@shifacare.example", "password": "Demo123!" }`
Response `data`: same as `state` when logged in. Errors: `VALIDATION_ERROR` 422, `INVALID_CREDENTIALS` 401, `RATE_LIMITED` 429 (20 failed attempts / 5 min / IP).

### POST logout
Response `data`: `{ "authenticated": false, "csrf_token": "..." }`

### GET state
Logged out:
```json
{ "authenticated": false, "session_expired": false, "csrf_token": "...", "clinic": { ... } }
```
Logged in (patient):
```json
{
  "authenticated": true,
  "csrf_token": "...",
  "user": { "id": 2, "name": "Bilal Hassan", "email": "bilal@shifacare.example", "role": "PATIENT" },
  "clinic": { "name": "ShifaCare Family Clinic, Islamabad", "today": "2026-12-15", "time": "09:00", "timezone": "Asia/Karachi", "display": "Clinic date: Tue 15 Dec 2026, 09:00" },
  "reset_version": 3,
  "ai_enabled": true,
  "doctors": [ Doctor ],
  "appointments": [ Appointment ],
  "chat_history": [ { "role": "user|assistant", "content": "...", "source": "ai|local|safety|system", "created_at": "..." } ],
  "pending_confirmation": ConfirmationCard | null
}
```
Reception gets `user`, `clinic`, `reset_version`, `ai_enabled`, `doctors` (no chat fields).
`pending_confirmation` after a refresh has `"token": null` but a `pending_id`: confirm with `pending_id`.

### POST chat
Request: `{ "message": "Parson busy hoon, Friday kar do" }` (1-500 chars)
Response `data`:
```json
{
  "reply": "Friday 18 December 2026 at 11:00 with Dr. Nadia Rehman is free. Move your appointment from ... ?",
  "source": "ai | local | safety | system",
  "source_label": "AI assistant (OpenRouter|Groq|Google Gemini) | Clinic scheduler (offline rules) | Safety check | Clinic system",
  "notice": "Offline scheduler used: ... (only when the AI failed)",
  "kind": "emergency | medical | privacy (only for safety replies)",
  "error_code": "SLOT_UNAVAILABLE | CLINIC_CLOSED | ... (when a request was not possible)",
  "pending_confirmation": ConfirmationCard | null,
  "pending_discarded": true,
  "alternatives": [ { "datetime": "2026-12-18 10:30:00", "display": "Friday 18 December 2026 at 10:30", "doctor_id": 1, "doctor_name": "Dr. Nadia Rehman", "reply_text": "10:30 on Friday 18 December is fine" } ],
  "changed": false,
  "confirmed_action": "BOOK | RESCHEDULE | CANCEL (when a chat 'Yes' confirmed)",
  "appointments": [ Appointment ]
}
```
Rules for the UI:
- Show `reply` as text (use `textContent`, never `innerHTML`).
- If `pending_confirmation` is not null show the confirmation card; otherwise hide any card.
- `alternatives`: show as buttons; on click send `reply_text` as a new chat message.
- Always re-render "My appointments" from `appointments`. `changed: true` means data changed (flash it).
- Errors: `CHAT_FAILED` 500, `RATE_LIMITED` 429 (20 msgs/min), `MESSAGE_TOO_LONG` 422.

### POST interpret
Request: `{ "message": "..." }` -> `data.loading_steps`: e.g.
`["Understanding your request with the AI assistant...", "Finding your appointment...", "Checking Dr. Nadia Rehman's availability on Friday 18 December 2026...", "Looking for the nearest free slots if needed...", "Preparing your answer..."]`
Fire it at the same time as `chat` and rotate the steps every ~1.4 s until `chat` returns.

### POST confirm
Request:
```json
{ "token": "<from card>", "pending_id": 12, "decision": "confirm" }
```
`decision: "cancel"` only discards the proposal (**it never cancels an appointment**; cancelling an appointment is a proposal with `action: "CANCEL"` that you *confirm*).
Send `token` when you have it; after a page refresh send `pending_id` only.

Success `data`: `{ "action": "RESCHEDULE", "appointment_id": 1, "appointments": [ ... ] }`, `message` = success text.
Errors (with `data.appointments` and `data.alternatives`):

| Code | HTTP | Meaning |
|---|---|---|
| `TOKEN_INVALID` | 400/403 | Bad token or not your proposal |
| `ALREADY_CONFIRMED` | 409 | Double click: already done once |
| `TOKEN_USED` | 409 | Proposal was discarded or replaced |
| `DATA_RESET` | 409 | Reset happened after the proposal |
| `TOKEN_EXPIRED` | 410 | Older than 10 minutes |
| `STALE_CONFIRMATION` | 409 | Appointment changed meanwhile |
| `APPOINTMENT_NOT_FOUND` / `APPOINTMENT_CANCELLED` | 404/409 | |
| `SLOT_UNAVAILABLE` | 409 | Someone booked it first: `alternatives` has real free slots |
| other validation codes | 422 | e.g. `PAST_DATETIME` |

### GET doctors
`data.doctors`: `[ Doctor ]`

### GET appointments
Patient: `{ "scope": "mine", "appointments": [ Appointment ] }` (query params ignored).
Reception: `?doctor_id=1&date=2026-12-18&status=BOOKED` (all optional) -> `{ "scope": "all", "appointments": [ Appointment + patient_id, patient_name, updated_at ] }`

### GET history (reception)
`data.history`:
```json
[{ "id": 1, "appointment_id": 1, "action": "RESCHEDULED", "patient_name": "Bilal Hassan", "doctor_name": "Dr. Nadia Rehman",
   "old_datetime": "2026-12-17 11:00:00", "new_datetime": "2026-12-18 11:00:00", "old_status": "BOOKED", "new_status": "BOOKED",
   "changed_by": "Bilal Hassan", "changed_by_role": "PATIENT", "created_at": "2026-12-15 11:15:18",
   "summary": "Rescheduled from Thu 17 Dec 11:00 to Fri 18 Dec 11:00 by patient" }]
```

### POST reset (reception)
Response: `message` + `data.reset_version`. Restores the 3 seed appointments; deletes all history, chats and pending proposals.

### GET health
`{ "status": "ok", "database": "ok", "ai_configured": true, "ai_providers": ["OpenRouter","Groq","Google Gemini"], "clinic": {...}, "time": "..." }`, or 503 `SERVICE_UNAVAILABLE`.

## Shapes

**Doctor**
```json
{ "id": 1, "name": "Dr. Nadia Rehman", "specialty": "General Physician", "working_days": [1,2,3,4,5], "days_label": "Monday to Friday", "start_time": "10:00", "end_time": "13:00", "last_slot": "12:30" }
```
**Appointment**
```json
{ "id": 1, "doctor_id": 1, "doctor_name": "Dr. Nadia Rehman", "specialty": "General Physician", "slot_datetime": "2026-12-17 11:00:00", "date": "2026-12-17", "time": "11:00", "display": "Thursday 17 December 2026 at 11:00", "status": "BOOKED" }
```
**ConfirmationCard**
```json
{ "token": "64-hex or null", "pending_id": 12, "action": "BOOK|RESCHEDULE|CANCEL", "appointment_id": 1, "doctor_id": 1,
  "doctor_name": "Dr. Nadia Rehman", "specialty": "General Physician",
  "old_datetime": "2026-12-17 11:00:00", "new_datetime": "2026-12-18 11:00:00",
  "old_display": "Thursday 17 December 2026 at 11:00", "new_display": "Friday 18 December 2026 at 11:00", "expires_in_seconds": 600 }
```
BOOK: `old_*` null. CANCEL: `new_*` null.

## Common error codes
`UNAUTHENTICATED` 401, `SESSION_EXPIRED` 401, `FORBIDDEN` 403, `CSRF_INVALID` 403, `NOT_FOUND` 404, `METHOD_NOT_ALLOWED` 405, `INVALID_JSON` 400, `REQUEST_TOO_LARGE` 413, `VALIDATION_ERROR` 422, `RATE_LIMITED` 429, `SERVER_ERROR` 500, `SERVICE_UNAVAILABLE` 503.

## Fetch examples (without api.js)
```js
let csrf = (await (await fetch('api.php?action=state', { credentials: 'same-origin' })).json()).data.csrf_token;

async function post(action, body) {
  const res = await fetch(`api.php?action=${action}`, {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
    body: JSON.stringify(body),
  });
  const json = await res.json();
  if (json.data && json.data.csrf_token) csrf = json.data.csrf_token;
  return json;
}

await post('login', { email: 'bilal@shifacare.example', password: 'Demo123!' });
const reply = await post('chat', { message: 'Move my appointment to Friday same time' });
if (reply.data.pending_confirmation) {
  const done = await post('confirm', { token: reply.data.pending_confirmation.token, pending_id: reply.data.pending_confirmation.pending_id, decision: 'confirm' });
}
```

## Dashboard refresh behaviour
- Patient: every `chat`/`confirm` response includes the fresh `appointments` list: no extra call needed.
- Reception: call `appointments` + `history` after login, after Reset, on filter change, and every 10 s (the test UI does this) so patient changes appear without a manual refresh.
- After `reset`, patients' chat history is empty on their next `state` call.
