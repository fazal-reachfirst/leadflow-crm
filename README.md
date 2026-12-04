# LeadFlow CRM

> Never lose a lead. Never miss a follow-up.

LeadFlow CRM is a lightweight, multi-tenant SaaS CRM for small service businesses (digital marketing and web agencies, roofing, plumbing, HVAC and other home-service companies). Businesses use it to capture website enquiries, manage leads, organise sales pipelines, schedule follow-ups, manage quotations and track conversions.

**Status:** Milestone 3 (team collaboration) is implemented. See [What's built](#whats-built).

## What's built

- **Accounts:** registration, login, password reset, email verification, 2FA and passkeys (Laravel Fortify).
- **Workspaces:** each business is a workspace (the tenant). A user can belong to several workspaces and switch between them from the sidebar.
- **Team management:**
  - invite people by email
  - change roles and remove members
  - leave a workspace
  - transfer ownership
- **CRM (early version):** dashboard, leads (list, form, detail), pipeline view, tasks and follow-ups, an activity log per lead, workspace settings, and optional sample data.

Not built yet: configurable pipelines, quotations, website lead-capture forms, reports, billing, Spatie Permission, Filament, Sanctum.

## Technology stack

| Layer | Choice |
| --- | --- |
| Backend | Laravel 13, PHP 8.4 |
| Frontend | Livewire 4 + Flux UI (free edition) |
| Styling | Tailwind CSS 4, Inter font (bundled locally at build time) |
| Icons | Lucide (imported as Flux icons, see below) |
| Authentication | Laravel Livewire starter kit (Laravel Fortify) |
| Database | MySQL 8 |
| Testing | Pest (in-memory SQLite), plus a MySQL concurrency suite |
| Local dev | Laravel Herd (Windows) |

Planned for later milestones: Spatie Laravel Permission (custom roles), Filament (platform admin panel), Sanctum (mobile API).

## Requirements

- PHP 8.3+ (Herd ships PHP 8.4) with the `pdo_mysql`, `mbstring`, `intl`, `zip` and `fileinfo` extensions
- Composer 2
- Node.js 20+ and npm
- MySQL 8 (or MariaDB 10.6+)
- Laravel Herd

## Local installation

```bash
git clone <repository-url> leadflow
cd leadflow
composer install
cp .env.example .env
php artisan key:generate
npm install
npm run build
```

## Database setup

1. Make sure the MySQL server is running. On Windows with a standalone MySQL install, start the service from an **administrator** terminal:

   ```bash
   net start MySQL80
   ```

2. Create the database (utf8mb4):

   ```sql
   CREATE DATABASE leadflow CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

3. Set your credentials in `.env`. Credentials are only ever read from environment variables. Never commit `.env`.

   ```dotenv
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=leadflow
   DB_USERNAME=root
   DB_PASSWORD=
   ```

## Migrations

```bash
php artisan migrate            # run pending migrations
php artisan migrate:fresh      # drop all tables and re-run (local only)
```

Sessions, cache and queue jobs use the database driver, so the app needs migrated tables before it can serve any page.

## Running the development environment

Herd serves PHP. Run Vite for hot-reloaded CSS and JS:

```bash
npm run dev
```

For a one-off production asset build use `npm run build`.

Log tail, if you need it:

```bash
php artisan pail
```

Emails (invitations, ownership transfers, verification) are sent synchronously after the database change commits, so no queue worker is needed yet. With the default `MAIL_MAILER=log`, emails, including invitation links, are written to `storage/logs/laravel.log`.

## Accessing the app through Herd

The project is linked to Herd under the name `leadflow`:

```bash
herd link leadflow
```

Open **http://leadflow.test**. To serve it over HTTPS, run `herd secure leadflow` and update `APP_URL` to `https://leadflow.test`.

## Testing and code quality

```bash
php artisan test               # main Pest suite (in-memory SQLite, no MySQL needed)
composer test:mysql            # MySQL concurrency suite (see below)
vendor/bin/pint                # code style
vendor/bin/phpstan analyse     # static analysis (Larastan, level 7)
```

In Git Bash, run PHPStan from the `D:` path (`cd /D/...`). From a lowercase `d:` path it reports false `env()` errors for every config file.

### MySQL concurrency suite

SQLite ignores row locks, so the main suite proves the membership rules but not the locking. `tests/MySql` races membership actions (two Owners leaving at once, competing transfers, double invitation acceptance, and so on) in separate PHP processes against a real MySQL server, and checks that every workspace keeps at least one Owner.

- It uses `phpunit.mysql.xml` and the database `leadflow_testing`. Create the database once:

  ```sql
  CREATE DATABASE leadflow_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  ```

- Host, username and password come from `.env`.
- It **empties every table** between tests, so it refuses to run against any database whose name doesn't end in `_testing`.
- CI runs both suites: the `ci` job (SQLite, Pint, PHPStan) and the `mysql-integration` job (MySQL 8 service).

## Project conventions

- **Layouts.** `resources/views/layouts/app.blade.php` is the authenticated shell (navy sidebar plus a mobile top bar). `layouts/auth.blade.php` wraps the guest and auth screens.
- **Reusable components** in `resources/views/components`:
  - `<x-page-header title="..." description="...">` with an optional `actions` slot
  - `<x-card>`, a white surface card
  - `<x-user-menu>`, the account dropdown used on desktop and mobile
  - `<x-workspace-switcher>`, the sidebar workspace switcher
- **Design tokens** live in `resources/css/app.css` under `@theme`. Use them instead of hex values:

  | Token | Utility | Value |
  | --- | --- | --- |
  | `brand-navy` | `bg-brand-navy`, `text-brand-navy` | `#172554` |
  | `brand-blue` | `bg-brand-blue`, ... | `#2563EB` (also the Flux accent) |
  | `brand-sky` | `bg-brand-sky`, ... | `#38BDF8` |
  | `brand-success` | `text-brand-success`, ... | `#16A34A` |
  | `surface` | `bg-surface` | `#F1F5F9` (page background) |
  | `card` | `bg-card` | `#FFFFFF` |

- **Icons.** Flux bundles Heroicons. Add Lucide icons with `php artisan flux:icon <name>` (for example `php artisan flux:icon users`), then use `<flux:icon.users />` or `icon="users"`. Imported icons live in `resources/views/flux/icon`.

## Architecture: multi-tenancy

LeadFlow uses **shared-database, row-level tenancy that we implement ourselves**. No tenancy package is installed. Full design: [`docs/milestone-2-plan.md`](docs/milestone-2-plan.md) and [`docs/milestone-3-plan.md`](docs/milestone-3-plan.md).

- **One MySQL database** shared by all businesses.
- **Workspace = tenant.** The `workspaces` table holds each business (soft-deletable).
- **Membership.** Users join workspaces through the `workspace_user` pivot (`WorkspaceMembership` model), which stores their role (Owner, Admin or Member) and when they joined. The active workspace is the user's `current_workspace_id`, resolved on every request by the `EnsureWorkspace` middleware into `WorkspaceContext`.
- **Every business-owned table** (leads, tasks, activities, invitations, ...) has an indexed, non-null `workspace_id` foreign key.
- **Isolation in depth:**
  1. The `BelongsToWorkspace` trait adds `WorkspaceScope` (filters by the current workspace) and fills `workspace_id` on create. `workspace_id` is never mass-assignable.
  2. Policies check the record's workspace and the user's role in it.
  3. `EnsureWorkspace` runs before route model binding, so an id from another workspace returns 404.
  4. Validation uses `WorkspaceRules::exists()` / `WorkspaceRules::member()` instead of raw `exists:` rules.
  5. Livewire components extend `WorkspaceComponent`, which pins them to the workspace they were rendered for, so a tab left open after switching workspace can't write into the new one.
  6. Feature and architecture tests check that data can't be read or written across workspaces, and that the rules above aren't bypassed.

### Membership changes and the Owner rule

Every workspace always has at least one Owner. Every action that changes membership or roles is in `app/Actions/Workspaces`, `app/Actions/Invitations` or `DeleteUserAccount`. Each one locks rows in one global order through `App\Support\WorkspaceOwnership` (workspaces, then their memberships, then invitations, each in ascending id order) and checks its rules on the locked rows. Never write `workspace_user` rows anywhere else, or by hand; an architecture test enforces this.

## Team features

### Roles

| Capability | Owner | Admin | Member |
| --- | --- | --- | --- |
| Use CRM data | ✓ | ✓ | ✓ |
| View the member list (name, email, role, joined date) | ✓ | ✓ | ✓ |
| Edit workspace settings | ✓ | – | – |
| Invite as Admin | ✓ | – | – |
| Invite as Member | ✓ | ✓ | – |
| Resend or revoke invitations | ✓ | Member invitations only | – |
| Change roles, promote to Owner (password required) | ✓ | – | – |
| Remove members | ✓ (anyone but the last Owner) | Members only | – |
| Leave the workspace | if another Owner remains | ✓ | ✓ |
| Transfer ownership (password required) | ✓ | – | – |

Nobody can be invited as Owner. Ownership is only ever granted to an existing member, by an Owner who re-enters their password.

### Invitations

- An invitation is bound to one email address and expires after **7 days**. Only a SHA-256 hash of the token is stored.
- Each link works once. Resending rotates the token, so the old link stops working.
- An existing user must be signed in with a verified email that matches the invitation.
- A new user can register through the link. In that case:
  - the registration form is tied to the invited email
  - no personal workspace is created
  - the email counts as verified, because they received the link
- **Rate limits:**
  - 20 invitations per inviter per hour
  - 50 invitations per workspace per day
  - one resend per invitation per minute
  - 30 requests per minute per IP on the invitation pages
  - 5 registrations per IP per hour

### Removing or leaving

When someone stops being a member, only their **open** leads and **open** tasks in that workspace are unassigned. Won/Lost leads, completed tasks, activity history and their other workspaces are untouched.

## Operations runbook

### Transferring ownership as support

Use this when an Owner can't do the transfer themselves (for example they have left the company). The new Owner must already be a member of the workspace.

```bash
php artisan workspace:transfer-ownership <workspace-slug> <new-owner-email> \
    --operator=<your-email> --ticket=<ticket-ref> \
    [--demote-current=<current-owner-email>] [--force]
```

- `--operator` and `--ticket` are required and are written to the audit log.
- `--demote-current` makes the named current Owner an Admin. Without it, they stay Owner as well.
- The command uses the same locked action as the app, so the Owner rule still holds. Never edit `workspace_user` rows by hand.
- Both people get an email.

### Audit log

Every change to who holds Owner (granted, revoked, transferred) is written as a structured event to `storage/logs/audit-YYYY-MM-DD.log` (`audit` channel, daily files). Files are kept for `LOG_AUDIT_DAYS` days (default 365). Each event records the workspace, previous and new Owner, actor, timestamp and a request id. It never includes passwords or invitation tokens.

### Email (SMTP / Brevo)

Set these in `.env` (values are examples):

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=smtp-relay.brevo.com
MAIL_PORT=587
MAIL_USERNAME=<brevo-smtp-login>
MAIL_PASSWORD=<brevo-smtp-key>
MAIL_FROM_ADDRESS="no-reply@yourdomain.com"
MAIL_FROM_NAME="LeadFlow CRM"
```

- `MAIL_FROM_ADDRESS` must be a sender verified in Brevo.
- Never commit SMTP credentials.
- If an email fails to send, the database change still stands and the failure is logged (by id, never with the token or link). For a failed invitation email, the inviter sees a warning and the link to share directly. For a failed verification email, the user can use "Resend".

### Deployment checklist

1. `APP_ENV=production`, `APP_DEBUG=false`, a unique `APP_KEY`, and `APP_URL` set to the real HTTPS URL (invitation links are built from it).
2. Database, SMTP and other credentials come from the server's environment or `.env`, never from the repository.
3. `composer install --no-dev --optimize-autoloader`, `npm ci && npm run build`, then `php artisan migrate --force`.
4. `php artisan config:cache`, `php artisan route:cache` and `php artisan view:cache`.
5. HTTPS only.
6. **Mask invitation tokens in access logs:** invitation links (`/invitations/{token}`) carry bearer tokens. Where you control the web server, proxy or load balancer, configure the access-log format to strip or mask that path segment. Example nginx setup:

   ```nginx
   map $request_uri $masked_uri {
       ~^/invitations/[^/?]+(?<rest>.*)$  /invitations/***$rest;
       default                            $request_uri;
   }
   log_format masked '$remote_addr - [$time_local] "$request_method $masked_uri" $status $body_bytes_sent';
   access_log /var/log/nginx/access.log masked;
   ```

   On shared hosting where logs can't be configured, this is an accepted residual risk. It is limited by single use, 7-day expiry and rotation on resend.

7. Error reporting services, if added (Sentry, Flare, ...), must scrub `token` and `invitation` fields and `/invitations/*` paths.
8. Make sure `storage/logs` is writable and that the audit log is kept and backed up according to `LOG_AUDIT_DAYS`.
9. Queue worker and scheduler: not required yet. Add them when the first queued job or scheduled task exists (the queue uses the database driver).

### Known launch blockers

- **Data retention:** deleted workspaces are soft-deleted and kept indefinitely. A privacy-aware retention and purge policy is needed before launch (milestone-2-plan §7.6).
