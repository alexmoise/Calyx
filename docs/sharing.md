# Shared Profiles (Collaboration)

Share one profile between devices or people through an optional self-hosted PHP mailbox ([`sync-server/`](../sync-server/README.md)). Local-first, end-to-end encrypted, works from `file://` and `https://`. Requires password mode. Related: [`architecture.md`](architecture.md) §9 (summary), [`encryption.md`](encryption.md) (vault and backups).

## 1. Model & Architecture

**Principles**
- **Unit of sharing:** one profile per share (profile row + its chats, messages, memories, files, images). An instance may take part in multiple shares. Global settings, API keys, `vault`, device identity, digests and segments are never shared.
- **Local-first:** IndexedDB stays canonical; the mailbox is transport only. If sync is removed or fails, every device stays fully functional from its last sync.
- **Roles:** the **owner** (share creator) may delete chats/memories, edit/pin memories, edit the profile name/persona, manage members and close the share. **Members** may only add: messages, new chats in the profile, memories (model-extracted or manual). The UI hides owner actions for members.
- **Permissions are enforced client-side on receive** (the server cannot read payloads): ops are validated against the signer's role; invalid ops are silently dropped. The server enforces membership/owner only for its own routes.
- **Member model:** every device is permanently its own member (`identity.memberId` is never reassigned; a joining device always self-declares its own memberId, and approval always creates a new manifest member). Two devices of the same person therefore appear as distinct names/colors.
- **Transport:** `https` required; `http://localhost` for development only. The server URL is entered at share start and carried in the invite.
- **Polling**, adaptive: ~3 s while the shared profile is open, ~30 s otherwise, paused while hidden, immediate on visibility/focus.
- Only complete turns are synced (no partial streaming); AI replies sync as they complete.
- **Ordering** = written time (HLC). Late blocks are inserted at their written position, with a UI divider and a `<sync_note>` for the model.
- **Digests and segments are local-only** (derived, regenerated per instance that has an API key); late inserts mark local segments stale.
- **Merge:** record-level last-write-wins by HLC + owner-only tombstones. Messages/memories are effectively append-only → union.
- **Retention:** a batch is deleted once covered by the latest snapshot **and** acked by all active devices; hard cap `retentionDays` (default 90); per-share quota.
- **Removing a member** = the owner rotates the profile key (new epoch) and the manifest drops their devices. Removed members keep their already-synced local copy (unavoidable).
- Share creation is gated by a server **create secret** (typed once at share start, never stored client-side; the server stores only its hash).

```mermaid
flowchart LR
  subgraph DevA[Device A]
    A1[IndexedDB canonical] --> A2[Outbox]
    A2 --> A3[Sync engine]
  end
  subgraph DevB[Device B]
    B3[Sync engine] --> B4[Validate role and signature]
    B4 --> B1[IndexedDB canonical]
  end
  A3 -->|signed encrypted batch| S[PHP mailbox]
  S -->|batches since cursor| B3
```
The server sees: share ID, public keys, batch sizes/timing, ciphertext. Never plaintext, names, titles or keys.

## 2. Keys & Identity (native Web Crypto only)
| Key | Scope | Purpose | Storage | In `.calyx` backup |
|---|---|---|---|---|
| Device keys (Ed25519 sign + X25519 kex) | per instance | sign batches/requests, receive wrapped profile key | `identity` table, sealed with master secret | **No** (new device = new identity) |
| Owner key (Ed25519) | per share, owner only | sign manifest, owner ops, owner server routes | `shares` row, sealed | **Yes** |
| Profile key PK (AES-256, per `epoch`) | per share | encrypt batches/snapshots | `shares` row, sealed; prior epochs kept | **Yes** |

