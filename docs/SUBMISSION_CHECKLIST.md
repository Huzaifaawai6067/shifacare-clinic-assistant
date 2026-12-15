# Final submission checklist

## Live app
- [ ] `https://yourdomain.com/clinic/api.php?action=health` -> `"status":"ok"`, `"ai_configured":true`
- [ ] Opens in incognito AND on a phone using mobile data, with no extra login (no hosting password page)
- [ ] All 5 demo logins work exactly as written (`Demo123!`)
- [ ] Clinic date visible: "Clinic date: Tue 15 Dec 2026, 09:00"
- [ ] Reset demo data works, then the judge flow works (see TEST_CASES.md manual checklist)
- [ ] Chat bubble says "AI assistant" (key has quota). Keep one **fresh** key for judging (judge sends 10-15 messages)
- [ ] Reset demo data one last time before the deadline
- [ ] **Do not change or redeploy after the deadline**

## Demo video (max 3 minutes)
- [ ] Recorded on the live link: login, reschedule with confirmation, reception view, double-booking block
- [ ] Uploaded to Google Drive, sharing = **Anyone with the link - Viewer**
- [ ] Plays in an incognito window

## GitHub
- [ ] Public repository created from `shifacare-github-public.zip`
- [ ] README: team name, members, live link, video link filled in (the TODOs)
- [ ] No `config/config.php`, no keys, no DB passwords in the repo (only `config.example.php`, `.env.example`)
- [ ] Opens in incognito

## Drive folder
- [ ] Folder named `TeamID - TeamName` inside the organisers' Drive folder
- [ ] `SUBMISSION` file: team ID, team name, university, member names, live link, video link, GitHub link
- [ ] Before the deadline (Drive timestamps are checked)

## Fair play
- [ ] Code stays inside your team (no sharing with other teams; similarity tools are used)
- [ ] Every member can explain: AI = understanding only; backend + MySQL UNIQUE key = rules and saving; confirmation token flow (see DEMO_SCRIPT.md "how does it work")
