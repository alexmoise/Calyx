# Calyx

A zero-backend AI workspace packaged in a single, portable `index.html` file. It runs entirely in your browser on Windows, macOS, and Linux — no server, no build step, no account.

Calyx is built around three ideas:

| | Pillar | What it means |
|---|---|---|
| 🤝 | **Collaborative** | Share an entire **profile** — its chats, memories, files, and images — with other people or your own devices. End-to-end encrypted, through an optional self-hosted mailbox. |
| 🧠 | **Self-managing context** | The assistant creates **memories** and **digests** as you talk, and Calyx assembles them into context automatically. Long relationships stay coherent across weeks, months, or years without manual note-taking. |
| 🔌 | **Flexible & private** | Use OpenAI, Anthropic, Gemini, OpenRouter, or a **local model on your machine or LAN** (LM Studio, Ollama, any OpenAI-compatible server). With local inference, nothing leaves your network. |

---

## 1. How Calyx Is Different

Current AI chat software forces a compromise between two extremes:

* **Fragile single-file scripts:** Portable, but bare-bones. They rely on transient memory or `localStorage` and offer minimal interface polish.
* **Heavy multi-tier web platforms:** Polished, but laden with npm dependencies, containerized backends, external databases, telemetry, and middleman servers between you and the model.

Calyx sits between them: **a desktop-grade interface delivered as one self-contained file.**

| | Typical chat UI | Calyx |
|---|---|---|
| **Install** | Backend, database, containers | Double-click `index.html` |
| **Your data** | On the vendor's or host's servers | Encrypted in your browser (IndexedDB) |
| **Long-term context** | Manual copy/paste or one flat "memory" list | Per-profile memories, session digests, rolling compaction — automatic |
| **Models** | One vendor, or a fixed list | Any of 5 provider types; saved models with raw JSON parameters |
| **Collaboration** | Shared accounts or screenshots | Share a whole profile, end-to-end encrypted; collaborators can either just contribute to chat context, or send to AI the latest contributions |
| **Offline / private** | Rarely | Local/LAN models; your own keys; no telemetry |

### Key Pillars

* **Absolute portability:** One file. Open it via `file://`, a local path, or static hosting. No Node runtime, compilation, or web server.
* **Data sovereignty:** Direct client-to-provider communication with Bring-Your-Own-Key (BYOK). No Calyx server sits in between; the only optional server is the mailbox you host yourself for shared profiles.
* **Encrypted at rest:** All chat content, memories, files, and settings are AES-GCM-256 encrypted in IndexedDB, with an optional password.
* **Scalable client-side persistence:** IndexedDB (via Dexie.js) supports large conversation histories and relational metadata.
* **Platform parity:** Identical behavior on Windows, macOS, and Linux.

> **Privacy depends on the provider you pick.** OpenAI, Anthropic, and Gemini receive your prompts directly. **OpenRouter** forwards them to the upstream model provider you choose. A **Local / LAN** endpoint keeps data on your network — but plain `http://` endpoints on a LAN are unencrypted in transit, so use `https://` or a trusted network.

---

## 2. Core Concepts

| Concept | Description |
|---|---|
| **Profile** | A named container for a person, account, or project you engage with across many conversations. Carries an optional persona prompt. |
| **Session** | One chat inside a profile. Chats can also be standalone (no profile). |
| **Memory** | A durable fact the assistant notices during a chat (decision, goal, preference, event…), stored with the date it was learned. |
| **Digest** | A short, incrementally-updated summary of a session, used when other sessions in the profile need context. |
| **Compaction** | Older turns are folded into frozen summaries (segments) so long chats stay within the context budget. Original messages are never deleted. |
| **Model** | A saved combination of **provider + model (+ local endpoint) + raw JSON parameters**. Switch models mid-conversation. |
| **Shared profile** | A profile synced between devices or people via a self-hosted mailbox. |

**How it works, in three steps:**

1. **Create a Profile** for each person, account, or project and give it a short persona instruction — e.g. *"You are a supportive career coach."* It shapes the assistant in every session under that profile.
2. **Just talk.** The assistant quietly saves durable facts as the conversation unfolds.
3. **Pick up where you left off.** In the next session, Calyx feeds the assistant a summary of past sessions plus the facts that matter most — even months later.

Because every fact is paired with the date it was learned, the assistant can tell what's still true from what has since changed — reasoning about evolution rather than contradiction.

