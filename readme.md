# Calyx

A zero-backend, state-of-the-art AI workspace packaged entirely within a single, portable `index.html` file. Calyx delivers the visual fidelity, performance, and feature depth of enterprise chat applications while running strictly client-side in modern web browsers across Windows, macOS, and Linux.

---

## Use Cases: What You Can Build With Calyx

At its core, Calyx organizes work around three ideas — **Profiles** (a person, account, or project you engage with across many conversations), **Sessions** (each individual chat), and **Memory** (facts the assistant notices and keeps). Together they turn any body of work that spans multiple conversations over time — weeks, months, or years — into a system that remembers.

**How it works, in three steps:**

1. **Create a Profile** for each person, account, or project you work with, and give it a short persona instruction — e.g. *"You are a supportive career coach"* or *"You are a pragmatic business advisor."* This instruction shapes the assistant's behavior in every session grouped under that profile.
2. **Just talk.** As the conversation unfolds, the assistant quietly notices and saves durable facts — decisions, goals, preferences, events — without you taking manual notes.
3. **Pick up where you left off.** In the next session, Calyx automatically feeds the assistant a summary of past sessions plus the facts that matter most, so it has full context from the very first message — even months later.

| Use Case | Profile = | Session = | What Gets Remembered |
|---|---|---|---|
| **Therapy & Coaching** | A client | Each appointment | Goals, patterns, agreements, life events |
| **Business & Executive Advisory** | A company or founder | Each strategy call | Decisions, priorities, key people, commitments |
| **Sales & Account Management** | A prospect or account | Each call or meeting | Agreements, objections, preferences, next steps |
| **Tutoring & Learning** | A student | Each lesson | Skill level, recurring mistakes, learning goals |
| **Legal & Clinical Case Notes** | A case or patient | Each consultation or visit | Events, decisions, status changes |

Because every fact is paired with the date it was learned, the assistant can tell what's still true today from what has since changed — reasoning about evolution over time rather than contradiction.

All of this runs entirely in your browser with your own API key (see below) — a meaningful advantage for sensitive use cases like therapy, legal, and medical work, where conversation data should never pass through a third-party server.

---

## 1. What Calyx Is & The Gap It Fills

Current AI chat software forces a compromise between two extremes:

* **Fragile single-file scripts:** Lightweight and portable, but bare-bones. They rely on transient memory or `localStorage`, lack streaming control, break when handling attachments, and offer minimal interface polish.
* **Heavy multi-tier web platforms:** Polished and capable, but laden with npm dependencies, containerized backends, external database setups, telemetry, and hosting overhead. They introduce middleman servers between your machine and provider APIs.

Calyx eliminates this trade-off by occupying the empty space between them: **an uncompromised, zero-build desktop-grade interface delivered as a single self-contained artifact.**

### Key Architectural Pillars

* **Absolute Portability:** A single file. Double-click to open in any browser (`file://`), run from a local path, or host via static storage. No Node runtime, no compilation step, and no web server required.
* **Complete Data Sovereignty:** Direct client-to-API communication using Bring-Your-Own-Key (BYOK). Prompts, attachments, and keys never touch a proxy or third-party server.
* **Scalable Client-Side Persistence:** Replaces fragile storage limits with IndexedDB, enabling large-scale conversation history and relational chat metadata directly in the browser sandbox.
* **Universal Platform Parity:** Works identically across Windows, macOS, and Linux with zero OS-specific dependencies.

---

## 2. Quick Start

1. **Download** — Save [`index.html`](index.html) to your machine (clone the repo or download the raw file).
2. **Open** — Double-click `index.html`, or open it in any modern browser (Chrome, Edge, Firefox, Safari).
3. **Add API key(s)** — Click **Settings**, paste your API key for OpenAI, Anthropic, and/or Gemini.
4. **Set default model** — In the same Settings panel, enter the model name to use by default.
5. **(Optional) Set a system prompt** — Add a global system prompt to steer the assistant's behavior across chats.
6. **Start chatting** — Close Settings, type a message, and press `Enter`.

Your keys, prompts, and chat history stay in the browser's local IndexedDB — nothing is sent anywhere except directly to the provider you configured.

