# Muster — Human Readiness Platform (demo)

A single-file web app that demonstrates an AI-style workforce readiness workflow:
**Define** what "ready" means, **Measure** knowledge, confidence and proficiency, and **Intervene** on the gaps.

![Muster dashboard](screenshot.png)

## Features
- **Readiness dashboard** – overall readiness, biggest gap, unit × skill readiness board, and a knowledge-vs-confidence quadrant (Mastery, Doubt, Misinformed, Uninformed).
- **Define** – map a mission to roles and each role to required skills with target levels 1–5; add or remove skills.
- **Measure** – unit rosters with per-skill status, plus a 5-question confidence-based readiness check.
- **Intervene** – gaps ranked by risk with root cause and a matching fix; Planned → In progress → Complete board that re-scores the unit.
- **Capability map** – roles linked to the skills they depend on, coloured by readiness.
- **Security & access** – SSO provider, MFA and mobile toggles, impact level (IL2–IL6) and role-based access matrix (display only).
- **Role views** – Admin, Unit leader and Learner.
- **Sample organizations** – Defense, Life Sciences, Utilities and Logistics.

## Run it
Open `index.html` in any modern browser. No build step or server is required.
Changes are saved in the browser's localStorage; use **Reset demo** to start over.

## Notes
All organizations, people and scores are sample data. The security settings do not configure a real identity provider.

© 2026 John H. Hinson III, PhD · NexaBridge AI
