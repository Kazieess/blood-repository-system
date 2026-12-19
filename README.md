# Blood Repository System

Davao del Sur Blood Repository and Donor Monitoring System: a public availability portal and a Laravel-connected staff workspace. This is a development baseline, not a production release.

The connected workspace implements session authentication, explicit Red Cross assignments, donation history/counts, controlled inventory, recipient-scoped alerts, encrypted clinical entries/revisions, restricted audit and actual local SQLite backup/isolated recovery. It also includes donation-to-unit traceability, aggregate reports/CSV exports, explicit public stock publication, staff-account administration and password recovery/change workflows. See [the improvements walkthrough](frontend/IMPROVEMENTS.md) and [implementation decisions](docs/backend/OPERATIONS.md). No clinical test panels, thresholds or automated medical decisions are seeded.

See the [hosting, email and SMS guide](docs/HOSTING-EMAIL-SMS.md) for provider recommendations, pricing examples, deployment checks, the isolated mail test and approval steps.

## Start an already configured local system

From the project root in a Windows terminal:

```powershell
.\start.cmd
```

Keep the terminal open and visit **http://127.0.0.1:8000/workspace**. Stop with **Ctrl+C**. If the project server is already running, use it instead of starting another. To choose a different available port, run `.\start.cmd -Port 8001` and use the printed URL. Restart the server after changing `.env`.

For automatic stock checks and scheduled local backups, start **one scheduler** in a second terminal at the project root unless one is already running. The web server runs separately.

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File ".\scripts\backend.ps1" -Action schedule
```

Keep this terminal open and the computer awake through the backup time. After the next minute tick, run the same command with `-Action check` in another terminal. Confirm that the heartbeat and stock reconciliation both pass. These checks do not confirm a completed backup. Stop the scheduler with **Ctrl+C**.

First-time dependency installation, database setup, and account creation are still required on a new checkout; follow the next section. See the [testing guide](frontend/TESTING.md), [API integration guide](docs/API-GUIDE.md), [release forecasting guide](docs/ML-GUIDE.md), and [final project proposal](docs/FINAL-PROJECT-PROPOSAL.md).

## Try the temporary settings

Run `npm.cmd run practice:settings` for a separate local staff workspace with a practice stock alert, an optional laboratory field, and a seven-day forecast from synthetic releases. The command prompts for a practice password. Use the [rehearsal instructions](docs/backend/OPERATIONS.md#temporary-settings-rehearsal) for sign-in and verification.

## Reproduce the development environment

Private repository: https://github.com/Kazieess/blood-repository-system. Authorized collaborators can clone it with:

```powershell
git clone https://github.com/Kazieess/blood-repository-system.git
cd blood-repository-system
```

GitHub authentication is required for private access. The default development branch is `develop`.

Use Git, Node.js and npm, Composer 2, and PHP with curl, fileinfo, mbstring, OpenSSL, PDO SQLite, SQLite3, PDO MySQL and ZIP. The recorded runtime baseline is **Node 26.8.2, npm 11.19.1 and PHP 8.4.27**. `.node-version` and CI record that Node version. The locked Composer dependencies require PHP 8.4.1 or later. Other runtime versions need separate testing.

From the cloned project root, install the locked frontend test dependencies:

```powershell
npm.cmd ci --ignore-scripts --no-audit --no-fund
```

Use `npm ci`, not `npm update`, when reproducing a run. `package-lock.json` locks Happy DOM and its transitive dependencies. Happy DOM is development-only; the browser frontend has no npm runtime dependency.

Install the locked backend dependencies with a compatible PHP/Composer installation:

```powershell
$env:COMPOSER = 'composer.json'
Push-Location backend
composer install --prefer-dist --no-interaction
Pop-Location
```

If Composer uses XAMPP PHP 8.2 on this Windows machine, use the existing portable runtime explicitly from inside `backend`:

```powershell
Push-Location backend
$env:COMPOSER = 'composer.json'
& '..\.tools\php84\php.exe' 'C:\ProgramData\ComposerSetup\bin\composer.phar' install --prefer-dist --no-interaction
Pop-Location
```

Portable runtimes and `vendor` are deliberately not committed. A fresh clone on another computer needs its own compatible PHP installation; the `C:\ProgramData` Composer path is specific to this machine. See [backend setup](backend/README.md).

To prepare the local database and application key:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File '.\scripts\backend.ps1' -Action setup
```

