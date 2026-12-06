# Encryption at Rest & Encrypted Backups

## Design Summary
*   **Always-encrypted storage, optional password.** Single code path; no-password mode = device-wrapped key (shown as a "Not protected" badge).
*   **Envelope keys:** random 256-bit master secret (MS), wrapped per unlock method ("slot"). Password change / add / remove = rewrap only, never re-encrypt data.
*   **Native Web Crypto** (AES-GCM-256, HKDF-SHA256, PBKDF2-SHA256 600k) behind a thin data-access layer. No dependency.
*   **Per-record envelope:** index fields plaintext, everything else in one AES-GCM blob, AAD = `table|id`. `files.hash` is a keyed HMAC.
*   **Recovery key** shown once when a password is set; acts as a second slot.
*   **Unlock per page load**, MS non-extractable in memory only, manual Lock + idle auto-lock (password mode).
*   **Exports always encrypted** (chunked AES-GCM stream). No-password mode prompts for a one-time export password.
*   Only `theme` is readable before unlock. API keys are encrypted like everything else.
*   Legacy plaintext `calyx-backup` v4 files remain importable (read-only path; records are encrypted on write). Plaintext export does not exist.
*   Passkey (WebAuthn PRF) unlock is not implemented; the keyring format reserves `type: 'passkey'`.
*   PIN-only and TOTP unlock are rejected: offline brute-force exposure, and no stable key material without a server.

## 1. Key Hierarchy
```mermaid
flowchart TD
  P[Password] -->|PBKDF2 600k + salt| KP[Slot KEK]
  R[Recovery key] -->|PBKDF2 + salt| KR[Slot KEK]
  D[Device key - non-extractable CryptoKey in IDB] --> KD[Slot KEK]
  KP -->|AES-KW / AES-GCM unwrap| MS[Master secret 256-bit]
  KR --> MS
  KD --> MS
  MS -->|HKDF info calyx-data-v1| DK[Data key AES-GCM]
  MS -->|HKDF info calyx-hmac-v1| HK[HMAC key]
  MS -->|HKDF info calyx-export-v1| EK[Export wrap key]
```
- MS imported as non-extractable HKDF base key; derived keys non-extractable.
- `device` slot exists **only** in no-password mode; deleted when a password is set; recreated when the password is removed.
- Rewrap operations (set/change/remove password, regenerate recovery key) unwrap MS transiently as extractable using a currently valid secret, rewrap, discard.

## 2. Keyring
Stored in the dedicated Dexie table `vault` (key `'keyring'`), **excluded** from export/import and sync (`LOCAL_ONLY_TABLES`). The same JSON shape is reused in export headers:
```
{ v:1, kid:"<uuid of MS>", slots:[
  { type:"password", kdf:{alg:"PBKDF2-SHA256", iter:600000, salt}, iv, wrapped },
  { type:"recovery", kdf:{...}, iv, wrapped },
  { type:"device", keyRef:"device", iv, wrapped }   // no-password mode only
]}
```
- `kid` identifies MS, so a backup made by the same instance imports silently.
- KDF params are stored per slot → iteration upgrades need no format change.

## 3. Record Envelope (IndexedDB)
- Plaintext index fields per table (all others encrypted): see the `PLAIN_FIELDS` constant in `index.html`. Typical set: `id`, `updatedAt`, `createdAt`, plus the fields a Dexie index needs (`chatId`, `profileId`, `isPinned`, `category`, `pinned`, `toAt`, `shareId`, `hlc`, `files.hash` as HMAC). `settings` keeps `value` plaintext **only** for `theme`.
- Stored shape: `{ ...indexFields, enc: { v:1, kid, iv(12B), ct(ArrayBuffer) } }`, AAD = `"<table>|<primaryKey>"` (prevents blob swapping).
- **Future tables default to fully encrypted** except `id`/`updatedAt`.
- Accepted metadata leakage: counts, timestamps, relations, memory categories, pin flags.

## 4. Data-Access Layer
- `seal(table, record)` / `open(table, stored)` + wrappers: `dbGet`, `dbBulkGet`, `dbQuery`, `dbPut`, `dbBulkPut`, `dbAdd`, `dbPatch`, `dbPatchWhere`, `dbDelete`.
- Encrypt **before** opening a transaction, decrypt **after** the read (Web Crypto is async and would auto-commit IDB transactions).
- `dbPatch` = get → open → merge → seal → put. Updates touching only plaintext index fields may stay direct but still require `updatedAt`.
- Transactional flows (session branching, cascade delete, Replace-import clear) seal all records first, then run one `rw` transaction with plain `put/add/delete`.
- Raw `db.<table>` writes outside the layer are banned.
- File dedup uses `hmacHex(HK, text)` for `files.hash`.

