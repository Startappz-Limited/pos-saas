---
name: pr-with-ui-evidence
description: Open a pull request for a UI-visible change in this POS project only after the flow has been exercised in a real browser against a safe `_testing` database, failures are fixed, and the PR body says why, what, and shows the flow with screenshots or a recording. Use when a branch changes a Blade screen, the web POS, a form, a report or any page a person sees, and the user asks for a PR, a PR description, or "evidence" that it works. Not for API-only, migration-only or docs-only changes (write the body, skip the media).
---

# PR with UI evidence (POS)

A UI change gets a PR only after the flow has run in a browser, passed, and been recorded. Read the
[pr-checklist](../pr-checklist/SKILL.md) first: it decides which standards apply and its gate (Pint, tests) still
has to pass. This skill adds the browser run and the PR body.

**There is no CI and no GitHub CLI on this machine.** `gh` is not installed, and `.github/` holds AI guidance, not
workflows. The PR body is a markdown file in [docs/pr/](../../../docs/pr/) (see `stage-11b.md`, `stage-10.md`),
committed with the branch. The user opens the PR on GitHub (`Startappz-Limited/pos-saas`) and pastes it in. Never
push, commit or open a PR unless the user asks for that step.

## 1. Understand the change

- `git status`, `git diff main...HEAD --stat`, `git log main..HEAD --oneline`. The base is `main`.
- The **why** comes from the stage file in [docs/saas/stages/](../../../docs/saas/stages/), `docs/saas/PROGRESS.md`,
  commit messages or the user's request. If it isn't discoverable, ask one short question. Don't invent a reason.
- List the user-visible flows, with the role that does each. Name the **screen, the role and the shop**, for example:
  "Owner: Products > a product > Units > set a shop price; Cashier: web POS > add the product > see the price."
- Flows are gated by permission and shop access (default-deny). Say which role you run each as; the evidence
  has to show the role that is meant to see it, and ideally one that must not.

## 2. Run the app against a safe database, never UAT

**The development database in `.env` is UAT and holds data.** A browser run creates records, so it must not run
against UAT. Check the target before the first write:

```bash
grep '^DB_DATABASE=' .env        # must end in _testing, e.g. pos_saas_demo_testing
```

- If it ends in `_testing`, carry on. If it names UAT (`fitness`, `pos`, `pos_saas_dev`), **stop** and ask the user
  to point `.env` at a `_testing` database. Don't edit `.env` yourself, and a shell prefix like
  `DB_DATABASE=x php artisan serve` will not work: lerd runs PHP in a container, so it never reaches PHP.
- The demo data is a story (real product names, KES prices, wholesale customers with credit, low stock, returns).
  It is built into an **empty** `_testing` database, and the PreToolUse hook blocks it without `--database=`:
  `php artisan dataset:build --demo --database=<connection ending in _testing>` (check `--help`; connections are
  in [config/database.php](../../../config/database.php)).
- The app is served by lerd/Herd at `APP_URL` (`https://fitness-center.test`). Use `get-absolute-url` from Boost
  rather than guessing. The certificate is local, so the browser needs `ignoreHTTPSErrors`.
- Look at what the database really holds before choosing logins (`php artisan tinker` read-only: businesses, shops,
  users). `pos_saas_demo_testing` has the live-like dataset (business 1 "Live-like Retail": `owner@dataset.test`,
  `manager.WST@dataset.test`, `cashier1.WST@dataset.test`, all with password `password`) plus businesses someone
  built by hand. `DemoSeeder` accounts (`owner@demo.test`) exist only if that dataset was built. Use seeded
  accounts only, never real credentials or a business with real-looking people in the screenshots.
- **Is the business writable?** A lapsed trial makes it read-only: every write is refused with "Your subscription has
  lapsed" (`EnforceSubscription`), and a form that silently redirects back looks like a pass if you only take a
  screenshot. Check `subscriptions.trial_ends_at` for the business; if it has passed, move it forward in the
  `_testing` database for the run, and put the original value back afterwards (and say so in the PR).
- **Do the products have base units?** Stage 11a's `catalogue:copy-to-units` must have been run for the business,
  or the units page is empty and `POST /pos/quote` answers 500. Dry-run it first (`--business=<id>`, no `--apply`);
  take `php artisan db:snapshot` before `--apply`.
- **Queues:** if the flow sends a WhatsApp message, invoice or sync, start the worker with its named queues
  (see CLAUDE.md "Commands"); a bare `queue:work` drains only `default` and the step looks like it hung.
- The UI is the static Bootstrap theme in `public/assets/`. **There is no build step**, so don't run `npm run dev`
  or `vite` for admin or POS screens (it only affects the Breeze leftover pages: welcome, auth, demo).
