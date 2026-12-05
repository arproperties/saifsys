# Deploy: Ledgerly finance door (saifsys)

Branch `feature/ledgerly-finance-door`. Read-only: nothing here writes to the database.
Bundle: `ledgerly-finance-door.zip` (same folder as this file).

## Files in the zip (paths are relative to the saifsys root = `public_html/sys/`)
- `api/jarvis/v1/index.php` (changed: second key, Ledgerly limited to module=finance)
- `api/jarvis/v1/modules/finance.php` (new)
- `tests/finance_api_test.php` (new; optional on the server, it is for local testing)

## Steps
1. **Make a key.** 40 random hex characters, e.g. in PowerShell:
   `-join ((1..20) | % { '{0:x2}' -f (Get-Random -Max 256) })`
2. **Add it to the server config first.** In `public_html/sys/includes/config.php` add one line:
   `define('LEDGERLY_API_KEY', '<the key>');`
   Leave `JARVIS_API_KEY` as it is. (Until this line exists, the Ledgerly key simply never matches.)
3. **Back up** the current `public_html/sys/api/jarvis/v1/index.php` (download a copy).
4. **Upload** `api/jarvis/v1/index.php` and `api/jarvis/v1/modules/finance.php` to the same paths under
   `public_html/sys/`. Skip `tests/` unless wanted.
5. **Test** (replace `<key>`):
   - `curl -H "X-Ledgerly-Key: <key>" "https://saifholdinggroup.com/sys/api/jarvis/v1/index.php?action=health"`
     → `{"ok":true,"version":"v1","modules":["finance"]}`
   - `curl -H "X-Ledgerly-Key: <key>" "https://saifholdinggroup.com/sys/api/jarvis/v1/index.php?module=finance&action=leases&company=2&from=2026-01-01&limit=5"`
     → `ok: true`, a `total`, and 5 leases
   - `curl -H "X-Ledgerly-Key: <key>" "https://saifholdinggroup.com/sys/api/jarvis/v1/index.php?module=ars&action=checkouts"`
     → 403 (the Ledgerly key cannot read other modules)
   - Check Jarvis still works (its health call with `X-Jarvis-Key`).
6. **Give Ledgerly the key:** in Ledgerly's `.env` set
   `SAIFSYS_URL=https://saifholdinggroup.com/sys` and `SAIFSYS_LEDGERLY_KEY=<the key>`.

## Roll back
Upload the backed-up `index.php` and delete `modules/finance.php`. The config line can stay (unused).
