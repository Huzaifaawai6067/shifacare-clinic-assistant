# Connecting the Figma frontend (for the frontend partner)

You never need to touch PHP. Everything goes through `public/assets/js/api.js`, which exposes `window.ShifaAPI`.

## 1. Include the client
```html
<script src="assets/js/api.js"></script>
<script src="assets/js/your-app.js"></script>
```
Your HTML can replace `public/index.php` (keep the file name, or rename to `index.html` and update `DirectoryIndex` in `.htaccess`). Keep pages on the **same domain/folder** as `api.php` (cookies are same-origin).

> **Fair play:** your partner's design must stay this team's own work. Do not use another team's code or UI.

## 2. Functions (all return `Promise<{ok, message?, data?, error?, status}>`)
| Call | Use |
|---|---|
| `ShifaAPI.state()` | On page load. `data.authenticated` decides login vs app screen |
| `ShifaAPI.login(email, password)` | Login form |
| `ShifaAPI.logout()` | Logout button |
| `ShifaAPI.chat(text)` | Send message |
| `ShifaAPI.interpret(text)` | Loading-message steps (call together with `chat`) |
| `ShifaAPI.confirm(card)` | Green Confirm button |
| `ShifaAPI.rejectProposal(card)` | Red Cancel button (discards proposal only) |
| `ShifaAPI.appointments({doctor_id, date})` | Reception table / patient list |
| `ShifaAPI.history()` | Reception change history |
| `ShifaAPI.reset()` | Reception Reset button |
| `ShifaAPI.doctors()` | Doctor list |

CSRF tokens are handled inside `api.js`.

## 3. Screens and what to show

**Login**
- Clinic name + clinic date (`state().data.clinic.display`, e.g. "Clinic date: Tue 15 Dec 2026, 09:00").
- 5 demo buttons that fill email + `Demo123!`. Do not add OTP/captcha/signup (judges must log in directly).
- On error show `res.error.message`.

**Patient**
```js
const s = await ShifaAPI.state();
renderAppointments(s.data.appointments);
renderChat(s.data.chat_history);
showCard(s.data.pending_confirmation);   // may be null

async function send(text) {
  disableInput(true);                       // prevents double submit
  showLoading('Understanding your request...');
  ShifaAPI.interpret(text).then(p => p.ok && rotateLoading(p.data.loading_steps));
  const r = await ShifaAPI.chat(text);
  hideLoading(); disableInput(false);
  if (!r.ok) return showError(r.error.message);        // 401 -> go to login
  addAssistantBubble(r.data.reply, r.data.source_label, r.data.notice);
  showSlotButtons(r.data.alternatives);                 // click -> send(alt.reply_text)
  showCard(r.data.pending_confirmation);                // null -> hide card
  renderAppointments(r.data.appointments);
}
```
Confirmation card: show `doctor_name`, `old_display` -> `new_display` (BOOK has no old, CANCEL has no new), a **green Confirm** and a **red Cancel**. After clicking, disable both buttons until the response arrives.
```js
const r = await ShifaAPI.confirm(card);
if (r.ok) { success(r.message); renderAppointments(r.data.appointments); }
else { error(r.error.message); showSlotButtons(r.data?.alternatives || []); }
```
Styling hints: `r.data.kind === 'emergency'` -> red alert bubble. `r.data.changed` -> green success bubble. `r.data.error_code` -> amber bubble. `source_label` -> small grey text under bubbles ("AI assistant" vs "Clinic scheduler (offline rules)").

**Reception**
- Table columns: patient, doctor, date, time, status. Filters: doctor dropdown (`doctors`), date input. Both go to `appointments({doctor_id, date})`.
- Change history list: show `summary` (e.g. "Rescheduled from Thu 17 Dec 11:00 to Fri 18 Dec 11:00 by patient").
- Reset demo data button (with a confirm dialog), then reload table + history.
- Refresh every ~10 s.

## 4. Must-keep rules (marks depend on them)
1. Render all text with `textContent` (or React text nodes): never `innerHTML` with chat text.
2. Always show a **specific** loading message while waiting (10 marks).
3. Never show "booked"/"moved" until `confirm` returns `ok: true`.
4. Always re-render My appointments from the response.
5. Clinic date visible on screen.
6. Mobile friendly (judges may test on a phone).

## 5. Testing your screens
Log in as Reception -> Reset. Then run the flow in `docs/DEMO_SCRIPT.md`. Nothing on the backend needs to change.
