# Calyx Architecture

## 1. Core Constraints & Tech Stack
*   **Format:** Strictly a single `index.html` file for maximum portability.
*   **Reactivity:** Vue 3 (Global Build via CDN). Components are defined using `<template id="...">` blocks within the HTML.
*   **Storage:** Dexie.js (IndexedDB wrapper) for local, persistent storage.
*   **Styling:** Tailwind CSS (Runtime via CDN).
*   **Rendering:** Marked.js + highlight.js (Markdown parsing and code highlighting).
*   **Security:** DOMPurify (Sanitization of marked output).
*   **Icons:** Lucide (via CDN).
*   **PDF Parsing:** PDF.js 3.11.174 (UMD build via CDN; last release exposing a global `pdfjsLib`) for client-side text extraction. The worker is SRI-verified and run from a blob URL.
*   **Supply-chain hardening:** pinned versions + SRI on all CDN assets, and a CSP `<meta>` (inline script allowed by hash; refresh with `php tools/update-csp-hash.php` after editing the main script).

## 2. Storage Schema (IndexedDB / Dexie)
Database name: **`Calyx`** (schema version 7).

**Encryption at rest:** Every table except `vault` stores records as an envelope — a small set of plaintext index fields (needed for Dexie `where()` queries) plus one encrypted blob (`enc: { v, kid, iv, ct }`, AES-GCM-256) holding everything else. See [`encryption.md`](encryption.md) for the key hierarchy and backup format. The **`vault`** table (`key` primary key, single row `'keyring'`) holds the keyring — wrapped master-secret slots (password/recovery/device) — and is never included in export/import or sync (see `LOCAL_ONLY_TABLES`, §8.4).

*   **`id`** fields across all tables are **string UUIDs** (`crypto.randomUUID()`), not auto-increment integers, so records from independent databases (imports, shared profiles) merge without ID collisions.
*   Every mutable record carries an **`updatedAt`** timestamp (ms epoch), used for last-write-wins conflict resolution on import merge.
*   **`profiles`**: `id`, `name`, `systemPrompt` (persona prompt, layered after the global prompt), `createdAt`, `updatedAt`, `shareId` (nullable). Optional grouping container for related chats ("sessions") — see §7.
*   **`chats`**: `id`, `title`, `createdAt`, `updatedAt`, `isPinned`, `profileId` (indexed, nullable — `null` = unassigned/standalone chat).
*   **`messages`**: `id`, `chatId` (indexed), `role` (user/assistant), `content`, `createdAt`, `updatedAt`, `attachments` (array of objects: `{ type, name }` for documents, `{ type: 'image', name, imageId }` for images — the image data itself lives in the `images` table), `memoryIds` (array, assistant messages only — memories extracted from that specific reply), `sessionProposal` (object, assistant messages only, optional — `{ title, purpose, status: 'pending'|'created'|'dismissed', chatId }`, see §7.8).
*   **`files`**: `id`, `chatId` (indexed), `name`, `type` (`text`/`pdf`), `hash` (indexed, keyed HMAC of normalized text, used for dedup), `text`, `tokens` (estimated), `createdAt`, `updatedAt`. Chat-scoped document attachments, decoupled from individual messages so they persist across every turn.
*   **`profileFiles`**: `id`, `profileId` (indexed), `name`, `type` (`text`/`pdf`), `hash` (indexed, keyed HMAC of normalized text, dedup within the profile), `text`, `tokens` (estimated), `createdAt`, `updatedAt`. Profile-scoped document attachments sent in every chat assigned to the profile (§4, §7.4). Managed from the Profile editor; the chat `files` table is untouched. Deleted with the profile, whether or not its chats are kept.
*   **`memories`**: `id`, `chatId` (indexed — ownership, not a FK to the active chat context), `category` (`trait`/`value`/`goal`/`event`/`person`/`decision`/`agreement`/`preference`/`pattern`/`state`/`other`), `content`, `when` (nullable — the period the fact *refers to*, e.g. "childhood", distinct from `createdAt`), `source` (`model`/`user`/`manual`), `pinned` (bool, indexed), `sourceMessageId`, `createdAt`, `updatedAt`. See §7 for how these compose into profile-level context.
*   **`segments`**: `id`, `chatId` (indexed), `content` (dense structured summary), `fromMessageId`, `toMessageId`, `fromAt`, `toAt` (indexed), `tokens` (estimated), `createdAt`, `updatedAt`. Frozen summaries of compacted raw turns — see §7.6.
*   **`digests`**: `id` (= `chatId`), `chatId`, `content` (150–300 token incremental summary of the whole session), `coversUntilAt` (last message timestamp folded in), `createdAt`, `updatedAt`.
*   **`images`**: `id`, `chatId` (indexed), `messageId` (indexed), `name`, `mimeType`, `data` (base64, normalized — see §4), `width`, `height`, `createdAt`, `updatedAt`. One row per attached image; referenced from `message.attachments[].imageId`. Deleted along with its chat.
*   **Shared-profile tables** (see §9):
    *   **`identity`** (`key`) — this device's sealed Ed25519/X25519 keys, `memberId`, `deviceId`, display/device names. Local-only.
    *   **`shares`** (`id` = shareId, `profileId` indexed) — per-share state: `serverUrl`, `role` (`owner`/`member`), `memberId`, sealed owner key (owner only), sealed profile keys per epoch, manifest copy, `status` (`pending-approval`/`active`/`recovery-needed`/`rejoin`/`left`/`closed`). Exported in backups (owner recovery), never synced.
    *   **`syncState`** (`shareId`) — per-share cursor, device seq, per-device `lastDeviceSeqSeen`, `seqGapWarning`, last error. Local-only.
    *   **`outbox`** (`id`, `shareId`, `createdAt`) — captured, not-yet-pushed ops. Local-only.
    *   **`tombstones`** (`id` = `table:recordId`, `shareId`, `hlc`) — owner-only deletes of shared-profile records. Synced and exported.
