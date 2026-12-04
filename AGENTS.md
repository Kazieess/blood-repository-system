# Project working agreements

Read `IT-SIA - Synthesized-Project/Master Development Prompt - Blood Repository System.md` and the applicable policies in `MD FIles - AI Skills` before non-trivial changes. Preserve the established branding and real connected workflows. The user explicitly retired the fictional demo on 2 December 2026; do not restore demo roles, fixtures, or simulated operational screens. Apply framework-specific examples only to frameworks actually in use.

The connected backend now includes authentication, explicit Red Cross staff assignments, donor profiles, donation history/counts, controlled inventory/expiry, recipient alerts, restricted clinical records and local SQLite backup/isolated recovery. The connected completion milestone adds donation-to-unit links, aggregate reports, explicit public snapshots and staff-account/password administration. See `docs/backend/OPERATIONS.md` for the implemented access matrix, configuration and limits. Clinical interpretations, external SMS, production MySQL validation and production recovery/cutover remain separate approval-dependent work. Do not silently promote frontend fixture rules into approved production policy.

Backend source is in `backend`; static frontend source is in `frontend`. A portable PHP runtime may exist in `.tools/php84` and must not be committed. MySQL is the intended production engine; SQLite is an explicit isolated local/test option, not by itself evidence of MySQL verification. The separate isolated MySQL 8.4.13 CI suite has passed; see frontend/QA.md for evidence and exclusions.

Use server-enforced permissions, safe API responses, CSRF-protected cookie sessions, transactions for donor changes plus audit, and fictional test data. Never print environment secrets or record donor names, credentials, or request bodies in operational logs. Restrict audit access.

Keep `frontend/index.html` working as the real public landing page. Staff features must use authenticated API responses and must not import fictional donor fixtures. Test-only fixtures must remain isolated from served application code. Tests should verify real behavior, authorization and persistence. Run the relevant Laravel feature tests, frontend tests and asset-path checks before claiming completion.

After each completed and verified system update, commit the task-related changes, merge them into `develop`, push to `origin`, and verify the remote commit. The project owner authorizes this workflow for future updates without a separate Git request. Honor branch protections and any later instruction to hold a change.