- Password mode required → all keys are usable only while unlocked; lock drops them from memory (sync pauses).
- **Member:** `memberId` UUID, exactly **one device each** (`deviceId` UUID + device name). Display names are stored encrypted (see manifest).
- **PK wrap per device:** ephemeral X25519 ECDH → HKDF-SHA256 (`calyx-share-wrap-v1`) → AES-GCM.
- **Batch:** `gzip(NDJSON ops)` → AES-GCM-256 with PK, AAD = `shareId|deviceId|seq|epoch`; signed Ed25519 by the device key. Owner-authored ops are recognized via the signer's role, not a second signature.
- **Manifest:** `{ shareId, epoch, ownerPub, members:[{memberId, role, devices:[{deviceId, signPub, kexPub}]}], wraps:{deviceId: wrappedPK}, encryptedMeta, version }`, signed by the owner key. `encryptedMeta` = AES-GCM(current epoch's PK, AAD `shareId|epoch`) of `{memberNames, deviceNames}` — display names never touch the manifest in the clear, and a decrypt failure resolves to an empty shape rather than an error. The server stores the latest manifest and uses it for route auth; `version` is monotonic.
- **Owner recovery:** restore a backup on a new device → generate a new device identity → sign a new manifest (replacing the owner member's sole device, rewrapping PK) with the restored owner key → upload. This is a **strict replace**: the previously authorized owner device loses access and must rejoin through the normal invite flow as a regular member. Member-role shares restored from a backup are marked "re-join required" (no self-authorization).
- **Safety code:** 80 bits — SHA-256(signPub‖kexPub) truncated to 10 bytes, Crockford-base32 grouped in 4s — shown on both the joining device and the owner's pending-join list for mandatory out-of-band comparison before Approve. Shorter codes are brute-forceable.
- Browser support: Web Crypto Ed25519 + X25519 (Chrome/Edge 137+, Firefox 130+, Safari 17+). Feature-detected; the sharing UI is hidden if unsupported.

## 3. Data Model (Dexie schema v6)
- Local-only tables (excluded from export/import/sync, registry `LOCAL_ONLY_TABLES` together with `vault`): `identity`, `syncState` (per share: cursor, seq, last ack, errors), `outbox`.
- `shares` (exported in backup, never synced): `id` (= shareId), `profileId`, `serverUrl`, `role`, `memberId`, sealed owner key (owner only), sealed PKs per epoch, manifest copy, `status`:
  - `pending-approval` — joined, awaiting the owner's Approve
  - `active`
  - `recovery-needed` — this device holds the owner key but isn't the manifest's current device
  - `rejoin` — this device fell out of the manifest and has no recovery path
  - `left` / `closed`
- `tombstones` (synced): `id` (= `table:recordId`), `table`, `recordId`, `hlc`, `shareId`.
- New fields:
  - Synced records of shared profiles: `hlc` (plaintext, sortable `wallMs:counter:deviceId`).
  - `chats`, `messages`, `memories`, `files`, `images`: `authorMemberId` (encrypted); `messages` also `authorDeviceId`, `aiRequested` (user turns; false = Add to chat), `model` (assistant turns).
  - `messages`: local-only `syncedAt` (late-block divider; stripped before outbound).
  - `profiles`: `shareId` (plaintext, nullable).
- Sync table scope: `profiles`, `chats`, `messages`, `memories`, `files`, `images`, `profileFiles` (owner-only, routed by `profileId`, included in snapshots), `tombstones`. **Not** `digests`, `segments`, `settings`, `agents`, `chatAgents` (model choice is per device; only `messages.agentName` syncs, as a display badge).

## 4. Sync Engine (client)
- **Capture:** single choke point in the data-access layer (`dbPut/dbAdd/dbPatch/dbDelete` + cascades): a record in a shared profile (cached `chatId → profileId → shareId` map) gets an `hlc` stamp and an op appended to `outbox`. Deletes → tombstone (owner only; member UI never offers deletes).
- **Moving an existing chat into a shared profile** (owner only; members cannot assign chats to a shared profile): `setChatProfile` re-puts the chat's messages (in `createdAt` order, so HLC order matches written order), memories, files and images so they are captured and synced alongside the chat row.
- **HLC:** `wall = max(now, last.wall)`, counter bump on tie, merged on receive.
- **Push:** debounce 500 ms → drain outbox → batch (≤ 4 MB plaintext; an oversized single op is sent alone) → seal + sign → `POST batch` → delete from outbox on 2xx. Exponential backoff. Idempotent via per-device `seq`, which only advances after a confirmed post.
- **Pull:** `GET batches?since=cursor` → verify device signature against the manifest → decrypt → **validate ops** → apply in global HLC order (incoming `hlc` > local → put; tombstone beats older puts) → advance cursor → `POST ack`. The manifest is re-fetched and verified every cycle.
- **Op validation rules:**
  - Owner-signed: any op on share-scoped tables.
  - Member: put only if the record is **new** or its `authorMemberId` equals the signer's member (covers automatic flows like auto-titling one's own new chat); `profiles` puts and all tombstones/deletes are rejected; `authorMemberId` must equal the signer.
  - Deletes always win (owner-authoritative, no HLC race against local edits).
  - Per-device `seq` gaps are detected → "server withholding" sync warning.
- **Bootstrap:** the latest snapshot (profile-scoped, reuses the backup stream pipeline, encrypted with PK, validated like ops) → batches since the snapshot cursor.
- **Snapshot:** auto-uploaded by the owner device once 20 batches have accumulated since the last one.
- **Late inserts:** an incoming message with `createdAt` ≤ a local segment's `toAt` deletes that chat's affected local segments (and every later one so the chain stays contiguous) and its stale digest; they regenerate lazily.
- **Epoch change:** a higher-epoch manifest → unwrap the new PK → use it for new batches; keep old PKs for history.

## 5. Context Composition (provider-safe)
Deterministic step in `buildContextForChat`, shared profiles only:
1. Order turns by `hlc`.
2. User turns are prefixed `[Name · YYYY-MM-DD HH:MM UTC]` (names sanitized so they cannot forge a prefix/tag); consecutive user turns (any authors) merge into one `user` message. Images/attachments are preserved.
3. Consecutive assistant turns merge into one `assistant` message, labelled `(parallel reply n)`.
4. Alternation + a trailing `user` turn are enforced; a leading assistant turn gets a minimal user placeholder.
5. Late blocks → `<sync_note>` in the system area: authors, written range, "written in parallel; neighbouring replies did not see them".
6. Protocol block: one fixed paragraph (`SHARED_PROFILE_BLOCK`) — multiple human participants, name prefixes, parallel turns as concurrent input.
7. Send to AI includes all turns since the last assistant reply from all members.

## 6. UI
- **Chat:** own turns right; others left with name + color derived from the `memberId` hash; AI full-width + model badge; Add-to-chat turns shown dashed/dimmed; "Waiting for AI" indicator; late-block divider "N turns from Ioana, written 10:02–11:15, synced 14:30".
- **Input:** primary **Send to AI** (disabled + tooltip without an API key; the sender's device calls the AI; no locks, parallel AI replies are kept); secondary **Add to chat** (always enabled).
- **Member restrictions:** hide delete chat, memory edit/delete/pin, file removal and profile edit for members; members may only rename/pin chats they authored.
- **Sidebar:** per-profile sync badge (synced / syncing / offline / error / rejoin / closed).
- **Profile editor → Sharing panel:** status + Sync now; Start sharing (server URL, create secret, display name, device name); Members (one row per device — name, remove for the owner); Invite (text only, copy/paste; pending requests with mandatory safety-code confirmation, Approve / Reject); Leave (keep local copy); Stop sharing (owner: close + delete server data); Recover owner access (when `status==='recovery-needed'`); Rejoin prompt (when `status==='rejoin'`).
- **Join:** sidebar "Join shared profile" → paste invite → wait for approval → initial sync.
- **Settings → My identity:** display name, device name.

## 7. Invite / Join Flow
```mermaid
sequenceDiagram
  participant O as Owner device
  participant S as Mailbox
  participant N as New device
  O->>S: POST invite hash of invite secret, expiry, owner-signed
  O-->>N: Invite out-of-band text: serverUrl, shareId, invite secret
  N->>S: POST join: deviceId, signPub, kexPub, requestedMemberId, secret (proof of possession)
  O->>S: GET joins owner-signed
  O->>O: Safety code from both pubkeys, confirmed on both screens
  O->>S: PUT manifest with new device + wrapped PK, owner-signed
  N->>S: GET manifest, device-signed, now authorized
  N->>S: GET snapshot + batches
```
- The invite is text only (base64url-encoded JSON of serverUrl/shareId/secret/inviter name). Invite secret: 128-bit, single-use, 24 h expiry, server stores the hash only. Treat the invite as sensitive.
- `leaveShare` is local-only (no server "leave" route); `stopSharing` calls `DELETE /shares/{id}` and unlinks the profile locally.
- Rejoin/recovery detection: an `unknown_signer` mailbox response flips `shares.status` to `recovery-needed` (this device holds the owner key but isn't the manifest's current owner device) or `rejoin` (any other device no longer recognized).

## 8. PHP Mailbox (`sync-server/`)
### 8.1 Files
```
sync-server/index.php            only web-exposed entry point
sync-server/.htaccess            deny all except index.php, no indexes, security headers
sync-server/config.example.php   copy to config.php
sync-server/README.md            install, config, hardening checklist
```
- Data dir outside the webroot (`data_dir`); fallback inside the webroot with `Require all denied` + a random dir name (documented in the README).
- `config.php`: loaded only from `DOCUMENT_ROOT/../config.php` (one level above the webroot, git-ignored). Keys: `data_dir`, `create_secret_hash` (`password_hash`, Argon2id if available), limits, `allow_http_localhost=false`.

### 8.2 API
| Method | Route | Auth | Purpose |
|---|---|---|---|
| POST | `/shares` | create secret + owner sig | create share + initial manifest |
| GET | `/shares/{id}/manifest` | device sig (any manifest device) | read manifest |
| PUT | `/shares/{id}/manifest` | owner sig, `version` > current | replace manifest |
| POST | `/shares/{id}/batches` | device sig | store batch (`deviceId`, `seq`) |
| GET | `/shares/{id}/batches?since=` | device sig | paged batches after cursor |
| POST | `/shares/{id}/ack` | device sig | cursor ack for GC |
| PUT/GET | `/shares/{id}/snapshot` | device sig | latest snapshot |
| POST | `/shares/{id}/invites` | owner sig | register invite hash + expiry |
| POST | `/shares/{id}/joins` | invite HMAC proof | join request (≤ 4 KB) |
| GET/DELETE | `/shares/{id}/joins` | owner sig | list / clear join requests |
| DELETE | `/shares/{id}` | owner sig | close share, delete all data |

### 8.3 Security Requirements
- **Request signing:** headers `X-Calyx-Key` (device or owner key id), `X-Calyx-Ts` (epoch **milliseconds**), `X-Calyx-Nonce`, `X-Calyx-Sig`; signed string = `method\npath\nquery\nts\nnonce\nsha256(body)`; `sodium_crypto_sign_verify_detached` against manifest keys. Reject `|ts − now| > 300000 ms`; per-key nonce replay cache (pruned by window).
- **Authorization:** routes check key ∈ manifest devices (device routes) or = `ownerPub` (owner routes). Manifest `version` is monotonic; epoch never decreases. `POST /shares` must be signed by the key in the submitted manifest's `ownerPub`.
- **No pre-auth writes:** the signature is verified and the key matched against the share's manifest before any nonce or per-key rate state is written; unknown shares return 404 without creating storage. Only the per-IP rate buckets are written for unauthenticated traffic.
- **Create secret:** `password_verify`, constant-time; rate-limited per IP; failures logged.
- **Input validation:** IDs strict regex (base64url, fixed length); integers bounded; JSON via `json_decode(..., flags: JSON_THROW_ON_ERROR, depth: 16)`; **no filenames from user input** (derived from validated IDs + server counters); `realpath` must stay under `data_dir`.
- **Limits:** body caps (batch 8 MB, snapshot 64 MB, manifest 256 KB, join 4 KB) checked via `Content-Length` before reading + stream read cap; per-share quota (default 500 MB); max shares; max pending joins; per-IP + per-key token-bucket rate limit (file-based, hashed IP, short TTL).
- **Integrity/concurrency:** per-share `flock`; temp file + `rename` atomic writes; server-assigned monotonic cursor.
- **Hardening:** `declare(strict_types=1)`; `display_errors=0`; generic error JSON; log outside webroot; no `eval`/dynamic `include`/`shell_exec`/`unserialize`; `hash_equals`; `random_bytes`; headers `X-Content-Type-Options: nosniff`, `Cache-Control: no-store`, `Referrer-Policy: no-referrer`, `Content-Security-Policy: default-src 'none'`; HTTPS enforced (HSTS) unless `allow_http_localhost`.
- **CORS:** `Access-Control-Allow-Origin: *`, no credentials, explicit allowed headers/methods, preflight cache. Safe because auth is signature-based with no cookies; enables `file://` (`Origin: null`).
- **GC:** bounded opportunistic work per request + optional cron: batches ≤ snapshot cursor and ≤ min ack of active devices, or > `retentionDays`; expired invites/joins/nonces/rate buckets.
- Requirements: PHP ≥ 8.1 with sodium, Apache with `AllowOverride`.
