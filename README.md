# ShifaCare — AI Clinic Booking Assistant

AI-assisted appointment management for **ShifaCare Family Clinic, Islamabad** (a fictional clinic). Built for Infinity Hack '26.

## Project overview

ShifaCare lets a logged-in patient book, reschedule or cancel appointments by chatting in plain English or Roman Urdu (for example *"Parson busy hoon, Friday kar do"*). An AI model interprets the request. The PHP backend checks the real doctor schedule and the appointments in MySQL, then shows the patient a confirmation card. Nothing in the database changes until the patient confirms.

Reception staff see every appointment, can filter by doctor, date and status, review the change history, and reset the demo data.

## Team information

| | |
|---|---|
| Team ID | IH-RKP2CA |
| Team name | Vibebotics |
| University | FAST Lahore (Muhammad Huzaifa Awais, Hamna Binte Kamran); COMSATS (Zaira Harmain) |

| Member | Role | Responsibilities |
|---|---|---|
| Hamna Binte Kamran | Frontend and submission | Frontend design, UI/UX, Figma AI prototyping, login, patient and reception screens, frontend integration coordination, GitHub repository, demo video, final submission |
| Zaira Harmain | Frontend and submission | Frontend design, UI/UX, Figma AI prototyping, login, patient and reception screens, frontend integration coordination, GitHub repository, demo video, final submission |
| Muhammad Huzaifa Awais | Backend and deployment | PHP backend, MySQL database, authentication, API, OpenRouter integration, appointment validation, double-booking prevention, confirmation workflow, reception features, Namecheap deployment |

## Live demo

https://huzaifaawais.me

## Demo video

https://drive.google.com/file/d/1VJuoWlPhCsY-FB7jDQIDHyuUdDVI5lo6/view?usp=sharing

## Figma design

The interface was designed with Figma AI (Figma Make) and rebuilt as HTML and Tailwind CSS connected to the PHP API. The production UI uses one plain font (DM Sans) for readability.
Figma link: not public

Screenshots of the integrated application (local test environment; the label "Clinic scheduler (offline rules)" appears because no AI key was configured there):

| Login | Patient dashboard | Reception dashboard |
|---|---|---|
| ![Login](docs/screenshots/login.png) | ![Patient dashboard](docs/screenshots/patient-dashboard.png) | ![Reception dashboard](docs/screenshots/reception-dashboard.png) |

Mobile view: [docs/screenshots/mobile-patient.png](docs/screenshots/mobile-patient.png)

## Key features

Implemented:
- Demo login and logout with the five required accounts (no signup).
- Patient dashboard: chat assistant, "Your next appointment", "My appointments", doctor schedules.
- Reception dashboard: appointment register with doctor, date, status and text filters; summary counts; change history; Reset Demo Data.
- AI-assisted booking, rescheduling and cancellation.
- English and Roman Urdu requests (kal, parson, aaj, juma, "kar do", "saade 4", "rehne do").
- Conversation memory for follow-ups ("Yes", "11:30 is fine", "No, leave it", "the first one").
- Availability checked against MySQL on every request.
- Confirmation card before any change; nothing changes until Confirm (or a typed "Yes").
- Database-level double-booking prevention, also when two patients confirm at the same moment.
- Nearest real free slots suggested when a request is not possible.
- Working-day, working-hours, 30-minute-slot, closed-weekend and past-date validation.
- Patient privacy: each patient sees only their own data; prompt-injection attempts are refused.
- Emergency detection (English and Roman Urdu) that stops booking and tells the patient to call 1122.
- Descriptive loading messages, e.g. "Checking Dr. Nadia Rehman's availability on Friday 18 December 2026...".
- AI provider fallback (OpenRouter → Groq → Gemini), then a built-in offline scheduler, clearly labelled.
- Responsive layout (desktop and mobile).

Not implemented: doctor login screen (optional bonus in the challenge), signup, password reset.

## Technology stack

- Figma AI (Figma Make): design
- HTML5, CSS3, Tailwind CSS (compiled to a static file, no CDN), vanilla JavaScript (Fetch API, JSON)
- DM Sans font and Lucide icons, bundled locally
- PHP 8.2+ (no framework), PDO, PHP sessions
- MySQL / MariaDB (InnoDB, utf8mb4)
- OpenRouter API (primary), Groq and Google Gemini (fallbacks) via PHP cURL
- Apache `.htaccess`, Namecheap shared hosting (cPanel, phpMyAdmin)

## System architecture

