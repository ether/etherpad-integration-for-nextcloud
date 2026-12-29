# End-to-end tests (Playwright)

SPDX-License-Identifier: AGPL-3.0-or-later

Browser-driven tests that complement our PHPUnit and vitest unit suites:
they drive a real Nextcloud + Etherpad and walk through the flows users
and admins actually perform in the browser — creating and opening pads
from the Files UI, templates, trash and restore, sharing, public-share
access, and the admin health check.

## What it talks to

The specs are **target-agnostic** — they drive whatever Nextcloud
instance `E2E_BASE_URL` points at. There are two ways to give them one:

- **A throwaway container stack**, built from images and thrown away
  afterwards — see [`docker/README.md`](docker/README.md). This is what
  CI uses, across every supported Nextcloud major, and it is the easiest
  way to run the suite locally too.
- **An existing instance** (your own Nextcloud, or the shared test
  server), configured through `.env.e2e` as described below.

`E2E_ENV_FILE` chooses between them: point it at a file and that file
wins over anything already exported in your shell. Without it the suite
falls back to `tests/e2e/.env.e2e`.

> Use a **dedicated throwaway test account**. The specs create and delete
> `.pad` files on the target instance, and the trash sweep at the end of
> a run deletes its own fixtures permanently.

## Setup

```bash
# 1. install the browser binaries once (Playwright itself is a devDep)
npx playwright install chromium

# 2. configure your target
cp tests/e2e/.env.e2e.example tests/e2e/.env.e2e
$EDITOR tests/e2e/.env.e2e
```

Required: `E2E_BASE_URL`, `E2E_USER`, `E2E_PASS`, `E2E_APP_PASSWORD`
(plus optional `E2E_LOGIN_URL`). The cross-user specs additionally need a
second account — `E2E_USER2`, `E2E_USER2_PASS`, `E2E_USER2_APP_PASSWORD`;
they skip cleanly when it isn't configured. The cases that ask the pad
server's API need `E2E_ETHERPAD_URL` and `E2E_ETHERPAD_API_KEY`; the URL
alone already runs the session-cookie case, which asks Etherpad only
`/health` and needs `E2E_USER` to be an admin.
See `.env.e2e.example` for what each one is for.

## Run

```bash
tests/e2e/docker/run-suite.sh   # against the container stack
npm run test:e2e                # against the instance in .env.e2e
npm run test:e2e:ui             # Playwright UI mode (watch + time-travel)
npm run typecheck:e2e           # strict TypeScript over the suite, as CI runs it
```

Playwright runs the suite's TypeScript without checking its types, so a
type error would otherwise go unseen until it fails a run. The check reads
`tests/e2e/tsconfig.json`, the plain JavaScript modules too, through their
JSDoc.

`run-suite.sh` is the entry point for the container target: besides the
env file it sets `NODE_EXTRA_CA_CERTS`, which node reads at startup and
which therefore cannot come from an env file.

### In CI

A pull request runs two stacks, the oldest Nextcloud on Etherpad 2 and the
newest on Etherpad 3, each split over two shards. Each shard has its own
stack; the tests of a shard share it, one after the other. The nightly run
takes every supported major, and Etherpad 2 on the newest too.

To spare the shared runners, `ci-scope.mjs` decides whether a push of a pull
request runs the suite at all, and its log says why. A push that changes
nothing the suite runs on starts no suite, if the run of the commit before
passed. Otherwise it runs: a push right after another cancels that one's run,
and nothing else would test its code. That passed run merged an older base if
the base has moved since, as with any pull request nobody pushes to: GitHub
starts no run for the base moving.

Cases that wait for background jobs do not wait for a job's due time: a query
removes it (`fixtures/background-jobs.ts`), and `cron.php` runs the jobs as
ever. Nightly runs set `E2E_REAL_JOB_WAIT=1` to retain scheduled delays. Set it
explicitly for throwaway targets outside the Docker stack, whose database the
helper cannot reach.

Each job lists its slowest tests in its summary, and keeps `e2e-results.json`
as an artifact for a week. Every test runs on every run, so that table is what
shows a new case costing too much: look at it when adding one.

The `setup` project logs in once per account and saves the sessions to
`tests/e2e/.auth/` (gitignored); every spec reuses the stored
`storageState` instead of re-logging in. `E2E_LOGIN_URL` defaults to
`/login` — override it for instances with a custom login front door,
for example `/login?noredir=1#body-login`.

## Layout

```
tests/e2e/
  playwright.config.ts     target selection, serial, retry + trace on failure
  auth.setup.ts            logs in each account -> .auth/state*.json
  global-setup.ts          stamps this run's id
  global-teardown.ts       sweeps this run's fixtures out of the trash
  browser-noise-summary.mjs  groups the run's browser noise of other software
  docker/                  throwaway Nextcloud + Etherpad stack (see its README)
  fixtures/
    env.ts                 required-env reader (+ optional secondary account)
    auth.ts                login flow, stored-state paths, wizard dismissal
    dav.ts                 WebDAV + OCS + plugin-API helpers (app password)
    nextcloud.ts           Files-app browser helpers
    browser-noise.ts       `test` and `expect` for the specs, with the noise guard
    browser-noise-rules.mjs  what is this app's, and the noise known elsewhere
  specs/                   one file per flow (see Coverage)
```