---

## 3. Use Cases

| Use Case | Profile = | Session = | What Gets Remembered |
|---|---|---|---|
| **Therapy & Coaching** | A client | Each appointment | Goals, patterns, agreements, life events |
| **Business & Executive Advisory** | A company or founder | Each strategy call | Decisions, priorities, key people, commitments |
| **Sales & Account Management** | A prospect or account | Each call or meeting | Agreements, objections, preferences, next steps |
| **Tutoring & Learning** | A student | Each lesson | Skill level, recurring mistakes, learning goals |
| **Legal & Clinical Case Notes** | A case or patient | Each consultation or visit | Events, decisions, status changes |

**Scenarios that combine the pillars:**

* **Sensitive work, fully private.** Point a saved model at a local endpoint (LM Studio or Ollama) and keep therapy, legal, or medical conversations on your own hardware. Add a password and encrypted backups for protection at rest.
* **A team working one case.** Share a client or case profile with colleagues. Everyone sees the same chats, memories, and files; the AI sees who said what.
* **Right model for the job.** Save one model for fast drafting, another for deep reasoning with custom parameters, and a third on a local endpoint — then switch between them in the same conversation.

---

## 4. Quick Start

1. **Download** — Save [`index.html`](index.html) to your machine (clone the repo or download the raw file).
2. **Open** — Double-click `index.html`, or open it in any modern browser (Chrome, Edge, Firefox, Safari).
3. **Add a provider** — Click **Settings → Providers**:
   * **Cloud:** paste an API key for OpenAI, Anthropic, Gemini, and/or OpenRouter.
   * **Local / LAN:** add an endpoint (base URL, optional key) for LM Studio, Ollama, or any OpenAI-compatible server on localhost or your LAN. The server must allow browser requests (LM Studio: enable CORS; Ollama: set `OLLAMA_ORIGINS`).
4. **Set the default provider & model** — Pick the default provider (and endpoint, for Local) and enter the model name.
5. **(Optional) Create models** — In **Settings → Models**, save named combinations of provider, model, and raw JSON parameters (e.g. `{"temperature": 0.7}`). Pick one next to the send button.
6. **(Optional) Set a system prompt** — A global prompt steers the assistant across chats; profiles add their own persona on top.
7. **Start chatting** — Close Settings, type a message, and press `Enter`.

On first launch you can set a password (recommended) or continue without one; either can be changed later in Settings → Security. Keys, prompts, and history stay in your browser's IndexedDB — requests go only to the provider or endpoint you configured.

---

## 5. Available Now

### Providers & Models
* **Providers:** OpenAI, Anthropic, Gemini (native browser streaming), **OpenRouter**, and **Local / LAN endpoints** — multiple named endpoints with optional keys, via the OpenAI-compatible Chat Completions adapter. See the provider registry in [`docs/architecture.md`](docs/architecture.md) §3.
* **Models:** Save a name, provider, model (and local endpoint), and a **raw JSON parameters object** (e.g. `temperature`, `top_p`, `effort`). Parameters are deep-merged into the request body, so saved models keep working as providers add or retire parameters. See [`docs/architecture.md`](docs/architecture.md) §3.1.
* **Per-chat model choice:** New chats start on the last-used model. Switch models mid-conversation; the new model inherits the full history, and each reply shows a `name · model` badge.
* **Utility model:** Choose a separate provider/model for summaries and digests.
* **Streaming:** Real-time Server-Sent Events with a live assistant bubble and thinking indicator.
* **Prompt caching:** Chat documents and stable context blocks are ordered for provider-side caching (explicit `cache_control` for Anthropic; automatic prefix caching for OpenAI and Gemini).

### Profiles & Automatic Context
* **Profiles & sessions** with a persona prompt layered after the global prompt.
* **Inline memory capture:** The model appends memory tags to its replies; Calyx parses, saves, and hides them, showing a dismissible chip under the message.
* **Membership-derived profile memory:** A profile's context is the live union of memories from every chat currently in it. Assign or un-assign a chat and context changes immediately.
* **Chronological grounding:** Memories are never auto-edited or superseded; differences over time are left to the model to interpret as evolution.
* **Deterministic memory selection:** Pinned and "cornerstone" categories (trait, value, goal, agreement by default) are always included; the rest fill by recency up to a budget; overflow is recoverable through a zero-dependency BM25 keyword pass.
* **Session digests:** Short, incrementally-updated summaries used when referencing other sessions in a profile.
* **Segmented rolling compaction:** Older turns beyond a raw-turn window become frozen segments, automatically at a configurable % of the context budget or on demand via "Compact now".
* **Memory review panel:** View, pin, edit, delete, and manually add memories; inspect the live profile pool.
* **Model-proposed session branching:** When a topic drifts, the model can propose a new session in the same profile; nothing is created without your confirmation.