- Schema or permissions changed on the branch? The `_testing` database must be migrated first, and only with
  `--database=<connection ending in _testing>`. Then run `permissions:sync` if permissions changed (always after
  the migration, never before). Take `php artisan db:snapshot` before migrating any database you can't rebuild.

## 3. Exercise the flow with recording

Playwright isn't a project dependency, and `package.json` carries only Vite and theme packages. **Don't add it to
`package.json` or the lockfile** for a PR that isn't about testing. Install it outside the repo:

```bash
mkdir -p <scratchpad>/e2e && cd <scratchpad>/e2e
/usr/bin/npm init -y && /usr/bin/npm i -D @playwright/test --include=dev && npx playwright install chromium
NODE_ENV=development ./node_modules/.bin/playwright test      # run with the local binary, not npx
```

Two traps on this machine: the shell sets `NODE_ENV=production`, so `npm i -D` quietly installs **nothing** ("up to
date") unless you pass `--include=dev`; and lerd's `npm` shim runs in a container that can't see a scratch folder, so
use `/usr/bin/npm`.

(`<scratchpad>` is any directory outside the repo, such as the session's scratchpad.) Write the spec there, not in
the repo, and point it at `APP_URL`:

```ts
use: {
  baseURL: 'https://fitness-center.test',   // APP_URL from .env
  ignoreHTTPSErrors: true,
  video: 'on', screenshot: 'on', trace: 'retain-on-failure',
  viewport: { width: 1280, height: 720 },
}
```

- If Playwright can't be installed, drive the flow with the built-in browser or Claude in Chrome (load the
  matching skill first) and record a GIF named after the feature.
- Log in through the real login form (there is a honeypot field; leave it empty; the button is "Sign In", and the
  page has a second submit button, the search, so don't select by `button[type=submit]`). Use a fresh browser
  context per role.
- **Assert, don't just screenshot.** After every save, expect the success flash (`.alert-success`, use `.first()`)
  and the saved value, and expect the URL to change. A test that only takes a picture passes on a refused form.
- Forms have HTML limits (`max`, `required`) that stop a bad value before the server sees it. To show the server's
  validation, set `form.noValidate = true` first, then submit.
- Wait for scrolling to settle before a screenshot of an error far down a form, or the picture catches a half-drawn page.
- Cover the happy path **plus at least one edge case that matters here**, chosen from the change:
  - a validation error: forms show errors next to the field; the required-column rules are in `StoreXRequest`;
  - the empty state;
  - the **permission edge**: the same screen as a role without the permission (expect the control hidden or a 403,
    not a broken page);
  - the **shop edge**: a user assigned to another shop must not see this shop's rows;
  - money screens: check the numbers in the screenshot against the seeded data (a `0.00` total is a failure, not a
    pass);
  - POS sales: also check the resulting invoice number shape (`INV-{shop}-W-{year}-{n}`) and that stock moved.
- Name a screenshot per key step: `01-list.png`, `02-form.png`, `03-success.png`. Add `__()`-translated text
  checks only where a label is the point.
- Watch the browser console and failed requests (a 5xx response is a failure; the expected 403s of a permission
  test are not). Also read `storage/logs/laravel.log` after the run for exceptions the page swallowed: the web POS
  falls back to the product's own price when `/pos/quote` fails, so the page looks fine while the log holds a 500.
  The debug bar's "Request 500" badge in a screenshot is the same warning.
- Write each run's screenshots to a **new** folder (`EV=<dir>`), so no cleanup `rm` is needed; Playwright clears its
  own `results/` folder.
- Each run **changes the `_testing` data** (a sale uses stock, a number sequence advances). Pick data you can lose,
  or rebuild the dataset into an empty `_testing` database for a clean rerun. Never delete rows from UAT to "clean up".

## 4. If it fails, fix and retry

A failure is an assertion failure, a console error, a 4xx/5xx, an exception in the log, or a visibly broken page
(unstyled markup, `0.00`, raw `__()` keys, a modal that doesn't open).

1. Read the trace, console, failing request and `laravel.log` for the root cause.
2. Fix the code, not the test, unless the test is wrong. Follow the sibling module's conventions
   (CLAUDE.md "Two-standard reality"), and keep web and API controllers in step.
3. Re-run the whole flow from the start so the final recording is one clean passing run.
4. Stop after 3 failed fix cycles and tell the user what fails and what was tried. Don't write the PR as ready.

## 5. Run the project's gate

This is what CI would have run (see CLAUDE.md "Before pushing"):

```bash
vendor/bin/pint --test --diff=origin/main                          # style
php artisan test --filter=<what you touched>                       # targeted tests while iterating
php artisan test --compact                                         # full SQLite suite, at the end of the part
vendor/bin/pest --configuration=phpunit.mysql.local.xml --compact  # full MySQL 8 suite, at the end of the part
```

The full SQLite suite takes about 35 minutes and the MySQL one over an hour: run them in the background. The MySQL
`LiveLikeDatasetTest` ("building on MySQL") is time-dependent (its factory draws dates from the real clock): if it is
the only failure, run it alone before calling it a regression, and say that in the PR.

Per the saved preference, run only targeted tests per step and the **full SQLite + MySQL suites once the part is
done**, before the PR is called ready. Also:

- UI added a model, route or page? It needs its row in `tests/Feature/TenantIsolation/ResourceMatrixTest`.
- Touched `routes/api.php`? Run `php artisan mobile:contract-diff` (needs `MOBILE_APP_PATH`) and say if it couldn't run.
- Report the result as it was. If the MySQL suite can't reach its database, say so rather than "passed".

## 6. Prepare the evidence

- Keep the final passing video (`.webm`) and the screenshots. Put them in
  `storage/app/pr-evidence/<branch-name>/`, which is **gitignored** (`storage/app/.gitignore` ignores everything
  but `private/` and `public/`). Do not commit media to the feature branch, and never put it in `public/`.
- If `ffmpeg` is installed, make a small GIF: `ffmpeg -i flow.webm -vf "fps=10,scale=800:-1" flow.gif`
  (under ~10 MB). If it isn't, keep the `.webm` and the screenshots, and say so.
- Check every screenshot before it goes in. They must show demo data only: no real customer names, phone numbers,
  tokens or `.env` values, and no address bar with credentials. The seeded dataset is fake, but a run against any
  other data isn't allowed anyway (section 2).
- **Hosting is the user's call.** Pushing media to a `pr-assets` branch publishes it to the GitHub repo, which
  may be cached even if deleted. Ask first. The options are: (a) the user drags the files into the PR on GitHub,
  which is the default, and you list the exact file paths; (b) with their approval, a `pr-assets` branch under
  `<branch-name>/`, linked as `https://github.com/Startappz-Limited/pos-saas/blob/pr-assets/<branch-name>/<file>?raw=true`.

## 7. Write the PR body

Write it to `docs/pr/<stage-or-topic>.md` (name it as the sibling files do: `stage-11b.md`, `fix-api-authz.md`),
and give the user the title. Title: short, imperative, scoped, like the repo's commits
(`Stage 11b: prices and discounts`, `Fix: shop access on the credit statement`).

Follow the shape of the existing files in `docs/pr/`, and lead with a **Why** that says what was wrong before:

```
## <Title>

Stage file: <link to docs/saas/stages/...>. Progress and evidence: <link to PROGRESS.md anchor>.

Before this change:
- <what was wrong or missing, in the user's terms>

### What changes
- <grouped by area: screens, server rules, API (flat, `{success,data}`), schema, permissions>
- <anything removed or renamed>

### UI flow
<GIF or video link, or "files to drag in: storage/app/pr-evidence/<branch>/...">

| Step | Role / shop | Screenshot |
|---|---|---|
| 1. <what the person does> | Owner, Nairobi | ![](...) |

### Schema
| Change | Existing data |
|---|---|
(Every schema change carries existing data across. If there is none: "None".)

### Rollout
1. Snapshot UAT (`php artisan db:snapshot`), restore into a `_testing` rehearsal database.
2. `php artisan migrate`, **then** `php artisan permissions:sync` (never the reverse).
3. <data commands, dry run first, then `--apply`; queue worker queues; env keys added to `.env.example`>

### Verification
| Check | Result |
|---|---|
| `vendor/bin/pint --test --diff=origin/main` | <pass/fail> |
| SQLite full suite | <result> |
| MySQL 8 full suite | <result> |
| Browser run (<n> fix cycles) | <pass; roles and shops covered> |
| `mobile:contract-diff` | <result, or why not run> |

Edge cases covered: <validation, empty state, permission, other-shop>

### Before merge / still open
- <decisions open, known gaps, what was not run and why>
```

- Never write results you didn't get. If a check wasn't run, write "not run" and why, as `stage-11b.md` does.
- A PR with a Flutter-visible change says so, and names the paired app change.
- A change with no UI: say so in the UI flow section and skip the media.
- End with the same attribution line the sibling files carry, if the session's instructions give one.

## 8. Finish

Report: the path of the PR body file, the suggested title, where the evidence files are, and one line on whether
the browser run passed. Mention anything that failed and was fixed, and anything unrun (a suite, the MySQL run, the
rehearsal). Then wait: the user decides when to commit, push and open the PR.
