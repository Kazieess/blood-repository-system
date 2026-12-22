# Connected improvements: use and verification

Delivered for local SQLite development on 9 November 2026. Open http://127.0.0.1:8000/workspace after starting Laravel. /workspace uses staff authentication. The former demo at `/` has been retired.

## Start and migrate

Additive migrations have been applied to this workspace without resetting existing records. On another checkout, from the project root:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File '.\scripts\backend.ps1' -Action setup
powershell -NoProfile -ExecutionPolicy Bypass -File '.\scripts\backend.ps1' -Action serve
```

Existing records are assigned to their original creator, without clinical grants. New registrations inherit the creator assignment under their Red Cross-provisioned create permission. Other chapter-wide donor access is removed. Administrators manage further access through the reference-only Staff assignments queue. Sign out/in or use Refresh access after upgrading to refresh navigation.

## Screens and access

| Workspace route | Purpose |
| --- | --- |
| `#/donors` | Assigned donor search/profile and recorded completed-donation count |
| `#/assignments` | Red Cross Administrator reference-only queue, without unassigned donor names |
| `#/assignments/{donor UUID}` | Grant/revoke assignment and separate clinical actions |
| `#/donations/{donor UUID}` | Assigned donation history, date/state filters, correction and voiding |
| `#/inventory` | Inventory staff search/filters, entered expiry order and mobile cards |
| `#/inventory/{unit UUID}` | Unit history and controlled verification/quarantine/spoil/release/discard |
| `#/alerts` | Recipient-scoped shortage episodes, awareness and resolution |
| `#/stock-rules` | Red Cross Administrator thresholds and responsible recipients |
| `#/catalog` | Administrator laboratory field definitions; no patient results |
| `#/clinical/{donor UUID}?category=screening` | Assigned screening/laboratory/eligibility grants and revision history |
| `#/backups` | System Administrator encrypted snapshots and isolated recovery |

On mobile, Workspace guide links to permitted operational pages. Desktop tables have corresponding mobile cards. Entry dialogs use review-before-save, protect unsaved entries and retain drafts/recording keys after unconfirmed requests. Conflicts require a fresh record before preparing another correction. No write is retried automatically.

## Assignments and donations

1. As Red Cross Administrator, open Staff assignments and select a donor reference. Grant an active operational worker access, choose only their authorized clinical actions, add a reason, review and save.
2. As that worker, confirm the donor appears. Open Donation history from the profile and record an actual completed documentary event with a unique reference, date and collection location.
3. Reload to verify persistence and count. Use an event without linked blood units to test correction or voiding with a reason. Linked events cannot be voided or have their donation date changed. Voided events remain visible, stop contributing to the count and cannot be reactivated.
4. Revoke the assignment as administrator. Subsequent donor/history/clinical requests must be denied. Re-grant retains an increasing version, protecting against stale forms.

Counts describe recorded completed events, not guaranteed lifetime history. No duplicate-person reconciliation or medical donation interval is inferred. Administrators do not bypass assignment checks for patient details.

## Inventory and shortage alerts

1. As Red Cross Administrator or Personnel, register a fictional bag with recorded blood type, approved component/location labels, collection timestamp and entered expiry timestamp. Form times use Philippine time; no shelf-life calculation/default expiry is supplied.
2. Confirm the unit starts Pending and is absent from Available. As an assigned donor worker with inventory write access, link its completed source donation by documentary reference. Its donation date must match the collection date in Philippine time. Open **Record stock action** and select **Verify and mark available**. Confirm the recorded verification and enter a reason. Switching to another action hides and clears this confirmation. Check the action in review before saving.
3. Register a matching unit with a later expiry, link its completed source donation and verify it. Available results must list the earlier expiry first. Ordering does not authorize suitability or release.
4. Mark a unit Spoiled. Its text state remains visible and it leaves usable stock. Pending/quarantined/spoiled/expired/released/discarded units are excluded from Available. Stale or repeated terminal actions fail.
5. As administrator, configure an approved threshold, exact blood type/component/location and responsible inventory staff. No threshold is seeded. Zero usable stock is out-of-stock; a positive count at or below the threshold is low stock.
6. As a recipient, acknowledge an alert. Awareness does not resolve the shortage. Replenishment above threshold resolves it; a later shortage opens another episode.
7. As the rule creator, use **Delete rule** on a disposable rule. Review its scope, enter a reason and confirm deletion. Check that its open alerts close and that another administrator cannot delete your rule.

The workspace notice checks unacknowledged open alerts every 60 seconds while an inventory user is online and the page is visible, and after acknowledgement/relevant stock changes. Refresh failure is explicit. Polling sends no messages. **Text me** is a separate, optional TextBee action for the assigned recipient. Leave it untouched during routine testing to avoid real SMS charges.