*   **Shared-profile fields:** `profiles.shareId` (indexed, plaintext, nullable); `hlc` (plaintext, `wallMs:counter:deviceId`) on every synced table (`profiles`, `chats`, `messages`, `memories`, `files`, `images`, `profileFiles`); `authorMemberId` on shared-profile records; `messages.authorDeviceId`, `aiRequested` (user turns; `false` = "Add to chat"), `model` (assistant turns); local-only `messages.syncedAt` (late-block marker, never synced).
*   **Saved-model tables** (see §3.1):
    *   **`agents`** (`id`, `updatedAt`) — `{ name, provider, endpointId?, model, params, createdAt, updatedAt }`. `provider` is a `PROVIDERS` id, `endpointId` only for `local`, `params` a raw JSON string (a plain object, possibly empty) parsed on each send. Encrypted, exported in backups, **not** synced (not in `SYNCED_TABLES`) and not local-only (not in `LOCAL_ONLY_TABLES`).
    *   **`chatAgents`** (`id` = chatId, `updatedAt`) — `{ agentId }` (`null` = explicit Default). The per-chat model choice on this device. Encrypted, exported, never synced; deleted with its chat.
*   **Saved-model fields:** `messages.agentName` (assistant turns — send-time snapshot of the saved model name, `"Default"` when the default or a fallback was used; syncs with the message); `settings.lastAgentId` (saved model given to new chats). Internal identifiers keep the legacy `agent` naming; the UI calls these "Models".
*   **`settings`**: Key-value pairs (`{ key, value, updatedAt }`).
    *   `systemPrompt` (Global — layered after the fixed built-in protocol block, before any profile persona prompt; see §7.4)
    *   `openaiApiKey`, `anthropicApiKey`, `geminiApiKey`, `openrouterApiKey` — **secret**, see §8.1
    *   `selectedProvider` (any `PROVIDERS` id, see §3), `selectedModel` (free text; default `gpt-5.6-terra`, `claude-sonnet-5`, `gemini-3.1-pro-preview`), `selectedEndpointId` (local endpoint used when the provider is `local`)
    *   `localEndpoints` — `[{ id, name, baseUrl }]` (non-secret, exported). `baseUrl` is `http:`/`https:` only, trailing slash stripped. Each endpoint's optional key lives in its own row `endpoint.<id>.apiKey` — **secret** by `SECRET_KEY_PATTERN` (never exported, kept locally on Replace-import). Removing an endpoint deletes its key row and clears any selection pointing at it.
    *   `theme` (light/dark)
    *   `pdfPageLimit` / `pdfSizeLimit`
    *   `docTokenWarn` (estimated token threshold for the chat-files warning toast; default `100000`)
    *   `maxOutputTokens`
    *   `utilityProvider` / `utilityModel` / `utilityEndpointId` — provider+model(+local endpoint) used for segment summaries and session digests (default: same as chat)
    *   `contextBudget` (tokens, default `200000`), `compactTriggerPct` (default `70`), `minRawTurns` (default `20`) — drive segmented compaction, see §7.6
    *   `memoryBudgetPct` (default `30`, % of `contextBudget`) — caps how many profile memories are injected per turn
    *   `cornerstoneCategories` (default `['trait','value','goal','agreement']`) — memory categories always included regardless of budget
    *   `branchSessions` (default `true`) — whether the model may propose a new session for a drifting topic, see §7.8
    *   `autoLockMinutes` (default `15`, `0` = off) — idle auto-lock timeout, password mode only; see [`encryption.md`](encryption.md) §6

