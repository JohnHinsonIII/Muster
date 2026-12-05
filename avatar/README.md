# Muster avatar interviewer (optional module)

An AI avatar that runs the **Guided SME interview** on *Capture knowledge* out loud. It asks the questions in order, one at a time, with at most one follow-up each. It drafts each answer into the matching form field, marked **"Drafted by avatar · not yet saved"**. When the interview ends, the person reviews and edits the drafts, then presses **Approve and save**. That button saves through Muster's existing interview form, so there is no second save path. The typed interview works exactly as before.

Delete this folder and Muster runs as it did in v2.6.

## How it hooks in
- `index.php` adds one include, `avatar/avatar.php`, and one script tag, emitted by `avatar_script_tag()`, which loads `assets/js/loader.js`.
- Core Muster provides a small bridge, `window.Muster`, with:
  - render, api and boot hooks;
  - `addPage()`;
  - access to `api`, `toast`, `openDlg` and the current project.
- API actions starting with `av` are handled by `api/handlers.php`; the admin actions are in `admin/handlers.php`.

## Turn it on
1. **Administration → Avatar interviewer → Where it is on**
   - Tick a client to turn it on for that client.
   - Optionally set a project to *Always on* or *Off*.
   - Choose a default avatar for each client.
2. Unit leaders and admins on that project see **Start avatar interview** on *Capture knowledge*. Learners cannot save interviews, so they don't see it.

## Secrets (never in the web root, never committed)
Copy `secrets.example.php` to one of these places. The first one found is used:
1. the file named by the `MUSTER_SECRETS` environment variable;
2. `<data folder>/secrets.php`, which is `../muster-data/secrets.php` by default;
3. `../muster-secrets.php`.

Set these keys:
- `anthropic_key` and `anthropic_model` (default `claude-sonnet-5-5`). Without a key, a built-in scripted interviewer runs instead. The optional Content Curator module (`curator/`) reads the same key and model to draft training from documents.
- `elevenlabs_key`.
- `elevenlabs_voices`: voice IDs keyed by each avatar's *voice key*, plus `women` and `men` defaults.

Keys and voice IDs are used only on the server. Provider errors are written to the PHP error log and never shown to people.

## Avatars
- Avatars are stored as data in the `avatar_personas` table. Four start active: **Jill, Kevin, Katie and Mike**. **Mary** starts turned off and is ready to use as a fifth.
- **Avatar interviewer → Avatars** lets an admin add, edit, reorder, turn off and delete (uploaded ones only) avatars, and upload portraits. Adding an avatar needs no code change.
- When a photo is uploaded, the browser:
  - finds the face, using the MediaPipe face mesh in a small sandboxed frame (`?avfm=1`);
  - crops the photo to 4:5;
  - can remove a plain background with a colour key and a shoulder fade.
- For studio-quality cut-outs, run `tools/avatars/build_portraits.py` (rembg → firm → defringe → shoulder fade, with a `--colorkey` fallback) and upload the `.webp` it makes as a *ready cut-out*.
- Uploaded files go to `<data folder>/avatar/`, so deploys never overwrite them. Built-in portraits ship in `portraits/` as a `.jpg`, a cut-out `.webp`, and 468 face landmarks in `.json`.

## Voices
- **Free voices** come from the browser and are matched to the avatar's gender.
  - Albert is never used; Eddy (en-US) is the fallback.
  - People pick their own free voice, microphone and speaker under **My account**.
- **Natural voices** (ElevenLabs) go through the PHP relay (`avTts`). Admins set them on **Administration → Voices**:
  1. Nobody or Everyone.
  2. Special voice codes with descriptions, assigned to people by an admin.
  3. Daily and monthly character caps, with usage shown per code.
- People can never turn natural voices on for themselves. When a natural voice fails or a cap is reached, the free voice takes over.
- The speaker choice applies only to natural voices; free voices use the device's default speaker.

## Data
| Table | What it holds |
|---|---|
| `avatar_personas` | The avatars |
| `avatar_sessions` | One row per interview: who, project, avatar, plan, status, consent time, linked saved document |
| `avatar_turns` | Text transcript (no audio, ever) |
| `avatar_field_drafts` | Draft, final text and status: drafted, approved or edited |
| `avatar_voice_codes`, `avatar_tts_usage` | Natural-voice access and usage |

Settings are stored in Muster's `settings` table as `avatar_clients`, `avatar_projects`, `avatar_defaults` and `avatar_voice`.

The audit log records:
- `AVATAR_SESSION_STARTED` and `AVATAR_SESSION_STOPPED`;
- `AVATAR_DRAFT_EDITED` and `AVATAR_DRAFTS_APPROVED` (Muster's own `INTERVIEW_SAVED` follows);
- `AVATAR_TRANSCRIPT_VIEWED` and `AVATAR_TRANSCRIPT_DOWNLOADED`;
- every admin change.

## Who sees what
- Context sent to the AI comes only from the person's own project: client and project names, mission, their role, the skill, this session's answers, and keyword-matched passages from documents in **that project that they are allowed to view** (TXT, MD, CSV, DOCX and interview notes). Other clients' data is never read.
- **Transcripts** can be read by the person who ran the interview, by leaders on that project, and by admins. They can be downloaded as TXT or PDF.
- Only the person running an interview can drive it or approve it.

## The AI turn
- The prompt is in `prompts/interviewer.md`. To change it without touching the deploy, put an edited copy at `<data folder>/avatar/interviewer.md`.
- The model returns `{"say","field_id","draft","next_action"}`. The server validates it before use:
  - the field must be the current question's field;
  - the action must be `follow_up`, `next` or `recap`;
  - a second follow-up becomes `next`.
- If the AI call fails, the scripted interviewer continues.

## Lessons kept from Face to Face
- No interrupt-by-speaking: use the **Stop** and **Ask now** buttons.
- On iPhone and iPad, the page releases the microphone and sets `navigator.audioSession.type = 'playback'` before a free-voice reply.
- Audio unlocks on the first tap.
- Every file is cache-busted with `APP_VERSION-AVATAR_VERSION`.

## Accessibility (Section 508 / WCAG 2.1 AA)
- Typed-only mode: no sound and no microphone.
- Captions, which stay available to screen readers even when hidden.
- Live regions for the avatar's lines and what it heard.
- Labelled controls and full keyboard use (Ctrl+Enter sends a typed answer).
- Reduced-motion support.
- Contrast checked with axe-core in light and dark modes.