For expiry reconciliation without a user write, run the scheduler in a separate terminal from the project root:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File '.\scripts\backend.ps1' -Action schedule
```

The helper uses the portable runtime when available, otherwise compatible PHP on PATH, and enters the backend directory before starting the worker. Keep the terminal open during local testing; stop with Ctrl+C. Stock evaluation runs every minute. Administrators can also use Reconcile now. Production needs its own scheduler configuration.

## Restricted clinical records

1. Configure the approved Laboratory catalog as Red Cross Administrator. It starts empty. Definitions have stable keys, display names, text/number/choice formats, optional units/reference text, and required/active settings. No panel, reference range or diagnostic interpretation is supplied.
2. Grant separate category View/Write/Review permissions on the donor. Review also requires View. Ordinary assignment and System Administrator access alone do not permit clinical reads.
3. From the assigned donor profile, open Restricted clinical records and enter the source reference, observation/source time, category values and notes. Review then save.
4. A second authorized assigned worker reviews the documentary source and entry. Self-review of one's latest edit is disabled by the explicit development setting.
5. Correct an entry with a reason. It returns to Recorded, clears approval and requires review again. Encrypted revision snapshots preserve definitions/provenance and correction reasons. Routine donor resources, stock alerts and general audit records omit clinical values.

Screening is staff-recorded status/notes. Eligibility is a staff decision and optional deferral date; reaching that date does not automatically establish eligibility. Laboratory entries retain their definition snapshots. No analyzer integration, attachments, automatic diagnosis or automatic eligibility/release rule is implemented.

## Encrypted backup and isolated recovery

1. As System Administrator, open Backup & recovery and create an encrypted snapshot with a reason. After an interrupted response, check run status or retry the unchanged entry. Failed runs are explicit.
2. For a completed snapshot, select Restore isolated copy, read the notice, confirm and review. The server creates a new private copy and checks integrity, relationships and snapshot counts. It never replaces the running database.
3. Check the verified timestamp and copy reference. Files are under `backend/storage/app/private/repository-backups` and `repository-restores`, outside Git/public assets. Restored copies contain private database data; restrict filesystem access. Keep the original application key separately to recover backups and encrypted clinical entries.

Set `REPOSITORY_BACKUP_AT=HH:MM` in the ignored local `.env` only for an approved daily Philippine-time schedule, then run the scheduler. Blank means no configured daily backup. Snapshot capacity is explicitly limited to 16 MiB for this synchronous local adapter. CLI commands `repository:backup` and `repository:restore-copy {backup UUID}` support the same workflow for authorized server operators.

Production cutover, retention deletion, key escrow, offsite storage, recovery objectives, MySQL backup/restore and large-database streaming remain deployment-specific work. Code and environment secrets are separate recovery responsibilities.

## Verification

```powershell
npm.cmd ci --ignore-scripts --no-audit --no-fund
npm.cmd run test:all
```

Tests cover assignment isolation, grants/revocation, donation reconciliation, retry/version protection, expiry boundaries, stock transitions, recipient alerts, encrypted clinical revisions/review, actual snapshot/recovery and tamper rejection, and real HTTP cookies/CSRF. DOM tests exercise the connected screens, form review, uncertain drafts, clinical controls, alert acknowledgement and session clearing.

Visual/browser/device/screen-reader review remains unverified: the native/browser automation hosts were unavailable. DOM tests are not pixel rendering or formal accessibility certification. MySQL and production hosting/recovery are not claimed.

See [testing guide](TESTING.md), [current decisions/contracts](../docs/backend/OPERATIONS.md) and [OpenAPI](../docs/backend/openapi.yaml).

## Next connected sequence: traceability, reporting and administration

After pulling this milestone, run the existing setup command to apply additive migrations. Existing data is preserved. Unlinked legacy units require source linking and re-verification before they count as available.

1. Record a completed donation as its assigned worker. On an inventory unit, choose **Link source donation**, enter that donation's documentary reference and a reason, review, then save. Its Philippine collection date must match the donation date. Verify the unit again. Open **Linked blood units** from the donor profile to check the trace. The source link is permanent; check the documentary source carefully.
2. In **Inventory reports**, compare grouped stock totals and expiry filters with saved units. Download filtered CSV. **Donation reports** include only your assigned records; a Report Viewer receives inventory/expiry reports only.
3. As Red Cross Administrator, open **Public availability**. Select a location and its approved public name. Use **Add another blood bank** for a second location. Each location and public name must be unique. Enter the validity duration, approve disclosure, review and publish. Open http://127.0.0.1:8000/availability signed out. Filter by bank and compare the aggregate counts. After a stock change, use **Refresh availability** and check that stale counts disappear. Withdraw the test publication when finished.
4. As System Administrator, open **Staff accounts** and create a fictional account. Sign in as that account in another browser profile. Use **Reset password** for that account, confirm your administrator password and review the change. Passwords must stay hidden in review. Confirm the old session fails on its next request and the new password works. Changing a role or active status must revoke donor grants. Self-demotion and self-deactivation are blocked.
5. Open **Change your password** from Workspace guide, or /recovery#change. Test current-password validation and the new login in a separate browser profile. /recovery explicitly states that reset email is unavailable until an approved mail service is configured. No email is sent by the default development configuration.
6. Run the normal automated checks. The separate npm.cmd run test:mysql command requires a disposable MySQL service and REPOSITORY_MYSQL_TEST=isolated; do not point it at your working database. GitHub CI supplies the isolated service automatically.

Technical preflight (read-only, expected to report missing production configuration locally): from backend, run the compatible PHP executable with artisan repository:deployment-check. It does not deploy anything. Keep the scheduler running during alert/heartbeat testing. See [browser checks](QA.md) for automated coverage and remaining physical device tests. Hosting, mail delivery and production MySQL recovery still need the selected deployment environment.
