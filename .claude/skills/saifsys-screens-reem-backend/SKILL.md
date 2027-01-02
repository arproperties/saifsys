---
name: saifsys-screens-reem-backend
description: Build a new saifsys module (a launcher tile) - either screens only with the data and rules kept in the Reem app (~/Sites/jarvis), or saifsys's own data that links to Reem. Use whenever the user asks for a new module, page or feature in saifsys, says "saifsys is frontend only", "my backend is in Reem", "same as building inventory", "link it with Reem", "show on launcher", or pastes a spec that asks for new saifsys tables or an api/jarvis/v1 module. Covers checking Reem first, the door Reem opens for saifsys, the launcher and role tick, the look (Ocean construction design system), testing both sides on this Mac, and putting it live (PR, merge, Hostinger upload, phpMyAdmin SQL).
---

# A new saifsys module, and how it meets Reem

The user's rule (2026-10-03, Building Inventory): "saifsys I want to use as frontend
layer only, because my backend + AI is already built in the Reem application." One
list, kept in one place. Worked examples:

- **Screens only, Reem keeps everything:** Building Inventory (`modules/building_inventory/`,
  Reem `server/inventory.js`).
- **saifsys keeps its own data, and links to Reem:** Daily Work Schedule. Its workers are
  HR employees, which live in saifsys, so its tables are `ws_*` here; only the project
  manpower plan goes to Reem (`server/projects.js` `savePlan`/`planOf`).
- **Its own small app on a subdomain, opened from the launcher:** the Work Schedule again,
  since 2027-01-02 (`~/Sites/work-schedule`, schedule.saifholdinggroup.com). The user: "global
  styling disturb my style ... i want like independent small app". saifsys keeps only the
  tile: `modules/work_schedule/index.php` checks login + role tick and redirects with a
  one-minute, one-use signed pass (HMAC, key in the git-ignored `app_link.php`); the app's
  `sso.php` checks it and starts its own session. Same database, no copy of staff. Offer this
  shape when a module needs its own look.

He wants short, plain answers, one point at a time, and a plan before any big change.

## 1. Read Reem before writing anything

`grep -ril <word> ~/Sites/jarvis/server` for the feature and its neighbours (for a
labour schedule, also look for manpower, projects, staff). Decide which case it is:

- **Reem has it** (tables in `server/db.js`, a router in `server/<name>.js`): saifsys
  gets screens only. No saifsys tables, no SQL, no `api/jarvis/v1` module.
- **Reem does not have it but should own it**: say so and plan the Reem backend first.
- **It is saifsys's own data** (HR employees, leases, payroll, bookings): saifsys tables
  are right. Still check whether Reem keeps something next to it, and offer a link
  rather than a second copy (the Work Schedule sends its plan; Reem keeps what the site
  confirms).

A pasted spec that asks for saifsys tables for something Reem keeps is wrong about it.
Say what you found and ask. That mistake once cost a full rebuild.

## 2. Plan in a few lines, wait for yes

What Reem has, what saifsys will show or store, what must change in Reem. "Can we...?"
is a question, not a go. If he picks several improvements at once, still show the plan
first, then do them in the order agreed.

## 3. The Reem side

