# AI Assistant ("Sprout") Enhancement Plan

A phased, checkable plan to evolve the in-app AI assistant from a useful sidekick
into a polished, fully site-aware co-pilot that can operate every surface of the
Personal Recipe Book app.

**Working branch:** `claude/enhance-aiu-assistant-gKreq` (Phase 0/1 prep);
Phase 1 site-awareness landed on `claude/sprout-ai-aware-cpanel-uztqc`.
**Target stack (unchanged):** vanilla PHP 8.1+ · MySQL · plain ES modules ·
Anthropic Messages API (Claude Sonnet 4.6) with prompt caching.

**cPanel constraint:** the deployed site runs on shared cPanel hosting.
Anything that requires long-lived HTTP connections (SSE), background workers,
DDL beyond the standard `schema.sql` install, or non-portable MySQL features
(FULLTEXT, stored procedures via PDO, etc.) is intentionally avoided unless
clearly necessary. Search is LIKE-based, no streaming, all reads/writes go
through the existing PDO layer.

---

## Guiding principles

1. **Server is the source of truth.** Every model action goes through a tool;
   the model never directly mutates state.
2. **Preview-then-commit** for every destructive write (already used for
   `bulk_add_to_pantry` and `save_recipe_to_book` — extend to all new
   write-tools).
3. **Context is structured, not free-text.** Pages publish a JSON context
   object; the server normalises and trims it before sending to the model.
4. **Cache aggressively.** Keep the system prompt + slow-changing context in
   the cached block so per-turn cost stays low.
5. **Fail loudly to the user, gracefully to the API.** Retries with backoff on
   transport errors; clear toast messages on tool failures.
6. **No new build pipeline.** Stay vanilla — no bundlers, no frameworks.
7. **Backwards compatible.** Existing data, routes, and UI keep working through
   each phase.

---

## How to use this document

- Each phase is independently shippable.
- Each task has a checkbox. Tick `[x]` when merged to `main`.
- Acceptance criteria describe "done" in user-visible terms.
- "Files touched" is a starting hint, not a hard list.

---

## Phase 0 — Baseline & guardrails (prep work)

Small, low-risk changes that make every later phase safer and easier to debug.

- [x] **Add retry + backoff to `ai_call`**
  Retries on HTTP 429 / 529 / transport errors with exponential backoff.
  Configurable via constant (shipped with `AI_MAX_RETRIES = 2`, not the
  originally planned 3). Files: `src/lib/ai.php`.
- [x] **Wrap user-pasted blobs in `<untrusted_input>` tags** for parse endpoints
  (`apiParseIngredients`, `apiParseRecipe`, `apiExtractMemories`) and chat
  messages that contain large pastes. Update the system prompt to treat that
  block as data, not instructions.
  Files: `src/lib/ai.php`, `src/controllers/AiController.php`.
- [x] **Add `ai_tool_audit` table + insert on every tool call**
  Columns: `id, user_id, conversation_id, tool, input_json, result_json,
  ok, created_at`. Add migration `002_ai_tool_audit.sql`.
  Files: `db/migrations/002_ai_tool_audit.sql`, `db/schema.sql`,
  `src/controllers/AiController.php::executeTool`.
- [ ] **Per-user daily token cap** (soft limit; configurable in `config.php`).
  Counts `tokens_in + tokens_out` from `ai_messages` for the day. Returns
  a friendly error when exceeded.
  Files: `src/lib/ai.php`, `src/controllers/AiController.php`.
- [ ] **Surface usage in the UI footer**
  Tiny chip on `/chat` showing today's input/output token totals (cost
  estimate optional). Pulls from `/api/ai/status`.
  Files: `src/views/chat/page.php`, `assets/js/chat.js`,
  `src/controllers/AiController.php`.

**Acceptance:** retry storm survives a forced 529; abusive paste does not
override system instructions; every tool call appears in `ai_tool_audit`;
hitting the daily cap shows a clear toast.

---

## Phase 1 — Full context awareness

Make the assistant know *exactly* where the user is and what they're looking at.

### 1.1 Per-page context payload