This creates missing local configuration and applies migrations/role seeds. It does not reset an existing database. Accounts and passwords are not seeded. For browser testing, provision your own fictional account with `-Action user` and start the server with `-Action serve`.

| URL | Purpose |
| --- | --- |
| http://127.0.0.1:8000/workspace | Authenticated connected workspace |
| http://127.0.0.1:8000/availability | Administrator-published real stock aggregates |
| http://127.0.0.1:8000/recovery | Password recovery (email disabled until configured) |
| http://127.0.0.1:8000/ | Public home with availability and staff sign-in |

## Run checks from the project root

```powershell
npm.cmd run check
npm.cmd test
npm.cmd run test:backend
```

Or run all three in sequence:

```powershell
npm.cmd run test:all
```

The test entry uses Node's current executable, expands test filenames without shell-specific globs, and propagates failures. Backend tests prefer the ignored Windows `.tools/php84/php.exe` when available, otherwise `php` on PATH. Set `PHP_BINARY` to an absolute compatible runtime path to override that selection.

Backend tests clear cached Laravel configuration and explicitly select isolated SQLite test settings. Test bootstrapping rejects file-backed SQLite targets, unsupported drivers, database URLs and non-testing environments before migrations; MySQL additionally requires its explicit disposable-database opt-in. The HTTP test creates/removes its own temporary database/server. No running development server, local staff account or existing donor records are required. Follow the setup above first to provide an application key. The Windows HTTP test needs normal process-cleanup permissions; restricted sandboxes can prevent teardown.

Verified on merged build `70108f4`: **51 frontend tests and 66 backend tests** ([CI run](https://github.com/Kazieess/blood-repository-system/actions/runs/47300698817)). Counts are descriptive, not enforced as a substitute for passing results. Manual visual/device testing is separate; see [the full testing guide](frontend/TESTING.md).

## Git workflow and private hosting

The initial development baseline uses `develop`. Start changes on a focused branch:

```powershell
git switch develop
git switch -c feat/donation-history
git status
```

Review and stage intended files, run checks, then commit with a conventional message such as `feat(donations): add persisted donation history`. Use pull requests into `develop` when the private remote is connected. Reserve `main` for reviewed release-ready work; this local baseline does not establish production readiness.

Git tracks source, tests, lockfiles, branding assets and Markdown project requirements. It ignores `.env`, database files, dependency folders, logs, keys, exports/backups, local tooling/editor state and original course PDF/Word reference binaries. Those files remain on disk. Git is not a backup of your database or recovery secrets.

The committed GitHub Actions workflow runs frontend checks on Linux/Windows and backend tests on Linux/PHP 8.4.27 with SQLite and a separate disposable MySQL 8.4.13 service. The MySQL job excludes the SQLite-specific backup/HTTP tests; those remain in the SQLite job. Actions are pinned to verified commit IDs, permissions are read-only and checkout credentials are not persisted. Check the latest Actions result; a committed workflow alone is not a successful cloud run. No deployment job is configured. Configure branch protection/rules on the remote when available; local branch conventions alone do not enforce protection.

To inspect the local history and remote configuration:

```powershell
git log --oneline -5
git remote -v
git status
```

Never commit actual donor data, credentials or copied development databases, even to the private repository. Review staged paths and diffs before committing. [GitHub workflow](.github/workflows/tests.yml) follows the upstream [checkout](https://github.com/actions/checkout), [Node setup](https://github.com/actions/setup-node) and [PHP setup](https://github.com/shivammathur/setup-php) documentation.

Verified on 18 November 2026: [GitHub Actions run 44144278513](https://github.com/Kazieess/blood-repository-system/actions/runs/44144278513) passed frontend checks on Windows/Linux (45 tests each), SQLite backend checks (59 tests, 510 assertions) and isolated MySQL 8.4.13 checks (55 tests, 444 assertions). SQLite-specific backup and HTTP tests run in the SQLite job. This is automated compatibility evidence, not production recovery or browser acceptance.
