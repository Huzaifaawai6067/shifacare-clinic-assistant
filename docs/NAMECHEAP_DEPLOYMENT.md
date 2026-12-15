# Deploying ShifaCare on Namecheap (step by step, no coding needed)

Your hosting (from your phpMyAdmin export): **MariaDB 11.4, PHP 8.4**. Both work with this app.

You need two things from me:
- `shifacare-namecheap-deploy.zip` (upload this to the server)
- your OpenRouter API key (starts with `sk-or-v1-`)

Inside the ZIP there are two folders:
```
shifacare-private/   -> goes OUTSIDE public_html (code, config, logs: never reachable from the web)
public_html/clinic/  -> goes INSIDE public_html (the website itself)
```

> Do **not** import `information_schema.sql`. That is MariaDB's own system schema. You will import `database.sql` from the ZIP into a NEW database.

---

## 1. Log in to Namecheap
Go to namecheap.com -> **Sign In** -> **Account** -> **Dashboard**.

## 2. Open cPanel
Dashboard -> **Hosting List** -> next to your hosting plan click **Go to cPanel**.

## 3. Select PHP 8.2 or newer
cPanel -> search **"Select PHP Version"** -> set **Current PHP version** to **8.2, 8.3 or 8.4** -> **Set as current**.
(Your server already reports PHP 8.4, which is fine.)

## 4. Enable PDO MySQL and cURL
Same page -> **Extensions** tab -> make sure these are ticked: **pdo_mysql**, **mysqlnd**, **curl**, **mbstring**, **json**. They save automatically.

## 5. Create a MySQL database
cPanel -> **MySQL Databases** -> "Create New Database" -> type `shifacare` -> **Create Database**.
cPanel adds your username in front, e.g. `abcduser_shifacare`. **Write down the full name.**

## 6. Create a database user
Same page -> "MySQL Users" -> username `shifa` -> click **Password Generator**, copy the password somewhere safe -> **Create User**.
Full username will look like `abcduser_shifa`. **Write it down.**

## 7. Give the user privileges
Same page -> "Add User To Database" -> choose the user and the database -> **Add** -> tick **ALL PRIVILEGES** -> **Make Changes**.

## 8. Import database.sql
cPanel -> **phpMyAdmin** -> click your new database (`abcduser_shifacare`) in the left list -> **Import** tab -> **Choose File** -> pick `database.sql` (inside `shifacare-private/database/` in the ZIP; extract the ZIP on your computer first) -> **Import** (bottom).
You should see 9 tables: `appointments, change_logs, chat_messages, conversation_state, doctors, pending_confirmations, rate_limits, settings, users`.

## 9 + 10 + 11. Upload and extract the files
1. cPanel -> **File Manager**. You start in `/home/abcduser/` (your home folder). You will see `public_html` there.
2. Click **Upload** -> choose `shifacare-namecheap-deploy.zip` -> wait for 100% -> **Go Back**.
3. Right-click the ZIP -> **Extract** -> extract to `/home/abcduser/` -> **Extract Files**.
4. You now have:
   - `/home/abcduser/shifacare-private/`  (private folder, step 10 done)
   - `/home/abcduser/public_html/clinic/` (public folder, step 9 done)
5. Delete the ZIP afterwards.

> If you are **removing the old site**: you can delete the old files inside `public_html` first, but keep the `public_html` folder itself. If you want the clinic at the main address (yourdomain.com instead of yourdomain.com/clinic), see "Use the root domain" at the bottom.

## 12. Configure the database
File Manager -> open `shifacare-private/config/` -> right-click `config.php` -> **Edit**. Fill in:
```php
define('DB_NAME', $env('DB_NAME', 'abcduser_shifacare'));
define('DB_USER', $env('DB_USER', 'abcduser_shifa'));
define('DB_PASS', $env('DB_PASS', 'the-password-from-step-6'));
```
Leave `DB_HOST` as `localhost`. Click **Save Changes**.

## 13. Configure the AI keys (already filled in your deploy ZIP)
Same file. The app tries **OpenRouter first, then Groq, then Gemini**:
```php
define('OPENROUTER_API_KEY', $env('OPENROUTER_API_KEY', 'sk-or-v1-...'));
define('GROQ_API_KEY', $env('GROQ_API_KEY', 'gsk_...'));
define('GEMINI_API_KEY', $env('GEMINI_API_KEY', 'AQ....'));
define('APP_PUBLIC_URL', $env('APP_PUBLIC_URL', 'https://yourdomain.com/clinic'));
```
Leave any key empty to skip that provider. If all fail, the app still works using its built-in offline scheduler (it says so in the chat). Set `APP_PUBLIC_URL` to your real link.

