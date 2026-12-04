# Pilot acceptance worksheet

Use this sheet to answer one question with a chapter witness. Can authorized staff trace one fictional donation into the exact count a visitor sees, and does access disappear when it should?

**Chapter-witnessed run: pending.** Copy the worksheet for each run. Record the build, expected outcome and actual observation together. The chapter representative decides whether the observed behavior fits the approved workflow.

## Completed technical rehearsal — 3 December 2026 (PHT)

Build: `9bffcc5`, facility-contact feature branch. Codex operated a freshly migrated, isolated SQLite database and a separate loopback Laravel server. Three fictional accounts signed in over HTTP with separate cookie jars and CSRF tokens. The visitor had no staff session. An isolated headless Edge session exercised the served frontend at a 390 × 844 CSS-pixel viewport. All assertions below passed in one run.

| Check | Actual result |
| --- | --- |
| Initial state and role access | Public state was unavailable. After assignment, worker B opened the donor. Worker C received HTTP 404 for the same donor. B received HTTP 403 for laboratory records without the separate grant. |
| Traceability and totals | One completed donation and two pending units were recorded. Usable inventory was 0, remained 0 after linking Unit A, and became 1 after verification. The staff inventory report showed 1 available and 1 pending for the test location. |
| Publication | The anonymous endpoint returned exactly one group: B+, QA Component, QA Public Center, 1 unit. The response keys and stock-row fields matched the expected public fields. The phone was null. Fictional opening hours appeared in the browser. |
| Withdrawal | The public response returned unavailable, an empty stock list, and null contact. Refresh removed both the stock cards and facility contact from the public page. Staff usable inventory remained 1. |
| Revocation and audit | The signed-in worker opened the fictional donor in the narrow browser view. After revocation, the next protected donor request returned HTTP 404. The administrator's audit queries found assignment grant, publication, withdrawal, and assignment revocation events. |
| Narrow-screen layout | The public lookup and signed-in donor profile both fit the emulated 390-pixel viewport without page-wide overflow. |

The isolated server was stopped at the end of the run. The technical rehearsal used HTTP for the staff mutations; it did not exercise every staff form by hand. The worksheet below remains available for an independent chapter witness to record their own observations, including keyboard/zoom, usability on the intended physical device, and operational acceptance.

## Prepare the run

| Record before starting | Entry |
| --- | --- |
| Commit from `git rev-parse HEAD`, date/time in PHT | |
| Dedicated local test database and server URL | |
| Fictional run label and unique storage location | |
| Browser, device, and browser profile per actor | |
| Chapter witness and person authorized to decide public disclosures | |
| Facilitator, tester, and count reconciler | |

