# Muster — Human Readiness Platform (demo)

A single-file web app that demonstrates a multi-client workforce readiness platform built around a six-step Readiness Engine:
**define outcomes → capture knowledge → build the knowledge graph → create content → assess learners → remediate gaps.**

![Muster dashboard](screenshot.png)

## Features
- **Clients & projects** – any number of clients, each with its own readiness projects (programs). Every project keeps separate outcomes, skills, sources, lessons, assessments, sign-offs and remediation. Switch from the header.
- **Sample clients** – Ironside Defense Group (2 projects), Northfield Therapeutics, Ridgeline Power Co-op, Crossway Freight, and the **Federal Benefits Services Agency** with three projects: **DevSecOps**, **IT Help Desk** and **Customer Service Call Center**. Each has its own units, roles, skills, outcomes, sources, lesson and readiness check.
- **Readiness dashboard** – overall readiness, biggest gap, unit × skill readiness board, knowledge-vs-confidence quadrant (Mastery, Doubt, Misinformed, Uninformed).
- **Readiness Engine** – the six steps as a live pipeline, outcomes at risk, and recommended next actions.
- **1 · Outcomes & roles** – performance outcomes linked to skills; duty positions mapped to skills with target levels 1–5; editable skill library.
- **2 · Capture knowledge** – import PDF, PPT, DOCX and video files (recorded with skill tags) and run a guided five-question SME interview that can be turned into a lesson draft.
- **3 · Knowledge graph** – taxonomy of domains → skills → outcomes, duty positions and sources, with a radial capability map and "no content" flags.
- **4 · Create content** – lesson editor with source links, lesson text and key facts; generates a quiz from the key facts; publish/unpublish.
- **5 · Assess** – unit rosters with per-skill status and a confidence-rated readiness check.
- **6 · Remediate** – gaps ranked by risk with root cause and a matching fix; Planned → In progress → Complete board that re-scores the unit.
- **Analytics** – cohort KPIs (enrolled, average score, completions, response rate), knowledge patterns, domain proficiency, most-missed questions with answer distribution and affected learners, instructor comparison, at-risk learners with one-click remediation.
- **Tasklists** – hands-on tasks per duty position with leader sign-off; learners see their own list.
- **Learner experience** – My readiness, My courses (lessons + confidence-rated quizzes that update the learner's scores), My tasklist, Readiness check.
- **Help & guided tour** – a Help page (getting-started steps, key terms, FAQ) and a Start Tour that walks a beginner through each screen; offered automatically on first visit and available any time from **? Help** in the header.
- **Security & access** – SSO provider, MFA and mobile toggles, impact level (IL2–IL6), role-based access matrix (display only).

## Run it
Open `index.html` in any modern browser. No build step or server is required.
Data is saved in the browser's localStorage; use **Reset demo** to start over.

## Deploy (Hostinger)
hPanel → Websites → Manage site → Advanced → Git → Connect with GitHub → pick this repository, branch `main`, root directory `public_html` (or a subfolder). Every push to `main` redeploys automatically.

## Character encoding
`index.html` is a full HTML document that declares UTF-8, and every special character (· — ’ ✓ …) is stored as an ASCII escape, so text displays correctly even if the server sends a different encoding. `.htaccess` also tells Apache/LiteSpeed (Hostinger) to serve files as UTF-8.

## Notes
All clients, people and scores are sample data. Quizzes are generated from the key facts you enter (no AI service is called). Imported files stay on the device; only their names, types, sizes and tags are recorded. The security settings do not configure a real identity provider.

© 2026 John H. Hinson III, PhD · NexaBridge AI