```mermaid
flowchart LR
    U[Patient / Reception] --> F[Frontend<br/>index.php + app.js + api.js]
    F -->|Fetch JSON + CSRF token| A[PHP API<br/>public/api.php]
    A --> AU[Auth + roles<br/>Session, AuthMiddleware]
    A --> C[ChatService]
    C --> S[SafetyService<br/>emergency / privacy]
    C --> AI[AIService<br/>intent only]
    AI --> OR[(OpenRouter)]
    AI -.fallback.-> GQ[(Groq)]
    AI -.fallback.-> GM[(Gemini)]
    C --> L[LocalIntentService<br/>offline English + Roman Urdu]
    C --> AV[AvailabilityService<br/>rules + free slots]
    C --> AP[AppointmentService<br/>proposals + confirm]
    AP --> DB[(MySQL<br/>UNIQUE active slot)]
    AV --> DB
    A --> R[Reception + Reset]
    R --> DB
```

The AI only interprets the request and returns strict JSON (`proposed_action`, `appointment_id`, `doctor_id`, `new_datetime`). PHP validates that output like any other untrusted input, checks availability and ownership, creates a server-side proposal, and writes to MySQL only after the patient confirms.

## Clinic scenario

Fixed clinic date: **Tuesday 15 December 2026, 09:00 (Asia/Karachi)**, set once in `config/config.php` (`CLINIC_TODAY`, `CLINIC_TIME`). Slots are 30 minutes, the last slot starts 30 minutes before closing, and the clinic is closed on Saturday and Sunday.

| Doctor | Speciality | Working days | Hours |
|---|---|---|---|
| Dr. Nadia Rehman | General Physician | Monday–Friday | 10:00–13:00 |
| Dr. Kashif Mir | Dentist | Monday, Wednesday, Friday | 15:00–18:00 |
| Dr. Amna Farooq | Paediatrician | Tuesday, Thursday | 11:00–14:00 |

## Demo login credentials

All accounts use the password `Demo123!` (fictional accounts required by the challenge).

| Account | Email | Role |
|---|---|---|
| Reception Admin | reception@shifacare.example | Reception |
| Bilal Hassan | bilal@shifacare.example | Patient |
| Usama Tariq | usama@shifacare.example | Patient |
| Rabia Anwar | rabia@shifacare.example | Patient |
| Hira Siddiqui | hira@shifacare.example | Patient |

## Initial seeded appointments

| Patient | Doctor | Date | Time |
|---|---|---|---|
| Bilal Hassan | Dr. Nadia Rehman | 17 December 2026 | 11:00 |
| Usama Tariq | Dr. Kashif Mir | 16 December 2026 | 16:00 |
| Rabia Anwar | Dr. Amna Farooq | 17 December 2026 | 11:00 |
| Hira Siddiqui | None | — | — |

## Installation and setup

### Namecheap (cPanel, no terminal)
Full beginner guide: [docs/NAMECHEAP_DEPLOYMENT.md](docs/NAMECHEAP_DEPLOYMENT.md)
1. Download this repository (Code → Download ZIP).
2. cPanel → MySQL Databases: create a database (e.g. `cpaneluser_shifacare`).
3. Create a database user and give it ALL PRIVILEGES on that database.
4. phpMyAdmin → select the database → Import → `database/database.sql`.
5. Upload `app/`, `config/`, `storage/` to `/home/USER/shifacare-private/`, and the contents of `public/` to `/home/USER/public_html/clinic/`.
6. Copy `config/config.example.php` to `config/config.php` and fill in the database values.
7. Add the OpenRouter key (and optionally Groq and Gemini keys) in the same file.
8. cPanel → Select PHP Version → 8.2 or newer.
9. Enable the `pdo_mysql`, `mysqlnd`, `curl` and `mbstring` extensions.
10. Open `https://your-domain/clinic/api.php?action=health` (should show `"status":"ok"`), then `https://your-domain/clinic/`.
11. Log in with each of the five demo accounts.

### Local
```bash
mysql -u root -e "CREATE DATABASE shifacare CHARACTER SET utf8mb4"
mysql -u root shifacare < database/database.sql
cp config/config.example.php config/config.php   # then edit DB_* and API keys
cd public && php -S 127.0.0.1:8000
# open http://127.0.0.1:8000
```

## Environment variables

Read by `config/config.php`. Each one can be set as a server environment variable or typed into `config.php`. Template: [.env.example](.env.example). Real values are never committed.

```env
CLINIC_TODAY=2026-12-15
CLINIC_TIME=09:00:00
CLINIC_TIMEZONE=Asia/Karachi
DB_HOST=localhost
DB_PORT=3306
DB_NAME=
DB_USER=
DB_PASS=
OPENROUTER_API_KEY=
OPENROUTER_MODELS=openrouter/free,meta-llama/llama-3.3-70b-instruct:free
GROQ_API_KEY=
GROQ_MODELS=openai/gpt-oss-120b,qwen/qwen3.6-27b
GEMINI_API_KEY=
GEMINI_MODELS=gemini-3.8-flash,gemini-flash-latest
APP_PUBLIC_URL=
APP_DEBUG=0
```
Optional tuning: `AI_CONNECT_TIMEOUT`, `AI_REQUEST_TIMEOUT`, `AI_TOTAL_BUDGET`, `SESSION_IDLE_MINUTES`, `CONFIRMATION_TTL_MINUTES`, `RATE_LIMIT_CHAT_PER_MIN`, `RATE_LIMIT_LOGIN_PER_5_MIN`.