---

## 3. Iterative Roadmap

The roadmap is organized into progressive milestones. Phases 1, 2, and 3a are complete and together deliver a robust daily driver with persistent memory; subsequent phases introduce nonlinear conversation control, specialized agents, and agentic protocols.

```
Phase 1 (Core MVP — done) ──> Phase 2 (Power UX) ──> Phase 3a (Profiles & Memory — done) ──> Phase 3b (Branching & Agents) ──> Phase 4 (Agentic/MCP)

```

---

### Phase 1: Foundation & The Polished MVP — ✅ Complete

*Goal: A bulletproof, elegant daily driver with native streaming, key management, and robust state storage.*

* **Single-File Architecture Setup:**
  * Declarative reactive UI powered by Vue 3 (global CDN build).
  * Responsive design system built with Tailwind CSS (CDN runtime).
  * Crisp vector iconography via Lucide icons.

* **Local Storage Engine:**
  * IndexedDB persistence powered by Dexie.js for asynchronous, non-blocking storage.
  * Schemas for `chats`, `messages`, and `settings`.

* **Unified API Adapter Layer:**
  * **OpenAI:** Streaming chat completions via native `fetch`.
  * **Anthropic:** Native browser calls utilizing the `anthropic-dangerous-direct-browser-access: "true"` header.
  * **Google Gemini:** Direct streaming endpoints via native `fetch` with token-by-token parsing.
  * Default provider/model selectable in Settings; API key stored per provider.

* **Streaming:**
  * Real-time Server-Sent Events (SSE) stream consumption with live-rendered assistant bubble and animated "thinking" indicator.

* **Core Conversation UX:**
  * Create, select, and delete chat sessions (with confirmation on delete).
  * Inline chat renaming (double-click title or list item) with auto-generated title proposal based on the initial user turn.
  * Chat pinning to keep priority threads fixed at the top of the sidebar.
  * Sidebar search filtering chats by title.
  * Auto-resizing prompt input field (`Enter` to send).