**Future tables** (MCP server definitions, skills, to-dos, etc.) must declare an `id` (UUID) primary key and an `updatedAt` field to automatically participate in export/import/sync. New fields on existing tables are encrypted by default (see above); add to `PLAIN_FIELDS` only if genuinely needed as a Dexie index.

**Known risk — shared `file://` storage origin:** When opened via `file://` (double-click, local path), all local HTML files share a single browser-wide storage origin (literal origin `"file://"`, with no per-folder/per-filename isolation in Chromium). Consequently: (1) moving, renaming, or copying `index.html` anywhere on the same machine, in the same browser profile, continues to see the same `Calyx` database — this is expected and relied upon (e.g. portable-browser installs on a USB stick carry their profile, and thus the DB, with them across machines); (2) any other local HTML file opened in that same browser profile that also creates an IndexedDB named `Calyx` would read/write the *same physical database*, with no isolation — a theoretical collision/corruption risk. Mitigations (unique DB name, boot-time fingerprint check) were considered and deliberately deferred; this is accepted as a documented risk rather than an active defense.

## 3. Model API Abstraction Layer
A unified class/functions to handle API communication, supporting **streaming** for all providers.
*   **Provider registry:** the `PROVIDERS` constant (`{ id, label, kind, baseUrl?, keySetting?, keyRequired }`) lists `openai`, `anthropic`, `gemini`, `openrouter` and `local`. `kind` is the wire protocol: `openai` (Chat Completions), `anthropic` (Messages) or `gemini` (`streamGenerateContent`). Settings dropdowns are generated from it.
*   **Target resolution:** `resolveTarget(settings, { provider, model, endpointId })` returns `{ provider, kind, model, baseUrl, apiKey, maxOutputTokens }` and throws a clear error for a missing required key or unknown/invalid local endpoint.
*   **Dispatcher:** `streamChat(target, ctx, meta, extraBody)` is the single entry point. It shapes the system prompt per kind (`buildAnthropicSystemBlocks` for Anthropic, `buildFlatSystemText` as a leading `system` message for OpenAI-kind and as `systemInstruction.parts` for Gemini) and calls the matching adapter. Used by `sendMessage`, `callUtilityModel` (utility provider/model/endpoint, falling back to the main settings) and, via `resolveTarget`, the `hasApiKey` check.
*   **OpenAI-kind Adapter (`streamOpenAI`):** `POST ${baseUrl}/chat/completions`; `Authorization: Bearer` is sent only when a key exists. Serves OpenAI (default model `gpt-5.6-terra`), OpenRouter (`https://openrouter.ai/api/v1`, no `HTTP-Referer`/`X-Title` headers) and Local/LAN endpoints (LM Studio, Ollama, any OpenAI-compatible server). Errors are prefixed with the provider label. A network `TypeError` against a `local` endpoint raises a hint covering LM Studio CORS, Ollama `OLLAMA_ORIGINS` (`file://` pages send `Origin: null`), https→http mixed content, and Chrome Private Network Access.
*   **Local/LAN endpoints:** `normalizeBaseUrl` accepts `http:`/`https:` only and drops credentials, query, hash and trailing slashes. Plain `http://` is allowed (typical for LAN servers) and is **not encrypted in transit** — prompts and any endpoint key are visible to the local network. OpenRouter relays requests to the upstream model provider, so it is not a direct-to-model path.
*   **Anthropic Adapter:** Uses `fetch` to Anthropic's Messages API. Injects `anthropic-dangerous-direct-browser-access: "true"`. Default model: `claude-sonnet-5`.
*   **Gemini Adapter:** Uses `fetch` to Google's REST endpoints. Default model: `gemini-3.1-pro-preview` (or `models/gemini-3.1-pro-preview`).
*   Adapters read model and key from the resolved `target`; request bodies are unchanged (except for saved-model `params`, §3.1). Thinking/reasoning text is ignored. Assistant messages record `target.model` in `messages.model`.