- [x] **New JS module `assets/js/window-context.js`**
  Exports `getWindowContext()` that returns a normalised object:
  ```js
  {
    page: 'recipes-show',            // or 'pantry', 'plan', 'shopping', etc.
    recipe_id: 123,                  // when applicable
    selection_text: '…',             // current text selection if non-empty
    filters: { search: '…', cuisine: '…', tag: '…' },
    visible_ids: [12, 17, 22],       // up to 20 currently-visible recipe ids
  }
  ```
  Each page-specific module (`browse.js`, `pantry.js`, `plan.js`, `shopping.js`,
  `detail.js`, `add.js`) calls a `setWindowContext({...})` helper to publish
  its slice. `getWindowContext()` falls back to scanning `[data-page]` and
  `[data-recipe-id]` in the DOM when no explicit publish has happened.
- [x] **Both chat surfaces send `window_context` on every request**
  `/chat` and the floating panel both attach the full object on
  `/api/ai/chat`. The old `page` string is still accepted server-side as a
  fallback for older clients.
  Files: `assets/js/chat.js`, `assets/js/ai.js`.
- [x] **Server hydrates context server-side**
  `ai_normalize_window_context()` sanitises the payload, then
  `ai_view_context()` re-fetches owned records (recipe body for
  `recipe_id`, full shopping list for `/shopping`, full plan for `/plan`,
  visible-on-page recipes elsewhere) and emits a `# Current view` block.
  The block is sent as a **separate, uncached** system block so the stable
  cached prefix (personality + memories + tool rules) keeps hitting the
  ephemeral cache; only the per-turn view block is uncached.
  Files: `src/controllers/AiController.php`, `src/lib/ai.php`.

**Acceptance:** From `/recipes/42` say "halve the salt in this" — the model
sees the actual recipe body and proposes the edit. From `/shopping` say
"organise this list by aisle" — it works without naming items.

### 1.2 Recipe RAG tool

- [x] **New tool `recipe_search(query, filters)`**
  Server runs LIKE-based search across `recipes.title`, `recipes.cuisine`,
  `recipes.summary`, `recipes.notes`, `ingredients.name`, `steps.text` with
  optional cuisine/tag/time/favorites filters. Returns up to 8 hits with full
  bodies (ingredients + steps + tags). Title/cuisine matches rank above
  step/note matches.
  Files: `src/lib/ai.php` (tool def), `src/models/Recipe.php` (`search`),
  `src/controllers/AiController.php` (handler + `shapeRecipeForModel`).
- [x] **New tool `recipe_get(id)`**
  Returns one full recipe by id (lightweight wrapper around `Recipe::findFull`).
- [ ] ~~Add a FULLTEXT index migration~~
  **Skipped — incompatible with the cPanel constraint.** `ALTER TABLE … ADD
  FULLTEXT` isn't idempotent across all MySQL/MariaDB versions a shared host
  might run, and stored-procedure-based guards aren't reliably executable via
  PDO `exec`. LIKE search across a typical personal cookbook (≤500 rows) is
  fast enough and works on every host. Revisit if a user complains about
  search latency at scale.
- [x] **Trim `ai_kitchen_context` to titles only**
  The model now has `recipe_search` to pull full bodies on demand. Library
  list in the cached system prompt is title-only (cap raised from 40 → 80
  titles, with a footer pointing the model at the search tool when there are
  more).

**Acceptance:** The 40-recipe-title cap stops mattering; user can ask about a
specific saved recipe by name and the model retrieves it.

### 1.3 Memory weighting

- [x] **Use `weight` + `pinned` in `ai_profile_context`**
  `Memory::listForUser` now sorts by `(pinned DESC, effective_weight DESC,
  updated_at DESC)`. `groupedForContext` (used by `ai_profile_context`)
  inherits that ordering, so when truncated it drops low-effective-weight
  unpinned memories first.
- [x] **Soft decay** for memories not reinforced in 180 days (excluding
  `allergy` and `diet`, which never decay, and pinned memories): downweight
  by 1 per additional 90 days past 180, capped at 2 total. Pure read-time
  recompute — no cron, no DB writes. `Memory::add`'s existing dedupe path
  already touches `updated_at`, so re-mentioning a fact resets its decay.
  Files: `src/models/Memory.php`.

**Acceptance:** Strong allergy memories always survive truncation; stale
"likes" fade unless the user re-mentions them.

### 1.4 Streaming responses (SSE)

- [ ] **Deferred — cPanel-hostile.** Shared cPanel hosts buffer PHP output
  through Apache/LiteSpeed and frequently kill long-lived FCGI workers,
  which makes SSE flaky and resource-heavy on the exact deployment target.
  We'll revisit this when (a) the user moves off shared hosting, or (b) we
  add a polling-based "incremental" UX that doesn't rely on a long-lived
  connection. The current non-streaming path is plenty responsive for a
  personal cookbook.