## 5. Boot / Lock State Machine
```mermaid
stateDiagram-v2
  [*] --> Detect
  Detect --> FirstRun: empty DB and no keyring
  Detect --> Migrate: plaintext records and no keyring
  Detect --> AutoUnlock: keyring has device slot
  Detect --> Locked: keyring password only
  FirstRun --> Ready: Continue without password
  FirstRun --> SetPassword: Set password recommended
  SetPassword --> ShowRecovery
  ShowRecovery --> Ready
  Migrate --> AutoUnlock
  AutoUnlock --> Ready
  Locked --> Ready: password or recovery key
  Ready --> Locked: Lock button or idle timeout
```
- The Vue app mounts a lock/first-run screen; the main UI and all DB reads are gated on `vaultReady`.
- Lock = drop key refs, clear reactive data (messages, chats, memories, settings secrets), show the lock screen.
- Wrong password: generic error, progressive UI delay (cosmetic; the real defense is KDF cost).
- Sidebar badge "Not protected" in no-password mode → opens Security settings.

## 6. Security Settings
- Set password (+ confirm, min-length/strength hint) → creates password + recovery slots, deletes the device slot, shows the recovery key once (copy/download `.txt`).
- Change password (requires current password or recovery key).
- Remove password (requires current) → recreates the device slot.
- Regenerate recovery key.
- Auto-lock idle minutes (`autoLockMinutes`, default `15`, `0` = off; password mode only).
- Recovery key format: 128-bit random, Crockford Base32 grouped (`XXXX-XXXX-…`).

## 7. Migration of Plaintext Databases
Databases created before encryption was introduced are sealed in place on first boot, in no-password mode with no prompt. The migration runs after the DB opens (Web Crypto cannot be awaited inside Dexie's `upgrade()`): it creates the MS + device slot, then seals records table by table in batches of 500. It is idempotent (a record with `enc` is done, so an interrupted run resumes on the next boot), recomputes `files.hash` as HMAC, and verifies per-table counts. The app is blocked behind a progress overlay until it finishes; on failure an error screen is shown and no data is deleted.

## 8. Encrypted Backup Format
File: `calyx-backup-<ISO>.calyx` (binary).
```
[magic "CALYXENC" 8B][u32 headerLen][header JSON][chunk]...[chunk]
chunk = [u32 ctLen][ct]   // AES-GCM, 64 KiB plaintext
```
- Header (plaintext, authenticated as AAD of every chunk):
  `{ format:"calyx-backup", version:5, dbSchema:6, exportedAt, enc:{ alg:"AES-GCM-256", chunk:65536, ivPrefix, fileKeyWraps:[…], keyring? } }`
- Random per-file key FK; `fileKeyWraps`:
  - `{ type:"kid", kid, iv, wrapped }` — FK wrapped by EK (same instance → silent import).
  - Password mode: header embeds the password + recovery slots of the keyring → another instance imports with the source password or recovery key.
  - No-password mode: `{ type:"export-password", kdf, iv, wrapped }` from the one-time export password; no keyring embedded.
- Chunk IV = 4B random file prefix ‖ 8B counter; chunk AAD = `headerHash ‖ index ‖ isFinal` → detects truncation, reordering and header tampering.
- Plaintext inside = gzip NDJSON stream (header/records/footer + counts) — see [`architecture.md`](architecture.md) §8.2.
- Pipeline: `backupLineStream → TextEncoderStream → CompressionStream(gzip) → EncryptChunkStream → file`. Import is the reverse with `DecryptChunkStream`.
- Records are exported **decrypted, then re-encrypted in the stream**, so the export format is independent of the local `kid`.

## 9. Import Pipeline
```mermaid
flowchart TD
  A[Pick file] --> B{Magic bytes}
  B -->|CALYXENC| C[Parse header]
  B -->|gzip 1f8b| L[Legacy plaintext v4 path]
  C --> K{Unwrap FK}
  K -->|kid matches local| D[Decrypt stream]
  K -->|keyring slots| P[Prompt source password or recovery key] --> D
  K -->|export-password| Q[Prompt export password] --> D
  D --> V[Pass 1 validate gzip NDJSON]
  L --> V
  V -->|invalid| X[Abort, no writes]
  V --> W[Pass 2 sanitize, seal with local key, bulkPut]
```
- The decrypted FK is kept in memory between pass 1 and pass 2 (no re-prompt).
- `vault` rows in any file are ignored; secrets are still stripped (`architecture.md` §8.1).
- Imported `files.hash` is recomputed as a local HMAC.
- File picker accepts `.calyx,.gz`.

## 10. Shared Profiles
Shared profiles use their own keys instead of sharing the master secret — full design in [`sharing.md`](sharing.md) §2:
- A per-share **profile key** (AES-256, per epoch) encrypts batches/snapshots; wrapped per device (ephemeral X25519 ECDH → HKDF `calyx-share-wrap-v1` → AES-GCM). Never derived from or wrapped with the MS.
- Per-device Ed25519/X25519 identity and per-share owner Ed25519 key are stored sealed with this vault's data key (`identity` / `shares` tables); lock drops the vault keys and pauses sync.
- Each device keeps its own MS/keyring; the keyring is never sent to the mailbox or other devices. The owner key and profile keys travel only inside the encrypted `.calyx` backup (owner recovery).
- Sharing requires **password mode** (start and join).
- `identity`, `syncState`, `outbox` are in `LOCAL_ONLY_TABLES` (never exported/synced), like `vault`.
