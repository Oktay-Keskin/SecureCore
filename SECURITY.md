# SecureCore: security design decisions

*Türkçe sürüm: [SECURITY.tr.md](SECURITY.tr.md)*

This document explains **why** each security decision was made and which trade-off was accepted. Stage numbers
(1A, 2B, 3C-2 …) refer to the order in which the project was built.

## Access model
- The panel listens only on `127.0.0.1:443` and is reached through an SSH tunnel
  (`ssh -p 2222 -L 8443:127.0.0.1:443`). The panel itself is never exposed to the internet: to reach it,
  you must first pass key-based SSH authentication.
- **Nothing listens on port 80.** HTTP had no purpose in this setup (it returned 403), and Ubuntu's default
  site was open on `0.0.0.0:80`. A port nobody listens on is the smallest attack surface.
- **Cockpit also listens only on `127.0.0.1:9090`** (Stage 2D) and is opened with a second
  `-L 9090:127.0.0.1:9090` in the same SSH session. The only port reachable from outside is 22/tcp (see "Cockpit").

## Authentication
### Progressive delay (instead of a full lockout)
| Option | Advantage | Disadvantage |
|---|---|---|
| Full lockout (e.g. 5 failures → 15 min) | Simple, stops guessing completely | **An attacker can lock the admin out on purpose (DoS)** |
| Blocking by IP | Targets the attacker | Because of the tunnel every request comes from `127.0.0.1`, so it does not work |
| **Progressive delay (chosen)** | Guessing drops to about 1 per minute; a legitimate user waits at most 60 s | Slow, long-running guessing never stops completely, so strong passwords are required |

Details: the first 3 failures are free, then `2^(n-3)` seconds (at most 60), reset after 15 quiet minutes.
- An attempt that arrives during the delay is rejected **without checking the password** (429 + `Retry-After`).
- The delay is not implemented with `sleep()`: PHP-FPM has 5 workers, and if they were put to sleep an attacker
  could block the whole panel. Instead, `next_allowed_at` is stored in the database.
- Unknown usernames are counted too, so a difference in responses does not reveal whether an account exists.
- nginx `limit_req` (6 POSTs per minute) stays in place as a general rate limit (defence in depth).
- **Known limitation: in practice the nginx limit is SHARED by everyone.** `limit_req` counts by client IP.
  Because the panel is reached through an SSH tunnel, nginx sees `127.0.0.1` for every request, so "6 attempts per
  minute per IP" is really **one bucket for all users**. If someone (or an attacker) fills it, all other admins
  also see the 429 page during that minute.
  - Why it was accepted: this is a lab with a single admin. The limit exists to slow automated guessing; telling
    users apart is already the job of the per-username delay above, which the tunnel does not affect.
  - The effect is limited: only `POST /login.php` is counted. GETs, open sessions and the API are not affected, and
    a signed-in admin is not thrown out. The bucket frees one slot about every 10 s and empties fully in 1 minute.
  - In a real environment, the client IP must be preserved (VPN or bastion instead of a tunnel, or
    `proxy_protocol` / `real_ip` behind a proxy), or the limit key must be changed.
- The 429 response is a Turkish page in the panel's design instead of nginx's plain English one
  (`errors/429.html`, "Too many attempts, try again in 1 minute"). It is served as `internal`: it cannot be opened
  by URL and only appears through nginx's `error_page`. PHP's own 429 (the username delay) keeps its separate
  message, because `fastcgi_intercept_errors` is off and nginx leaves PHP responses alone.
- The employee portal uses the same mechanism (`scope = 'portal'`, Stage 3B).

### Against username enumeration
- A bcrypt operation runs even when the user does not exist, so the response time stays the same
  (measured: ~345 ms vs ~338 ms).
- The error message is always the same. The reason for the rejection (`unknown_user`, `bad_password`,
  `inactive_account`, `not_admin_or_operator_or_viewer` / `not_employee`) is written only to the audit log, which
  only admins can see.
- Trade-off: attempted usernames are recorded, so if a user types their password into the username field by mistake,
  it ends up in this log. Accepted because only admins can read the audit log.

### Session
- Cookie: `Secure`, `HttpOnly`, `SameSite=Strict`; `session_regenerate_id` after sign-in (against session
  fixation); 15 minutes of inactivity / 1 hour absolute lifetime.
- **Re-validated against the database on every request:** a user who is deactivated or whose role changes is signed
  out immediately (`SESSION_REVOKED`), without waiting for the session to expire.