### Collaboration
* **Shared profiles:** Share one profile (chats, messages, memories, files, images) between devices or people through an optional self-hosted PHP mailbox ([`sync-server/`](sync-server/README.md)). Works from `file://` and `https://`. Requires password mode. Design: [`docs/sharing.md`](docs/sharing.md).
* **End-to-end encrypted and signed** client-side; the server never sees plaintext, names, or titles.
* **Owner-managed membership:** invite with mandatory safety-code confirmation, member removal with key rotation, owner recovery from a backup. Members may only add content.
* **Multi-participant context:** name-prefixed turns, **Send to AI** / **Add to chat**, late-sync notes.
* **Local-first:** IndexedDB stays canonical; the mailbox is transport only.

### Privacy & Encryption
* **Encryption at rest:** AES-GCM-256 for all content, always on — there is no unencrypted mode.
* **Password optional:** Without a password, the key is stored on-device (a "Not protected" indicator is shown); with one, Calyx prompts on every reload and supports idle auto-lock (default 15 minutes).
* **Recovery key:** Shown once when a password is set. Losing both password and recovery key makes data permanently unrecoverable — there is no backdoor.
* **Encrypted backups:** Always encrypted. See [`docs/encryption.md`](docs/encryption.md).

### Chat, Files & Rendering
* Create, rename (with auto-proposed titles), pin, delete, and search chats by title.
* **Images:** File-picker ingestion with client-side normalization (≤1568px, WebP with PNG/JPEG fallback) and thumbnails.
* **Documents:** PDF text extraction (`pdf.js`, configurable page/size limits) and `.txt`/`.md` ingestion with SHA-256 deduplication. Documents are pinned to the chat and reused every turn, with per-file and total estimated token counts and a configurable warning threshold.
* **Safe rendering:** Markdown via `marked.js`, sanitized with `DOMPurify`, code highlighted with `highlight.js` and a one-click Copy button.
* Light/dark theme, toast notifications, responsive layout down to touch devices.

### Data Portability
* **Full export:** Every stored table is streamed into a single encrypted `.calyx` file with no size-driven memory ceiling. API keys and any credential-shaped field are always excluded.
* **Full import:** **Replace** (wipe local data and restore) or **Merge** (newest `updatedAt` wins). API keys are never imported. Legacy plaintext `.ndjson.gz` backups remain importable.
* Files are validated end-to-end before any data is written.

---

## 6. Roadmap

