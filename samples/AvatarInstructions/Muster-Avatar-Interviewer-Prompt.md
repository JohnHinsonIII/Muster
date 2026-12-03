# Prompt: Add an AI Avatar Interviewer module to Muster

Copy everything below the line into Claude (Claude Code works best, with both repositories attached).

---

You are working on **Muster**, my multi-client workforce readiness platform (PHP + SQLite, GitHub repo `JohnHinsonIII/Muster`, auto-deployed to Hostinger by GitHub Actions). I want to add an **optional AI avatar interviewer**: a talking, animated character that conducts a Muster interview by voice or text, using Muster's own data and materials, and writes the answers into the interview's existing text boxes.

my New avatars are in `JohnHinsonIII/Muster/samples/AvatarInstructions/AvatarImages`

The avatar technology already exists in another project of mine, **Face to Face Bible** (repo `JohnHinsonIII/F2FBibleWebPHPProject`, folder `hosting/`). Use it as the **reference implementation**. Reuse its ideas and code, but do not copy its Bible content, branding or single-file structure.

## 1. Before writing any code

1. Read both repositories.
2. In Muster, find and summarize for me:
   - the folder layout, PHP entry points, routing and how pages are built;
   - the database schema (tables for clients, users, roles, projects, documents, interviews, interview sections and questions, and answers);
   - how an interview page renders its sections and text areas, and the exact function or endpoint that saves an answer;
   - the CSS: design tokens, variables, fonts, colors, buttons, cards, modals and form styles;
   - how documents and materials are uploaded and stored, and how text can be pulled from them;
   - roles and permissions, audit logging, email notifications, and where secrets and config live.
3. In Face to Face Bible, read and note what to reuse:
   - `index.html`: the avatar stage, portrait rig and mouth animation (`buildRig`, `drawAvatar`), the speech queue (`playNext`, `speakBrowser`), speech recognition (`browserStart` / `browserStop`), the Stop and Ask now buttons, captions and state handling;
   - `api/_common.php`: config, secrets loading, rate limits, SQLite helpers;
   - `api/claude.php` and `api/elevenlabs.php`: server relays, so API keys never reach the browser;
   - `admin.php` → Voices: the Nobody / Everyone switch, special voice codes, and daily and monthly character caps;
   - `tools/`: the scripts that cut portraits out of their backgrounds and paint backgrounds.
4. Write me a short plan:
   - files to add and change;
   - new database tables;
   - how the module plugs into the interview page;
   - anything in Muster that blocks the design.
5. **Wait for my approval before building.**

## 2. What to build

### 2.1 An optional "Interview with an avatar" mode

- On any interview, add a button: **Start avatar interview**.
- The normal typed interview must keep working exactly as it does today.
- An admin can turn the feature on or off for each client and each interview template.
- Before starting, show a short consent notice and require a checkbox. It says that the conversation is recorded and saved to this interview, and that an AI is asking the questions.

### 2.2 The interview flow

- The avatar greets the person by name and explains the interview in one or two sentences.
- It then works through the **interview's own sections and questions, in order**, one question at a time.
- It may ask **at most one short follow-up** when an answer is vague or incomplete, then moves on.
- It uses Muster's data as context, limited to what this user is allowed to see:
  - the client and project;
  - the role being assessed;
  - the interview template;
  - previous answers;
  - relevant uploaded documents and materials.
- Retrieve only the relevant passages from documents (simple keyword or chunk search in SQLite is fine). Don't send whole files.
- After each question is answered, the avatar writes a clean summary of the answer into **the matching text area** on the interview page. The summary stays in the person's own words, lightly tidied.
  - The text area visibly updates and is marked "Drafted by avatar, not yet saved".
  - The person can edit any field at any time.
  - Nothing is saved to the official answer until they press Save (or approve at the end).
- The person can always:
  - type instead of speaking;
  - say or tap Skip, Repeat, Go back, Pause or Stop;
  - finish early. The fields filled so far stay as drafts.