- **The door:** `server/fromSaifsys.js` checks the shared key (`SAIFSYS_DOOR_KEY` in
  Reem's `.env` = `REEM_DOOR_KEY` in saifsys `includes/config.php`) and turns the request
  into the Reem user linked to the HR employee code (`X-Saifsys-Employee`, via
  `hr_links`). Never by email.
- Mount the feature's existing router behind it in `server/index.js`, next to the others
  and above `app.use('/api', requireUser)`:
  `app.use('/api/from-saifsys/<name>', fromSaifsys, <name>Routes);`
  Mounted so far: inventory, recurring-payments, projects.
- **Who may do what stays Reem's rule** (master, project manager, building keeper).
  saifsys never decides it; it shows Reem's sentence when Reem refuses.
- New behaviour = a function + route in Reem, with a test in `tests/` (e.g.
  `tests/projects.test.js` "the office plan for a day").
- Schema: `CREATE TABLE IF NOT EXISTS` / `ADD COLUMN IF NOT EXISTS` in `server/db.js`;
  it runs on every start, so it must be safe twice.
- Something the office plans must never be stored as what actually happened (the plan
  is its own table; `project_manpower` is still only what the site confirms).

## 4. The saifsys side

- **Reem calls:** reuse `binv_reem()` from `modules/building_inventory/includes/binv_helper.php`
  with your own base path (its last argument) instead of copying it. Short timeouts.
  A Reem failure must never undo a saifsys save or break a page: save first, then tell
  the user "Saved here, but Reem did not get ...".
- **Pages:** `require_login` + `require_department_access`, `csrf_field()`/`csrf_verify()`,
  redirect after every POST, `h()` on everything. Dates: force `Asia/Dubai` in the
  helper and write times from PHP (`date()`), not MySQL `NOW()` (live MySQL is UTC).
- **Own tables (own-data case):** a migration in `migrations/<module>.sql` that is safe to
  run twice (`IF NOT EXISTS`, `INSERT IGNORE`, guarded `INSERT ... SELECT`). Live is
  MariaDB. Any guess seeded from HR (skills from job title...) must match whole words —
  `LIKE 'AC%'` ticked "Accountant"; use `BINARY ... LIKE 'AC %'` etc. — and say on the page
  that it was guessed.
- **Launcher, for a role-tick module** (Recurring Payments, Work Schedule): constant in
  `includes/module_access.php` (define, `$allModules`, shared-module list, display name,
  summary label, module route, department route), in `includes/rbac_department.php`
  (DEPT constant, module constant, Owner/Admin list, display name,
  `get_module_departments`, dept→module mapping), the checkbox in `settings.php`
  `$allDepartments`, and the icon in `select-module.php` (Bootstrap Icons 1.11 only).
  Copy the Recurring Payments lines (`git show 36effa0`).
- **Launcher, for a Reem-decided module** (Building Inventory): no role tick; a try/catch in
  `get_user_departments()` that asks Reem (session-cached ten minutes, 4-second wait, any
  failure = not shown).
- Never edit `operation/*.php`, the tenant portal, or the old inventory (`inv_*`).

## 5. The look

**Newest reference (2027-01-02): the RDC case tracker** (`~/Sites/case-tracker/public/assets/app.css`):
left menu, glass panels, hero with the core and a priority queue, right-side panels, a
theme page. "that is my updated ui". For a subdomain app copy that file as `assets/base.css`
and add your own `assets/app.css`; default theme Ocean. The rest of this section is the
older in-saifsys way.

The user liked the Construction dashboard in **Ocean Slate**. Reuse it, don't redraw it:

- Layout: own `includes/<x>_layout_header.php` / `_footer.php` modelled on
  `modules/work_schedule/includes/ws_layout_*.php`; body class `co-ui-v2`,
  `data-co-theme-mode="dark"`; colours from
  `erp_theme_css_variables(co_theme_template_by_id('ocean_slate'))`; helpers from
  `modules/construction/includes/ui/co_ui_helpers.php` (`co_ui_page_header`, `co_ui_kpi`,
  `co_ui_empty`, `co_ui_status_pill`), Lucide icons, Chart.js for charts.
- **Ship the module's own copy of `construction-ui-v2.css`** (e.g. `assets/ws-ui.css`).
  Live's shared copy is older and has no sidebar styles: the first live Work Schedule
  showed plain blue links ("its looks so bad").
- Dashboard pattern: two KPI rows, Smart Insights (advice with a link), an "at a glance"
  board of cards, charts, recent list, Quick Actions. Editors: cards that collapse,
  chips with an initial, a sticky side column on wide screens only.
- Check 500 px width too (headless Chrome cannot go narrower; a 390 px screenshot is
  just cropped, not overflowing).

## 6. Test on this Mac

- **saifsys:** `php -S 127.0.0.1:8765 -t ~/Sites/saifsys <router.php>` with a scratchpad
  router that has `/__testlogin?uid=<Admin id>&next=<url>` (sets `$_SESSION['user']`).
  Drive POSTs with curl (take `_csrf` from the page). Screenshots:
  `"/Applications/Google Chrome.app/Contents/MacOS/Google Chrome" --headless=new
  --user-data-dir=<fresh dir> --window-size=1440,1800 --screenshot=<png> <login url>` and
  Read the png. Click-tests: let the router include the page with output buffering and
  append a script that clicks buttons and writes results to a `data-` attribute, then
  `--dump-dom` and grep it. Check a non-admin user gets no tile and no page.
- **Reem:** start local Postgres (memory `reem-local-test-db`), run the touched test files
  with `node --test`. The full `npm test` has failures that are not yours: compare the
  failure list against `git stash` (main) before blaming the change.
- **saifsys ↔ Reem:** Reem cannot run here; a small Node stand-in on `REEM_URL`
  (127.0.0.1:3001) that checks `X-Saifsys-Key` and answers the routes. Test Reem-down too.
- `php -l` every file; `node --check` Reem files. Remove test rows and stop the servers.

## 7. Put it live (after he says go / "make live")

1. Branch, commit (attribution line), push, `gh pr create`, `gh pr merge --merge`,
   `git checkout main && git pull`. Reem: same in `~/Sites/jarvis`; deploy with the
   `deploy-jarvis` skill only when he asks.
2. **Compare every changed shared file with live first** (`hosting_files_website-content`
   with `max_lines: 1` gives `size_bytes`; compare with `git show HEAD:<file> | wc -c`).
   If live differs, pull the live file and patch that copy instead (it may use CRLF; rebuild
   it from git, convert, and confirm the size matches before editing). `settings.php`
   cannot be read through Hostinger — leave it and say so, or ask him.
3. New tables or columns: put the SQL in `~/Downloads/<name>_live.sql` and
   `live_hotfix/`, open it for him, he runs it in phpMyAdmin. **Upload code that reads new
   columns only after he confirms the SQL ran.**
4. Upload with `hosting_files_generate-upload-url` + curl (POST then PATCH, see memory
   `hostinger-mcp-plugin`). In zsh, never write `$VAR:path` (`:s`, `:h` are modifiers) —
   use separate variables. Then read each file's size back from live.
5. Tell him: what changed, the SQL step, the role tick for whoever uses it, what was not
   tested on live.

Say plainly whether a change was to the screen only or to how data is stored and
decided. He wants the real change, not a screen that hides the old behaviour.
