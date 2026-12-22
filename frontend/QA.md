# Frontend verification

## Workflow and layout review (23 December 2026)

The local run passed 77 frontend tests and 99 Laravel tests with 1,022 assertions on isolated SQLite. Regression cases cover session and role changes before a write, edited entries after review, an unconfirmed inventory response, duplicate publication fields and inconsistent public counts. The access tests change the stored account while retaining the original authenticated user. They do not measure concurrent database performance.

Headless Chrome visited 31 staff sections across five disposable accounts plus home, availability, recovery and sign-in at 360, 768 and 1440 CSS pixels. The first run showed Sign out wrapping beneath Back at 360 pixels. After the header change, a repeat run found no split rows for these controls at that width and no page-wide overflow at the three widths. The sampled axe checks at 360 and 1440 reported no violations for the WCAG 2 A, AA and 2.1 AA tags. Physical device, screen reader and cross-browser acceptance remain open.

## Browser check and manual retest (18 December 2026)

Headless Chrome used disposable staff accounts with a separate SQLite database. The role menus exposed 31 section visits across five accounts. The check covered those visits plus home, availability, recovery and sign-in at 360, 768 and 1440 CSS pixels. After the fixes, the check found no page-wide horizontal overflow or buttons, inputs or links extending past the right edge. Automated axe checks on the first visit to each distinct section at 360 and 1440 found no violations for the selected WCAG 2 A, AA and 2.1 AA tags. This sample leaves physical devices, screen readers, other browsers and complete accessibility review outstanding.

Repeat these checks with fictional accounts in an isolated environment. The single-account practice launcher alone cannot exercise every role.

- [ ] At phone width, sign in and confirm the account controls and any stock alert are visible above the overview. Change sections using the bottom picker.
- [ ] As Red Cross Administrator and System Administrator, open Audit trail. Use Inspect on a card, then press Escape. At desktop width verify the same action in the table.
- [ ] As Red Cross Personnel, Barangay Health Coordinator and Report Viewer, open `/workspace#/audit` directly. Verify restricted access and no activity buttons.
- [ ] For each role with donor access, open Donor registry. Check the full search hint, open Register donor and dismiss the unchanged form with Escape.
- [ ] Sign out for each role and verify the sign-in form returns.

The connected public portal and authenticated workspace are the current testing targets. Use [the local testing guide](TESTING.md) and [the chapter acceptance worksheet](../docs/PILOT-ACCEPTANCE.md). The worksheet records the December technical rehearsal and outstanding chapter review.

## Historical connected improvement checks (18 November 2026)

- 59 backend tests pass with 510 assertions, including the real-HTTP session/CSRF flow, assigned access, donation counts, controlled stock/expiry, recipient alerts, restricted encrypted clinical history and actual SQLite recovery/tamper checks.
- 45 frontend tests pass. The new connected operations scenario covers review-before-write, uncertain retries, unsaved entries, Philippine time conversion, stock verification, assignment grants, catalog/results, independent review, alert acknowledgement, isolated restore confirmation and clearing on sign-out.
- Regression checks also cover late private responses after sign-out/navigation, public-count expiry during refresh, publication retry conflicts, revoked administrator/password sessions and rejection of file-backed SQLite test targets.
- New screens and modules use the existing same-origin authenticated workspace and contain no demo-store imports.
- Native/browser automation hosts were unavailable; pixel/device/screen-reader review remains outstanding. Production MySQL recovery is not verified.

## Historical foundation and Phase 2 checks

- All JavaScript modules pass `node --check`.
- 37 automated checks pass using `node --test frontend/tests/*.test.mjs`.
- Nine behavior tests cover role restrictions, input validation, donor corrections, explicit assessments, donation-history reconciliation, duplicate prevention, inventory verification and terminal transitions, public snapshot separation, report date filters, CSV safety and escaped markup.
- Eight contrast tests verify selected text pairs at 4.5:1 or better.
- One demo DOM integration test exercises the actual event handlers and rendered pages from public home through donor workflows, inventory, reports, notification simulation, user administration, recovery, settings, role denial, error retry and exit.
- A separate connected-workspace DOM test covers sign-in, server-backed overview, review-before-save, stale-version comparison, retained drafts, unchanged-key registration retry, URL filters, audit inspection, permission refresh, expired sessions and logout.
- Five API-client checks cover CSRF cookies, structured validation, safe service errors, request deadlines and navigation cancellation. Seven workspace-view checks cover server totals, permission-aware states, filtering and pagination, safe output and Philippine-time rollover. Two asset checks cover relocated stylesheets and the connected dependency boundary.
- JavaScript syntax checks pass. The staff entry and all new connected stylesheets/modules return HTTP 200 from Laravel.
- The existing Laravel asset feature test passes with 13 assertions. No PHP or database change was required for Phase 2.

Happy DOM 21.0.4 is now a locked root development dependency installed with `npm.cmd ci --ignore-scripts --no-audit --no-fund`. It is not a runtime dependency or part of the served frontend. The root `npm.cmd run test:all` entry and GitHub workflow provide repeatable checks; a remote CI run must be verified separately after publication.