Planned features, grouped by theme (not in priority order). Everything not listed here is already covered in [Available Now](#5-available-now).

### Agentic Capabilities
* **Model Context Protocol (MCP):** Native client support. Connect to local or remote MCP servers via WebSocket bridges (`ws://localhost:...`) or SSE endpoints, with automatic tool discovery, schema parsing, and model-driven tool loops inside the chat.
* **Skills:** Attach local files or remote URLs of specialized instructions to agents. Skills are advertised to the agent, which reads them dynamically when needed.
* **File access:** Let agents read local files under user control.
* **Native Task Management (ToDo):** Tool calling that lets the model read, write, and manage a persistent ToDo list stored in IndexedDB and rendered natively in the UI.

### Conversation Control
* **Chat Forking:** Branch a new thread from any historical message, preserving context up to that point.
* **Message Editing & Regeneration:** Edit a previous user prompt, or regenerate a reply using a different model, without deleting earlier attempts. Alternatives are browsable in a carousel ("Turn 1 of N").

### Discovery & Output
* **Full-Text Search:** Extend search from chat titles to message bodies.
* **LaTeX rendering:** Mathematical formulas via KaTeX.
* **Markdown Export:** Clean, human-readable `.md` output with timestamps, system prompts, and message bodies.

### Settings & Insight
* **Model Selection:** Curated per-provider model dropdown, replacing the free-text model field.
* **Token & Cost Telemetry:**
  * **Live conversation cost** per chat, updated after each stream from exact API usage statistics.
  * **Dynamic pricing:** read prices from the API response when available; otherwise fall back to manual per-model prices in Settings.
  * **Adaptive display:** dollars when prices are known, raw token counts when not; historical counts convert automatically once prices are added.

---

## 7. Architecture Constraints

These rules are non-negotiable for all future development and must be enforced in every change.

* **Export/Import Parity:** The backup pipeline iterates all Dexie tables generically — any new table or field is included automatically with no code change required. The only permitted exclusions are secret-shaped fields (API keys, tokens, passwords, authorization headers), stripped on export and ignored on import by a central pattern-based registry, and the `LOCAL_ONLY_TABLES` registry in `index.html` (`vault`, `identity`, `syncState`, `outbox` — device-local keys, keyring, and transport state with no portable meaning), which never leave the device (see [`docs/architecture.md`](docs/architecture.md) §8.1, §8.4). No non-secret setting may exist that cannot round-trip through a backup file.
* **Remote Sync Coverage:** Every record of a shared profile (except derived digests/segments) is included in its sync payload, with one exception: the per-device tables `agents` and `chatAgents` (a device's saved model definitions and per-chat model choice) are exported in backups but never synced; only `messages.agentName` travels with a message. Global settings, secrets, `vault` and local-only tables are never synced.
* **Minimal HTML Footprint:** `index.html` must remain as small as possible. Heavy libraries, renderers, and optional features must be loaded dynamically from CDNs at runtime — never bundled inline.
* **Pinned CDN Versions:** All CDN dependencies must reference a specific, immutable version (e.g., `@1.2.3`). Unpinned or `@latest` references are prohibited to prevent upstream breaking changes.
* **Subresource Integrity + CSP:** Every CDN `<script>`/`<link>` carries an `integrity` hash and `crossorigin="anonymous"`; bump a version only together with its regenerated hash. The pdf.js worker is fetched with SRI in `ensurePdfWorker()` and started from a blob URL. A CSP `<meta>` in `<head>` allows the inline app script by SHA-256 hash — after **any** edit of that script run `php tools/update-csp-hash.php`, otherwise the app will not start. `connect-src` is intentionally open (user-configured Local/LAN endpoints and mailbox URL). API keys are sent only in headers (never in URLs).
* **Offline Resilience:** Core functionality must remain operational without network access. CDN-loaded assets must degrade gracefully or be cached; the user must never be left with a broken interface due to a failed CDN fetch.
* **Local Storage as Source of Truth:** IndexedDB is the canonical data store. The shared-profile mailbox (`sync-server/`) is a transport only — received changes are validated against the signer's role before being applied, and the mailbox never overrides local state on its own.
* **Mandatory Encryption at Rest:** Every IndexedDB record is encrypted (AES-GCM-256 via Web Crypto API) except a small set of plaintext index fields needed for querying and the `theme` setting — see [`docs/encryption.md`](docs/encryption.md). This applies regardless of whether a password is set; password status only changes how the underlying key is protected, never whether data is encrypted.
* **Mandatory Client-Side Encryption (Sync/Export):** Everything synced to remote storage or written to a backup file must be encrypted client-side (AES-GCM via Web Crypto API) before transmission or disk write. No plaintext user data may leave the browser.
* **Data-Access Layer Only:** All reads/writes of encrypted tables must go through the `seal`/`open` envelope helpers and their `db*` wrappers (`dbGet`, `dbAdd`, `dbPut`, `dbPatch`, etc.) — never raw `db.<table>.get/put/add` on encrypted fields. Future tables are encrypted by default; only `id`/`updatedAt` are plaintext unless explicitly added to `PLAIN_FIELDS`.
* **Native-First Dependencies:** Prefer native browser APIs and ES module patterns over adding new external libraries. Every new dependency must be justified against an equivalent native implementation.

---

## 8. Documentation

| Document | Contents |
|---|---|
| [`docs/architecture.md`](docs/architecture.md) | Tech stack, storage schema, provider layer and saved models, context assembly, backups |
| [`docs/encryption.md`](docs/encryption.md) | Key hierarchy, record envelope, encrypted backup format |
| [`docs/sharing.md`](docs/sharing.md) | Shared-profile design: keys, sync engine, roles, mailbox API |
| [`sync-server/README.md`](sync-server/README.md) | Installing and hardening the self-hosted PHP mailbox |
