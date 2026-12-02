# Frontend design

The public home pairs a single availability action with locally hosted ruby-drop artwork. On narrow screens, the action appears above the artwork. Staff sign-in sits in the header and password assistance in the footer. Availability shows publication time and a clear state for current, stale, and unavailable counts. The public pages share the established Blood Repository branding.

Staff sign-in pairs the credential form with chapter artwork on desktop and a compact introduction on phones. The workspace overview shows account-scoped totals and shortcuts to permitted tools. Staff pages use role-based navigation, desktop tables and mobile record cards. Data-entry flows distinguish editing, review and saved records. API errors retain recoverable input where appropriate. The server controls access to every private record.

The release forecast follows the reports permission. It shows the stock group, date range, daily estimates, recent actual releases, and model comparison. Missing or stale results have a dedicated state and no estimate table. Staff can reach the page from the sidebar or the Workspace guide.

All four entry pages load `css/site-layout.css` last. It defines public header and footer alignment, shared action shapes, page gutters, staff section headings, and panel spacing. Each route keeps its own content and the authenticated workspace keeps its permission-aware navigation.

Use the [testing guide](TESTING.md) for keyboard, mobile, zoom, and visibility checks. Use [operations documentation](../docs/backend/OPERATIONS.md) for data and policy rules.
