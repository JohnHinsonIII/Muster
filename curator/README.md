# Muster Content Curator (optional module, v1.0)

Content Curator turns unformatted documents (manuals, SOPs, slide decks, spreadsheets, PDFs) into draft training
material that Muster's readiness engine can use: lessons, key facts, check questions, misconceptions and practice
tasks, each mapped to a project skill and each citing the page or section it came from. A unit leader reviews every
item side by side with the source. Only approved items are added, and added lessons start as unpublished drafts.

Delete the `curator/` folder and Muster runs exactly as before. Nothing in `index.php` depends on it.

## What it does

1. **Choose a document.** On **Readiness Engine → Curate content**, pick any project document the curator can read:
   Word (.docx), PowerPoint (.pptx), Excel (.xlsx), PDF, text, Markdown or CSV.
   - Office files are read on the server with PHP's zip extension.
   - PDF text is read in the person's browser with pdf.js (shared hosts have no PDF tools). Pages without text,
     usually scanned pictures, are flagged; run those through OCR first.
2. **Sections and skills.** The text is split into sections at its headings (slides and sheets become sections), and
   each section gets a suggested skill from the project's skill library, with a match score. Change it in the
   **Teaches** list.
3. **Draft.** Each section is drafted in its own request, so long documents never hit a server time limit.
   - **With an Anthropic key:** Claude drafts from that section only. Every fact, question, misconception and task
     must quote the section, or most of its key words must appear in it. Anything unsupported is dropped and
     counted ("2 unsupported AI items dropped").
   - **Without a key, or when the document is screened out:** built-in rules draft it. The section text becomes the
     lesson, "Term: definition" and "X is Y" sentences become key facts, table rows become key facts, imperative
     steps become practice tasks, and "myth" or "common mistake" sentences become misconceptions.
4. **Review.** Each item shows **Drafted · not yet saved** until someone approves, edits (saving an edit approves
   it) or rejects it. **Approve this section** and **Approve everything drafted** are shortcuts.
5. **Add approved lessons to project.** Each approved lesson goes to **Build content** as an unpublished draft:
   - its key facts feed Muster's quiz generator, and the approved check questions are added after them;
   - misconceptions and practice tasks are added to the lesson text under "Common misconceptions" and "Practice";
   - the source document is linked to the lesson and tagged with the skills, so the knowledge graph counts it as
     coverage.

   Sections with no skill chosen are skipped, with a message.
6. **Publish training document.** Builds a formatted Word file and/or PDF from the approved items. Each has a title
   block, one chapter per lesson with key facts, check questions, misconceptions and practice, plus an answer key
   and a source citation on every chapter. Both are stored as project documents tagged with the skills.

Note: in the lesson editor, **Generate quiz from key facts** replaces the whole quiz, including the check questions
the curator added. Edit the questions there instead if you want to keep them.

## Safety and privacy

- **Screen before AI.** Before anything is sent to an AI service, the text is screened for Social Security
  numbers, payment card numbers (Luhn-checked), CUI/FOUO markings and classification markings (SECRET//, NOFORN,
  ORCON). If anything is found, the whole package is drafted with built-in rules, the reason is shown to the
  reviewer, and `CURATOR_AI_BLOCKED` is written to the audit log.
- **The key stays on the server.** The Anthropic key never reaches the browser. Provider errors are logged on the
  server (`[Muster curator] …`) and never shown to users. If the AI call fails, the built-in rules are used.
- **Permissions.** Only unit leaders and administrators can curate, and only in projects they belong to. Learners
  never see the page. Packages, items and outputs follow the project's existing permissions. Published documents
  get project visibility, like any upload.
- **Nothing reaches learners by accident.** Added lessons are unpublished until a leader publishes them on
  **Build content**.
- **Text only.** Packages keep the extracted text and the drafts. Discarding a package deletes its drafts; lessons
  already added stay in the project.

## Setup

1. Copy the `curator/` folder next to `index.php`. Muster v2.8 or later loads it automatically.
2. As an administrator, open **Administration → Content Curator** and turn it on for a client, or for single projects.
3. Optional: to let Claude draft, put an Anthropic key in the secrets file the avatar interviewer uses (outside the
   web root): `secrets.php` in the Muster data folder, or the file named by `MUSTER_SECRETS`. See
   `avatar/secrets.example.php`.

   ```php
   <?php return ['anthropic_key' => 'sk-ant-…', 'anthropic_model' => 'claude-sonnet-5-5'];
   ```
4. Requirements:
   - PHP 8.1 or later;
   - the zip extension, for Word, PowerPoint and Excel files and for writing Word output (without it, PDF, text,
     Markdown and CSV still work, and output is PDF only);
   - curl, for Claude.

   The admin page shows what is available.

To change the drafting prompt, copy `curator/prompts/curator.md` to `<data folder>/curator/curator.md` and edit the
copy. Limits (section size, items per section, drafting rate) are in `curator/config/config.php`.

## Files

| Path | What it is |
|---|---|
| `curator.php` | Bootstrap: tables, settings, secrets lookup, script tag |
| `lib/Extractor.php` | Reads text and structure from Word, PowerPoint, Excel, text, Markdown and CSV, and from PDF pages sent by the browser |
| `lib/Sectioner.php` | Splits the text into sections of useful size |
| `lib/SkillMatcher.php` | Suggests the skill each section teaches |
| `lib/SafetyScreen.php` | Screens for SSNs, card numbers, CUI and classification markings |
| `lib/CuratorAi.php` | Server-side Claude relay |
| `lib/Drafter.php` | Drafts items (Claude, or built-in rules) and drops anything the source does not support |
| `lib/DocBuilder.php`, `lib/CuratorPdf.php` | Word and PDF training documents |
| `api/handlers.php` | Leader actions (`cuConfig`, `cuList`, `cuStart`, `cuPackage`, `cuMap`, `cuDraft`, `cuItem`, `cuApproveAll`, `cuAdd`, `cuAdded`, `cuPublish`, `cuDiscard`) |
| `admin/handlers.php` | Admin actions (`cuAdmin`, `cuEnableSave`) |
| `assets/js/*`, `assets/css/curator.css` | The Curate content page, the admin page and hint cards on Capture knowledge and Build content |
| `vendor/pdfjs/` | pdf.js 3.11.174 legacy build (Apache-2.0), loaded only when a PDF is curated |
| `prompts/curator.md` | Drafting prompt |

**Tables:**
- `curator_packages`: one per curated document: sections, suggested skills, status and stats.
- `curator_items`: drafted items with citation and review status.

Both are deleted with their project.

**Audit events:**
- `CURATOR_PACKAGE_CREATED`, `CURATOR_DRAFTED`, `CURATOR_ITEMS_APPROVED`
- `CURATOR_LESSONS_ADDED`, `CURATOR_DOC_PUBLISHED`, `CURATOR_PACKAGE_DISCARDED`
- `CURATOR_AI_BLOCKED`, `CURATOR_SETTINGS_CHANGED`
