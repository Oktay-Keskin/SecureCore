# Screenshots

Take these after `sudo deploy/demo-reset.sh`, so only demo data is visible. Check each image for
real names, addresses and browser bookmarks before committing it.

| File | Page | Signed in as |
|---|---|---|
| `dashboard.png` | `/` | admin |
| `security.png` | `/#security` | admin |
| `tickets.png` | `/tickets/` | operator |
| `ticket-assistant.png` | `/portal/`, the ticket created from the assistant | employee |
| `portal.png` | `/portal/` | employee |
| `assistant.png` | `/portal/assistant.php` with an answer | employee |

The main `README.md` shows these files. After replacing one, shrink it without quality loss:
`optipng -o5 docs/screenshots/<file>.png`
