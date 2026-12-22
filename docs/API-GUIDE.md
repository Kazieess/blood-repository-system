# Blood Repository API Integration Guide

Run `.\start.cmd` from the project root and use `http://127.0.0.1:8000` consistently. Laravel serves the pages and API from the same origin. Staff endpoints require a valid session, an active account, and permission for the requested operation or record.

## Connect a page to the API

Use the existing [browser API client](../frontend/src/api.js). It sends session cookies and JSON headers, prepares the CSRF cookie for writes, and surfaces validation and request references. Use `api.login(email, password)` with values from the sign-in form. Never hard-code credentials. For requests from another client, use one cookie jar, first GET `/sanctum/csrf-cookie`, then URL-decode the `XSRF-TOKEN` cookie and send it as `X-XSRF-TOKEN` on writes. Retain cookie updates after login and send `Accept: application/json`. This contract is for the same-origin session workflow. Partner integrations need a separate approved authentication contract.

```js
import { api, request } from '/src/api.js';

await api.login(email, password);
const { data: account } = await api.me();
const result = account.permissions.includes('reports.read')
  ? await request('/api/v1/forecasts/releases')
  : null;
```

Use a provisioned account with fictional records during development. Start with `GET /api/v1/health` and `GET /api/v1/public/availability`, then exercise sign-in and `GET /api/v1/me`. Public availability may return empty counts when a snapshot is unavailable or stale.

## Route map

Paths below are relative to `/api/v1`. See [registered routes](../backend/routes/web.php), [controller validation](../backend/app/Http/Controllers/Api), and the [operations permission matrix](backend/OPERATIONS.md) for each action's requirements. Obtain the exact method and path list from inside `backend` with `php artisan route:list --path=api/v1 --except-vendor`.