### 3.1 Models
A saved **model** (stored in the `agents` table) bundles provider, (local endpoint,) model and raw JSON `params`. Managed in Settings → Models; chosen per chat via the picker next to the send button ("Default" + all saved models).
*   **Resolution** (`agentResolution` / `resolveSend` in `index.html`): `chatAgents` row with an existing saved model → that model. Row with `agentId` pointing at a missing model, or a shared-profile chat (`profile.shareId` set) with no row → **Default as a stand-in (fallback)**: the picker shows an amber border and warning icon with a tooltip giving the reason (model deleted / no model selected on this device for a shared chat). Otherwise (no row in a non-shared chat, or an explicit `agentId: null` row) → plain Default (`selectedProvider`/`selectedModel`/`selectedEndpointId`).
*   **Picker:** changing it upserts the chat's `chatAgents` row and sets `settings.lastAgentId`. A new chat (or branch session) gets a row from `lastAgentId` if that saved model still exists.
*   **Params:** `mergeParams(body, params)` deep-merges into the provider request body for **main chat sends only** (never utility calls). Plain objects merge recursively; arrays and scalars replace; saved-model values win. Top-level `model`, `messages`, `stream`, `system`, `contents`, `systemInstruction` are skipped; `__proto__`, `constructor`, `prototype` are skipped at every depth. On save, `JSON.parse` must yield a plain object (empty allowed), otherwise an inline error is shown.
*   **Badge:** assistant bubbles show `agentName · model`; older messages without `agentName` show the model only.
*   **Sync/backup:** `agents` and `chatAgents` are included in backups but never captured into the shared-profile `outbox`; only `messages.agentName` travels with the message.

