# Calyx Sync Mailbox

A minimal, self-hosted store-and-forward relay used by Calyx to sync a
**shared profile** across devices and members. It never sees plaintext:
every batch, snapshot and manifest field it stores is either opaque
ciphertext or a public key. See [`docs/sharing.md`](../docs/sharing.md)
for the full product-level design and [`docs/encryption.md`](../docs/encryption.md)
for the encryption model.

This is **one PHP file**. There is no database, no Composer, no build step.

## What it does and does not do

- It **stores** signed, encrypted batches of changes, keyed by share, and
  lets authorized devices **list** batches since a cursor.
- It **does not** decrypt, read, or modify any content. It cannot forge a
  message, because every write is verified against an Ed25519 public key
  listed in the share's manifest before it is accepted.
- It **cannot** be used as free-form storage: creating a new share
  requires a secret configured by the server owner (`create_secret_hash`).
- Local data in Calyx is always the source of truth. If this server goes
  away, is reset, or a batch is lost, every device keeps working from its
  last synced state; a new snapshot can always be re-uploaded.

## Requirements

- PHP **8.1+** with the **sodium** extension (bundled with PHP since 7.2;
  check with `php -m | grep sodium`).
- Apache with `.htaccess` support (`AllowOverride All` or at least
  `AllowOverride Options AuthConfig Limit FileInfo`) and `mod_rewrite`,
  `mod_headers` enabled. Any host offering standard shared PHP hosting
  with `.htaccess` works.
- HTTPS. The script refuses plain HTTP except on `localhost`, and only if
  `allow_http_localhost` is explicitly enabled in `config.php` — for local
  development only, never on a public host.

## Installation

1. Upload the contents of this folder to a directory served over HTTPS,
   e.g. `public_html/calyx-sync/`.
2. Create a data directory **outside the web root** (e.g. one level above
   `public_html`), writable by the PHP process:
   ```
   mkdir -m 700 ~/calyx-data
   ```
   If your hosting truly cannot place anything outside the web root, you
   may point `data_dir` at a folder inside it — but then it is **critical**
   that the folder also contains a `.htaccess` with `Require all denied`
   (or `Deny from all` on older Apache) so the raw encrypted files can
   never be listed or fetched directly. Prefer outside-webroot whenever
   possible.
3. Generate a create-secret and its hash. This secret is what gates who
   may create a new share on your server — treat it like a password and
   share it only with people you want to allow to start shares (e.g.
   yourself):
   ```
   php -r "echo bin2hex(random_bytes(16)), PHP_EOL;"          # the secret
   php -r "echo password_hash('paste-the-secret-here', PASSWORD_ARGON2ID ?? PASSWORD_DEFAULT), PHP_EOL;"  # its hash
   ```
4. Copy `config.example.php` to `config.php` and place it exactly **one
   level above the web root** (`DOCUMENT_ROOT/../config.php`, e.g. next to
   `public_html`). `index.php` loads it only from there, so it can never be
   served over HTTP. Do not keep a copy next to `index.php`. Then set:
   - `data_dir` → the absolute path created in step 2.
   - `create_secret_hash` → the hash from step 3.
   - Review `limits`, `retention_days`, `rate_limits` — defaults are
     reasonable for a few shares and a handful of devices.
5. Verify `.htaccess` is in effect: requesting any `.php`/`.json`/`.md`/
   `.log`/`.txt`/`.bak`/dotfile/editor-backup (`~`, `.swp`, `.orig`) except
   `index.php` over HTTP must return `403 Forbidden`, and any other unknown
   URL must return the JSON `{"error":"not_found"}` (every request is
   routed to `index.php`). If such a request is not `403`, your host
   ignores `.htaccess` for this directive set — contact your host or switch
   to a VPS/NGINX setup (not covered by this guide).
6. In Calyx, open a profile's **Sharing** panel and enter this server's
   base URL (e.g. `https://example.com/calyx-sync` or, for a dedicated
   host, `https://sync.example.com`) plus the create secret from step 3 to
   start sharing. Clean URLs (`<base>/shares/...`) work through the rewrite
   rule; an explicit `<base>/index.php/shares/...` also works.

## Operational notes

- **No database required.** All state is flat JSON/binary files under
  `data_dir`, one subdirectory per share. Back up `data_dir` like any
  other data directory if you want extra resilience — it is not required
  for correctness (Calyx itself is the source of truth).
- **Garbage collection** runs opportunistically on requests (bounded, at
  most once per hour per share) — no cron job is required, though a
  cron that calls any endpoint periodically doesn't hurt.
- **Multiple shares** can live on the same server; each is isolated under
  its own `shares/<uuid>/` directory with its own lock, quota and manifest.
- **Removing a share:** either let a Calyx owner device call "Stop
  sharing" (issues an authenticated delete), or manually remove its
  directory under `data_dir/shares/`.

## Hardening checklist

Run through this before pointing a real share at the server:

- [ ] `config.php` sits one level above the web root and no copy exists
      inside it (it is also in `.gitignore`; never commit it).
- [ ] `data_dir` is outside the web root (preferred) or equally protected.
- [ ] The server is reachable only over HTTPS (HSTS header is present in
      responses; confirm with `curl -I`).
- [ ] `allow_http_localhost` is `false` in production.
- [ ] `create_secret_hash` is a real Argon2id/bcrypt hash, not a plaintext
      secret, and the plaintext secret is not committed anywhere.
- [ ] PHP `display_errors` is off (the script already sets this, but
      confirm your host's `php.ini` doesn't override it back on).
- [ ] PHP error log is writable and located outside the web root.
- [ ] `open_basedir` (if your host supports it) is set to include at
      least this script's directory and `data_dir`, nothing broader.
- [ ] File permissions: `data_dir` and its contents are not
      world-readable (`chmod 700` on directories the script creates is
      the default; verify your host's `umask` doesn't loosen this).
- [ ] Rate limit values in `config.php` match your expected usage (a
      single household sharing a few profiles needs far less headroom
      than the defaults assume for safety margin — tightening is fine).
- [ ] You have tested that requesting any path other than `/` (e.g.
      `/anything`, `/config.php`, `/../`) does not leak file contents or
      directory listings.
- [ ] You understand that requests with an invalid signature, an unknown
      key or an unknown share are rejected before anything is written to
      disk (apart from per-IP rate-limit counters, which are pruned
      automatically).
- [ ] You understand that anyone who obtains the `create_secret` can
      create shares that consume your `max_shares` / storage quota —
      keep it private and rotate (new secret + hash) if ever exposed.
- [ ] TLS certificate is valid and auto-renewing (e.g. Let's Encrypt via
      your host's control panel) — an expired certificate silently
      breaks all sync for every device.

## API summary

See [`docs/sharing.md`](../docs/sharing.md) §8 for the full
route table, request-signing scheme, and per-route authorization rules.
All requests other than `POST /shares` and `POST /shares/{id}/joins` must
carry `X-Calyx-Key`, `X-Calyx-Ts`, `X-Calyx-Nonce`, `X-Calyx-Sig` headers
(Ed25519 signature over method, path, query, timestamp, nonce and body
hash). The server rejects anything it cannot verify against the share's
manifest.
