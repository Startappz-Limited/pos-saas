---
name: pr-with-ui-evidence
description: Use when opening or updating a pull request for a feature with a user-visible flow in this POS codebase. Runs the flow in a real browser against a _testing database, fixes failures, records GIF/screenshots, and writes a PR with Why, What changed, UI flow, How I tested and Deploy notes.
---

# PR with UI evidence (POS)

There is no CI, so the PR description is the only record of what was verified. Never open a PR for a UI
feature until the flow has been exercised in a browser, failures are fixed, and the body explains the why
and the what and shows the flow. Run [pr-checklist](../pr-checklist/SKILL.md) Steps 1–4 first; this skill
is its Step 5.

## 0. Hard safety rule: never UAT

The `.env` database is UAT and holds live data. The destructive-DB hook cannot see what a browser does, so
a recorded "Complete sale" against UAT writes real rows. **Drive the UI only against a database whose name
ends in `_testing`.**

1. Restore a snapshot into a scratch database:
   `php artisan db:restore-snapshot FILE --database=rehearsal_testing --yes` (take one first with
   `php artisan db:snapshot` if none exists). Never restore anywhere else.
2. Serve the app so its default connection is that test database. Shell prefixes like `DB_DATABASE=…`
   never reach lerd's PHP, so use a separate env file (for example `.env.e2e` pointing at the
   `_testing` connection) and serve with it. If it is unclear how the app is served here (the project docs
   mention both lerd and Herd), ask the user once; do not guess.
3. **Verify the target before the first write.** With the Boost `database-query` tool, or tinker, run
   `select database()`. If the name does not end in `_testing`, stop and report. Do not click anything.
4. Use `get-absolute-url` for the app URL. Use test credentials seeded into the "Test Business" (a user
   with the shop and permissions the flow needs), never real ones.

## 1. Understand the change

- `git status`, `git diff <base>...HEAD --stat`, `git log <base>..HEAD --oneline` (base is usually `main`).
- Work out the **why** from the ticket, issue, commit messages or the user's request. If it is not
  discoverable, ask the user one short question. Never invent a reason.
- List the user-visible flow(s) affected (for example: sign in, open Products, set a purchase cost, see it
  in the list).

## 2. Exercise the flow with recording

Prefer Playwright (`npm i -D @playwright/test`, `npx playwright install chromium`; keep it out of the
production dependencies and do not commit changes to `package.json` or the lock file unless the user
wants the test kept). Config:

```ts
use: { video: 'on', screenshot: 'on', trace: 'retain-on-failure', viewport: { width: 1280, height: 720 } }
```

- Cover the happy path and at least one edge case (validation error, empty state, a user without the
  permission).
- Take a named screenshot at each key step (`01-list.png`, `02-form.png`, `03-success.png`).
- Watch for browser console errors (Boost `browser-logs`) and 4xx/5xx responses during the run.
- If Playwright is not usable, drive the flow with the Chrome browser tools and record a named GIF.
- For flows that touch money, stock, or VAT, also check the resulting numbers on screen against the
  rules in [pos-domain-rules](../pos-domain-rules/SKILL.md), not only that the page loaded.

## 3. If it fails, fix and retry

A failure is an assertion failure, a console error, a 4xx/5xx, or a visibly broken screen.
1. Read the trace, console output and failing request to find the root cause.
2. Fix the code (not the test) unless the test itself is wrong. Follow the sibling-module conventions in
   [CLAUDE.md](../../../CLAUDE.md).
3. Re-run the **whole** flow from the start so the final recording is one clean passing run.
4. Stop after 3 failed fix cycles and tell the user what is failing and what was tried. Do not open the PR
   with a failing flow unless the user says to.

After any fix, re-run the "Before pushing" block from CLAUDE.md. A UI fix can break something the browser
run does not touch.

## 4. Prepare the evidence

- Convert the final passing video to a small GIF: `ffmpeg -i flow.webm -vf "fps=10,scale=800:-1" flow.gif`
  (keep it under about 10 MB). Keep the `.webm` too.
- Never commit media to the feature branch.
- Publishing media means pushing a `pr-assets` branch (files under `<branch-name>/`), linked as
  `https://github.com/<owner>/<repo>/blob/pr-assets/<branch-name>/<file>?raw=true`. **That is a push, so do it only when the user has asked for the PR** (asking for a PR counts). If they have not,
  leave the files local and say where they are. Never push to `main`.
- A GIF and screenshots render inline in the PR. A `.webm`/`.mp4` only plays inline if the user
  drags it into the PR description in the browser; say so and name the file.
- Open the PR as a **draft first**, check the images render, then mark it ready.

## 5. Write the PR

Title: short, imperative, scoped (`feat(products): add purchase cost entry`).

```
## Why
<problem or motivation; ticket/issue link if any>

## What changed
- <bullet per meaningful change, grouped: backend, frontend, DB/migrations, config, tests>
- <anything removed or renamed>

## UI flow
<GIF link>

| Step | Screenshot |
|---|---|
| 1. <what the user does> | ![](…) |

## How I tested
- [x] Browser flow against a `_testing` database (passing; <n> fix cycles needed)
- [x] `vendor/bin/pint --test --diff=origin/main`
- [x] `php artisan test --compact` (SQLite) — <result>
- [x] `vendor/bin/pest --configuration=phpunit.mysql.local.xml --compact` (MySQL 8) — <result>
- [x] `php artisan mobile:contract-diff` — <result, only if routes/api.php changed>
- Edge cases covered: <list>

## Deploy notes
<migrations to run (snapshot first); `php artisan migrate` then `php artisan permissions:sync`; new env
vars; queue/schedule needs; data backfill commands; Flutter changes needed; or "none">

## Notes for reviewers
<risks, follow-ups, known gaps>
```

Create it with `gh pr create --draft --title … --body-file <file>`; for an existing PR use `gh pr edit`.
If the change has no UI, say so under "UI flow" and skip the media, but keep the other sections.

## 6. Finish

Report the PR link and one line on whether the browser run passed, including anything that failed and was
fixed. If `rehearsal_testing` was written to, say so.