- At the end, the avatar reads a short recap and asks the person to review the fields. Then it saves through **Muster's existing save function**. Do not write a second save path.

### 2.3 Saving the conversation

New tables (names may be adjusted to Muster's conventions):

- **`avatar_personas`**: id, name, gender, voice settings (browser voice hint, ElevenLabs voice ID), portrait file, greeting style, active flag, sort order.
- **`avatar_sessions`**: id, interview id, user id, persona id, started, ended, status, consent timestamp, and the voice mode used.
- **`avatar_turns`**: session id, sequence, speaker (`avatar` / `person`), text, the question or field it relates to, and a timestamp.
- **`avatar_field_drafts`**: session id, field id, draft text, and whether it was accepted, edited or rejected.

Requirements:

- The full transcript is viewable from the interview by people with permission. It can be downloaded as text or PDF.
- Every save, edit and approval goes through Muster's existing audit log.
- Never store audio recordings unless I turn that on later. Store text only.

### 2.4 Avatars

- Ship **four avatars: two men and two women**, with different ages and ethnic backgrounds and professional, approachable looks.
- Ask me for portrait images, or use clearly marked placeholders until I provide them.
- Avatars are **data, not code**:
  - a registry row plus one image file each;
  - an admin page lets me add, edit, reorder and deactivate avatars and upload a portrait;
  - adding a fifth avatar must not need a code change.
- **Portrait processing:**
  - Use front-facing headshots.
  - Run each portrait through the Face to Face cut-out process: rembg cut-out, matte firmed against a white backdrop, white fringe removed, shoulders faded at the sides.
  - Keep a colour-key fallback for big hair or veils (`tools/make_cutout_colorkey.py`).
  - Store the face landmarks the mouth animation needs.
- **Background:** a calm, professional background behind the avatar that matches Muster's colors (a soft office or abstract scene), not plain white.
- **Choosing an avatar:** the person picks one before starting. A default can be set per client.

### 2.5 Voices

Use the Face to Face approach:

- **Free voices** come from the browser's built-in speech.
  - Match the avatar's gender automatically.
  - Leave out bad voices (for example Albert on Apple devices) and use a good fallback such as Eddy (en-US).
- **Natural voices** come from **ElevenLabs** through a PHP relay.
  - The key and voice IDs live in a secrets file outside the web root.
  - Never send the key to the browser or commit it.
- **Admin controls, in one clear page:**
  - Step 1: Nobody or Everyone hears natural voices.
  - Step 2: special voice codes, each with a description and a code set once, that a user enters in Settings.
  - Step 3: daily and monthly character caps. When a cap is reached, fall back to free voices.
  - Usage per code is shown.
- **Visitor Settings:** choose a free voice, run a voice test, and pick the microphone and speaker. Users cannot turn natural voices on themselves.

### 2.6 Interface and style

- Follow **Muster's existing look exactly**: its CSS variables, fonts, buttons, cards, modals, spacing and dark or light modes.
- Don't bring over Face to Face's parchment and gold style.
- **Desktop layout:** the avatar panel sits beside the interview form, so the person can watch the text areas fill in.
- **Phone layout:** the avatar sits on top and the form below, with a full-screen "talking head" view.
- **Controls:**
  - Start, Stop, Ask now (cut the avatar off and answer now);
  - Skip, Repeat, Type instead;
  - captions of everything the avatar says;
  - a progress indicator (question 3 of 12).
- **Accessibility (Section 508 / WCAG 2.1 AA):**
  - full keyboard use and visible focus;
  - captions always available;
  - screen-reader labels and announcements of avatar speech;
  - no information carried by color alone;
  - a typed-only mode with no microphone.

### 2.7 Code structure (modular and easy to maintain)

Keep the module self-contained, for example:

```
avatar/
  avatar.config.php          feature flags, defaults, limits
  api/
    session.php              start/end session, consent
    turn.php                 send person's answer, get avatar's next line + field drafts
    llm.php                  Claude relay (server-side key, streaming)
    tts.php                  ElevenLabs relay with access rules and caps
    personas.php             list avatars for the picker
  lib/
    InterviewPlanner.php     builds the question plan from Muster's interview template
    ContextBuilder.php       gathers client/project/role/docs context within the user's permissions
    DocSearch.php            chunking + keyword search over uploaded materials
    FieldMapper.php          maps answers to interview field ids, produces drafts
    TranscriptStore.php      sessions, turns, drafts (SQLite)
    VoiceAccess.php          Nobody/Everyone, voice codes, caps
  assets/
    avatar.css               uses Muster's CSS variables only
    js/stage.js              portrait rig, mouth animation, background
    js/speech.js             browser TTS, ElevenLabs playback, speech recognition
    js/interviewer.js        flow: ask, listen, follow-up, skip, recap
    js/fields.js             writes drafts into the page's text areas, marks them unsaved
    js/ui.js                 controls, captions, progress, settings
  admin/
    avatars.php              manage personas and portraits
    voices.php               natural-voice controls and usage
  portraits/                 cut-out images (webp) + landmarks json
tools/                       portrait cut-out scripts
```

- **Hooking in:** the interview page loads the module with **one include and one script tag**. Removing those two lines disables the feature cleanly.
- **Prompts:** the AI interviewer's instructions live in an editable template file, not inside code. They cover tone, one question at a time, follow-ups, staying on topic, no advice outside scope, and the output format for field drafts.
- **Output format:** the AI returns structured JSON for each turn (`say`, `field_id`, `draft`, `next_action`). Validate it on the server before anything reaches the page.
- **Documentation:** comment each file's purpose at the top, and add a short `avatar/README.md` covering how it works, how to add an avatar, and how to change the prompts.

## 3. Lessons already learned in Face to Face Bible (build these in from the start)

- **No interrupt-by-speaking.** The mic hears the avatar's own voice and keeps pausing it. Use **Stop** and **Ask now** buttons instead.
- **iPhone and iPad:**
  - Release the app's microphone stream before a free-voice reply, and set `navigator.audioSession.type` to `'playback'` while speaking. Switch back when listening. Otherwise iOS mutes the built-in voice or sends it to the earpiece.
  - Unlock speech and audio on the first tap.
- **Speaker choice only affects natural voices.** Browsers play their built-in voices on the system default output, so say so in Settings.
- **Natural voice failures:** if natural voice audio fails, fall back to the free voice for that line so the person always hears something.
- **Never show provider error details or keys to users.** Log them server-side.
- **Cache busting:** bump the cache/version number (service worker or query string) on every release, so phones pick up changes.
- **Secrets:** keep them outside the web root. Never commit them. The deploy must not overwrite live data files or the SQLite database.

## 4. Testing and acceptance

Test locally with `php -S`, mock Claude and ElevenLabs responses, and Playwright in desktop and iPhone viewports. Before you say it's done, confirm each of these:

- [ ] Typed interviews work exactly as before with the module off and on.
- [ ] An avatar interview walks every section, fills each text area with a draft, and nothing is saved until the person approves.
- [ ] Saved answers go through Muster's existing save path and appear in the audit log.
- [ ] The transcript is stored, viewable with permission, and downloadable.
- [ ] Users only get context and documents they are permitted to see; other clients' data never leaks.
- [ ] The four avatars work, and a fifth can be added from admin without code changes.
- [ ] Free voices, natural voices with a special code, caps and fallback all behave as described.
- [ ] Keyboard-only and screen-reader use work; captions are always shown.
- [ ] No PHP warnings, no browser console errors, and no keys in the browser or repo.

When finished:
1. Commit with clear messages and push to `main` so GitHub Actions deploys.
2. Check the deploy finished.
3. Give me a short summary: what was built, how to turn it on for a client, how to add an avatar, what I need to add to the secrets file (keys and voice IDs, which I will enter myself), and anything you could not test.