Use a dedicated test installation with fictional accounts. Publishing replaces the newest snapshot for the entire installation. A unique facility name alone does not isolate a run. In a separate checkout of the agreed commit, follow the [local setup and account steps](../frontend/TESTING.md#3-prepare-and-start-the-connected-workspace). Keep the normal working database and its publications out of this exercise. Use the connected staff and public pages on the same test server. The port 8011 preview already contains a prepared publication and is suitable only for a public display check.

Suggested first baseline: integrated commit `209ceb2`. The optional phone/hours scenario belongs to `9bffcc5` or a later commit containing it. Select one build and record it above.

| Actor | How to use the account |
| --- | --- |
| A: Red Cross Administrator | Registers the donor, grants/revokes staff access, checks the inventory report, publishes and withdraws. |
| B: Red Cross Personnel | Receives a donor assignment with no clinical grants. Records the donation, links the unit and verifies it. |
| C: Red Cross Personnel | Has the same operational role as B but no assignment to this donor. Checks that the donor remains inaccessible. |
| Public visitor | Opens a separate signed-out browser profile. Checks the public page and response. |

Suggested team roles: Erich facilitates and records policy questions. Kyla operates the walkthrough with staff. Zie independently reconciles counts. Cindy checks server responses and audit records. Airon observes labels, focus, mobile layout and recovery after errors. The team may reassign these duties.

## Test inputs and expected count

Choose a unique fictional location and a single blood type/component group. Use two fictional unit references, one completed donation reference, and the current Philippine date for both donation and collection. Choose future expiry times for the test. These inputs exercise the software; the test dates do not establish shelf life or suitability.

| Point in the run | Unit A | Unit B | Expected usable count for this group |
| --- | --- | --- | --- |
| Both units registered | Pending | Pending | 0 |
| Source linked, before verification | Pending, linked | Pending | 0 |
| Authorized verification of A complete | Verified, linked and unexpired | Pending | 1 |

## Witnessed walkthrough

Record one of **pass**, **fail**, **blocked** or **not run** per row, with the actual result. Preserve only fictional references and sanitized evidence. The public API is `GET /api/v1/public/availability`.

| Step | Action and expected observation | Actual / evidence / result |
| --- | --- | --- |
| 1. Baseline | Open the public page signed out in the fresh installation. The response has no published counts. A registers the fictional donor and records the donor reference. | Not run |
| 2. Assignment | A assigns B without clinical grants. B can open that donor. C opens the same profile URL and receives a scoped not-found response. A donor assignment alone gives B no clinical records. Check the protected response where applicable. | Not run |
| 3. Source and inventory | B records the completed donation, registers two pending units at the test location and links Unit A to the completed documentary donation reference. Compare collection dates in PHT before confirming the permanent link. Available stock remains zero. | Not run |
| 4. Verification | B verifies Unit A for this fictional scenario and leaves Unit B pending. Zie counts one available unit and one pending unit. A checks the inventory report for the same location and blood group, distinguishing stock states. | Not run |
| 5. Publication | A prepares a publication for that location, chooses a fictional public label, reviews the disclosure, enters a reason and confirms. The public visitor refreshes and sees one published unit for the expected type/component, the public label and publication time. Check the response for absence of donor details, bag references, staff identities and clinical values. | Not run |
| 6. Withdrawal | A withdraws with a reason. After refresh, the public API reports unavailable with an empty data array. The page no longer displays a count. Staff inventory still has one available unit. | Not run |
| 7. Revocation | A revokes B's assignment. On B's next protected donor request, the record is inaccessible. The administrator can trace the assignment and publication actions in the restricted audit trail. | Not run |
| 8. Device check | On the intended pilot device, repeat the public lookup and one permitted staff lookup. Record width, zoom, keyboard reachability and any action the participant could not complete unaided. | Not run |

**Optional contact check on the feature build.** Use fictional opening hours and leave the phone blank. Check the review summary, then confirm that the hours appear with the current publication and disappear after withdrawal. Record real public fields and their approver separately before any real publication.

## Decisions and follow-up

| Decision | Proposed lead | Evidence needed to close it |
| --- | --- | --- |
| Who assigns, revokes, publishes, withdraws and resolves a mistaken source link? | Erich with chapter operations lead | Named owners and an agreed exception procedure. Record any discrepancy with the implemented permissions. |
| Which fields may be collected or published, and under whose retention rules? | Chapter data owner with Cindy | Written field, purpose, access, retention and public disclosure decisions for the pilot scope. |
| What happens during an outage or count mismatch? | Kyla with staff, Zie and Airon | Observed failed connection/retry and agreed paper fallback, reconciliation owner and stop condition. |
| Can the pilot environment be recovered? | Cindy and Zie | Restore an isolated copy on the engine used for the intended pilot; record integrity checks, elapsed time and reconciliation. |
| Are forecasting or external delivery in the pilot? | Chapter owner with Zie and Cindy | Record included/deferred. Forecasting needs approved historical release coverage and later-period evaluation. Mail/SMS needs an approved provider, recipients and a delivery/failure test if included. |

### Run disposition

Record the affected workflow, actual versus expected result, evidence, owner and retest date for every failure or blocker. A disclosure or unexplained count mismatch stops use of the affected workflow with real records. Fictional-data investigation may continue.

Witness decision: ____  Date: ____  Accepted scope: ____  Outstanding exceptions: ____  Retest owner/date: ____

**Before a real-data pilot:** confirm scope, participants, permission and disclosure rules, approved clinical/catalog inputs if used, privacy/retention owner, fallback and recovery for the actual pilot environment. Record the witness's decision and exclusions.

**Before production:** rehearse a clean restore and rollback on the approved MySQL host, compare results with agreed recovery objectives, verify HTTPS/session configuration, scheduler and failure monitoring, and test supported devices and expected load. Verify any promised external delivery. Record support ownership and explicit release approval.

References: [operational access and traceability](backend/OPERATIONS.md), [test guide](../frontend/TESTING.md), [API guide](API-GUIDE.md), [forecast evidence requirements](ML-GUIDE.md).