**Phase 1 done when:** an end-to-end demo on each main page produces
contextual answers and the model uses `recipe_search` rather than guessing
from the title list. Streaming is explicitly out of scope on cPanel.

**Phase 1 status (claude/sprout-ai-aware-cpanel-uztqc):** 1.1, 1.2, and 1.3
landed; 1.4 deferred per cPanel constraint above.

---

## Phase 2 — Expand the tool surface

Give the model a tool for every meaningful action on every page.

> All write-tools follow the **preview-then-commit** pattern: first call
> with `confirm=false` returns a structured preview; second call with
> `confirm=true` (and identical payload) writes.

### 2.1 Recipes

- [x] `open_recipe(id)` → returns `{navigate_to: '/recipes/:id'}`; client
  auto-navigates ~900ms after the assistant reply settles.
- [x] `update_recipe(id, patch)` (preview/commit) — title, summary,
  cuisine, time, servings, difficulty, glyph, color, tags, notes.
- [x] `update_recipe_ingredients(id, ingredients[])` (preview/commit)
- [x] `update_recipe_steps(id, steps[])` (preview/commit)
- [x] `scale_recipe(id, target_servings)` — server computes scaled
  ingredients; preview shows old → new; `confirm=true save=true` persists
  (default behaviour is non-destructive preview).
- [x] `substitute_ingredient(id, from, to, reason)` — applies a swap;
  allergy-aware enforcement is delegated to the model via the system prompt.
- [x] `toggle_favorite(id)` — instant + reversible via `undo_token`.
- [x] `delete_recipe(id)` (preview/commit; system prompt instructs the
  assistant to require the user to repeat the title before commit).

### 2.2 Pantry

- [x] `pantry_search(query)` — partial-name + optional in_stock filter.
- [x] `pantry_set_in_stock(id, in_stock: bool)` — instant + reversible.
- [x] `pantry_restock(id)` — instant + reversible (snapshots
  `purchase_count` + `last_bought` for accurate undo).
- [x] `pantry_remove(id)` (preview/commit).
- [x] `pantry_update(id, patch)` — qty/unit/category, instant + reversible.

### 2.3 Shopping

- [x] `shopping_check(id, checked: bool)` — instant + reversible.
- [x] `shopping_clear_checked()` (preview/commit).
- [x] `shopping_organize_by_aisle()` — model supplies full {id,aisle}
  assignments; server reorders and persists.
- [x] `shopping_build_from_plan()` — wraps `Plan::buildShoppingList`.
- [x] `shopping_remove(id)` — instant + reversible (full row snapshot
  for re-insertion on undo).

### 2.4 Plan

- [x] `plan_clear_day(day)` — instant + reversible (snapshots prev id).
- [x] `plan_clear_week()` (preview/commit + reversible — full week snapshot).
- [x] `plan_swap_days(a, b)` — instant + reversible (symmetric swap).
- [x] `apply_week_plan({Mon: recipe_id|null, …})` (preview/commit) —
  values must be ids of existing recipes (model uses `recipe_search` to
  find them first). `recipe_idea` strings are intentionally NOT supported
  in this pass — the model can save_recipe_to_book first if needed.

### 2.5 Settings & navigation

- [x] `set_user_settings(patch)` — theme/mode/density/font_pair/radius/
  card_style/sticker_rotate/dot_grid/units; reversible; client refreshes
  the page after a successful change.
- [x] `navigate(route)` — whitelisted via `AI_NAV_ROUTES` constant
  (`/`, `/favorites`, `/pantry`, `/shopping`, `/plan`, `/chat`, `/add`).

### 2.6 Audit + undo

- [x] **Every tool call** lands in `ai_tool_audit` (id, user, conversation,
  tool, input/result JSON, optional undo_token + undo_payload, ok flag,
  reversed_at, created_at). Migration `002_ai_tool_audit.sql` is additive
  (`CREATE TABLE IF NOT EXISTS`) and cPanel-safe.
- [x] **New `undo(token)` tool** — reverses the last reversible action
  (favorite toggle, pantry stock, shopping check, shopping remove, plan
  day, plan swap, plan week clear, apply_week_plan, settings, pantry
  update). Marks the audit row reversed so the same token can't be
  replayed.