## 4. Multi-modal Processing Pipeline
*   **Images:** Decoded via `createImageBitmap` (applies EXIF orientation, strips metadata), downscaled on canvas to a max 1568px longest side, and re-encoded to WebP (quality 0.85) — falling back to PNG (if the source had transparency) or JPEG when the browser's canvas can't encode WebP (e.g. Safari). Animated GIFs are reduced to their first frame; formats the browser cannot decode (e.g. HEIC on Chrome/Firefox) are rejected with a toast. The normalized base64 result is persisted in the `images` table (`normalizeImage` in `index.html`), referenced from the message via `attachments[].imageId`, and rendered as a thumbnail in both the input tray and the message bubble. Sent to the model API as an `images` array on every user turn still within the raw (uncompacted) context window (§7.6); turns folded into a compaction segment are replaced with an `[image: name]` text placeholder. Each image adds ~1600 tokens to the context estimate. Each provider adapter maps this neutral shape to its own wire format (`toOpenAIMessage`/`toAnthropicMessage`/`toGeminiContent`).
*   **Documents (TXT/MD/PDF):** Extracted via `FileReader`/`pdf.js`, normalized (CRLF→LF, trailing-space strip, blank-line collapse), hashed for chat-scoped deduplication, and stored in the `files` table — decoupled from any single message.
*   **Profile documents:** `profileFiles` rows use the same extraction/normalization/hash pipeline, added from the Profile editor. They render as a `<profile_documents>` block (same `<document>` shape) placed immediately before the chat `<documents>` block; on Anthropic both share one `cache_control` block. A chat upload whose `hash` matches an existing profile file is skipped as a duplicate. Chat view shows profile files as read-only dashed chips. The `docTokenWarn` toast and compaction estimate count profile and chat documents together.
*   **Context Assembly:** On each turn, all chat `files` are rendered into a single `<documents><document index="n" name="...">…</document></documents>` block and injected into the system/instruction area (after the system prompt, documents last) rather than inlined into message `content`:
    *   **Anthropic:** `system` is sent as a block array; the documents block carries `cache_control: { type: "ephemeral" }` for prompt caching.
    *   **OpenAI:** Documents are appended to the `system` role message, relying on automatic prefix caching.
    *   **Gemini:** Documents are appended to `systemInstruction`, relying on implicit context caching.
*   Message `content` holds only the user's typed text (or an `Attached: name1, name2` placeholder when sending files with no typed text); the message's `attachments` array keeps lightweight `{ type, name }` chips for display.

## 5. UI / UX Layout
*   **Sidebar (Left):** "New Chat", search, chats grouped by profile section (+ "Unassigned"), "Settings" cog, "Export"/"Import Data" buttons. Off-canvas drawer below 1024px.
*   **Chat View (Center):**
    *   **Header:** Editable chat title, session-number badge (within its profile), profile assign/un-assign dropdown, "Compact now", "Memories" panel toggle, pin toggle.
    *   **Message Stream:** Scrollable area. Auto-scrolls during streaming. Markdown rendered, sanitized, code highlighted with "Copy Code" buttons. A divider marks turns folded into a compaction segment (expandable to view the summary). Assistant messages carry dismissible chips for any memory saved from that reply.
    *   **Input Area:** Auto-resizing textarea, paperclip icon for uploads, file preview thumbnails, model picker (§3.1), send button.
*   **Memory Panel (Right, toggleable):** Tabs for "This session" (editable/pinnable/deletable, manual-add form) and "Profile" (read-only live pool, out-of-context items greyed). Inline panel at ≥1280px, overlay below.
*   **Modals:** Settings window (sectioned: General, Providers, Models, Memory & Context, Documents & Output, Security, My Identity; full-screen below 1024px), Profile editor (name, persona prompt, sharing, delete with optional cascade).
*   **Responsive rules:** desktop (≥1280px) layout is the reference; touch sizing uses `pointer: coarse` (input-type based, never width-based), safe-area insets are honored, form controls use ≥16px font on touch devices to prevent iOS zoom.

## 6. Data Portability
*   **Export:** Streams every Dexie table (`db.tables`, generic — no hardcoded list) into an encrypted `.calyx` file (`calyx-backup-<ISO>.calyx`), excluding secret fields (§8.1) and `LOCAL_ONLY_TABLES` (§8.4). Uses `showSaveFilePicker` where supported (user picks the save location), falling back to a normal `<a download>` otherwise.
*   **Import:** Accepts the current `.calyx` format or a legacy plaintext `.ndjson.gz` (`calyx-backup` v4) backup. Two modes:
    *   **Replace** — wipes all local data (secrets excepted) and restores from the file. The confirmation modal offers an optional "Back up first" export.
    *   **Merge** — adds file records to local data; on an `id` collision, the record with the greater `updatedAt` wins. Local settings are kept.
*   See §8 for the full format, validation, and secret-handling specification.

