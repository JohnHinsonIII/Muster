# Muster — Human Readiness Platform

A multi-client workforce readiness platform built around a six-step Readiness Engine:
**define outcomes → capture knowledge → build the knowledge graph → create content → assess learners → remediate gaps.**

Version 2.6 is a **PHP application with an SQLite database**, adding user accounts and roles, document upload and sharing, and e-mail notifications. It is still a single file: `index.php`.

![Muster dashboard](screenshot.png)

## What's new in v2
- **Sign-in and accounts** – first visit runs setup and creates the administrator. Passwords are hashed (Argon2id/bcrypt), sign-in is rate-limited with account lockout, sessions are protected with CSRF tokens, and every action lands in an **audit log**. Forgot-password and invitation links are one-time and time-limited.
- **User role management** – **Admin** (everything, every project), **Unit leader** (edits the projects they are a member of), **Learner** (own readiness, courses, tasklist, documents). Admins add users, change roles, disable accounts, reset passwords and choose project **members**. Admins and leaders can still *View as* a lower role to preview screens.
- **Documents** – a library per project: drag-and-drop upload with progress, skill tags, project or private visibility, **versions**, **comments**, inline view (PDF, images, text, video) and download. Dangerous file types (scripts, executables, web pages, double extensions) are blocked; files are stored under random names outside the web root.
- **Sharing** – share a document with people in Muster (view or edit), or create a **secure link** with an expiry date, optional password and download limit, and e-mail it to anyone. Links can be switched off; downloads are counted and the owner is notified.
- **Notifications** – a bell with in-app notices, plus e-mail for: documents shared with you, new project documents, comments on your documents, lessons published, remediation assigned or completed, invitations, role or project changes, and password resets. Each person can turn e-mail notices off under **My account**.
- **Email & notices** (admin) – SMTP (SSL/TLS or STARTTLS, AUTH LOGIN) or PHP `mail()`, encrypted saved password, test e-mail, and a log of every message sent or failed.
- **Appearance** – Light mode by default, with Dark and Match-system modes and six color palettes (Classic, Ocean, Forest, Plum, Sunrise, Slate). Pick from the user menu or **My account**; each person's choice is saved to their account and follows them to any device.
- **Sample clients on demand** – admins can add any ready-made sample client from **Clients & projects → Sample clients**, including the new **Maximus Federal – Business Development & Growth** client with three proposal-lifecycle projects: **Capture Management**, **Proposal Development** and **Post-Submission & Growth**.
- **Client & project management** – one page to search, add, rename and delete clients; give any client blank projects straight from its card; and rename, move between clients, or delete projects from **Manage**. Clients can exist with no projects yet.
- **Blank projects** – start a client and project from scratch, without a template: add the first project right in the client form, or choose “Blank project” (the default) when adding a project. Define the mission, teams, duty positions, skills and outcomes yourself; a setup checklist guides you until the readiness dashboards have enough to show. Readiness check questions come from your published lessons.
- **Shared data** – outcomes, roles, lessons, remediation and sign-offs are saved on the server, so everyone on a project sees the same plan. Each person's quiz answers and lesson completions are their own. Concurrent edits are detected (version check) instead of silently overwritten.

## Readiness features (from v1)
Clients & projects with industry templates (defense, life sciences, utilities, freight, and the **Federal Benefits Services Agency** with DevSecOps, IT Help Desk and Customer Service Call Center); readiness dashboard with unit × skill board and knowledge-vs-confidence quadrant; Readiness Engine pipeline; outcomes & roles; capture knowledge (real uploads plus guided SME interviews); knowledge graph; lesson editor with quizzes generated from key facts; assessments; remediation board; analytics; tasklists; learner experience; Help page with a guided Start Tour; security settings.

## Requirements
PHP **8.1 or newer** with `pdo_sqlite` (standard on Hostinger). `openssl` and `fileinfo` are recommended.

## Deploy on Hostinger (Git auto-deploy)
1. hPanel → **Advanced → PHP Configuration**: choose PHP 8.1+ and make sure `pdo_sqlite` is on.
2. hPanel → **Advanced → Git**: connect this repository, branch `main`, into `public_html` (or a subfolder). Turn on auto-deployment so each push redeploys.
3. Open the site. The first visit shows **Set up Muster**: create the administrator and (optionally) load the sample clients and projects.
4. Under **Email & notices**, create a mailbox in hPanel and enter `smtp.hostinger.com`, port **465**, **SSL/TLS**, the mailbox address and password. Send a test.
5. Add people under **Users & roles** and put them on projects.

### Where data lives
Muster keeps `muster.db`, uploaded `files/` and `.app-key` in one data folder. By default it is created **beside** the web folder (`../muster-data`), so Git deployments never touch it and it is never reachable from the web. If that folder can't be created it falls back to `./data`, which is locked by `.htaccess` (and ignored by Git). To choose another place set the `MUSTER_DATA_DIR` environment variable. **Back up this folder** — it is your whole database and every uploaded file.

### Upload size
`.user.ini` raises PHP's limits to 64 MB per file. Muster's own limit (default 50 MB) and the longest share-link lifetime are set under **Security & access**.

## Run locally
```
php -S 127.0.0.1:8000
```
then open http://127.0.0.1:8000/.

## Sample training packet
`samples/Federal Benefits Services Agency - Training Packet/` holds 27 ready-to-load training files for the three federal example projects (DevSecOps, IT Help Desk, Customer Service Call Center), covering every file type Muster accepts: PDF, PowerPoint, Word, Excel, CSV, text, Markdown, PNG, MP4, MP3 and ZIP. Start with `00 Packet guide - start here.pdf`; `manifest.csv` lists the Muster skills to tag each file with. The folder is blocked from web access by `.htaccess`, so deploying the repo does not publish it.

`samples/Maximus Federal - Proposal Lifecycle Training Packet/` holds 25 training files for the Business Development & Growth projects (capture, proposal development, orals, debriefs and growth), again covering every file type. They are generic training samples, not official Maximus policy.

## Previous version
The browser-only demo (localStorage, no server) is kept at `legacy/muster-static.html`.

## Notes
Sample clients, people and scores are simulated for demonstration. Quizzes are generated from the key facts you enter (no AI service is called). The SSO provider and impact-level settings are recorded preferences; connecting a real identity provider needs a separate integration.

© 2026 John H. Hinson III, PhD · NexaBridge AI