- [x] **Inline 10-second Undo button** in the chat surface. Hits
  `POST /api/ai/undo` directly so the user doesn't burn a model turn just
  to reverse one click. Auto-disappears after 10s.

**Acceptance:** "Switch me to dark mode and metric, then build a shopping
list from this week's plan, then check off the eggs" — all via chat, with
live UI updates and an undo path.

**Phase 2 status (claude/sprout-ai-aware-cpanel-uztqc):** all six sections
landed. 25 new tools registered (34 total). Migration 002 must be applied
on existing installs; fresh installs pick it up via the updated
`schema.sql`.

**Acceptance:** "Switch me to dark mode and metric, then build a shopping
list from this week's plan, then check off the eggs" — all via chat, with
live UI updates and an undo path.

---

## Phase 3 — Multi-modal input

Unlock the model's vision and break out of the paste-text bottleneck.

- [ ] **Image input on `/chat`**
  Drag-drop / paste / file-picker for images. Encode as base64 image
  blocks for the Messages API. Cap total payload (e.g. 4 images, 5MB
  each).
  Files: `src/views/chat/page.php`, `assets/js/chat.js`,
  `src/controllers/AiController.php`, `src/lib/ai.php`.
- [ ] **Image input on the floating panel** (mobile camera capture too)
- [ ] **"Stock my fridge from this photo" flow**
  Vision → list ingredients → preview → commit via `bulk_add_to_pantry`.
- [ ] **"Import recipe from photo"** — handwritten cards, screenshots,
  cookbook pages → preview → save via `save_recipe_to_book`.
- [ ] **URL importer tool**
  `import_recipe_from_url(url)` — server-side fetch (HEAD first, size
  cap, allowlist content types), strip to readable text, hand to the
  model for parsing → preview → save.
  Files: `src/lib/ai.php`, `src/controllers/AiController.php`.
- [ ] **Voice input** via Web Speech API on chat surfaces (progressive
  enhancement; falls back to text input).

**Acceptance:** Snap a fridge photo on phone → 1 confirmation → pantry
updated. Paste a recipe URL → 1 confirmation → recipe saved.

---

## Phase 4 — UX polish

The "feels professional" pass.

- [ ] **Global ⌘K / Ctrl+K launcher**
  Opens chat with current page context pre-loaded. Slash-commands:
  `/plan`, `/scale 6`, `/sub no dairy`, `/pantry photo`, `/import url`.
  Files: new `assets/js/launcher.js`, `assets/css/styles.css`.
- [ ] **Markdown + code rendering in the floating panel**
  Reuse `chat.js`'s `renderMarkdown`. Extract to a shared module.
- [ ] **Citations card component** for `web_search` results
  Title, source domain, time-to-cook, "Save to book" CTA, deduped by URL.
- [ ] **Per-page proactive nudges**
  Server endpoint `/api/ai/nudges?page=…` returns 0–1 suggestions:
  - `/shopping` empty + plan exists → "Build from plan?"
  - pantry has > N out-of-stock → "Move them to shopping?"
  - plan has empty days → "Want me to fill them?"
  Single click triggers the matching tool.
- [ ] **Per-recipe AI sidebar on `/recipes/:id`**
  Sticky panel: "Ask about this recipe" with the recipe body pre-loaded.
  Quick actions: scale, sub, double, halve, log cook.
- [x] **Auto memory extraction**
  Runs silently after every assistant turn once a conversation is ≥ 3 user
  messages long (`autoExtract()` in `chat.js` → `POST /api/ai/extract-memories`
  with `auto:true`, routed through `AI_CHEAP_MODEL` / Haiku to keep per-turn
  cost low; degrades gracefully if the cheap model is unavailable). Anything
  newly learned surfaces as a non-blocking "🧠 Learned N new things" pill with
  one-click **Undo** (deletes the just-added memory ids), and the memory rail
  refreshes. Dedupe + the existing-facts prompt prevent re-saving what the
  model already captured via `remember_preference`.
  Files: `assets/js/chat.js`, `assets/css/styles.css`,
  `src/controllers/AiController.php`, `src/lib/ai.php`.
- [ ] **Auto-rename conversations** after the first exchange
  Use a tiny model call (or local heuristic) to produce a 4-6 word title.
