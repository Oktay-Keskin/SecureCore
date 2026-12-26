# SecureCore

A server monitoring and security panel with an IT help desk, running on a single hardened Ubuntu server.
It simulates a small company's IT environment: departments, employees, support staff and administrators.

I built it as an internship portfolio project. The goal is less the feature list than the reasoning: every
security decision has a written reason and a stated trade-off in [SECURITY.md](SECURITY.md)
([Turkish version](SECURITY.tr.md)).

Current version: see [`VERSION`](rootfs/etc/securecore/VERSION). Both sign-in pages and the panel read this file.

## Architecture

**Request path.** Only port 22 is reachable from outside; everything else listens on loopback.

```mermaid
flowchart TB
    B["Browser on the Windows host"]
    T["SSH client<br/>tunnels 8443 and 9090"]

    subgraph vm["Ubuntu Server VM"]
        SSH["sshd :22<br/>keys only"]
        N["nginx<br/>127.0.0.1:443"]
        C["Cockpit<br/>127.0.0.1:9090"]
        P1["PHP-FPM pool: securecore<br/>panel, tickets, portal"]
        P2["PHP-FPM pool: assistant<br/>/portal/assistant.php"]
        DB[("MariaDB<br/>unix socket, no password")]
        O["Ollama<br/>127.0.0.1:11434<br/>no outbound network"]
    end

    B --> T
    T -->|"NAT 2222 to 22"| SSH
    SSH --> N
    SSH --> C
    N --> P1
    N --> P2
    P1 --> DB
    P2 --> DB
    P2 --> O
```

**Background jobs.** These run as root in systemd sandboxes, apart from the web process (`www-data`).

```mermaid
flowchart TB
    P["Panel (www-data)<br/>admin asks for a scan"]
    R["Empty request file"]
    S["securecore-scan.path"]
    TM["Timer<br/>every 30 s"]
    COL["Security collector (root)"]
    J["security.json"]
    V["Panel (www-data)<br/>shows the status"]

    BT["Timer<br/>daily, 03:30"]
    BK["Database backup (root)"]
    F["Compressed dumps<br/>kept for 14 days"]

    P -->|"creates"| R
    R -->|"is noticed by"| S
    S --> COL
    TM --> COL
    COL -->|"writes"| J
    J -->|"read only"| V

    BT --> BK
    BK --> F
```

fail2ban watches the sshd log separately and does not touch the panel.

The web process never runs anything as root. A root collector writes a JSON file that PHP reads. When an admin
asks for a scan, PHP only drops a request file and systemd starts the collector.

## Features

- **Panel (`/`, admin):** CPU, memory, disk and network; status of 11 systemd units; security findings;
  user and department checks against the real Linux accounts and folder permissions; filterable audit log.
- **Tickets (`/tickets/`, admin, operator, viewer):** filters, staff replies and enforced status transitions.
  Viewers are read-only.
- **Employee portal (`/portal/`):** employees open and follow their own tickets, in a session separate from the panel.
- **IT assistant (`/portal/assistant.php`):** finds matching help articles with SQL full-text search, then a local
  model (`qwen2.5:1.5b`, CPU only) writes the answer. One click turns the conversation into a ticket. If no article
  matches the topic, the model is not called.
- **Operations:** idempotent deployment with a dry run and rollback, numbered migrations, daily backups.

## Screenshots

Demo data only.