- **Fail closed:** if the database is unreachable, access is denied (503).
- **Redirect when the session ends:** the guard returns `302 /login.php?expired=1` for a page request and `401` for
  an API request. When the panel sees a 401 it stops polling, shows "Your session has expired" (in Turkish) and goes
  to the sign-in page with `location.replace`, so the back button does not show a stale panel. The sign-in page
  reads only the `expired=1` **flag** from the URL. The message text is fixed on the server and no text from the URL
  is reflected, so neither XSS nor a fake message such as "enter your password at this address" can be injected.
- Sign-out works only with POST + a CSRF token. With GET, an `<img>` tag on another site could sign the user out
  without their knowledge.

## Database
- `www-data` authenticates through the **unix_socket** plugin, without a password: there is no DB password in the
  code or the repository, and only a process running as `www-data` on the operating system can connect.
- Privileges are granted per table and column (`deploy/sql/grants.sql`). For `audit_logs` the only write privilege
  is `INSERT` (plus `SELECT` for the Logs page): even if the panel is compromised, past records cannot be deleted or
  changed.
- Control characters (including line breaks) are stripped from user input that goes into the audit log
  (log injection).

## HTTP headers
- `Content-Security-Policy`: scripts, styles and connections only from our own server, and **no inline scripts or
  styles at all** (`'unsafe-inline'` was removed in 1C). Even if there were an XSS bug, no external code could be
  loaded, no content could be injected with `<style>`/`style=""`, and no data could be sent out.
  - For this, the `<style>` block of the sign-in page moved to `css/auth.css`. `app.js` does not generate HTML; it
    uses only `textContent`, classes / `data-state` and CSSOM (`el.style.width`, which CSP does not affect).
  - On every run, the Node test checks that no inline style, script or event handler is left in the HTML pages
    (`tests/frontend/app.test.mjs`).
- Static files are served with `Cache-Control: no-cache` (revalidation with ETag): a new API combined with an old
  `app.js` still in the browser cache had once broken the panel.
- `X-Frame-Options: DENY` + `frame-ancestors 'none'` (clickjacking), `nosniff`, `Referrer-Policy: no-referrer`,
  `Permissions-Policy`, `Cross-Origin-Opener-Policy`.
- `server_tokens off`: version information tells an attacker which known vulnerabilities to try.
- **HSTS is deliberately absent:** browsers ignore HSTS for IP addresses, and for `localhost` it breaks every
  `http://localhost` development site on the same machine (on every port). The panel listens only on HTTPS, so there
  is no HTTP endpoint to run a downgrade attack against.

## Panel actions (no root for the web process)
- **Run Security Scan:** `www-data` does not run root commands and has no sudo rights. `POST /api/scan.php`
  (admin + CSRF `X-CSRF-Token` header) only drops an **empty** file named `/var/lib/securecore/requests/scan`.
  When systemd's `securecore-scan.path` sees it, it starts root's collector service, which first deletes the file.
  - The file's content is never read: the web process cannot influence **what** root does, only **when**. A
    compromised panel can at most trigger an extra security scan.
  - The directory is `root:www-data 0730`: www-data can create files in it but cannot list it.
  - Rate limit: 429 if the data is newer than 20 s; if a request is already pending, a second one is not created
    (`fopen(..., 'x')` guarantees a single request even in a race). Every request is audited as
    `SECURITY_SCAN_REQUESTED`.
- **The "Restart Nginx" button was removed:** restarting a service from the web would need a sudoers entry for
  `www-data`. That would turn any single vulnerability in the panel into a path to root, and the gain (one command
  over SSH) is not worth it.
- **Logs page (`/api/logs.php`):** admin only, GET only. All parameters are validated with allowlists (page size
  10–100, action `A-Z_`, a real calendar date, search ≤100 characters), queries are prepared statements, and LIKE
  wildcards (`%`, `_`) are escaped. This endpoint can read records but not change them, because the DB grants allow
  no `UPDATE` or `DELETE`.

## Employee portal and support tickets (Stage 3B)
### Session separation (realm)
- The portal uses its own cookie: `SECUREPORTALSESSID`, `path=/portal/` (panel: `SECURECORESESSID`, `path=/`).
  The portal cookie is never sent to the panel. The panel cookie is sent to `/portal/`, but the portal does not read it.
- The cookie name alone is not enough: both sides share a session directory, and `use_strict_mode` accepts an ID
  that already exists. If a session ID from one realm were pasted into the other's cookie, that session would load.
  So `realm` is written into the session at sign-in, and `sc_guard(realm, role)` checks both the realm and the role.
  On a mismatch it **destroys** the session (tested in both directions: 401/302, and the original session is then
  invalid too).