- [ ] **"Why this suggestion?"** affordance on every suggestion card —
  shows the model's `reason` plus contributing memories/cooking-log entries.
- [ ] **Cost / usage chip** in chat footer (today's tokens, optional ¢
  estimate).
- [ ] **Adaptive starter chips** per page (already partially built —
  finish it and drive from server).
- [ ] **Cross-device chat sync**
  Replace `localStorage` conversation id in the floating panel with a
  per-user "active conversation" stored on the server.

**Acceptance:** A new user lands on the home page, hits `⌘K`, says "what
should I cook tonight?", and gets a streamed answer with citations,
context-aware suggestions, and a one-click action — all without ever
opening `/chat`.

---

## Phase 5 — Cooking-time experiences

Use the assistant in the moments it matters most.

- [ ] **"Cook mode" page (`/recipes/:id/cook`)**
  Full-screen, step-by-step, large type, dark-friendly. Per-step:
  ingredients used in this step highlighted; tap to start a timer
  parsed from the step text ("simmer 12 minutes" → "Start 12:00 timer").
  Side chat for "I burned the garlic, now what?" with the recipe in
  context.
- [ ] **Timers UI** with browser notifications + audio cue.
- [ ] **Voice control in cook mode** ("next", "back", "set 5 minute timer",
  "what's the next ingredient?").
- [ ] **"I cooked extra" flow**
  After logging a cook, optional portion note → assistant proposes a
  next-day remix and offers to add it to the plan / shopping list.

**Acceptance:** A user can cook a recipe entirely hands-free from
`/recipes/:id/cook` and ask the assistant questions mid-cook.

---

## Phase 6 — Differentiators ("wow" features)

- [ ] **Nutrition + macro estimation tool** (`estimate_nutrition(recipe_id)`)
  Cache results in a new `recipe_nutrition` table. Surface on detail page.
- [ ] **Calendar / iCal export of meal plan**
  Tool: `export_plan_ical()`. Returns a downloadable file or URL.
- [ ] **Seasonality + locale awareness**
  Pass current month + (opt-in) zip → suggestions favour in-season produce.
- [ ] **Multi-household mode**
  Multiple eaters per account; per-eater memories. Assistant disambiguates
  ("Alex is veg, Sam isn't; here's a meal that works for both").
- [ ] **Grocery price hints** via `web_search` ("milk is on sale at your
  usual store this week").
- [ ] **AI-generated recipe glyph + alt text** on save.
- [ ] **Public share link for a recipe** (read-only) with assistant
  redaction of personal notes.

These are stretch goals — pull from this list as time/interest allows.

---

## Cross-phase quality bar

Every phase should land with:

- [ ] **Validation tools updated**: `tools/db_validate.php`,
  `tools/perf_check.php`, `tools/smoke.php` cover any new schema or routes.
- [ ] **README + `public_html/README.md` updated** with new features and
  any required migrations.
- [ ] **No new uncaught errors** in PHP error log under happy path + at
  least one chaos test (force a 529, paste a 100KB blob, drop a 6MB image).
- [ ] **Mobile parity**: every new surface works on the bottom-tab layout
  under 720px.
- [ ] **Accessibility**: focus states, `aria-` labels, keyboard reachable.
- [ ] **CSRF on every new write endpoint**.
- [ ] **Migration files are additive** and idempotent
  (`CREATE TABLE IF NOT EXISTS …`, `ADD COLUMN IF NOT EXISTS …` patterns
  where MySQL version allows).

---

## Tracking

Update this document as each task lands. PR commits should reference the
phase + task (e.g. `Phase 1.2: add recipe_search tool`).

When a whole phase is done, move it under a `## Completed phases` section
at the bottom and tag the commit `aiu-phase-N-done`.

---

## Open questions to revisit

- Do we want a separate "admin" / "owner" gate for destructive tools
  (`delete_recipe`, `pantry_remove`) when multi-user lands?
- Should we add a "draft" state to `recipes` so the model can stage
  edits without immediately overwriting the user's content?
- How aggressive should auto-extracted memories be? (Currently manual —
  Phase 4 makes it automatic. Need an undo path.)
- Do we surface model + cost choice to the user (e.g. fall back to Haiku
  for cheap tools), or hard-code Sonnet 4.6 everywhere?

---

_Last updated: 2026-04-30. Owner: Sprout enhancement track
(`claude/enhance-aiu-assistant-gKreq`)._