## 14. Check the file paths
Nothing to change if you kept the folder names. `public_html/clinic/locate_app.php` automatically finds `/home/abcduser/shifacare-private`.

**If your host does not allow folders outside public_html** (rare on Namecheap): move `app`, `config` and `storage` from `shifacare-private` into a new folder `public_html/clinic/private/`. The included `.htaccess` blocks every file in `private/` from the web (tested: all return 403 Forbidden).

## 15. Enable HTTPS
cPanel -> **SSL/TLS Status** -> tick your domain -> **Run AutoSSL** (Namecheap usually has it on already).
The app forces HTTPS automatically. If the site shows "too many redirects" or does not open before SSL is active, edit `public_html/clinic/.htaccess` and put `#` in front of the three lines under `# Force HTTPS`.

## 16. Test the health endpoint
Open: `https://yourdomain.com/clinic/api.php?action=health`
Expected: `"status":"ok","database":"ok"`, `"ai_configured":true`, `"ai_providers":["OpenRouter","Groq","Google Gemini"]` (names only, never keys).
- `database":"error"` -> recheck step 12 (full prefixed names, password) and step 7 (privileges).

## 17. Test all five logins
Open `https://yourdomain.com/clinic/` and click each demo button, then **Sign in** (password `Demo123!`):
reception@, bilal@, usama@, rabia@, hira@ shifacare.example. Test in an **incognito window** and on a **phone using mobile data**.

## 18. Test bookings and reception
1. Log in as **Reception** -> press **Reset demo data**.
2. Log in as **Bilal** -> type `I'm busy the day after tomorrow, move my appointment to Friday same time` -> **Confirm**.
3. Log in as **Hira** -> `Book Dr Nadia on Friday at 11` -> must say *already booked* with 3 slots.
4. Log in as **Reception** -> Bilal shows Fri 18 Dec 11:00, history shows "Rescheduled from Thu 17 Dec 11:00...".
5. Check the chat bubble label says **AI assistant (OpenRouter)**, **(Groq)** or **(Google Gemini)**: that shows which provider answered. If it says *Offline scheduler used: ...rate limit*, your free key is out of quota: put a teammate's key in `config.php`.
6. Press **Reset demo data** again before judging.

## 19. Troubleshooting
| Symptom | Fix |
|---|---|
| HTTP 500 / blank page | cPanel -> Select PHP Version: must be 8.2+. Check `pdo_mysql` is ticked. Look at `shifacare-private/storage/logs/` and cPanel -> **Errors**. |
| "Setup error: the private application folder was not found" | `shifacare-private` must be directly in `/home/abcduser/` (next to `public_html`), or use the `private/` fallback (step 14). |
| "The database is not reachable" | Wrong DB name, user or password, or the user is not added to the database (steps 5-7). Names must include the `abcduser_` prefix. |
| Login says "Incorrect email or password" for demo users | `database.sql` was not imported into this database. Re-import (step 8). |
| "Too many failed login attempts" | Wait 5 minutes, or in phpMyAdmin empty the `rate_limits` table. |
| AI always "offline" | Key missing or out of quota. Check `config.php`; try another key. |
| Styles missing | Make sure `public_html/clinic/assets/css/tailwind.css` was uploaded. |

## 20. Prepare the public GitHub repository
1. Create a **public** repo on github.com (New repository -> Public).
2. Extract `shifacare-github-public.zip` on your computer and upload all its files (Add file -> Upload files), or push with git.
3. That ZIP contains **no** `config.php`, no keys and no passwords: only `config/config.example.php` and `.env.example`.
4. Edit `README.md` on GitHub: fill in team name, members, live link and video link.
5. Open the repo in an incognito window to check it is public.

---

### Use the root domain (optional)
To serve the app at `https://yourdomain.com/` instead of `/clinic`: move the **contents** of `public_html/clinic/` directly into `public_html/`. `locate_app.php` then finds `/home/abcduser/shifacare-private` via `../shifacare-private`. Nothing else changes.

### Changing the clinic date later
Organisers may ask for a different date: edit `CLINIC_TODAY` and `CLINIC_TIME` in `shifacare-private/config/config.php`. It is used everywhere from that one setting. If you change it, the seed appointments in `database.sql` and `app/Services/ResetService.php` stay at their original dates (as required by the pack).
