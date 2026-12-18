# Hosting, email and SMS guide

Davao del Sur Blood Repository and Donor Monitoring System · 18 December 2026

## Decision

For your solo presentation, use the isolated local workspace. For an approved hosted pilot, I recommend the following stack if your team can assign someone to maintain a Linux server. This is a proposal. No cloud account, live domain, subscription or messaging permission is implied.

| Need | Recommendation | Reason and trade-off |
| --- | --- | --- |
| Hosting | AWS EC2 running Nginx and PHP 8.4 FPM, with private Amazon RDS for MySQL 8.4 | Keeps the existing Laravel and frontend folders together, supports scheduled commands and separates database recovery from the app server. EC2 still needs patching, monitoring and an operator. A single app server can go down. [EC2 and RDS networking](https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/ec2-rds-connect.html) · [MySQL versions](https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/MySQL.Concepts.VersionMgmt.html) |
| Staff password recovery | Amazon SES via authenticated SMTP | Fits the existing direct SMTP check. Requires a verified sender, DNS management and regional SMTP credentials. [SES setup](https://docs.aws.amazon.com/ses/latest/dg/getting-started-sending.html) |
| Philippine SMS | Semaphore, after approval and implementation | Local pricing, sender registration and message status lookup. The current system has in-app staff alerts only. [API](https://semaphore.co/docs) · [Sender and status FAQ](https://www.semaphore.co/faq) |

Singapore (`ap-southeast-1`) is a candidate for evaluation. Obtain written approval for the provider, processing region, backup locations, data handling, authorized access and ongoing costs before placing any real records there. If the chapter needs Philippine-only processing, pause this region choice and obtain an approved alternative. If there is no server operator, keep the presentation local while selecting managed operations.

### Budget worksheet

- Estimate EC2 runtime, public addressing, storage, RDS instance and storage, backups, monitoring, DNS, network transfer and any load balancer or NAT charges in the [AWS Pricing Calculator](https://calculator.aws/). Compare one month with the approved spending limit. Include maintenance time and decide who receives cost alerts. No fixed monthly estimate is defensible without sizing and availability requirements.
- [SES pricing](https://aws.amazon.com/ses/pricing/) lists standard outbound email at US$0.10 per 1,000 emails before extras. The base example for 1,000 single-recipient messages is US$0.10.
- [Semaphore pricing](https://semaphore.co/) lists PHP 0.56 per outbound text excluding VAT. One thousand billable texts cost PHP 560 before VAT. Count each billed segment and recipient. Verify current prices, tax and sender charges before purchase.

## 1. Test locally first

From the repository root in Windows PowerShell with the dependencies installed, run the following checks. See [local setup](../README.md) and [manual testing](../frontend/TESTING.md).

```powershell
npm.cmd run test:all
npm.cmd run practice:settings -- --check
npm.cmd run practice:settings
```

For the interactive rehearsal use a private window at [the practice workspace](http://127.0.0.1:8012/workspace), the fictional account `practice@example.test` and the password you chose at the prompt. Stop with Ctrl+C. The normal connected workspace uses port 8000. Never publish either development server directly.

Use the [isolated Mailpit procedure](backend/OPERATIONS.md#isolated-windows-recovery-mail-check) for the email flow. It uses a disposable inbox and database. Keep `REPOSITORY_PASSWORD_RESET_EMAIL=false` for the ordinary local workspace. The assisted recovery command is limited to local development and testing.

## 2. Prepare a hosted staging environment

1. Assign a project account owner, billing contact, server operator and recovery lead. Use named access with MFA. Choose an approved domain and set a budget alert. Use fictional records throughout staging.
2. Create a private RDS MySQL 8.4 instance with backups and encryption enabled. Restrict database access to the application security group. Set up a separate migration account and limit the runtime account to required database operations. Install the [RDS CA bundle](https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/UsingWithRDS.SSL.html) and verify server identity and encrypted connections. Test a restore before pilot use.
3. Deploy a reviewed commit on EC2 with Composer, PHP 8.4 CLI and FPM, PDO MySQL, and the extensions required by the lockfile. Keep `frontend/` and `backend/` as sibling directories. The Laravel controller reads HTML and allowlisted assets from `../frontend`. No separate frontend host or Vite build is required.
4. Use the [Laravel Nginx configuration](https://laravel.com/docs/13.x/deployment) with document root `/srv/repository/current/backend/public`. Send application routes to `index.php`. Never expose the repository root, `.env`, private storage, tests or `.tools`. Terminate HTTPS at Nginx for this setup, redirect HTTP and restrict administrative access. A separate TLS proxy requires an explicit proxy trust review.
5. Persist private storage and the original application key across releases. Grant the runtime write access to Laravel storage and bootstrap cache. Store secrets outside Git, logs and screenshots. Never rotate an existing application key as a deployment shortcut. Use a separate new key for each fresh environment.

### Configuration

Use the following as a checklist for the hosted target. Replace all examples and supply `APP_KEY`, `DB_USERNAME` and `DB_PASSWORD` through protected configuration. Never copy the local SQLite file or local environment file to staging. Check that `DB_URL` does not override the database settings.

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://repository.example.org
DB_CONNECTION=mysql
DB_HOST=replace-with-private-rds-endpoint
DB_PORT=3306
DB_DATABASE=blood_repository
MYSQL_ATTR_SSL_CA=/etc/repository/rds-ca.pem
SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
SANCTUM_STATEFUL_DOMAINS=repository.example.org
CACHE_STORE=database
QUEUE_CONNECTION=database
REPOSITORY_BACKUP_AT=
REPOSITORY_PASSWORD_RESET_EMAIL=false
MAIL_MAILER=log
```

The empty snapshot schedule is intentional for MySQL. The approved 18:00 Philippine-time encrypted snapshot is a separate local SQLite feature. Never enable reset delivery with a log mailer.

### Release commands

Run from the hosted release directory with the correct protected environment loaded. Check the database target, previous backup and migration plan before running any database writes. The seed command currently creates missing roles. Review it again before each release.

```bash
cd /srv/repository/current/backend
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
composer check-platform-reqs
php artisan migrate:status
php artisan migrate --force
php artisan db:seed --force
php artisan config:cache
php artisan schedule:list
```

On an empty database, the first status check may report a missing migrations table. Establish authorized staff accounts through the approved provisioning process. Never include passwords in scripts. If using a separate migration identity, switch back to the runtime identity before caching configuration.

Install a single [scheduler entry](https://laravel.com/docs/13.x/scheduling) as the runtime user. Adjust paths for the server. Send failures to restricted monitoring.

```cron
* * * * * cd /srv/repository/current/backend && /usr/bin/php artisan schedule:run
```

After two scheduler cycles run `php artisan repository:deployment-check`. Inspect failed checks individually. The command checks configuration, migrations, database access and recent scheduler and stock reconciliation timestamps. It cannot verify domain ownership, live delivery, TLS negotiation, uptime or production recovery.

## 3. Enable SES only after approval

1. In the approved region, [verify the sending domain and Easy DKIM records](https://docs.aws.amazon.com/ses/latest/dg/creating-identities.html). Review SPF and DMARC with the domain owner. Configure bounce and complaint monitoring. Disable link rewriting and click tracking for password resets.
2. Create [regional SMTP credentials](https://docs.aws.amazon.com/ses/latest/dg/smtp-credentials.html). Keep `MAIL_USERNAME` and `MAIL_PASSWORD` in protected server configuration. Use SMTP credentials instead of AWS console or ordinary API credentials. Remove any conflicting `MAIL_URL`.
3. For Singapore, use the [regional SMTP endpoint](https://docs.aws.amazon.com/general/latest/gr/ses.html) and implicit TLS on port 465. Permit outbound traffic only as required. Replace the sender with an approved verified address.

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=smtps
MAIL_HOST=email-smtp.ap-southeast-1.amazonaws.com
MAIL_PORT=465
MAIL_FROM_ADDRESS=recovery@example.org
MAIL_FROM_NAME="Blood Repository"
REPOSITORY_PASSWORD_RESET_EMAIL=true
```

4. Rebuild the configuration cache and restart long-lived processes. Run the deployment check again. Inspect `GET /api/v1/auth/recovery`. A true flag means configuration passed. It does not establish inbox delivery.
5. In the [SES sandbox](https://docs.aws.amazon.com/ses/latest/dg/getting-started-sending.html), use a verified test recipient. Open `/recovery`, request a reset, verify the exact HTTPS host and intact URL fragment, redeem once, reject reuse and sign in with the new password. Check that an unknown email receives the same on-screen response. Never screenshot reset links.
6. Request SES production access only after approval. Monitor failed mail by request reference. A generic browser response protects account privacy and cannot be used as proof of delivery. If delivery fails, disable the flag, refresh configuration and use the approved administrator escalation procedure. Agree on that procedure before releasing the service.

## 4. Plan SMS without switching it on

There is no live SMS adapter or approved recipient phone directory. Adding an API key alone will not enable SMS. Do not reuse public facility numbers or donor details as staff contact records.

1. Obtain written approval for purpose, sender, recipients, consent or other applicable authority, wording, allowed hours, costs, opt-out handling and retention. Submit the actual proposed sender and sample to [Semaphore](https://www.semaphore.co/faq).
2. After approval implement a server-only gateway behind the existing alert workflow. Store its secret outside source control. Queue after commit and keep delivery failures independent of inventory saves. Use one delivery record per approved event and recipient, bounded retries and reconciliation of uncertain sends before retrying.
3. Use the [messages API](https://semaphore.co/docs). Record only the approved provider reference and minimal delivery metadata. Never log request URLs with keys, phone numbers or message content. The provider's sent status indicates network handoff. It does not confirm that a person read the message.
4. Test first with a fake transport confined to tests. Then use one approved test handset and a capped budget. Verify duplicates, timeout, insufficient credit, invalid number, failure reporting and the off switch. Keep in-app alerts usable when SMS is off. Do not send medical details.

## 5. Release and rollback checklist

- [ ] Confirm DNS, TLS, private database networking, session cookies and storage isolation. Check `/`, `/availability`, `/workspace`, `/recovery` and `/api/v1/health`. Health checks only establish application and database reachability.
- [ ] Exercise all five roles with fictional data. Verify assignment boundaries, session expiry, stock counts, report filters, audit entries and withdrawal of public counts. Check physical devices and assistive technology.
- [ ] Agree on recovery time and acceptable data loss. [Restore RDS to a separate instance](https://docs.aws.amazon.com/AmazonRDS/latest/UserGuide/USER_PIT.html). Keep outbound services off. Verify migrations, row counts, relationships, encrypted fields with the matching protected key, and permissions. Record measured recovery time and restored timestamp. Do not overwrite the live database.
- [ ] Confirm production monitoring, incident contacts and cost alerts. A failed check blocks the affected release until reviewed. For rollback, pause affected writes and jobs, retain evidence, return to the last compatible release and restore configuration. Review schema compatibility before switching versions. Require an explicit cutover decision for any database restore.

See [operations](backend/OPERATIONS.md), [API guidance](API-GUIDE.md) and [pilot acceptance](PILOT-ACCEPTANCE.md).