## How the application works

1. The patient logs in (PHP session, password checked with `password_verify`).
2. The patient types a request in English or Roman Urdu.
3. The safety check runs first (emergency, medical-advice and privacy requests).
4. The AI interprets the request into strict JSON. The local parser fills in if every AI provider fails, and also cross-checks explicit dates and times.
5. PHP validates the doctor, day, hours, 30-minute slot, past dates, availability and appointment ownership.
6. If the slot is free, the backend stores a server-side proposal with a random token and the patient sees a confirmation card. If it is not free, the patient sees the reason and the nearest real free slots.
7. The patient confirms or rejects. Confirm re-checks everything inside a MySQL transaction, saves the change and writes a change-log row.
8. "My appointments" and "Your next appointment" refresh from the response.
9. Reception sees the updated appointment and history (the view auto-refreshes every 10 seconds).

## Security and data integrity

- Passwords stored with bcrypt (`password_hash` / `password_verify`).
- PDO prepared statements only (no string-built SQL with user input).
- Session authentication with ID regeneration on login and Secure / HttpOnly / SameSite cookies.
- Role-based authorization on every endpoint; the role is read from the database, never from the client or the AI.
- CSRF token required on every POST.
- Appointment ownership checked on every proposal and again at confirmation.
- Server-side confirmation tokens (only the SHA-256 hash is stored), with a 10-minute expiry and single use.
- `UNIQUE(doctor_id, slot_datetime, active_flag)` with a generated `active_flag` (1 when BOOKED, NULL otherwise): a doctor can never hold two booked appointments at the same time; cancelled rows keep their history.
- Transactions for confirm and reset; a reset blocks confirmations while it runs.
- Emergency, medical-advice and prompt-injection handling before any AI call; AI replies that mention other patients are replaced.
- API keys and the database password live only in `config/config.php` on the server (outside `public_html`, never in the frontend or this repository).
- Rate limits on failed logins and chat messages; generic public error messages; private logs.
- All chat text is rendered with `textContent` (no HTML injection).

## Testing

Automated suite: [tests/run.php](tests/run.php), with details in [tests/TEST_CASES.md](tests/TEST_CASES.md). The suite runs real HTTP requests against a MariaDB database.

| Area | Local automated tests | Live site |
|---|---|---|
| Demo logins (all five) | Passed | _Not yet tested_ |
| Appointment booking | Passed | _Not yet tested_ |
| Rescheduling | Passed | _Not yet tested_ |
| Cancellation | Passed | _Not yet tested_ |
| Double-booking prevention (incl. simultaneous confirms) | Passed | _Not yet tested_ |
| Confirmation required / Cancel leaves data unchanged | Passed | _Not yet tested_ |
| Closed-day handling | Passed | _Not yet tested_ |
| Doctor off-day handling | Passed | _Not yet tested_ |
| Privacy protection | Passed | _Not yet tested_ |
| Emergency handling | Passed | _Not yet tested_ |
| Roman Urdu | Passed | _Not yet tested_ |
| Reception filters | Passed | _Not yet tested_ |
| Change history | Passed | _Not yet tested_ |
| Reset functionality | Passed | _Not yet tested_ |
| Real OpenRouter / Groq / Gemini responses | Not testable locally (simulated responses only) | _Not yet tested_ |

Last local results:
- Backend suite: 267 passed, 0 failed (PHP built-in server, MariaDB 10.11), and 259 passed on Apache over HTTPS with `.htaccess`.
- Browser end-to-end run in headless Chrome: 13 of 13 checks passed.

## Known limitations

- Free AI tiers have small rate limits (OpenRouter free accounts get about 50 requests a day). If every provider fails, the app uses its built-in offline scheduler, which handles common phrasings but not every possible sentence.
- External AI requests need an internet connection from the server.
- The clinic date is fixed to 15 December 2026, 09:00 for judging.
- All patients and appointments are fictional; this is a hackathon prototype, not a production medical records system.
- A reschedule keeps the same doctor; to switch doctors, cancel and book again.
- Plain weekday names include today ("Tuesday" on Tuesday 15 December means today); "next Tuesday" means 22 December.
- No doctor login, signup or password reset.

## Project structure

```
public/      index.php, api.php, .htaccess, locate_app.php, assets/ (css, js, fonts)
app/         Controllers, Services, Models, Middleware, Core, bootstrap.php, helpers.php
config/      config.example.php, ai_prompt.php
database/    database.sql (schema + seed data)
storage/     logs/ (private, blocked from the web)
tests/       run.php, TEST_CASES.md
docs/        API_DOCUMENTATION.md, FRONTEND_INTEGRATION.md, NAMECHEAP_DEPLOYMENT.md, DEMO_SCRIPT.md, screenshots/
```