| | |
|---|---|
| **Dashboard**<br>[![Dashboard](docs/screenshots/dashboard.png)](docs/screenshots/dashboard.png) | **Security findings**<br>[![Security findings](docs/screenshots/security.png)](docs/screenshots/security.png) |
| **Ticket list (IT staff)**<br>[![Ticket list (IT staff)](docs/screenshots/tickets.png)](docs/screenshots/tickets.png) | **Ticket created from the assistant (#19) in the staff list**<br>[![Ticket created from the assistant (#19) in the staff list](docs/screenshots/ticket-assistant.png)](docs/screenshots/ticket-assistant.png) |
| **Employee portal**<br>[![Employee portal](docs/screenshots/portal.png)](docs/screenshots/portal.png) | **IT assistant**<br>[![IT assistant](docs/screenshots/assistant.png)](docs/screenshots/assistant.png) |

## Security design

| Area | Decision |
|---|---|
| Exposure | Only SSH is reachable. The panel and Cockpit listen on loopback and are used through an SSH tunnel. |
| Sign-in | Progressive delay per username instead of a lockout, so an attacker cannot lock the admin out. Blocking by IP would not help: every tunnelled request comes from 127.0.0.1. |
| Authorization | One guard for every page re-checks account, role and password change on each request. Another employee's ticket returns the same 404 as a missing one. |
| Database | No password to leak: `www-data` signs in through the unix socket and has only the grants it needs. It cannot delete tickets or change audit records. |
| PHP | Code lives outside the web root, `exec` functions are disabled and `open_basedir` limits file access. |
| AI assistant | The model has no tools and never sees other users' data. Its output is untrusted: filtered, then shown as escaped plain text. |
| Services | The collector, backup and Ollama run in systemd sandboxes. Ollama cannot open outbound connections. |

Reasons, trade-offs and known limits: [SECURITY.md](SECURITY.md) (Turkish: [SECURITY.tr.md](SECURITY.tr.md)).

### Demo data and the audit log

`deploy/demo-reset.sh` replaces **all** tickets with nine fictional ones, after a backup and a typed confirmation.
It does not clear `audit_logs`. An audit log is only useful if nobody can quietly rewrite it, so it is append-only,
and that includes the demo. The script *adds* one `DEMO_RESET` row, so the bulk delete itself leaves a trace. Ticket
numbers are not reset either: an old entry about "Ticket #10" must never point to a different ticket. As a result,
the log shows activity for tickets that no longer exist.

## Tests

298 checks in five suites. There are no npm or Composer dependencies.

| Suite | Checks | Needs | Command |
|---|---|---|---|
| Panel frontend | 43 | Node.js | `node --test tests/frontend/*.test.mjs` |
| Assistant output filter | 23 | PHP | `php tests/helpdesk/filter_test.php` |
| Help article search | 38 | PHP, MariaDB binaries (starts a temporary instance) | `tests/helpdesk/kb_search_test.sh` |
| Portal and ticket security | 140 | Installed system, five accounts | `tests/portal/security_test.sh <employeeA> <employeeB> <admin> <operator> <viewer>` |
| Assistant end to end | 54 | Installed system, two employees, Ollama | `tests/helpdesk/assistant_test.sh <employeeA> <employeeB>` |

The last two ask for passwords without echoing them. They cover access to other users' tickets, role separation,
CSRF, XSS, rate limits, prompt injection and double submission. They also create tickets, so run `demo-reset.sh`
afterwards.

## Installation

Written for a fresh Ubuntu Server VM with PHP 8.5 packages. Script messages are in Turkish.

> **Risk of locking yourself out:** the SSH configuration allows keys only, and only for the user `istadmin`. Before
> installing, change `AllowUsers` in `rootfs/etc/ssh/sshd_config.d/00-securecore.conf` to your user and make sure key
> sign-in works. If you do not use VirtualBox NAT, also review `ignoreip` in
> `rootfs/etc/fail2ban/jail.d/securecore.local`.

```bash
# 1. Groups, folders, database and TLS certificate (lists missing packages)
sudo deploy/provision.sh --dry-run
sudo deploy/provision.sh

# 2. Ollama binary (pinned version, checksum verified)
sudo deploy/install-ollama.sh

# 3. Database migrations, then files and services
sudo deploy/migrate.sh
sudo deploy/install.sh --dry-run
sudo deploy/install.sh
sudo apt install fail2ban        # after install.sh, so it starts with the right configuration

# 4. Download the model: allow network access temporarily, then remove it again
sudo systemctl set-property --runtime ollama.service IPAddressDeny=
ollama pull qwen2.5:1.5b
sudo rm -r /run/systemd/system.control/ollama.service.d
sudo systemctl daemon-reload && sudo systemctl restart ollama

# 5. Accounts (passwords are typed, never passed as arguments)
sudo deploy/create-admin.sh admin
sudo deploy/create-admin.sh --role operator itsupport
sudo deploy/create-admin.sh --role viewer auditor
sudo deploy/create-employee.sh alice it
sudo deploy/create-employee.sh bob hr

# 6. Optional: demo tickets
sudo deploy/demo-reset.sh
```

`install.sh` checks the SSH configuration but never reloads sshd. To apply it, keep your session open, run
`sudo systemctl reload ssh` and test a second connection. The scripts do not change the firewall: allow 22/tcp in UFW
before you enable it.

Open the tunnel from the host (VirtualBox NAT forwards host port 2222 to 22):

```bash
ssh -p 2222 -L 8443:127.0.0.1:443 -L 9090:127.0.0.1:9090 <user>@127.0.0.1
```

- Panel: <https://127.0.0.1:8443/>
- Employee portal: <https://127.0.0.1:8443/portal/>
- Cockpit: <https://127.0.0.1:9090/>

## Repository layout

| Path | Content |
|---|---|
| `rootfs/` | Mirror of the real system paths (`rootfs/etc/x` is installed to `/etc/x`) |
| `deploy/` | Installation, migration, account and demo scripts; `manifest` sets owner and mode for every file |
| `database/` | Schema, seed data, migrations and demo tickets |
| `tests/` | Test suites |
| `docs/` | Measurements (Turkish) and screenshots |

## Lab limitations & next steps

- **Self-signed certificate:** browsers show a warning. Next: an internal CA or a real domain with ACME.
- **Single VM:** web, database and model share one machine, and backups stay on the same disk. Next: a separate
  database host and encrypted off-site backups.
- **No CI:** tests are run by hand. Next: the three suites that need no installed system in GitHub Actions, then the
  end-to-end suites on a disposable VM.
- **VirtualBox NAT:** every SSH connection appears to come from 10.0.2.2, which must be exempt from bans. fail2ban
  therefore detects attacks here but cannot block them. On a network with real client addresses it would.
- **Small model:** a 1.5B model on two CPU cores answers one question at a time, in English only, and can be wrong.
- **No MFA in the panel:** access relies on the SSH key and then a password. Next: TOTP for staff accounts.

## How this was built

I used [Claude Code](https://claude.com/claude-code) as an assistant during development, including for writing code,
tests and documentation. The design, review and testing decisions are mine: I approved each stage before it was
built, ran the changes on the server myself and tested them there.

## License

[MIT](LICENSE)
