# Connected improvement implementation

Implementation baseline: 9 November 2026. The user authorized Red Cross Administrator-managed assignments and separate clinical grants, with an initially empty configurable laboratory catalog. This document specifies development behavior, not medical policy or production readiness.

## Access checks during a save

Donor, assignment, donation, clinical, inventory, source-link, stock rule and publication writes recheck the active account, session version and required permission inside the transaction. Account rows for an assignment or rule are read together in ID order. A password reset or deactivation that commits before the account check prevents the pending write. A write that already holds the account lock can finish first. This check complements the existing grant and record version checks.

## Concurrent corrections on local SQLite

SQLite starts explicit transactions in `IMMEDIATE` mode so a writer waits its turn before checking assignments and reading versions. When two assigned staff submit corrections against one version, only one correction should commit. The other request gets HTTP 409. Keep the draft, choose **Load latest record**, compare the fields and review before saving again.

Run `npm.cmd run test:backend` from the repository root with PHP cURL and SQLite enabled. `HttpIntegrationTest` starts two loopback servers on a temporary SQLite database. It checks that concurrent registration retries create one donor, five competing edit pairs each advance the version once with the correct audit actor, and duplicate donation references count once. This checks write consistency on SQLite. MySQL concurrency and sustained load require separate tests.

## Access and migration

All operational donor reads, corrections, donation history and counts require an active donor assignment and the existing action permission. There is no administrator bypass for donor/clinical details. Red Cross Administrators can manage assignments using a reference-only queue and active operational staff directory. They may assign themselves explicitly. Assignment changes require a reason and current version. Revocation retains the row/version, clears grants and applies on the next protected request; re-grant does not reset the version. Inactive accounts remain blocked independently.

Migration assigns existing donor records to their original creator without clinical grants. New registrations inherit that creator assignment under their Red Cross-provisioned create permission. Other former chapter-wide visibility is removed; administrators assign other staff explicitly. No existing donor, account or audit row is deleted.

| Role | Assigned donors/donations | Assignment/grant administration | Inventory | Stock rules | Clinical catalog | Backups | Inventory/expiry reports | Publish availability | Staff accounts | Audit |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Red Cross Administrator | Read/create/correct | Yes | Read/write | Yes | Yes | No | Yes | Yes | No | Yes |
| Red Cross Personnel | Read/create/correct | No | Read/write | No | No | No | No | No | No | No |
| Barangay Health Coordinator | Read/create/correct | No | No | No | No | No | No | No | No | No |
| System Administrator | No | No | No | No | No | Yes | No | No | Yes | Yes |
| Report Viewer | No | No | No | No | No | No | Yes | No | No | No |
| Public visitor | No | No | No | No | No | No | No | No | No | No |

All visitors may read only the current public aggregate snapshot at `/availability`. Assigned donor readers may obtain donation reports over their accessible records. All active staff may change their own password; this does not grant staff-account administration.

Clinical read/write/review is separately granted per assigned staff, donor and category. A role or ordinary assignment alone grants no clinical access. Laboratory catalog administration does not grant access to results.

## Initial field dictionary

All identifiers are server-owned. Staff timestamps are UTC instants, displayed in Philippine time. No retention period is assumed; no delete endpoint is introduced for official events.

| Record | Fields and validation | Ownership / privacy |
| --- | --- | --- |
| Assignment | donor/user references; assigner; active boolean; distinct clinical grants from fixed action allowlist; positive version | Red Cross Administrator / restricted |
| Donation | UUID; unique documentary reference (1–80 letters/digits/underscore/hyphen); donor; actual donation date (YYYY-MM-DD, not future); location (2–100 chars); completed/voided state; version; creator/idempotency metadata | Assigned operational staff / private |
| Stock unit | Unique bag reference; entered blood type; component/location; explicit collection/expiry instants; verification/state/version; optional documentary source | Authorized inventory staff / restricted |
| Stock rule | Exact blood type/component/location; administrator-entered nonnegative threshold; explicit recipients; active/version | Red Cross Administrator / restricted |
| Stock alert | Rule; open/resolved condition; computed available count; acknowledgement per assigned recipient; timestamps | Rule recipients / restricted aggregate |
| Clinical entry | Donor/category; structured payload restricted to catalog; entered/reviewed status; recorder/reviewer; version; source/time; correction provenance | Assigned category permissions / sensitive |
| Backup | Opaque ID; run state; checksum/size; verification result; timestamps; internal encrypted artifact reference | System Administrator / restricted; artifact path not public |

