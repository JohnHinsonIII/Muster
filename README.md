# Muster — Human Readiness Platform

A multi-client workforce readiness platform built around a six-step Readiness Engine:
**define outcomes → capture knowledge → build the knowledge graph → create content → assess learners → remediate gaps.**

**Current version: 2.8.3.** Version 2 is a **PHP application with an SQLite database**, adding user accounts and roles, document upload and sharing, and e-mail notifications. It is still a single file: `index.php`.

![Muster dashboard](screenshot.png)

## What's new in v2.8.3
- **Credits:** Eric Martin is now credited as Partner on the About page and in this README, alongside John H. Hinson III, PhD.
- **Version 2.8.3.** After a deploy, About and the menu footer show **Muster v2.8.3**.

## What's new in v2.8.2
- **About moved to the top of the menu.** For every role, **About** is now the first item in the side menu, above Overview (or My readiness for learners). The Support section keeps Help & tour.
- **Version 2.8.2.** After a deploy, About and the menu footer show **Muster v2.8.2**.

## What's new in v2.8.1
- **Version 2.8.1** confirms the deploy end to end. After a successful deploy, **About** (top of the menu) and the menu footer show **Muster v2.8.1** on the live site, and every page reloads its scripts and styles automatically.
- **Deploy workflow:** the upload is retried up to three times, and `docs/`, `tools/` and `samples/` are no longer uploaded to the web server.

## What's new in v2.8: Content Curator (optional)
**Readiness Engine → Curate content** turns unformatted documents into draft training mapped to your skills. It reads:
- Word, PowerPoint, Excel, text, Markdown and CSV on the server;
- PDF in the browser, with pdf.js.

It splits the document into sections and suggests the skill each one teaches. It then drafts lessons, key facts, check questions, misconceptions and practice tasks, each citing its source page or section.
- **Review.** Unit leaders review every item side by side with the source: *Drafted · not yet saved* → approve, edit or reject.
- **Add approved lessons.** They land on *Build content* as **unpublished** drafts. Key facts feed the quiz generator, approved check questions are added to the quiz, and the source document is tagged with the skills.
- **Publish training document.** Builds a formatted Word and/or PDF document and stores it as a skill-tagged project document.
- **With an Anthropic key, Claude drafts.** Every item must be supported by the source text, and anything unsupported is dropped.
- **Without a key, built-in rules draft.** Text with SSNs, card numbers, CUI or classification markings is never sent to AI.
- **Turning it on.** Admins turn it on per client or project under **Administration → Content Curator**. The key is shared with the avatar interviewer and kept in `secrets.php` outside the web root.

The module lives in `curator/`; delete the folder to remove it. See `curator/README.md`.

### About page (v2.8)
**About**, at the top of the side menu above Overview and open to every role, shows:
- what Muster does;
- the running version and which optional modules are installed;
- credits: **John H. Hinson III, PhD, Developer and Engineer, NexaBridge AI**, and **Eric Martin, Partner**.

### Layout for iPads and laptops (v2.8)
- **Below 1024 px wide (iPad portrait and phones):** the sidebar becomes a slide-out menu (☰). The header stays on one line, and on phones the Client, Project and View as pickers move to the top of the menu. The menu is keyboard and screen-reader accessible: focus moves in, Escape closes it, and focus returns to ☰.
- **1024–1439 px (iPad landscape and smaller laptops):** the sidebar is narrower (200 px instead of 240 px).
- **Page layouts:** they follow the width the page area actually has (a `ResizeObserver` sets `w-lt900`, `w-lt720`, `w-lt640` and `w-lt560` on `#main`), so they reflow when the sidebar narrows or slides away. The avatar and Content Curator modules use the same classes.

## What's new in v2.7: avatar interviewer (optional)
An AI avatar (Jill, Kevin, Katie, Mike, or any you add) can run the **Guided SME interview** on *Capture knowledge* out loud. It asks the questions one at a time, with at most one follow-up each. It drafts each answer into the form, marked *not yet saved*. At the end it recaps, and the person edits and approves the answers before Muster's normal interview save runs.
- Turn it on per client, with per-project overrides and a default avatar, under **Administration → Avatar interviewer**.
- Natural voices are controlled under **Administration → Voices**.
- Each person sets their free voice, microphone and speaker under **My account**.
- Text transcripts only, never audio. They can be downloaded as TXT or PDF and every step is in the audit log.
- Claude and ElevenLabs keys go in a `secrets.php` **outside the web root**. Without them a scripted interviewer and the free browser voices are used.

The module lives in `avatar/`; delete the folder to remove it. See `avatar/README.md` for setup, secrets and how to add avatars.