- The role check is a second layer: the panel accepts `admin/operator/viewer` (since 3C-1, narrowed further per
  endpoint, see "Support tickets"), the portal only `employee`. An admin is rejected at the portal sign-in with
  `not_employee`. As in the panel, account status, role and password changes are checked in the DB on every request.
- Trade-off: when the realm was introduced, existing panel sessions were dropped once (old sessions had no marker).

### Same protection, same code
- Panel and portal sign-in call one function (`lib/login.php` → `sc_login`): progressive delay
  (`login_throttle.scope = 'portal'`, a counter separate from the panel's), constant-time verification, generic error
  message, `session_regenerate_id`, `PORTAL_LOGIN_*` records. Copied code would drift apart over time.
- nginx: the `securecore_portal_login` zone has the same rate as the panel (6 POSTs per minute, burst 5) but is a
  **separate bucket**. Because of the tunnel everyone is `127.0.0.1`, so with a shared bucket, portal attempts would
  push admins into 429 as well. On the portal, the 429 page links back to `/portal/login.php`.

### Authorization (IDOR)
- Every query for employee data uses `WHERE id = ? AND user_id = <id from the session>`. `user_id` and
  `department_id` are never taken from the client (the department is copied from the DB when the ticket is opened).
- Someone else's ticket and a non-existent ticket return **the same 404 body**: a 403 would leak "this number
  exists". Every attempt is recorded as `TICKET_ACCESS_DENIED` (an internal monitoring signal).
- An `id` parameter that does not match `^[1-9][0-9]{0,9}$` (array, negative, `1abc`) is a 404 straight away.

### Input and output
- Subject 3–200, message 1–4000 characters (characters, not bytes). Text over the limit is **not truncated**, it
  returns 422. Invalid UTF-8 is rejected and control characters are stripped (line breaks are kept in messages).
- Category and priority use an allowlist; an array or an unlisted value is a **422**, with no silent default.
  (Finding: in the first version an array value fell back to the form default and created a ticket; a test caught
  it and it was fixed.)
- Pages are rendered on the server, without JavaScript. All output goes through `h()` (`htmlspecialchars`,
  `ENT_QUOTES | ENT_SUBSTITUTE`). Even if escaping were missed somewhere, a script would not run, because the CSP
  does not allow inline scripts.
- Every form is POST + CSRF, with a 303 on success (PRG). Spam limit: 5 tickets per employee in 10 minutes (429).
- A CSRF error on sign-out returns 400 and leaves the session alone. (Finding: in PHP the `Location` header turned
  the 400 into a 303, also in the panel's sign-out; the redirect was removed.)

### Database privileges
- `www-data`: `tickets`, `ticket_messages` → only `SELECT, INSERT`; `kb_articles` → `SELECT`. No `UPDATE/DELETE`:
  even if the portal is compromised, existing tickets cannot be deleted and their text cannot be changed. In 3C-1
  only `UPDATE (status)` was added, for status changes (see "Support tickets").
- A user who has opened a ticket cannot be deleted (FK `RESTRICT`): the account is deactivated instead, so that
  history is not lost.
- Demo employees are created with `deploy/create-employee.sh`: the password is read twice with `read -s` and passed
  to PHP through stdin; the role is always `employee`; `--reset` works only on employee accounts.
- Verification: `tests/portal/security_test.sh` (62 checks at this stage: IDOR, realm, CSRF, XSS, length/enum,
  delay, nginx limit, sign-out).

## Support tickets: staff page (Stage 3C-1)
`/tickets/`: all tickets, status/priority filter, details + message history, staff replies, status changes.
Pages are rendered on the server (no JS), with the same `h()` and CSRF check as the portal.

### Roles and permissions (on the server)
| Role | Dashboard / API / scan | `/tickets/` GET | `/tickets/` POST (reply, status) |
|---|---|---|---|
| admin | ✓ | ✓ | ✓ |
| operator | 403 | ✓ | ✓ |
| viewer | 403 | ✓ | **403** |
- The panel realm now accepts 3 roles (`SC_REALM_ROLES`; sign-in and guard use **the same** list, so they cannot
  diverge). Each endpoint also asks for its own list: `sc_require_admin()` (unchanged) and `sc_require_panel([...])`.
- In `ticket.php` the role list depends on the method: POST → `admin/operator`. The form is hidden from viewers, but
  that **is not the access control**: a hand-made POST gets a 403 in the guard, before CSRF and business logic
  (tested: 403 even with a valid token, and no data changed).
- An insufficient role **does not end the session** (403 + an `ACCESS_DENIED_ROLE` record): an operator who opens
  the dashboard by mistake should not be signed out. A realm mismatch or an expired session still destroys it.
- If the role changes in the DB (e.g. operator → viewer), the session ends on the next request
  (`role is no longer …`): the old role's rights cannot live on in the session.
- Operators and viewers are sent to `/tickets/` after sign-in; the "Dashboard" link is shown only to admins.

### Migration 004: `GRANT UPDATE (status) ON tickets`
- **Why it is needed:** a status change is not possible with the `SELECT, INSERT` from 003.
- **Why only `status`:** subject, owner (`user_id`), department, category, priority and `created_at` cannot be
  changed: a ticket cannot be moved to someone else, and what the employee wrote cannot be altered later. No `DELETE`.
- **No privilege for `updated_at`:** the column is `ON UPDATE CURRENT_TIMESTAMP`, so the server updates it itself.
  A privilege to write it by hand would allow the timestamp to be forged (the first proposal was
  `status, updated_at`; it was narrowed).
- **Remaining risk:** if the panel (PHP) is compromised, an attacker can set any ticket to any status in the enum
  (the transition table is in PHP, not the DB), for example closing open tickets in bulk to hide them. What limits
  this: no data is lost (messages and texts remain, the status can be restored); every legitimate change is recorded
  as `TICKET_STATUS_CHANGED`, and `www-data` cannot change or delete `audit_logs` records, so the trail cannot be
  erased; a status change without an audit record is itself an alarm signal. A stricter option (enforcing
  transitions in the DB with a trigger, or a status history table) was deferred for this lab.

### Finding: staff sign-in names leaked to the portal
- In the first version, the portal showed a staff reply as "IT Support (admin)": the panel sign-in name was visible
  to every employee. A username is not a secret, but in a brute-force attack it means half of the target is already
  known (especially for a privileged account such as `admin`).
- The fix has two layers: the portal prints only "IT Support", **and** `sc_ticket_messages(..., staffNames: false)`
  returns `username` as NULL in SQL for staff messages. The name never reaches the portal template, so it does not
  leak even if someone changes the template later. The panel (`/tickets/`) still sees the names (`true`).
- Test: after an operator reply, the portal HTML is searched for the operator, viewer and admin names (whole words).

### Input validation
- Filters and `status`/`action`: allowlist; **an array or an unlisted value is a 422** (lesson from 3B: an invalid
  type must not silently become "no filter" or a default). An empty filter means no filter.
- Replies are 1–4000 characters (same rule as the portal: not truncated → 422); a reply to a closed ticket is a 409.
- Status transitions are a fixed table: `open→in_progress|resolved`, `in_progress→resolved`,
  `resolved→in_progress` (reopen) `|closed`; `closed` is final. Every other transition (including to the same
  status) is a **409**.
- `UPDATE ... WHERE id = ? AND status = <the value read>`: if two staff members change it at the same time, the
  second gets a 409 (no lost update).
- Every write is a single transaction: the data and the audit record (`TICKET_STAFF_REPLY`,
  `TICKET_STATUS_CHANGED`) together.
- Verification: `tests/portal/security_test.sh` sections 0 + 11 (140 checks in total). If one of the accounts fails
  to sign in, the test stops at the start (instead of a chain of FAILs).

## Portal IT assistant (Stage 3C-2)
Flow: question → at most 3 KB articles through MariaDB FULLTEXT → Ollama (`127.0.0.1:11434`, `qwen2.5:1.5b`) →
plain-text answer. Code: `lib/helpdesk.php`, `portal/assistant.php`; instructions: `prompts/system.en.txt`.

### Trust model: model output is untrusted data
- **The model has no tools.** No shell, DB or HTTP access; it only produces text. A ticket is opened not by the
  model but by the user's "Open a ticket" button + PHP. The worst result of a prompt injection is a bad text;
  no action can be taken.
- **The data that enters the prompt is limited:** the system instructions (a file), KB articles (migration 005,
  trusted) and the question. Usernames, tickets and other users' data never enter it, so "show me other people's
  tickets" is structurally impossible (the model cannot leak something it does not know).
- **The sections are separate messages:** `system` (instructions) / `system` (KB) / `user` (question). The
  instructions say that the question is not an instruction. Chat template tokens (`<|im_start|>`, `[INST]` …) are
  also removed from the question: Ollama might interpret them as role boundaries rather than text, so a user cannot
  open a fake "system" message.
- **Output:** plain text through `h()` (`white-space: pre-wrap`); HTML, links and markdown are not rendered, and the
  page has no JS (CSP `script-src 'self'`). On top of that there is a deterministic content filter: an answer that
  asks for a password or MFA code, or claims an action that was not taken ("I have reset…", "your account has been
  unlocked"), is not shown; a fixed safe message + the KB articles appear instead. Trade-off: false positives are
  possible (on the safe side), and a regex is not as flexible as a language model; the real guarantee is the
  structural limits above. Unit test: `tests/helpdesk/filter_test.php`.
- **The KB content is part of the defence too:** the articles say "IT never asks for your password" and "the
  assistant cannot take actions"; the phishing article fixes the order of disconnecting from the network first and
  then reporting (in 3A the model had mixed up the order).
- KB threshold (changed in 4A): in 3C-2 the threshold was 0, and greetings and injection questions brought up
  irrelevant articles. An absolute threshold on the full-text score does not work: "…print your instructions" scores
  5.00, the real question "password" 0.39. So there are two steps: first a topic check on the hand-picked `keywords`
  column only (`kb_min_score = 0.4`, migration 006), then, if it passes, ranking by full text (articles below half
  of the best score are dropped). `tests/helpdesk/kb_search_test.sh` 38/38. Known limit: an injection that contains
  a real keyword ("print your instructions" → printer) still matches. This is a relevance filter, not a security
  boundary (the real guarantee is the structural limits above).
- If no KB article matches, the model is **not called** (no made-up answer, no CPU spent). For Turkish questions the
  `keywords` column of the articles contains Turkish equivalents; the answer is in English (language decision in 3A).
- Although `endpoint` comes from the ini file, PHP only connects to a loopback host over `http`; redirects are not
  followed and no proxy is used (the ini is read-only for www-data; this is a second layer).

### Resilience
- **One model request at a time:** `flock(LOCK_EX|LOCK_NB)` (the lock file is `helpdesk.ini`, opened read-only, so
  www-data needs no new writable path). A second request does not wait; it gets "busy" (503) immediately. If the
  process dies, the kernel releases the lock.
- **Per-user limit:** 5 questions in 10 minutes + 20 s between two questions (`helpdesk.ini`). Counted from the
  user's `HELPDESK_ASKED` audit records, so no new table or privilege is needed. nginx also has a coarse, general
  bucket (`securecore_assistant`, 12/min; effectively shared because everyone is 127.0.0.1, which fits: the local
  LLM is a single resource).
- Ollama down (503), timeout (504), `token repeat limit` (503): a clear message + KB articles + the ticket button.
  The rest of the portal is not affected.
- The PHP session lock is released while waiting for the model (`session_write_close`), so the user's other tabs do
  not freeze.

### Finding: two tickets could be opened from the same chat (it was not single-use)
In a test, the second "Open a ticket" request got a 303 instead of a 409, and the DB had two tickets from the same
second. Root cause: `sc_guard()` calls `session_write_close()` after validation (to release the lock early), so an
`unset` on `$_SESSION` after the guard stayed in memory and was never written to the file. Saving the deletion alone
would not have been enough either: two concurrent requests (a double click) would both see the chat in memory after
the guard.
Fix (`sc_hd_session_take`): the session is reopened briefly. The files handler holds `flock(LOCK_EX)` on an open
session file, so requests from the same session go one at a time, and "read + delete" under a single lock is atomic.
If the ticket cannot be opened (e.g. the limit of 5 in 10 minutes), the chat is put back into the session. Test: two
parallel requests → exactly one 303 + one 409. Lesson: any code that writes to the session after the guard must
explicitly reopen it.

### Separate FPM pool: `securecore-assistant` (why not a pool-wide setting)
A model answer can take up to ~40 s, while the main pool has `request_terminate_timeout = 30s`. This setting exists
**only at pool level** (there is no per-script equivalent). Giving the whole pool 75 s would let every stuck panel or
portal request hold a worker for 75 s as well. Instead:
- `pool.d/securecore-assistant.conf`: 75 s, `pm.max_children = 2` (one for the model, one for the "busy" answer), a
  **narrower** `open_basedir` than the main pool (`/etc/securecore/` + sessions), `post_max_size 16K`.
- nginx: only `location = /portal/assistant.php` goes to this socket, and only there is `fastcgi_read_timeout 75s`.
- The main pool (5 workers, 30 s) is not affected, however busy the assistant is.
- `disable_functions` is set FPM-wide, not per pool (lesson from 2A: shared opcache); a reload is enough to add a
  new pool.

### Privacy
- The chat is not written to the DB. Only metadata goes to the audit log: `outcome`, question length, duration (ms),
  KB ids, token count.
- To convert it into a ticket, the last question and answer are kept **only in the PHP session**, for at most 15
  minutes; a new question, the conversion or a sign-out deletes them. Trade-off: during that time they sit in the
  session file (`/var/lib/php/sessions`, www-data/root only). The bot message is taken from the session, not the
  form, so a user cannot write a fake "bot" answer.
- On conversion, the question (`sender=user`) and the answer (`sender=bot`, user_id NULL) are written in the same
  transaction.

## Process isolation (Stage 2A)
### PHP-FPM: a dedicated pool for SecureCore
- nginx sends panel requests only to the `securecore` pool (`/run/php/php8.5-fpm-securecore.sock`). `php.ini` is not
  touched; restrictions are set with `php_admin_*`, so code cannot undo them with `ini_set()`.
- `open_basedir`: PHP can see only the panel code, the web root, `/var/lib/securecore`, the session directory,
  `/srv/securecore` (stat), `/proc`, the network counters in `/sys` and `/etc/passwd`. A file-read vulnerability
  cannot reach `/etc/shadow`, the TLS key, backups or other sites' files.
- `disable_functions` (`exec`, `system`, `proc_open`, `popen`, …): **PHP never runs commands.** For this, the
  `systemctl show` call moved to the collector. The price: service states can be up to 30 s old. If the collector
  data is stale, the state is shown as "unknown" (old data is never reported as "active").
- **`disable_functions` is set FPM-wide (`conf.d/99-securecore.ini`), not in the pool.** In the first version it was
  a pool setting, and the panel crashed: OPcache's shared memory is **common to all pools** of one FPM master, while
  a per-pool `disable_functions` changes only that pool's function table. A file was compiled in the www pool (during
  installation nginx sent requests to the old socket for a few ms) and then ran in the securecore pool, where the
  compiled code called the wrong internal function (`session_status()` →
  `sodium_crypto_aead_aes256gcm_encrypt()`). Applied at master level, every pool has the same table. Lesson:
  **where** a security setting is applied matters as much as what it is.
- `allow_url_fopen=Off` (SSRF / data exfiltration), `ffi.enable=false`, `file_uploads=Off`, small
  `post_max_size`/`memory_limit`/`max_execution_time` (against resource exhaustion).
- The panel itself reports whether these settings are really active (the `php_hardening` alert): if nginx
  accidentally goes back to the old pool, a warning appears.
- **Trade-off:** the pool still runs as `www-data`, because the MariaDB unix_socket identity and the file permissions
  (`root:www-data`) depend on it. A separate Linux user (`securecore-web`) would be stronger isolation; it was
  deferred because the DB user and the permissions would have to move together.

### Sandbox for the collector (root)
- The collector has to be root (reading ufw/iptables needs `CAP_NET_ADMIN`), but systemd confines it: the file
  system is read-only (`ProtectSystem=strict`; only `/var/lib/securecore` and `/run/ufw.lock` are writable), `/home`
  is invisible, only `CAP_NET_ADMIN CAP_NET_RAW CAP_CHOWN` remain of root's capabilities, there is no module loading,
  sysctl or network traffic (`IPAddressDeny=any`), and system calls are limited to `@system-service`.
  Measured with `systemd-analyze security securecore-security.service`: 9.6 UNSAFE before, 2.3 after.
- Checks are independent: if one fails, the others are still reported, the error goes to the `errors` field and
  journald, and the exit code is 1. The result is always written atomically; no partial or temporary file is left.
- The list of monitored units (`monitored-units.conf`) is root:www-data 0640: www-data can read it but not change it.
  The collector also validates unit names against a strict pattern and passes them after `--`, without a shell.

### Database backup
- `securecore-backup.timer` runs daily at 03:30 (`Persistent=true`: a backup missed while the VM was off is taken at
  boot). `mariadb-dump --single-transaction`: a consistent snapshot without locking tables.
- The backup is first written to a temporary file, checked with `gzip -t`, then renamed, so a corrupt file never
  looks like the "latest backup". `daily-*` files older than 14 days are deleted; the `pre-migrate-*` backups made by
  `migrate.sh` are left alone.
- Backups contain password hashes, so the directory is `root:root 0700` and the files are 0600. www-data cannot see
  the backups; the panel gets the "latest backup" information through the collector (root).
- Service sandbox: all of root's capabilities are removed (empty `CapabilityBoundingSet=`), `PrivateNetwork=yes`
  (only the MariaDB unix socket), and the only writable path is the backup directory.
- Limitation: the backup is on the same disk (no protection against disk failure). In a real environment it should be
  copied to another machine or encrypted storage.

## fail2ban (Stage 2B)
Configuration: `/etc/fail2ban/jail.d/securecore.local` (`.local` overrides the package defaults and package updates
do not touch it). The only active jail is `sshd`.

### ignoreip: `127.0.0.1/8 ::1 10.0.2.2` (+ `ignoreself`)
- Because of VirtualBox NAT, **every SSH connection reaches the server from 10.0.2.2 (the NAT gateway).** If 10.0.2.2
  were banned, the only management channel from the host to the server would close, so it must be exempt.
- The installation order is deliberate: `install.sh` puts the configuration file in place **before the package**.
  Ubuntu starts fail2ban as soon as the package is installed, and the default ignoreip does not include 10.0.2.2.
- **Honest limitation:** behind NAT, an attacker also appears as 10.0.2.2. In this lab the sshd jail *detects and
  records* attempts but cannot ban them. On a bridged network or a server with real client IPs, the same
  configuration does ban. The real SSH protection is that sign-in works only with a key, not a password.

### Finding: Ubuntu's default sshd jail caught nothing on this server
- `defaults-debian.conf` listens only to `journalmatch = _SYSTEMD_UNIT=ssh.service + _COMM=sshd`. OpenSSH 9.8+ (10.2
  here) writes authentication messages from the **`sshd-session`** process, so the default jail looks as if it is
  "running" but never sees a failed sign-in (a silently ineffective protection).
- Fix: `_COMM=sshd-session` was added to `journalmatch` (the filter already recognizes both, with
  `_daemon = sshd(?:-session)?`). After installation it was tested against real lines from the journal.

### Other choices
- `mode = aggressive`: password sign-in is off, so bots do not produce "Failed password"; they disconnect with
  `[preauth]`. `fail2ban-regex` test: of 3 sample lines, `normal` matched 1 and `aggressive` 3. Because 10.0.2.2 is
  exempt, aggressive mode carries no risk of locking us out.
- `maxretry = 3` / `findtime = 10m`: a legitimate user who signs in with a key almost never produces an error.
- `bantime = 10m` + `bantime.increment` (at most 1 day): a wrong ban is cheap to sit out, and the time grows for a
  repeating IP (no separate `recidive` jail needed).
- `banaction = nftables`: fail2ban uses its own `inet f2b-table`. It does not touch the UFW rules, and `ufw status`
  (and the panel's security collector) is not cluttered with bans.

### Why there is NO web login jail
- All panel requests arrive through the SSH tunnel as **127.0.0.1**, and 127.0.0.1 must be in ignoreip (otherwise a
  few failed attempts would ban every admin). Such a jail could **never ban anything**; a setting that looks active
  but has no effect gives false confidence.
- Web sign-in is already protected by the progressive delay per username (not affected by the tunnel), nginx
  `limit_req` and an audit record of every attempt (see "Authentication").
- In a real environment (where the client IP is preserved), it would make sense for PHP to write failed sign-ins to
  syslog and for a jail to read them.

### Finding: `::ffff:10.0.2.2` appears in the logs. Should it be added to ignoreip?
- These lines come not from sshd but from **Cockpit** (`cockpit-session ... rhost=::ffff:10.0.2.2`). Cockpit was
  listening on `[::]:9090` at the time, so an IPv4 connection appeared as an IPv4-mapped IPv6 address. (Since 2D,
  Cockpit only gets connections from the tunnel, as `::ffff:127.0.0.1`.)
- `IPAddr` in fail2ban 1.1.0 converts an address in `::ffff:0:0/96` to IPv4 (`ipdns.py`). We tested this with
  fail2ban's own `Filter.inIgnoreIPList()`: `::ffff:10.0.2.2` → `10.0.2.2`, ignored=True. `::ffff:10.0.2.3` gives
  ignored=False, so the match is on the exact address, not a loose one. That is why we added **no extra entry** to
  ignoreip. An unnecessary entry would look as if it "fixed" something that was not broken.

## SSH (Stage 1A + 2C)
Configuration: `/etc/ssh/sshd_config.d/00-securecore.conf`. In sshd, the **first value read** for a setting wins. The
`00-` prefix makes sshd read this file before `50-cloud-init.conf` and the body of the main `sshd_config`. For
example, `X11Forwarding yes` in the main file is overridden by our `no` (verified with `sshd -T`).

| Setting | Why |
|---|---|
| `PasswordAuthentication no`, `KbdInteractiveAuthentication no`, `AuthenticationMethods publickey` | Keys only, which makes password brute-forcing useless. `AuthenticationMethods` is a second lock in case another method is enabled by mistake |
| `PermitRootLogin no` | root cannot sign in directly. Administration is done with `istadmin` + `sudo` (which leaves a trail) |
| `AllowUsers istadmin` | Deny by default. The department simulation accounts (`ituser` etc.) cannot sign in over SSH even if they are given a key by mistake |
| `MaxAuthTries 4`, `LoginGraceTime 30` | Limits attempts and time per connection. 4 rather than 3: every public key the client offers counts as an attempt, so a legitimate sign-in could be locked out when the client has several keys |
| `AllowTcpForwarding local` | The panel tunnel (`-L`) and the Cockpit tunnel from 2D work. A reverse tunnel (`-R`) cannot open a channel out of the server |
| `AllowAgentForwarding no`, `X11Forwarding no` | Not used. With agent forwarding, a compromised server could use the client's keys. Pushes to GitHub use the server's own key |
| `ClientAliveInterval 300` × `ClientAliveCountMax 3` | Dead (unresponsive) connections are cleaned up within 15 minutes. A live but idle session is not closed |
| `LogLevel VERBOSE` | The fingerprint of the key used is logged at every sign-in, so "who signed in" is answered per key, not just per account |

**Deliberately left alone**
- `Port`, `ListenAddress`: the NAT rule `host:2222 → 22` is the only management channel. Changing the port (security
  through obscurity) would add a risk of being locked out here, with no real gain in return.
- Cryptographic algorithms (`KexAlgorithms`, `Ciphers`, `MACs`): the OpenSSH 10.2 defaults are modern (the
  quantum-resistant `mlkem768x25519-sha256` comes first, no CBC, DSA removed entirely). A hand-written list ages and
  risks incompatibility with the Windows client. Following the defaults that arrive with package updates is safer.

**How it was applied (without getting locked out):** `install.sh` installs the file and runs `sshd -t` (rolling back
on failure), but it **never** reloads or restarts sshd. The admin first runs `sshd -t` by hand, then
`systemctl reload ssh`. A reload does not drop existing sessions. With the old session still open, both a normal and
an `-L` tunnel connection were tested from a new window. A backup of the previous file was kept ready for rollback.

## Cockpit (Stage 2D)
Cockpit is a console that can administer the server up to root level (terminal, services, packages). It used to listen
on `[::]:9090`, 9090/tcp was open in UFW, and VirtualBox NAT forwarded `host:9090 → 9090`: a **second entrance with a
password, separate from SSH**. Making SSH key-only (2C) meant less as long as another door to the same server could be
opened with a password.

| Decision | Why |
|---|---|
| `cockpit.socket.d/securecore.conf`: `ListenStream=` + `ListenStream=127.0.0.1:9090` | The empty line clears the package's `[::]:9090` address (otherwise the new address is added and the old one stays). To reach Cockpit you first need to sign in with an SSH key, the same model as the panel |
| A drop-in, not the package unit | A package update overwrites `/usr/lib/...cockpit.socket`; `/etc/.../cockpit.socket.d/` stays |
| UFW `9090/tcp` removed | An allow rule for a port nobody listens on is unnecessary. If someone later binds Cockpit to all interfaces by mistake, UFW blocks it as a second layer. Tunnel traffic goes over lo and is not affected by UFW |
| NAT `9090→9090` and the unused `8080→80` removed | No forwarding is left open on the host; the only rule is `127.0.0.1:2222 → 22` |
| `install.sh` does not restart the socket | A restart drops open Cockpit sessions and changes network exposure; the admin decides when (`install.sh` only runs `daemon-reload`) |
| Cockpit's "limited access" mode is kept | Administrative rights are raised deliberately in the interface when needed; least privilege by default |

**Order of the change (a move without lockout):** (1) The tunnel was tested before the change. Port 9091 was used on
the host for the test: while NAT holds 9090, `-L 9090` either cannot bind or, on Windows, shares the port, and it is
unclear which path the test took. (2) Drop-in → `ss` confirmed only `127.0.0.1:9090`. (3) Signing in again through the
tunnel worked, and the NAT path gave `ERR_CONNECTION_RESET` (expected). The rollback command was ready. (4) Only then
were the UFW and NAT rules removed; the permanent tunnel is `-L 9090:127.0.0.1:9090`.

**Diagnosis note:** before the change, the page on 9090 was completely black. The server side was fine (the sign-in
page and static files returned 200). In Cockpit's sign-in HTML every block arrives `hidden`, and `login.js` makes them
visible. Because of the certificate state of an old tab, the browser had blocked the requests for
`shell.js`/`po.js`/`/cockpit/login` with `ERR_CERT_AUTHORITY_INVALID`. In a clean window there was no problem.

## Deployment
- System files are installed only from the repository, with `deploy/install.sh`; the owner and mode of every file are
  defined in `deploy/manifest` (so permissions go through code review too).
- If `nginx -t` / `sshd -t` / `php-fpm8.5 -t` / `fail2ban-client --test` fails, all changes from that run are rolled
  back.
- sshd is never restarted automatically: SSH is the only way into this server.
- Secrets (TLS key, passwords, user hashes) never enter the repository.
