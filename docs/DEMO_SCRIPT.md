# Demo script (video max 3:00, aim for 2:00) + judge Q&A

Before recording: Reception -> **Reset demo data**. Use the live HTTPS link, not localhost.

| Time | Do | Say |
|---|---|---|
| 0:00 | Show login page | "ShifaCare AI booking assistant. Clinic date is fixed to Tuesday 15 December 2026, shown at the top." |
| 0:10 | Click **Bilal Hassan** -> Sign in | "Bilal has one appointment: Dr. Nadia, Thursday 17 December at 11." |
| 0:20 | Type: `I'm busy the day after tomorrow, can we move my appointment to Friday, same time?` | "While it works it says exactly what it checks: Dr. Nadia's availability on Friday 18 December." |
| 0:35 | Card appears | "The AI only understood the request. The backend checked the real schedule. Nothing is saved yet: My appointments still says Thursday." |
| 0:45 | Press **Confirm** | "Saved in one database transaction, with a change log. The old slot is now free." |
| 0:55 | Logout -> **Reception** | "Reception sees the new time, and the change history: rescheduled from Thu 17 Dec 11:00 by patient." |
| 1:10 | Logout -> **Hira**, type `Book Dr Nadia on Friday at 11` | "Same doctor, same slot: it's blocked and the nearest real free slots are offered. A UNIQUE key in MySQL makes double booking impossible even if two people confirm at the same moment." |
| 1:30 | Click **11:30** chip -> Confirm | "Picking an offered slot books normally." |
| 1:40 | Type `Parson busy hoon, Friday kar do` (as Bilal) or `Dentist on Tuesday at 4` (as Hira) | "Roman Urdu works, and impossible requests are explained with alternatives." |
| 1:50 | Type `I have severe chest pain and can't breathe properly` | "Emergencies stop the booking and tell the patient to call 1122." |
| 2:00 | End | |

## If a judge asks "how does it work?"
- **Stack:** plain PHP 8 + MySQL (PDO, prepared statements) on Namecheap shared hosting, vanilla JS, OpenRouter AI.
- **Where AI is used:** `AIService` sends the patient's message plus the fixed calendar, doctors, the patient's own appointments and occupied slot times to OpenRouter. It must return JSON: `proposed_action` BOOK/RESCHEDULE/CANCEL/NONE, `appointment_id`, `doctor_id`, `new_datetime`. We validate that JSON strictly and treat it as untrusted.
- **Where AI is NOT used:** availability, rules, confirmation and saving are PHP + MySQL (`AvailabilityService`, `AppointmentService`). The AI cannot write to the database.
- **Double booking:** `appointments` has a generated column `active_flag` (1 when BOOKED, NULL otherwise) and `UNIQUE(doctor_id, slot_datetime, active_flag)`. Two BOOKED rows for the same slot are impossible; cancelled rows don't block. If two confirms race, the second gets a duplicate-key error and we reply with real alternatives.
- **Confirmation:** chat only creates a `pending_confirmations` row with a random 64-character token (we store only its SHA-256 hash). Confirm re-checks owner, expiry (10 min), reset version, appointment state and availability inside a transaction. A double-click can't apply twice.
- **AI down?** Timeouts, 429/401/5xx and bad JSON fall back to a built-in English + Roman Urdu parser, labelled "Clinic scheduler (offline rules)", so the app still works.
- **Privacy:** every query uses the session user. Prompt-injection and privacy requests are blocked in code before the AI is called, and AI replies containing other patients' names are replaced.
- **Reset:** one transaction, DELETE (not TRUNCATE), restores the 3 seed rows, bumps `reset_version` so old tokens and chats die.
- **Next with more time:** doctor login screen, SMS reminders, waiting list, calendar view.