## What's new in v2
- **Sign-in and accounts** – first visit runs setup and creates the administrator. Passwords are hashed (Argon2id/bcrypt), sign-in is rate-limited with account lockout, sessions are protected with CSRF tokens, and every action lands in an **audit log**. Forgot-password and invitation links are one-time and time-limited.
- **User role management** – **Admin** (everything, every project), **Unit leader** (edits the projects they are a member of), **Learner** (own readiness, courses, tasklist, documents). Admins add users, change roles, disable accounts, reset passwords and choose project **members**. Admins and leaders can still *View as* a lower role to preview screens.
- **Documents** – a library per project: drag-and-drop upload with progress, skill tags, project or private visibility, **versions**, **comments**, inline view (PDF, images, text, video) and download. Dangerous file types (scripts, executables, web pages, double extensions) are blocked; files are stored under random names outside the web root.
- **Sharing** – share a document with people in Muster (view or edit), or create a **secure link** with an expiry date, optional password and download limit, and e-mail it to anyone. Links can be switched off; downloads are counted and the owner is notified.
- **Notifications** – a bell with in-app notices, plus e-mail for: documents shared with you, new project documents, comments on your documents, lessons published, remediation assigned or completed, invitations, role or project changes, and password resets. Each person can turn e-mail notices off under **My account**.
- **Email & notices** (admin) – SMTP (SSL/TLS or STARTTLS, AUTH LOGIN) or PHP `mail()`, encrypted saved password, test e-mail, and a log of every message sent or failed.
- **Shared data** – outcomes, roles, lessons, remediation and sign-offs are saved on the server, so everyone on a project sees the same plan. Each person's quiz answers and lesson completions are their own. Concurrent edits are detected (version check) instead of silently overwritten.

## Readiness features (from v1)
Clients & projects with industry templates (defense, life sciences, utilities, freight, and the **Federal Benefits Services Agency** with DevSecOps, IT Help Desk and Customer Service Call Center); readiness dashboard with unit × skill board and knowledge-vs-confidence quadrant; Readiness Engine pipeline; outcomes & roles; capture knowledge (real uploads plus guided SME interviews); knowledge graph; lesson editor with quizzes generated from key facts; assessments; remediation board; analytics; tasklists; learner experience; Help page with a guided Start Tour; security settings.

## Requirements
PHP **8.1 or newer** with `pdo_sqlite` (standard on Hostinger). `openssl` and `fileinfo` are recommended. Content Curator also uses `zip`, for Office files, and `curl`, for Claude. Both are standard on Hostinger.

## Deploy on Hostinger (Git auto-deploy)
1. hPanel → **Advanced → PHP Configuration**: choose PHP 8.1+ and make sure `pdo_sqlite` is on.
2. hPanel → **Advanced → Git**: connect this repository, branch `main`, into `public_html` (or a subfolder). Turn on auto-deployment so each push redeploys.
3. Open the site. The first visit shows **Set up Muster**: create the administrator and (optionally) load the sample clients and projects.
4. Under **Email & notices**, create a mailbox in hPanel and enter `smtp.hostinger.com`, port **465**, **SSL/TLS**, the mailbox address and password. Send a test.
5. Add people under **Users & roles** and put them on projects.

### Where data lives
Muster keeps `muster.db`, uploaded `files/` and `.app-key` in one data folder. By default it is created **beside** the web folder (`../muster-data`), so Git deployments never touch it and it is never reachable from the web. If that folder can't be created it falls back to `./data`, which is locked by `.htaccess` (and ignored by Git). To choose another place set the `MUSTER_DATA_DIR` environment variable. **Back up this folder** — it is your whole database and every uploaded file.

### AI secrets (avatar interviewer and Content Curator)
Copy `avatar/secrets.example.php` to `../muster-data/secrets.php`, next to `muster.db` and outside `public_html`, and add your keys:
- `anthropic_key`
- `elevenlabs_key` and the voice IDs

Content Curator uses the same `anthropic_key`. Git deploys never touch that folder. Uploaded avatar portraits are also kept there, in `avatar/`.

### Upload size
`.user.ini` raises PHP's limits to 64 MB per file. Muster's own limit (default 50 MB) and the longest share-link lifetime are set under **Security & access**.

## Editing index.php
`index.php` is a PHP backend followed by the ASCII-only page. `python3 tools/build/muster_build.py split index.php src/` splits it into `backend.php` and `page.html`. `python3 tools/build/muster_build.py join src/ index.php` joins them back and runs `php -l`.

## Run locally
```
php -S 127.0.0.1:8000
```
then open http://127.0.0.1:8000/.

## Design documents
`docs/Design/` holds the design and specification set for v2.8 (including Content Curator) in Word and PDF: index, Software Requirements Specification, System Architecture Document, Software Design Document, Database Design and Data Dictionary, API and Interface Control Document, Security Design and NIST SP 800-53 mapping, Deployment and Operations Guide, Test Plan with traceability matrix, and a one-page overview.

## Training guide
`docs/Training Guide/` holds the complete **Muster Training Guide** (v2.8) as Word and PDF, organized for administrators, unit leaders and learners, with screenshots of every page. Like `samples/`, the folder is blocked from web access by `.htaccess`.

## Previous version
The browser-only demo (localStorage, no server) is kept at `legacy/muster-static.html`.

## Credits
| Role | Name |
|---|---|
| Developer and Engineer | **John H. Hinson III, PhD**, NexaBridge AI |
| Partner | **Eric Martin** |

Muster's design, development and engineering:
- the Readiness Engine and confidence model;
- the AI avatar interviewer and Content Curator;
- the security design;
- the design and training documentation.

## Notes
Sample clients, people and scores are simulated for demonstration. Quizzes are generated from key facts (no AI service writes them); key facts come from you or from Content Curator drafts you approve. The SSO provider and impact-level settings are recorded preferences; connecting a real identity provider needs a separate integration.

© 2026 John H. Hinson III, PhD · NexaBridge AI