Selectors prefer stable hooks (NC `data-cy-*`, our own `data-testid`)
over localized text so specs survive UI-language changes. Content checks
usually go through the plugin's own HTTP endpoints and WebDAV. A case that
has to ask the pad server itself - setting a pad's text behind the file's
back, deleting a pad in Etherpad, counting a group's sessions - uses the
Etherpad API and skips without `E2E_ETHERPAD_URL` and
`E2E_ETHERPAD_API_KEY`; the container stack sets both, and there their
absence is an error. A few cases drive the real Etherpad editor where the
editor is what they check: the author name it shows, that it takes no more
changes after the trash, and that a public pad in the trash still takes
them through its link.

### Browser noise

Specs import `test` and `expect` from `fixtures/browser-noise.ts`, not
from `@playwright/test`. It watches what the browser reports that no
assertion looked at: an error on the console, an exception nothing
caught, a request that failed outright, a `5xx`, or a script, stylesheet
or font that did not load. A flow can pass every assertion and still
leave one of these behind.

- A test fails on what comes from this app: its scripts, its routes and
  their answers, the srcdoc wrapper around the Etherpad frame, and the
  browser refusing to frame Etherpad. A console line goes by the script
  that logged it or the stack it logs, an exception by its stack, not by
  the words in them. Not the app's error: a request that met a dropped
  connection, a `502`/`503`/`504` that says `retryable` or is not the
  app's JSON (the client is built for both), a request aborted within 9.5
  seconds. One that hung longer is reported, even if the client would have
  waited on.
- Everything else fails nothing. Nextcloud and its other apps log errors
  of their own on most pages; they are not this app's to fix, and would
  turn runs red with every release.
- What of that is known and explained (on Nextcloud 34: the Files service
  worker, the Viewer registering each handler twice, Text's rich
  workspace, a modal's focus trap; on 35 the Viewer's call into the Files
  sidebar as it closes) is on `KNOWN_ELSEWHERE` in
  `fixtures/browser-noise-rules.mjs`, each entry with why, and only
  counted, per entry, folded away in the summary. One that stays at 0
  can be struck.
- The rest goes into the test's report as `browser-noise`, and into
  `test-results/browser-noise.jsonl` for the whole run, which
  `global-setup.ts` starts empty. This app's own errors go into the
  report as `browser-errors-of-this-app`, also when the test failed for
  another reason first.
  `node tests/e2e/browser-noise-summary.mjs` groups it as Markdown; CI puts
  that on each job's summary page, so the noise a new Nextcloud release
  brings shows without downloading a report and without failing a test.
- Only a test with a browser context is watched; an API spec opens none.
  The record holds the attempt that counts, not each retry.
- `tests/js/e2e-browser-noise.test.js` holds the rules, the summary and
  every spec's import of `test` from the fixture.
- What a test causes on purpose it allows itself, with a reason:
  `browserNoise.allow('response', /\/pads\/open-by-id/, 'Etherpad is stopped on purpose')`.
- A context the test opens itself is watched once the test hands it
  over: `browserNoise.watch(context)`, on the next line. The unit test
  holds every `browser.newContext()` to it. A page from
  `browser.newPage()` comes with a context of its own, which
  `browserNoise.watch(page.context())` would take, but the unit test
  does not see that; a spec opens the context itself.
- A context names how it is signed in. Left without a `storageState`, it
  is signed in as the test user, whom the project's state fills in, and a
  public page answers it as it does the share's owner. A visitor signed
  in nowhere opens
  `browser.newContext({ storageState: { cookies: [], origins: [] } })`,
  the second account `browser.newContext({ storageState: SECONDARY_STATE_FILE })`;
  the same holds for `request.newContext()` and `browser.newPage()`. The
  unit test catches a call that names no `storageState`, in its options
  or in a constant they are or spread; it reads the text, so it is a
  safety net, not a proof.
- A test that failed already reports nothing more; the guard would only
  bury the first error.

## Coverage

Each `specs/*.spec.ts` covers one flow:

- **pad-create-public** — internal public pad create + open, reopening an
  existing pad, and external pad from URL → external-snapshot viewer; a
  link the app does not take (http, a group pad) is refused with its
  reason and leaves no file.
- **pad-create-template** — create from the blank template-picker entry.
- **embed-create** — the create launcher creates inside an iframe and tells
  its host; for a folder that is gone it tells the host and shows the
  refusal; opened on its own it refuses and sends nothing.
- **pad-author-display-name** — protected pad opens with the NC account's
  display name visible in Etherpad's user list.