* **File Attachments:**
  * Image ingestion (file picker) with client-side normalization (resize to ≤1568px, re-encoded to WebP — JPEG/PNG fallback where WebP encoding isn't available) and visual thumbnail previews in the attachment tray and message bubbles; images are sent to the model API for every turn still in the raw (uncompacted) context window.
  * PDF text extraction via `pdf.js`, bounded by configurable page and file-size limits.
  * Plain-text (`.txt`, `.md`) ingestion via `FileReader`, with whitespace normalization and SHA-256 content deduplication.
  * **Chat-Level Documents:** Text/PDF attachments are pinned to the chat (not the message) and reused across every turn, with a chip bar showing per-file and total estimated token counts (configurable warning threshold).
  * **Prompt Caching:** Chat documents are assembled into a `<documents>` block placed in the system/instruction area — Anthropic requests mark it `cache_control: ephemeral`; OpenAI and Gemini benefit from automatic prefix caching.

* **Render Pipeline & Content Security:**
  * Markdown parsing with `marked.js`.
  * DOM sanitization using `DOMPurify` to eliminate XSS risks from untrusted model outputs.
  * Code block syntax highlighting with `highlight.js`, accompanied by a one-click "Copy" button.

* **Settings & Security Window:**
  * Modal drawer to store API keys directly to IndexedDB (OpenAI, Anthropic, Gemini).
  * Default provider and model (free-text) configuration.
  * Global system prompt configuration.
  * Configurable PDF page-count and file-size limits.
  * Light/dark theme toggle (persisted).

* **Data Portability:**
  * **Full export:** Every stored table — chats, messages, files, settings, and any future table added to the database — is streamed into a single encrypted `.calyx` backup file (`calyx-backup-<timestamp>.calyx`), with no size-driven memory ceiling. API keys and any other credential-shaped field (tokens, secrets, passwords, authorization headers) are always excluded.
  * **Full import:** Restore from a Calyx backup in two modes — **Replace** (wipe local data and restore from the file) or **Merge** (add file records to local data, newest `updatedAt` wins on conflict). API keys are never imported; your locally configured keys are always kept. Legacy plaintext `.ndjson.gz` backups from older Calyx versions can still be imported (read-only; re-encrypted on write).
  * The backup file is validated end-to-end (format, schema compatibility, record integrity) before any data is written, and the browser's native "Save As" dialog is used where supported so you choose exactly where backups are written.

* **Encryption at Rest:**
  * All chat content, memories, files, and settings (except theme) are encrypted in IndexedDB with AES-GCM-256, always — there is no unencrypted mode.
  * **First launch:** a one-time screen offers "Set password (recommended)" or "Continue without password" — either choice can be changed later in Settings → Security with no data re-encryption, only the key wrapping changes.
  * **Password optional:** by default the encryption key is stored on-device so Calyx opens instantly, same as before; a "Not protected" indicator shows in the sidebar. This protects your data if the browser profile/files are copied or inspected directly (e.g. disk image, cloud sync), but **not** against anyone who can open this browser profile on this device — there is no unlock prompt in this mode.
  * **Recovery key:** shown once when a password is set; it's the only way to recover your data if the password is forgotten. Losing both the password and the recovery key makes the data permanently unrecoverable — there is no backdoor.
  * **Unlock & auto-lock:** password mode prompts for the password or recovery key on every reload, with a manual Lock button and an idle auto-lock timer (default 15 minutes, configurable, password mode only).
  * **Encrypted exports:** backup files are always encrypted — with your account password/recovery key (password mode) or a one-time export password you set at export time (no-password mode).
  * Existing installs upgrade automatically on first load of this version; data is sealed in place with no prompt, keeping the no-password default until you opt in to a password.

* **Feedback:**
  * Toast notifications for errors and confirmations.

---

### Phase 2: Power User UX & Document Intelligence

*Goal: Turn Calyx into a high-utility knowledge tool with rich output rendering and richer client-side ingestion.*

* **Chat Organization & Discovery:**
  * **Full-Text Search:** Extend search to match message bodies, not just chat titles.

* **Client-Side Document & Vision Ingestion:**
  * **Drag-and-Drop & Clipboard Paste:** Ingest images by dragging onto the window or pasting from clipboard, in addition to the file picker.

* **Render Pipeline Enhancements:**
  * LaTeX mathematical formula rendering via KaTeX.

* **Formatted Chat Export & Archival:**
  * **Markdown Export:** Clean, human-readable `.md` output containing timestamps, system prompts, and message bodies.
  * **Self-Contained HTML Export:** Styled, standalone read-only transcripts ready for sharing.

* **Generation Control:**
  * **Stop Generation:** Instant cancellation of an in-flight response using `AbortController`.

* **Model Selection:**
  * Curated per-provider model dropdown (replacing the current free-text model field).

---

### Phase 3a: Profiles & Persistent Memory — ✅ Complete

*Goal: Turn Calyx into a system that remembers people, accounts, and projects across many separate conversations — the foundation for every use case in the section above.*

* **Profiles:** Optional named containers (e.g., "Jane D. — Therapy", "Acme Corp — Advisory") that group related chats ("sessions") and carry a persona system prompt, layered after the global prompt.
* **Inline Memory Capture:** The model continuously assesses the conversation and appends `<memory category="..." when="...">` tags to its replies; Calyx parses, saves, and hides them, surfacing each as a dismissible chip under the message.
* **Membership-Derived Profile Memory:** Memories are owned by the chat they originated in; a profile's context is the live union of memories from every chat currently assigned to it. Assigning/un-assigning a chat changes context immediately — no copying, no cross-chat edits.
* **Chronological Grounding:** Memories are never edited or superseded by the app — differences over time are left for the model to interpret as evolution, using per-memory `when`/`category`/timestamp metadata and session labels.
* **Deterministic Memory Selection:** Pinned memories and configurable "cornerstone" categories (trait, value, goal, agreement by default) are always included; remaining memories fill by recency up to a configurable budget; memories that don't fit are still recoverable via a zero-dependency BM25 keyword-recall pass matched against the live conversation.
* **Session Digests:** Each chat maintains a short, incrementally-updated digest injected (instead of full memories) when referencing other sessions in a profile, refreshed on chat switch, lazily before sending, or via a per-profile "Refresh digests" action.
* **Segmented Rolling Compaction:** Older turns beyond a configurable raw-turn window are summarized into frozen "segments" (never re-summarized individually); only the oldest segments are merged further when the segment budget is exceeded. Original messages are never deleted. Auto-triggers at a configurable % of the context budget, or on demand via "Compact now".
* **Memory Review Panel:** Per-chat panel to view, pin, edit, delete, and manually add memories, plus a read-only view of the live profile memory pool with out-of-context items greyed out.
* **Model-Proposed Session Branching:** When a profile chat's topic drifts, the model can propose continuing it in a new session of the same profile; Calyx shows a confirmation card (editable title, Create/Dismiss) rather than creating anything automatically. The current chat stays open — the new session is linked back via a memory in each chat, with no manual setup required.

---

### Phase 3b: Advanced Conversation Control & Specialized Agents

*Goal: Provide nonlinear thinking tools, precise cost tracking, and persona-driven agent workflows.*

* **Nonlinear Conversation Control:**
  * **Chat Forking:** Branch a new conversation thread from any historical message turn, preserving context up to that point.
  * **Message Editing & Regeneration:** Edit any previous user prompt and re-run inference from that juncture without deleting previous attempts.
  * **Alternative Message Swapping:** Carousel through regenerated assistant responses (Turn 1 of N).

* **Granular Context Controls:**
  * **Context Cache:** Leverage provider-side prompt/context caching (e.g., Anthropic, OpenAI) to reduce redundant token cost on repeated or growing context.

* **Browser-Native Agentic Tools:**
  * **Specialized Agents System:** Create custom "Agents" (e.g., Law Advisor, Medical Advisor, Finance Specialist) by configuring a title, provider, model, and an agent-specific system prompt.
  * **Dynamic Inference Parameters:** Per-agent parameters defined as freeform, addable/removable name-value tags (e.g. `temperature`, `top_p`, `effort`) rather than a fixed set of fields — so agents stay compatible as providers retire or introduce new parameters over time.
  * **Skill Files:** Enhance agents by uploading local files or linking remote URLs containing specialized instructions or structured tools. These skills are "advertised" to the agent, allowing it to read them dynamically when necessary.
  * **Agent-Driven Conversations:** Start new chats by selecting a specific agent.
  * **Mid-Conversation Agent Switching:** Change the active agent at any point during a chat session. The new agent inherits the entire conversation history and context seamlessly, replacing the simpler "Mid-Conversation Provider Switching" concept.
  * **Native Task Management (ToDo):** Built-in tool calling allowing the LLM to read, write, and manage a persistent ToDo list stored in IndexedDB, rendered natively in the UI.

* **Dual-Model Compare Mode:**
  * Side-by-side prompt dispatch: send the identical prompt simultaneously to two providers to evaluate reasoning, latency, and tone side by side.

* **Token & Cost Telemetry:**
  * **Live Conversation Cost:** Calculate and display live cost per chat, updated at the end of each message stream based on exact API usage statistics.
  * **Dynamic Pricing Engine:** Read real prices directly from the API response if available. If not, fallback to manual price inputs (global per model) configured in Settings.
  * **Adaptive Display:** If prices are available, display the cost in dollars ($). If prices are missing, display raw token counts. If manual prices are added later, historical token counts automatically convert to dollar displays.

---

### Phase 4: Frontier Integrations & Agentic Protocols

*Goal: Elevate Calyx into an extensible local agentic workstation.*

* **Model Context Protocol (MCP) Integration:**
  * Native client support for Anthropic's Model Context Protocol.
  * Connect the browser UI to local or remote MCP servers via WebSocket bridges (`ws://localhost:...`) or SSE endpoints.
  * Automatic tool discovery, schema parsing, and model-driven tool execution loops directly inside the chat interface.

* **Client-Side Media Compression:**
  * Browser-side Canvas/Wasm image optimization to scale and compress oversized images before API dispatch, cutting token costs and latency.

* **Offline/Hybrid Local LLM Support:**
  * WebGPU-accelerated local inference fallback (via WebLLM/Wasm) for zero-connectivity prompt handling.
  * Seamless switching between local on-device models and frontier cloud APIs.

* **Local Server Endpoints (LM Studio / Ollama):**
  * New provider adapter targeting OpenAI-compatible chat completions APIs exposed by local inference servers (LM Studio, Ollama, and similar).
  * Settings: configurable base URL (default `http://localhost:1234/v1`), optional API key, and free-text model name.
  * Supports `localhost`, LAN IPs/hostnames, and publicly resolvable hostnames — enabling on-machine, LAN-hosted, or remotely reachable local-model servers.

* **Shared Profiles (Collaboration):** *(see [`docs/sharing.md`](docs/sharing.md))*
  * Share one profile (its chats, messages, memories, files, images) between devices or people through an optional self-hosted PHP mailbox ([`sync-server/`](sync-server/README.md)) — works from `file://` and `https://`. Requires password mode.
  * Local-first: IndexedDB stays canonical, the mailbox is transport only. Everything is end-to-end encrypted and signed client-side (per-share profile key, Ed25519 device/owner keys); the server never sees plaintext, names, or titles.
  * Owner-managed membership (invite + mandatory safety-code confirmation, member removal with key rotation, owner recovery from a `.calyx` backup); members may only add content.
  * Context composition for multiple participants: name-prefixed turns, "Send to AI" / "Add to chat", late-sync notes.

---

## 4. Architecture Constraints

These rules are non-negotiable for all future development iterations and must be enforced at every phase.

* **Export/Import Parity:** The backup pipeline iterates all Dexie tables generically — any new table or field is included automatically with no code change required. The only permitted exclusions are secret-shaped fields (API keys, tokens, passwords, authorization headers), stripped on export and ignored on import by a central pattern-based registry, and the `LOCAL_ONLY_TABLES` registry in `index.html` (`vault`, `identity`, `syncState`, `outbox` — device-local keys, keyring, and transport state with no portable meaning), which never leave the device (see [`docs/architecture.md`](docs/architecture.md) §8.1, §8.4). No non-secret setting may exist that cannot round-trip through a backup file.
* **Remote Sync Coverage:** Every record of a shared profile (except derived digests/segments) is included in its sync payload; global settings, secrets, `vault` and local-only tables are never synced.
* **Minimal HTML Footprint:** `index.html` must remain as small as possible. Heavy libraries, renderers, and optional features must be loaded dynamically from CDNs at runtime — never bundled inline.
* **Pinned CDN Versions:** All CDN dependencies must reference a specific, immutable version (e.g., `@1.2.3`). Unpinned or `@latest` references are prohibited to prevent upstream breaking changes.
* **Offline Resilience:** Core functionality must remain operational without network access. CDN-loaded assets must degrade gracefully or be cached; the user must never be left with a broken interface due to a failed CDN fetch.
* **Local Storage as Source of Truth:** IndexedDB is the canonical data store. The shared-profile mailbox (`sync-server/`) is a transport only — received changes are validated against the signer's role before being applied, and the mailbox never overrides local state on its own.
* **Mandatory Encryption at Rest:** Every IndexedDB record is encrypted (AES-GCM-256 via Web Crypto API) except a small set of plaintext index fields needed for querying and the `theme` setting — see [`docs/encryption.md`](docs/encryption.md). This applies regardless of whether a password is set; password status only changes how the underlying key is protected, never whether data is encrypted.
* **Mandatory Client-Side Encryption (Sync/Export):** Everything synced to remote storage or written to a backup file must be encrypted client-side (AES-GCM via Web Crypto API) before transmission or disk write. No plaintext user data may leave the browser.
* **Data-Access Layer Only:** All reads/writes of encrypted tables must go through the `seal`/`open` envelope helpers and their `db*` wrappers (`dbGet`, `dbAdd`, `dbPut`, `dbPatch`, etc.) — never raw `db.<table>.get/put/add` on encrypted fields. Future tables are encrypted by default; only `id`/`updatedAt` are plaintext unless explicitly added to `PLAIN_FIELDS`.
* **Native-First Dependencies:** Prefer native browser APIs and ES module patterns over adding new external libraries. Every new dependency must be justified against an equivalent native implementation.