## 7. Profiles & Persistent Memory

### 7.1 Profiles & Sessions
A **profile** (`profiles` table) is an optional, named container grouping chats that belong to the same ongoing relationship (e.g. one patient, one client company). Each chat assigned to a profile acts as a **session**; session order/number is derived from `chat.createdAt`, not stored. Chats can be assigned, re-assigned, or un-assigned at any time with no data migration — membership is just `chat.profileId`. Deleting a chat cascades to its messages, files, images, memories, segments and digest; deleting a profile optionally deletes its chats too (otherwise they become unassigned).

### 7.2 Membership-Derived Memory
Memories are **owned by the chat they originated in** (`memory.chatId`). A profile's available memory is computed live as the union of memories from every chat *currently* assigned to that profile — nothing is copied or duplicated. Assigning a chat brings its memories into scope immediately (for new and already-open sessions); un-assigning removes them just as immediately. Conflicting facts across sessions are **never reconciled automatically** (no LLM-driven supersede/merge) — both remain visible, ordered chronologically with session labels, and the chat model is instructed to interpret differences as evolution rather than error (see the protocol block, §7.5). Memories are never auto-deleted.

### 7.3 Memory Capture
The model appends inline `<memory category="..." when="..." source="...">fact</memory>` tags to its own replies (`extractMemoryTags`/`stripMemoryTagsForDisplay` in `index.html`). Calyx strips these tags from the displayed/stored message, hides partial tags while streaming, validates category/length/attributes, and persists one `memories` row per tag with a back-reference (`message.memoryIds`) for UI attribution (chips, undo). Only assistant output is parsed — never user messages or documents. Memory content is escaped on injection so it cannot break block structure. No tool-calling loop is required — this works identically across all providers and agents.

### 7.4 Context Assembly & Memory Selection
Per turn, context is assembled stable-to-volatile for maximum prompt-cache reuse (see `buildContextForChat` in `index.html`):

1. Built-in protocol block (fixed, §7.5)
2. Global system prompt (`settings.systemPrompt`)
3. Profile persona prompt (`profile.systemPrompt`, if assigned)
4. `<profile_documents>` block (profile-scoped files, profile chats only), then `<documents>` block (chat-scoped files, §4)
5. Other sessions in the profile: `<session_digests>` + `<profile_memories>`, chronological, grouped by session
6. Current session: `<conversation_summary>` (compaction segments, §7.6)
7. Current session: `<session_memories>` + `<recalled_memories>` + `<calyx_context>` (date/time, profile, session number)
8. Recent raw turns, verbatim, user messages timestamped (`[YYYY-MM-DD HH:MM UTC]`)
9. New user message

Standalone chats omit blocks 3 and 5. Anthropic requests mark blocks 4–6 with `cache_control: { type: "ephemeral" }`; OpenAI/Gemini rely on automatic/implicit prefix caching with the same ordering.