## Manual review still needed

DOM tests do not render pixels. A visual browser review at 360px, 768px, 1024px and 1440px, 200% zoom, keyboard-only operation, dialog focus restoration, screen-reader announcements, touch use and slow connections remains necessary. CSS provides responsive behavior; that is not equivalent to evidence from each target device. Do not claim a pixel-perfect or formally accessibility-certified result.

Suggested review: public hero and navigation; published, stale and unavailable stock; staff sign-in; all permitted staff routes; donor/stock dialogs; wide-table scrolling; mobile More navigation; report CSV download; browser back/forward; missing records; native invalid-field feedback; reduced motion. For the connected workspace, review mobile record cards, two-step dialogs, conflict choices, discard confirmation, account access refresh and long names/references.

## Intentional limits

The public landing page links to published availability and the authenticated staff workspace. The fictional demo was retired on 2 December 2026. Recorded clinical information, inventory, shortage jobs and local SQLite isolated recovery are now connected as described in IMPROVEMENTS.md. Explicit public snapshots and aggregate reports are connected. External SMS, production publication approval and production recovery remain separate work. Passing DOM tests does not establish production readiness.

## Backend foundation verification

The backend-connected workspace is available at http://127.0.0.1:8000/workspace after local account provisioning. It does not load the demo store. See backend/README.md and docs/backend/FOUNDATION.md.

Earlier checks for the backend foundation (before this frontend milestone):

- 22 Laravel tests pass with 141 assertions, including actual HTTP cookies, CSRF protection, login/logout, persistence, permissions, idempotency, concurrency checks and asset delivery.
- 19 frontend checks pass, including the new connected-client DOM workflow for API errors, validation, successful saves, stale-version conflicts and logout.
- JavaScript syntax checks pass. CSS, connected modules, staff entry and health return HTTP 200.
- Database verification is SQLite only. No MySQL result or production readiness is claimed.
- On Windows, the real-HTTP test needs permission to clean up its temporary process tree; the sandbox's taskkill restriction can hang cleanup. It was run successfully outside the sandbox. The HTTP test uses its own temporary database and stops its own server.

The two existing stylesheet files now live in css/, and both static and backend-served entries reference that location.

Verified on 18 November 2026: [GitHub Actions run 44144278513](https://github.com/Kazieess/blood-repository-system/actions/runs/44144278513) passed frontend checks on Windows/Linux (45 tests each), SQLite backend checks (59 tests, 510 assertions) and isolated MySQL 8.4.13 checks (55 tests, 444 assertions). SQLite-specific backup and HTTP tests run in the SQLite job. This is automated compatibility evidence, not production recovery or browser acceptance.

## Local performance measurements (21 November 2026)

A fixed sequential HTTP sample requested `/workspace`, three stylesheets, seven JavaScript modules, and the primary logo. Before the repair, the two measured batches took 6,686 ms and 5,962 ms; every asset started Laravel and set session cookies. After the asset fast path and revised launcher, the batches took 472 ms and 159 ms, with no asset session cookies. The revised wrapper reached its first workspace response in 1,897 ms in that run; a separate run measured the listener ready at 948 ms. Cold framework startup remains variable; an earlier readiness probe timed out and was investigated before these successful runs.

These are local HTTP timings on this machine, not browser rendering, production throughput, or guaranteed startup times. The fixed sample does not cover every authenticated operation. Browser automation was unavailable during this task. The real-HTTP regression now exercises the local router, public asset headers/ETags/HEAD, private-file denial, and existing authenticated session/CSRF workflows. A second launcher was confirmed to reject an occupied port without stopping the existing process. All temporary measurement servers were stopped.

Local verification completed before the 23 November resumption: 51 frontend tests passed with no failures/skips; JavaScript syntax checks passed; 63 backend tests passed with 557 assertions against isolated SQLite data. PHP formatting and asset-path checks passed. Added regressions cover recipient-scoped alert polling, batched staff validation, cancellation while shared CSRF preparation is pending, fewer initial requests, and the sign-in form layout structure. The Windows start shortcut also correctly rejected an occupied test port. Remote CI for these changes is tracked separately below when verified.

Verified on 23 November 2026: [GitHub Actions run 45091263644](https://github.com/Kazieess/blood-repository-system/actions/runs/45091263644) passed all four jobs for performance commit `e08101a`: frontend on Windows/Linux, backend SQLite, and isolated MySQL 8.4.13. This verifies the performance regressions across those environments; visual browser acceptance remains pending.

## Connected-only application and forecasting (2 December 2026)

JavaScript checks and 47 frontend tests passed. The isolated SQLite backend suite passed 65 tests with 584 assertions. The real HTTP checks confirm the public home links to approved availability, former fixture JavaScript paths return 404, and anonymous requests cannot read forecasts. Isolated release-event tests verify training, Philippine day boundaries, stock scope, method selection, and removal of stale predictions. The forecast is awaiting verified history for operational evaluation. Browser automation and Word render tooling were unavailable in this session.