Donation counts derive only from recorded completed events, not a lifetime claim or editable number. Voided events remain in history and cannot be reactivated. Unique references and retry keys prevent repeated recording of the same documentary event; identifying duplicate people requires separate approved reconciliation.

## Inventory and alerts

Expiry ordering applies only to verified, available, unexpired matching stock with a completed linked donation; expiry is an entered instant, with equality considered expired. No shelf-life, compatibility, suitability or medical-release calculation is supplied. Component/location values and thresholds are explicit staff-entered configuration, not inferred medical constants. Authorized staff manually verify/release. Pending, quarantined, spoiled, expired, released and discarded units are excluded from available counts. Release/discard are terminal; spoilage is a distinct labeled unusable status and cannot directly become available. Every transition has a reason and optimistic version check.

Rules are scoped to blood type + component + location; no threshold is seeded. Zero available units is out-of-stock. Low stock is a positive usable count at or below the configured threshold. Durable alerts represent one unresolved condition per rule, with acknowledgement separate from resolution. Repeating an acknowledgement preserves its original timestamp and audit entry. The workspace submits the condition the recipient saw and refreshes on a changed or resolved alert (HTTP 409). Replenishment resolves the condition; later shortage opens another alert. Evaluation runs after changes and via a scheduled reconciliation to account for expiry without user writes. Optional [local TextBee reminders](../HOSTING-EMAIL-SMS.md#4-textbee-for-a-local-student-project) require a configured recipient and manual confirmation. No scheduled texts or alert emails are sent.

The rule creator with alerts.manage can use DELETE /stock-rules/{rule} with version and reason. Deletion archives the rule, closes outstanding alerts and frees the scope for a new rule. Existing ownership comes from the earliest creation audit when available. Previously deleted scopes must be reconciled before rolling back the unique index if reused.

## Clinical boundaries

The catalog starts empty. Administrators define named laboratory fields with text/number/choice formats and optional units/reference text, supplying their own approved definitions. No tests, reference ranges or interpretations are seeded. Screening and eligibility records store staff-entered status/notes, not algorithmic clearance. Entry, review and correction are separate actions. Results are omitted from routine donor resources, stock views, aggregate alerts and audit values; access is rechecked on every request. Attachments remain out of scope.

## Recovery boundary

The first actual backup adapter targets the existing local SQLite configuration. Backups are private encrypted snapshots with checksums and application-key fingerprint metadata; the application key must be kept separately. Restore verification uses a new isolated file target and checks integrity/counts; it cannot overwrite the running database. MySQL backup/restore is explicitly unsupported until an approved MySQL service/tooling is tested. No production cutover, key escrow, offsite destination, retention deletion or guaranteed recovery objective is implied.

## API conventions

The operational routes listed immediately below are protected session/CSRF `/api/v1` routes; GETs require read access, writes use action authorization and atomic audit. List responses use `data` and pagination metadata. Validation 422, no access 403 or scoped missing 404, stale/duplicate 409; safe errors contain request references. Creation accepts a UUID `Idempotency-Key` where specified; corrections require current `version` and `reason`.

- `GET /assignments`: reference-only queue/staff directory for administrators; `GET|PUT /assignments/{donor}`: inspect/grant/revoke versioned assignments.
- `GET|POST /donors/{donor}/donations`, `PATCH /donors/{donor}/donations/{donation}`: scoped completed history, date/status filters, correction/void, retry-safe creation.
- `GET|POST /inventory`, `GET /inventory/{unit}`, `POST /inventory/{unit}/transitions`: expiry-ordered filters, unit history and versioned verify/quarantine/spoil/release/discard. Creation is retry-safe.
- `GET|POST /stock-rules`: administrator-entered scopes, thresholds and recipients, with versioned updates. `GET /stock-alerts`, `POST /stock-alerts/reconcile`, `POST /stock-alerts/{alert}/acknowledge`: recipient-scoped conditions, administrator reconciliation and acknowledgement.
- `POST /stock-alerts/{alert}/sms` accepts only the displayed `condition`. The server checks the active assignment, open condition and outstanding acknowledgement, reserves the receipt and audits before contacting TextBee. The receipt stores the outcome. Only definite rejections or quota limits permit another attempt.
- `GET /stock-alerts?summary=1` returns only `unacknowledged_open_count` for the current inventory recipient. The visible staff workspace polls 30 seconds after each response and refreshes on reconnect. Stock evaluation runs separately on the scheduler.
- `GET|POST /clinical-catalog`: administrator-managed laboratory definitions. Keys/formats are immutable; updates require a version and reason. Corrections cannot silently omit previously recorded laboratory fields, including retired definitions; restore an approved definition before correcting those entries. No default panel is installed.
- `GET|POST /donors/{donor}/clinical/{category}`, `PATCH .../{entry}`, `POST .../{entry}/review`, `GET .../{entry}/history`: category-scoped encrypted entries/revisions and access auditing. Creation is retry-safe. Categories are screening/laboratory/eligibility. Read and review grants are both needed to review. Self-review is disabled by the explicit `repository.allow_clinical_self_review` development setting. Corrections require re-review; deferral dates never automatically establish eligibility.
- `GET /donors/{donor}/clinical/{category}/form` requires the assigned category write grant and returns only input definitions. Staff with write access alone can submit a new entry without opening history. The workspace checks laboratory field versions on submission. See the [API guide](../API-GUIDE.md).
- `GET|POST /backups`, `POST /backups/{backup}/restore-copy`: technical administrator metadata, retry-safe encrypted SQLite snapshot and explicit isolated restore confirmation. No public backup download or running-database replacement endpoint exists.

Scheduler: `stock:evaluate` runs every minute when Laravel's scheduler is running. Set `REPOSITORY_BACKUP_AT=HH:MM` in the ignored local `.env` to enable daily backups at that Philippine time; an empty value leaves the backup schedule unconfigured. `repository:backup` and `repository:restore-copy {backup-uuid}` are technical CLI commands. The initial local snapshot capacity is explicitly limited to 16 MiB in configuration; large databases need a reviewed streaming/offsite strategy rather than increasing limits blindly. Keep the application key separately to recover encrypted backups and clinical entries. Restore copies contain private plaintext database data and stay under `storage/app/private/repository-restores`; they are never placed in a public directory.

SQLite snapshot implementation uses [VACUUM INTO](https://www.sqlite.org/lang_vacuum.html), with encryption, integrity and foreign-key checks and reconciliation against counts taken from the snapshot itself. This validates a local recovery copy, not a production recovery-time or availability guarantee.

Rollback: revert the corresponding feature commits and preserve a verified database snapshot first. Do not roll back/drop additive event tables on populated data merely to undo a UI change. No destructive migration command is part of normal setup.

## Connected completion milestone (verified 18 November 2026)

### Traceability

Blood units now have an optional, foreign-key protected donation link. Existing units are not guessed or deleted. An assigned worker with inventory write permission links an unlinked Pending/legacy Available unit by its completed documentary donation reference. Collection date and donation date must match in Philippine time. Linking is versioned, audited, permanent and resets the unit to Pending for re-verification. Source mistakes require an administrative reconciliation procedure; the API does not silently replace a source. Verification/release requires a completed linked donation. Unlinked units are excluded from usable stock and public publication. A donation with linked units cannot be voided or have its date changed. Clinical entries may optionally identify a donation belonging to the same donor; association is immutable and retained in encrypted revisions. No clinical clearance prerequisite is inferred.

GET /donors/{donor}/units returns a paginated source trace only to assigned donor readers with inventory.read. POST /inventory/{unit}/source accepts donation_reference, version and reason. Routine inventory responses expose only source_linked, never donor/donation identity or clinical results.

### Reports and public availability

Red Cross Administrators and Report Viewers receive reports.read for inventory/expiry aggregates. Assigned operational donor readers can obtain donation aggregates over their accessible donors only. Report Viewers do not receive donor profiles or donation reports. GET /reports/{kind} supports inventory/expiry/donations with from/to dates, exact location, inventory blood type and page. Inventory dates refer to collection, expiry dates to expiry, donation dates to the recorded event; date boundaries use Philippine time. Pages contain 25 groups. POST /reports/{kind}/export returns formula-escaped CSV in JSON (csv, filename, row_count), up to 5,000 groups, and requires a successful audit write. Exports contain no donor identity or clinical payload.

Red Cross Administrators receive availability.publish. GET/POST /publications lists/prepares publications; POST /publications/{snapshot}/withdraw withdraws without resurrecting an older publication. Publishing requires explicit disclosure confirmation, one or more distinct storage locations with unique approved public bank names, validity of 1 to 1,440 minutes and a reason. Stock rows contain blood type, component label, public location label and aggregate count. Administrators can also approve an optional public phone and hours for the first bank. These are attached to the publication and disappear when it expires or is withdrawn. First included expiry caps validity; subsequent inventory writes invalidate it. No snapshot is automatically published or sent externally. Only the newest publication is served. Retry keys require unchanged inputs.

The new /availability page reads GET /api/v1/public/availability without login. State is available/stale/unavailable; stale and unavailable return empty counts. Visitors can filter approved counts by bank. A compact note records the check time and clarifies that counts cannot guarantee release or reserve a bag. The page refreshes while visible and removes counts at expiry. Publication is an as-of snapshot, not live reservation/medical approval. The / route is the public landing page. The fictional demonstration was retired on 2 December 2026.

### Account administration and recovery

System Administrators receive users.manage. GET /staff provides paginated name/email search, POST provisions an account, PATCH /staff/{id} updates name, role and active state. All writes require the administrator's current password and a reason; updates also require the current record version. Initial passwords must contain 12 to 128 characters, including uppercase and lowercase letters, a number and a symbol. Create retries use a UUID and keyed input digest; no plaintext password is persisted or audited. Email is immutable in this milestone. Administrators cannot change their own access or remove the last active System Administrator. Role/activation changes increment session version, revoke all donor assignments and category grants, and invalidate reset tokens. Red Cross Administrators must explicitly reassign access after a role change/reactivation. No clinical grant is inherited from a technical role.

POST /staff/{staff}/password lets a System Administrator reset another active account with current_password, password, password_confirmation, version and reason. It requires reauthentication, invalidates previous sessions and reset tokens and audits the change without passwords. Use Change your password for your own account.

/recovery supports disabled-email guidance, reset-link consumption and authenticated password changes (/recovery#change). POST /auth/password confirms the old password, rotates session version and preserves the current session. POST /auth/forgot-password has a generic response and login throttling; POST /auth/reset-password consumes a single-use broker token (60-minute default expiry) atomically with audit/password changes. Other sessions fail on their next protected request. Reset tokens/email are in the email URL fragment, removed from the address bar on loading; no token is sent as a URL query to the app server.

### Local account recovery without email

For a fictional local account, a different active System Administrator can assist the verified account holder at a supervised project terminal. From the project root run `powershell -NoProfile -ExecutionPolicy Bypass -File ".\scripts\backend.ps1" -Action recover`. The administrator authenticates, verifies the intended staff email, and lets the account holder enter and confirm their new password privately. Keep control of the terminal. Previous sessions and outstanding reset links are invalidated. The audit entry records the administrator and affected account. A forgotten sole administrator password requires a separate recovery decision. Production recovery remains subject to chapter approval.

REPOSITORY_PASSWORD_RESET_EMAIL defaults false. Configure an approved mail service and APP_URL before enabling it; log/array/failover mail transports cannot enable recovery. The status endpoint checks the resolved SMTP transport without sending a message. Verify delivery with a private inbox.

To test locally, start a private loopback SMTP capture service and use a fictional staff account. In the ignored backend .env set MAIL_MAILER=smtp, MAIL_HOST=127.0.0.1, MAIL_PORT to the capture port, MAIL_FROM_ADDRESS to repository@example.test, APP_URL to the local server URL, and REPOSITORY_PASSWORD_RESET_EMAIL=true. Clear any cached Laravel configuration and restart the server. Request a link at /recovery, open it in the capture inbox, change the password and sign in. Treat the message as a credential. Disable the flag and clear the capture inbox afterward.

From the project root run powershell -NoProfile -ExecutionPolicy Bypass -File ".\scripts\backend.ps1" -Action check for the local operations check. The check reports scheduler heartbeat and successful stock reconciliation independently. A failed stock:evaluate clears its success marker. An absent or older-than-five-minute marker reports NOT READY. After correcting the issue, run stock:evaluate or wait for the next scheduled run and repeat the check. For a missing heartbeat, start the same wrapper with -Action schedule in a second terminal and check again after one minute. Daily snapshots need SQLite and a valid 24-hour Philippine time. Framework password broker behavior follows [Laravel's password recovery documentation](https://laravel.com/framework/docs/passwords).

### Validation and deployment boundary

The MySQL CI job uses a disposable blood_repository_ci service database. Explicit REPOSITORY_MYSQL_TEST=isolated is required; normal tests continue using isolated SQLite. SQLite backup and temporary HTTP-server tests are excluded from the MySQL job and remain covered in the SQLite job. Neither passing MySQL feature tests nor the read-only repository:deployment-check command establishes production MySQL backup/restore, load capacity or deployment readiness.

The deployment check prints pass/fail labels only for environment, debug, HTTPS URL, session cookie settings, key presence, MySQL selection, writable directories, connectivity, migrations and recent scheduler heartbeat. Scheduler heartbeat runs every minute alongside stock evaluation. No hosting/mail provider has been selected. Hosting/TLS verification, production recovery/offsite retention, browser/device/accessibility acceptance and load testing remain pending. Follow [Laravel deployment guidance](https://laravel.com/framework/docs/13.x/deployment) when an approved host is selected. Do not configure a production database as a disposable test target.

Verified on 18 November 2026: [GitHub Actions run 44144278513](https://github.com/Kazieess/blood-repository-system/actions/runs/44144278513) passed frontend checks on Windows/Linux (45 tests each), SQLite backend checks (59 tests, 510 assertions) and isolated MySQL 8.4.13 checks (55 tests, 444 assertions). SQLite-specific backup and HTTP tests run in the SQLite job. This is automated compatibility evidence, not production recovery or browser acceptance.

### Isolated Windows recovery-mail check

Install the official [Mailpit v1.34.1 Windows amd64 release](https://github.com/axllent/mailpit/releases/tag/v1.34.1) under `.tools/mailpit-1.34.1/mailpit.exe` after comparing the ZIP SHA-256 with the published asset digest. From the project root run:

```powershell
Push-Location backend
try { & '..\.tools\php84\php.exe' vendor/bin/phpunit -c phpunit.xml tests/LocalRecoveryMailTest.php } finally { Pop-Location }
```

This optional test starts and stops a loopback inbox with a temporary message database, delivers a fictional account reset email over SMTP and consumes the link once. The ordinary workspace keeps its own mail settings. On the local development installation the approved daily SQLite snapshot time is 18:00 PHT. Keep the scheduler running and the computer awake at that time. Check the private backup run history for completion.

## Temporary settings rehearsal

Run `npm.cmd run practice:settings` from the project root. Choose a password for the practice operator and open http://127.0.0.1:8012/workspace in a private browser window. Sign in with `practice@example.test`. Leave the terminal open during the rehearsal and stop it with Ctrl+C. Each launch uses a new temporary SQLite database, application key and private storage directory. Use fictional inputs only.

Open Stock rules and Stock alerts to inspect the O+ practice scope, threshold of two units and the operator's out-of-stock alert. Open Laboratory catalog to inspect the optional Practice worksheet reference text field. Open Release forecast to inspect a seven-day forecast trained on synthetic history. These values exercise the software. Clinical decisions, procurement and public stock publication require approved inputs. Hosting for the rehearsal is loopback, alerts use the staff workspace, and external message delivery is disabled. The separate local SMTP check above verifies mail capture. To check the rehearsal automatically, run `npm.cmd run practice:settings -- --check`.

### MySQL recovery rehearsal in CI

The MySQL job runs the locked MySQL client and server in its disposable service. After the feature tests, it applies the application migrations and role seeds, creates a separate empty recovery database, and streams a logical snapshot into it. The job requires a nonempty source table list, compares the sorted table names, and checks that each restored table has the same row count as its source. Column definitions and individual row values are outside this comparison. An existing recovery database or a failed dump, import, or comparison fails the job. The source stays in place. The service and its test credentials expire with the job; no SQL dump is uploaded. Verify the job for the exact commit before citing a result.

Production still needs the selected host's backup retention and encryption configuration, separate recovery keys, a timed restore from the retained backup, and a cutover rehearsal with agreed recovery objectives.