- **pad-template-placeholders** — `{{date}}` / `{{user}}` substitution
  when creating from a Templates-folder `.pad`.
- **pad-move-rename** — the binding (keyed on file id) survives an
  in-place rename and a move into a subfolder.
- **pad-orphan-recovery** — a file with a row whose text names a pad on
  another server is refused; a binding-less `.pad` (WebDAV copy) shows the
  recovery card and "Open the original" navigates to the source pad; so
  does such a copy after a trash + restore round-trip, which gives it no
  pad of its own. A copy refuses sync status, sync and a forced sync with
  `missing_binding`, and is left as it is.
- **pad-snapshot-roundtrip** — recover-from-snapshot pushes a known
  marker into a new pad and sync reads it back (the content copy that
  restore and recover share).
- **pad-trash-restore** — trash + restore round-trip, pad reopens; an
  editor still open when its protected pad's file goes to the trash writes
  no more.
- **pad-lost** — a pad Etherpad has lost answers `pad_missing`, and a new
  pad is made from the file's content, in the API and in the viewer; a
  restore makes it at once. The file then counts the new pad's revisions,
  and a forced sync never writes a pad made anew over it. Needs the
  Etherpad API.
- **pad-gone-for-good** — a pad goes once its file is deleted for good,
  however that happens, however the file is called by then, and however
  many at once; a file in a trash, a user's or a team folder's, keeps it;
  with `delete_pad_with_file` off the pads wait. The admin's handling of
  vanished files too. Deleting every vanished file's pad, and two exact
  counts, run only where `E2E_THROWAWAY_STACK=1`, which the container
  stack's `up.sh` sets.
  Needs the Etherpad API; the team folder part needs
  groupfolders; makes and removes throwaway accounts, groups and team
  folders.
- **pad-user-share** — user-to-user share grants access, revoke removes
  it (NC boundary; Etherpad's own session-cookie window is out of scope).
- **pad-federated-share** — a folder shared from another Nextcloud, made
  by sharing with the instance's own second account: the receiving side
  shows what the file saved, with its note and nothing to sync, and
  refuses a sync and a new pad with 409, the new pad before its file is
  made. Needs the Etherpad API.
- **pad-ownership-boundary** — cross-user `open-by-id` is rejected.
- **pad-app-limited-to-groups** — with the app limited to a group, a user
  outside it gets no "New pad" entry, a template create provisions no pad,
  and the Files page carries no viewer of the app; a public link still
  does. Makes and removes a throwaway account and group.
- **public-share-view** — public share opens without login, plus auth
  boundaries (tokenless access, invalid / non-pad tokens), all signed out.
  A viewer link sends a signed-out visitor to the login; the old address
  of a share with a password leads to its password page. A read-only
  link to a protected pad shows its content and hands out neither the pad
  nor a session; a copy in a public folder share answers without a `code`.
- **protected-session-cookie-httponly** — a protected open sets the
  Etherpad session cookie exactly once, `Secure`, `SameSite=Lax`, and
  `HttpOnly` from Etherpad 3 on.
- **pad-legacy-migration** — an `[InternetShortcut]` Ownpad file migrates
  to YAML frontmatter on first open.
- **admin-health-check** — the admin "Test Etherpad connection" button.

## Cleanup

Every file and folder a spec creates must be named through
`uniqueName()` (or `uniquePadName()`) from `fixtures/nextcloud.ts`. The
name it builds — `e2e-<label>-r<runid>-<timestamp>[.pad|.txt]` — is what
the trash sweep recognises afterwards. A hand-built name leaks forever,
silently, so `fixtures/fixture-name.ts` is the single place that both
builds and matches names, and it throws on a label or extension it could
not recognise later.

Specs delete their files in `afterAll` via WebDAV. `E2E_APP_PASSWORD` is
required for these non-browser requests.

That `DELETE` only moves a file to the trash, so `global-teardown.ts`
sweeps the trash at the end of the run. Without it a shared account
collects a dozen entries per green run, and a single unreadable one
breaks the trash listing for every spec that reads it.

The sweep purges **only entries carrying this run's id**, which
`global-setup.ts` stamps before the workers start. Fixtures from another
run are left alone — that suite may be about to restore the very entry —
and entries from before run ids existed are reported for a person to
deal with, never deleted. Ownership is never inferred from age: a run
that starts later has later timestamps throughout, so time cannot say
who created what. Every purge is named in the output, because it is the
one irreversible thing the suite does.

Keep `E2E_PASS` and `E2E_APP_PASSWORD` separate:

- `E2E_PASS` logs into the interactive Nextcloud web UI once and stores
  Playwright's browser `storageState`.
- `E2E_APP_PASSWORD` is used only for BasicAuth requests outside the
  browser, such as WebDAV cleanup and plugin-API calls.

> Note: a brand-new account shows Nextcloud's first-run wizard modal,
> which blocks clicks. `auth.ts` dismisses it after login; on a shared
> instance you can also disable it once with
> `occ app:disable firstrunwizard`.