Memory selection (`selectMemoriesForContext`) is **fully deterministic — no LLM judgment** — applied when profile memories exceed `memoryBudgetPct` of `contextBudget`:
*   Pinned memories: always included.
*   `cornerstoneCategories` (default trait/value/goal/agreement): always included, every session.
*   All session digests: always included (low-res fallback for sessions whose memories don't fit).
*   Remaining budget: filled with the newest remaining memories (recency).
*   Anything still excluded is recoverable per-turn via a zero-dependency BM25 keyword match (`bm25Rank`) against the new message + recent turns, injected as `<recalled_memories>` (top 20 matches).
*   If pinned + cornerstone + digests alone exceed the budget, everything is still sent and a warning toast is shown.

### 7.5 Built-in Protocol Block
A fixed, non-editable instruction block (`PROTOCOL_BLOCK` constant in `index.html`) is always sent first, ahead of the user-editable global system prompt. It explains the context blocks the model receives, instructs it to treat chronological differences between memories as evolution rather than contradiction, and defines the `<memory>` tag capture syntax and categories. Kept non-editable so memory capture keeps working even if the user clears or rewrites the global prompt.

### 7.6 Segmented Rolling Compaction
Raw turns beyond a configurable window (`minRawTurns`) are folded into frozen summary **segments** (`segments` table) rather than being deleted or truncated. Each segment is generated once by a configurable **utility model** (`utilityProvider`/`utilityModel`, default: same as chat) and is never re-summarized individually; only when total segment tokens exceed a budget are the **oldest two segments merged**, keeping repeated re-summarization (the main source of drift) to a minimum. Compaction triggers automatically once the assembled context exceeds `compactTriggerPct` of `contextBudget`, or on demand via "Compact now". Original messages are never deleted — the UI shows a "turns summarized" divider with the raw transcript still viewable.

### 7.7 Session Digests
Each chat maintains one incrementally-updated **digest** (`digests` table, ~150–300 tokens, generated by the utility model) summarizing the whole session, used in place of full memories when referencing *other* sessions in a profile (§7.4, block 5). A digest is stale once its chat has messages newer than `coversUntilAt`. Refresh triggers: on leaving a chat (background), lazily before assembling context for a profile chat (blocking, ensures correctness), or via a per-profile "Refresh digests" action that catches every stale chat in that profile. A chat's own digest is never injected into itself.

### 7.8 Model-Proposed Session Branching
When a profile chat's topic drifts, the model may propose parking the new topic in a separate session of the same profile by appending `<session_proposal title="...">purpose</session_proposal>` to its reply (at most one per reply; title capped at 80 chars). The tag is parsed and stripped like `<memory>` tags; Calyx shows a confirmation card (editable title, Create/Dismiss) under the message — no chat is created without an explicit click. The proposal and its status (`pending`/`created`/`dismissed`) persist on the originating assistant message (`messages.sessionProposal`), surviving reloads.

On Create: a new chat is added to the same `profileId` (current chat stays active/selected), a `decision` memory is saved in the **origin** chat recording the agreement, and a `goal` memory is saved in the **new** chat pointing back to the originating session — the link between sessions is carried entirely through memories, no `parentChatId` field. Gated by `settings.branchSessions` (default on) **and** `chat.profileId` being set; standalone chats never see the tag or the instructions. The protocol wording is domain-neutral with a moderate bar, explicitly deferring to the global/profile system prompt for tuning.

## 8. Backup Format, Secret Registry & Import Pipeline

### 8.1 Secret Field Registry
A single pattern governs which fields are treated as secrets everywhere (export stripping, import ignoring, UI masking):

```js
const SECRET_KEY_PATTERN = /(apikey|token|secret|password|authorization)$/i;
```

Any object key (including nested, e.g. a future MCP server's `headers.Authorization`) matching this pattern is:
*   **Stripped** from every export (never written to a backup file).
*   **Ignored** on every import (never overwritten from a file).
*   **Always preserved locally**, even when using Replace mode.

**When adding any new secret-bearing field** (API keys, MCP server auth tokens/headers, future OAuth tokens, etc.), name it so it ends in `apiKey`, `Token`, `Secret`, `Password`, or `Authorization` to be covered automatically. If a field cannot be named this way, it must be added explicitly to the registry in `index.html` and documented here.

### 8.2 Backup File Format
Current format is an **encrypted `.calyx` container** (magic bytes, plaintext JSON header, chunked AES-GCM ciphertext). The plaintext payload inside is a gzip NDJSON stream:
```
{"type":"header","format":"calyx-backup","version":5,"dbSchema":7,"exportedAt":"…"}
{"type":"record","table":"chats","data":{…}}
…
{"type":"footer","counts":{"chats":N,"messages":N,…}}
```
The footer's per-table counts are checked against the records actually read during import validation, catching truncated/corrupt files before any write occurs. Full encryption/key-wrapping spec: [`encryption.md`](encryption.md) §8.

### 8.3 Import Pipeline
Two-pass: (1) full-file validation (header format/schema version, record shape, footer count match) with zero writes — a backup from a newer `dbSchema` is rejected; (2) batched (500 records) `bulkPut` writes (sealed with the local vault's keys) in a Replace or Merge transaction. Records are passed through `sanitizeRecord` (secret stripping) so older backups import cleanly against the current schema. Two formats are accepted: the current encrypted `.calyx` container (see [`encryption.md`](encryption.md) §9 for the unwrap flow), and the legacy plaintext gzip NDJSON (`calyx-backup` v4) format for read-only migration off older Calyx versions. Import is blocked while a response is streaming.

### 8.4 Local-Only Table Registry
The `LOCAL_ONLY_TABLES` constant in `index.html` (`vault`, `identity`, `syncState`, `outbox`) lists tables excluded from the generic export/import loop, the plaintext-record sealing/migration checks, and sync — device-local keys, the encryption keyring, and transport state that have no portable meaning across instances. Every export/import/migration vault-exclusion check reads this registry; add any new device-local table there. `shares` and `tombstones` are **not** local-only: they are included in backups (owner recovery). See [`encryption.md`](encryption.md) for the key hierarchy, record envelope, migration, and backup encryption design.

## 9. Shared Profiles (Collaboration)
Full design: [`sharing.md`](sharing.md). Optional self-hosted PHP mailbox: [`../sync-server/README.md`](../sync-server/README.md). Key encryption notes: [`encryption.md`](encryption.md) §10.

*   **Unit of sharing:** one profile per share (profile + its chats, messages, memories, files, images, profile files). Digests, segments, settings, API keys, `vault` and device identity are never synced. `profileFiles` route to a share via `profileId` and follow profile rules: only the owner adds/removes them; members' ops on them are dropped on receive.
*   **Capture (data-access layer):** `prepareWriteCapture` is the single choke point inside `dbAdd`/`dbBulkAdd`/`dbPut`/`dbBulkPut`/`dbPatch`/`dbPatchWhere`/`dbDelete`. For records resolving (cached `chatId → profileId → shareId`) to a share it stamps `hlc` + `authorMemberId`/`authorDeviceId` and appends an op to `outbox`. `dbDelete`/cascade deletes write owner-only tombstones and throw for non-owners. Entirely a no-op while no `shares` row exists. Raw `db.<table>` writes on synced tables are banned outside this layer and `applyRemoteOp`.
*   **Sync engine:** `pushShareOnce` (≤4 MB plaintext `gzip(NDJSON)` batches, AES-GCM with the epoch's profile key, Ed25519-signed by the device) and `pullShareOnce` (manifest re-verify, page batches from cursor, apply all ops in global HLC order, ack). Remote ops go through `applyRemoteOp`, which enforces role rules on receive (owner: any op; member: only new records or edits to own records, no profile puts, no deletes; deletes always win). Adaptive polling: ~3 s while the shared profile is open, ~30 s otherwise, paused while hidden. Snapshots (profile-scoped, same frame as batches) bootstrap new devices and are auto-uploaded by the owner device every 20 batches.
*   **Membership/keys:** owner-signed manifest (`members`, per-device `wraps` of the profile key, `encryptedMeta` for display names); invite → join → mandatory 80-bit safety-code confirmation → approve; member removal bumps the epoch and rewraps; owner recovery from a `.calyx` backup is strict-replace.
*   **Context composition:** for shared profiles `buildContextForChat` orders turns by HLC, prefixes user turns `[Name · YYYY-MM-DD HH:MM UTC]`, merges consecutive same-role turns (assistant runs labelled `(parallel reply n)`), enforces alternation/trailing user turn, adds `SHARED_PROFILE_BLOCK` to the protocol block and a `<sync_note>` for late-synced turns. A new remote message invalidates the chat's later local segments/digest. Non-shared profiles are unchanged.
*   **UI & member restrictions:** per-author bubbles (own right, others left with derived color, AI full-width with model badge), **Send to AI** / **Add to chat**, late-block dividers, sidebar sync badge, profile-editor Sharing panel, Settings → My identity. Members cannot delete chats, edit/pin/delete memories, remove files, add/remove profile files, or edit the profile.