| Area | Available routes |
| --- | --- |
| Public | GET `/health`, `/public/availability`, `/auth/recovery` |
| Account access | POST `/auth/login`, `/auth/logout`, `/auth/password`, `/auth/forgot-password`, `/auth/reset-password`. GET `/me` |
| Staff | GET/POST `/staff`, PATCH `/staff/{staff}`, POST `/staff/{staff}/password` |
| Donors | GET/POST `/donors`, POST `/donors/match`, GET/PATCH `/donors/{donor}` |
| Assignments | GET `/assignments`, GET/PUT `/assignments/{donor}` |
| Donations and links | GET/POST `/donors/{donor}/donations`, PATCH `/donors/{donor}/donations/{donation}`, GET `/donors/{donor}/units`, POST `/inventory/{unit}/source` |
| Inventory | GET/POST `/inventory`, GET `/inventory/{unit}`, POST `/inventory/{unit}/transitions` |
| Alerts | GET/POST `/stock-rules`, DELETE `/stock-rules/{rule}`, GET `/stock-alerts`, POST `/stock-alerts/reconcile`, POST `/stock-alerts/{alert}/acknowledge`, POST `/stock-alerts/{alert}/sms` ([manual local setup](HOSTING-EMAIL-SMS.md#4-textbee-for-a-local-student-project)) |
| Clinical | GET/POST `/clinical-catalog`. Private entry routes under `/donors/{donor}/clinical/{category}` cover list, create, correction, review and history. |
| Reports | GET `/reports/{kind}`, POST `/reports/{kind}/export`. Supported kinds are `inventory`, `expiry`, and `donations` with their respective permissions. |
| Forecast | GET `/forecasts/releases` |
| Publications | GET/POST `/publications`, POST `/publications/{snapshot}/withdraw` |
| Recovery and audit | GET/POST `/backups`, POST `/backups/{backup}/restore-copy`, GET `/audit-logs` |

List routes commonly return `data` plus `meta` for pagination. Use endpoint-specific filters. For example, `GET /api/v1/donors?q=QA&blood_type=O%2B&per_page=10` searches only accessible records. Protected endpoints allow up to 120 requests per minute per authenticated staff account. The public availability and health limits are 60 and 30 requests per minute respectively. Login and recovery writes have separate throttles.

## Stock and filter behavior

Report pages include `meta.export_limit` (currently 5,000 groups). Compare it with `meta.total`, the number of matching groups across all pages. A group can represent many units or donation events. For example, 5,001 units in 5,000 groups can be exported. Narrow the filters if there are more groups than the limit. The server rechecks the limit at export time. If you edit filters during CSV preparation, the workspace discards the earlier download. Apply the updated filters and download again.

- Report responses use `meta.total` for the number of matching groups and `meta.filtered_quantity` for the sum across those groups. Inventory counts include all matching states. Donation events include voided events when present. Use the state breakdown to distinguish those from completed events. The page subtotal covers only the rows displayed.
- Donor and staff search treats percent and underscore as literal characters. The search string `0` is a real filter.
- SQLite snapshot creation checks the stored encrypted file before reporting completion. A retry with the same key checks its size and checksum. A missing or changed file returns HTTP 409. Investigate the run before creating a new backup. An isolated restore still requires its own integrity checks.

- Inventory lists, unit details and linked donor units expose `stock_state` using the inventory report rules. Use this value for the current label. The stored `status` preserves the last recorded workflow state. A previously available unit can now be expired or unverified. Released and discarded units retain their terminal state even after their expiry date.
- `GET /api/v1/inventory/{unit}` includes `data.allowed_actions` for the signed-in staff member. An empty list means no stock transition is offered. Refresh after a conflict. Laravel checks the unit again under lock when saving.
- Inventory and expiry reports accept `blood_type`. Donation reports and donation exports reject that filter with HTTP 422. Date ranges are inclusive Philippine dates. Apply changes before exporting. A CSV queries the current matching groups across pages, so concurrent changes can affect the results.
- `GET /api/v1/public/availability` includes `checked_at` in UTC. Use the difference between `valid_until` and `checked_at`, deduct request time and remove counts at expiry. Only the available state may show stock or contact details. Older responses without the check time fall back to the device clock.
- POST `/publications` accepts an optional `additional_banks` list. Each entry must contain a unique internal `location` and an approved `public_label`. Publish all selected banks together. The public response groups counts by approved label. `facility_contact.banks` includes labels with zero available bags. Optional phone and hours apply only to the first bank.
- POST `/staff/{staff}/password` requires `users.manage`, a different active staff account, current record version, administrator password, matching new password fields and a reason. DELETE `/stock-rules/{rule}` requires the creating administrator, version and reason. Both actions are audited.

## Writes and errors

Clinical write permissions and read permissions are separate for each donor and category. Create, retry and correction responses for a writer without read access contain only `data.id`, `data.version` and `data.status`. They omit the clinical payload, source, reviewer and other private fields. A revoked assignment blocks further submissions. A review requires both read and review access. Revision history accepts positive page numbers.

For a category with write access only, use `GET /api/v1/donors/{donor}/clinical/{category}/form`. It returns only `catalog`, with active input definitions for laboratory entries and an empty array for screening or eligibility. This endpoint never includes entries, history or totals. The regular list still requires read access.

The workspace sends `catalog_versions` on laboratory creates and corrections. This maps every active field key to its version. A mismatch returns HTTP 409 before saving. Reopen the form and compare the current labels, units and choices with the source document. Older API clients that omit this map still use the server's current definitions.

Keep the form open until the response confirms the requested operation. For example, verify the saved record ID, the updated assignment and version, or the isolated recovery copy ID with successful integrity and count checks. An incomplete reply can follow a committed change. Check saved records before retrying, and keep the original key for an unchanged retry. A report download requires CSV content, the expected report filename and a nonnegative row count.

Create routes for donors, donations, units, clinical entries, staff, publications, and backups use an `Idempotency-Key`. Generate a UUID once for the intended submission. When delivery is uncertain, retry the identical body with the original key only where supported. Generate a new key for a different submission. Correction routes with a `version` field require the latest saved record version and the reason when applicable. A stale version requires reviewing the newer record before resubmitting.

| HTTP result | Client response |
| --- | --- |
| 200 / 201 / 204 | Read the endpoint response. A 204 has no body. |
| 401 / 419 | Recover the session and CSRF state. Ask the user to sign in again when required. |
| 403 / 404 | Show access denied or unavailable. Record scope can intentionally return 404. |
| 409 / 422 | Reload stale versions or show field errors. Preserve pending input. |
| 429 / 503 | Respect rate limits or show temporary unavailability. Check the record before retrying uncertain writes. |

Display the safe message and `X-Request-ID` when available. Avoid logging credentials, clinical fields, and request bodies.

## Forecast contract

`GET /api/v1/forecasts/releases` requires `reports.read`. An authorized request without a configured inventory group receives HTTP 200 with the following body.

```json
{
  "data": {
    "status": "insufficient_data",
    "message": "Configure a blood type, component and storage location before reviewing recorded releases."
  }
}
```

For a configured group with insufficient verified history, the response includes `scope` and `activity`. The latter contains the 365-day window (`from`, `through`), `units`, distinct `release_days` and releases in the last seven completed days (`last_seven_days`). All dates use Philippine time.

`stale` and `unavailable` also return a status and message without predictions. A `ready` result includes `scope` (blood type, component, location), `generated_at`, `cutoff_date`, coverage start, model name/version, evaluation dates, both MAEs, selected method, 28 observed daily counts in `history`, and seven `forecast` values. Each daily row includes `date` and `units`. The [forecast guide](ML-GUIDE.md) explains verified data preparation and the offline training command.

The repository uses its own application API. Training and forecasts need no external service or API key. Password reset delivery and any SMS provider configuration remain separate from this integration.

## Registration and overview

Before confirming a new registration, the workspace posts only `name` and `municipality` to `/api/v1/donors/match` with session and CSRF protection. This read-only check returns a `possible_match` boolean for active assignments. It compares both fields using database lowercase matching. Spelling, spacing, accents and database collation can affect results. A match prompts staff review. A negative result cannot establish a unique identity. No records are merged or blocked automatically.

If a registration response is interrupted, retry the unchanged entry with its original key. A revoked assignment prevents a retry from returning the donor. Check access before starting a new registration.

The dashboard uses `GET /api/v1/donors?overview=1` for up to five recent summaries, completed donation counts and `meta.total` within the same assignment scope. Use ordinary registry and detail requests for full pagination and permissions.

## Publication history and withdrawal

Authenticated publishers can call `GET /api/v1/publications` to see up to ten updates, newest first. Use the server's `checked_at` and per-row `state` when displaying history. Only the latest update can be `available` or `stale`. Older updates are `superseded` unless already `withdrawn`. A stale or withdrawn latest update keeps all older counts and contacts hidden.

If another update replaces the selected publication while a withdrawal form is open, the withdrawal returns HTTP 409. Refresh history and review the latest publication before deciding whether to withdraw it. Never retry against another ID automatically. Repeating a completed withdrawal on the same ID is safe.

## Public facility contact

Staff with `availability.publish` can include optional `public_phone` and `public_hours` fields when reviewing and confirming a publication. Use a facility line approved for public display and give hours in Philippine time. The public availability response includes `facility_contact` with the approved label, phone and hours, or null. Contacts expire with the publication, including when stock changes or staff withdraw it. Existing publications work without contact details. Apply the new migration before publishing.
