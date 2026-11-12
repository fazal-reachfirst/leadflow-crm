# LeadFlow CRM

> Never lose a lead. Never miss a follow-up.

LeadFlow CRM is a lightweight, multi-tenant SaaS CRM for small service businesses (digital marketing and web agencies, roofing, plumbing, HVAC and other home-service companies). Businesses use it to capture website enquiries, manage leads, organise sales pipelines, schedule follow-ups, manage quotations and track conversions.

**Status:** Milestone 1, the project foundation. Authentication and the application shell are in place. CRM modules are not built yet.

## Technology stack

| Layer | Choice |
| --- | --- |
| Backend | Laravel 13, PHP 8.4 |
| Frontend | Livewire 4 + Flux UI (free edition) |
| Styling | Tailwind CSS 4, Inter font (bundled locally at build time) |
| Icons | Lucide (imported as Flux icons, see below) |
| Authentication | Laravel Livewire starter kit (Laravel Fortify): login, registration, password reset, email verification, 2FA, passkeys |
| Database | MySQL 8 |
| Testing | Pest 5 (in-memory SQLite) |
| Local dev | Laravel Herd (Windows) |

Planned for later milestones: Spatie Laravel Permission (roles in a workspace), Filament (platform admin panel).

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

Queue worker and log tail, if you need them:

```bash
php artisan queue:listen --tries=1
```

```bash
php artisan pail
```

## Accessing the app through Herd

The project is linked to Herd under the name `leadflow`:

```bash
herd link leadflow
```

Open **http://leadflow.test**. To serve it over HTTPS, run `herd secure leadflow` and update `APP_URL` to `https://leadflow.test`.

## Testing and code quality

```bash
php artisan test               # Pest test suite (uses in-memory SQLite, no MySQL needed)
vendor/bin/pint                # code style
vendor/bin/phpstan analyse     # static analysis (Larastan)
```

## Project conventions

- **Layouts.** `resources/views/layouts/app.blade.php` is the authenticated shell (navy sidebar plus a mobile top bar). `layouts/auth.blade.php` wraps the guest and auth screens.
- **Reusable components** in `resources/views/components`:
  - `<x-page-header title="..." description="...">` with an optional `actions` slot
  - `<x-card>`, a white surface card
  - `<x-user-menu>`, the account dropdown used on desktop and mobile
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

## Architecture: multi-tenancy (planned)

LeadFlow will use **shared-database, row-level tenancy that we implement ourselves**. No tenancy package is installed. A database-per-tenant package such as stancl/tenancy adds operational overhead we don't need, and the row-scoped model below is small enough to own.

- **One MySQL database** shared by all businesses.
- **Workspace = tenant.** A `workspaces` table holds each business.
- **Membership.** Users relate to workspaces through a `workspace_user` pivot (with a role), so one user can belong to several workspaces. The active workspace is resolved per request (for example from the session).
- **Every business-owned table** (leads, pipelines, follow-ups, quotations, ...) carries an indexed, non-null `workspace_id` foreign key.
- **Isolation in depth:**
  1. A `BelongsToWorkspace` model trait adds a global scope filtering by the current workspace and fills `workspace_id` automatically on create.
  2. Policies check that the record's `workspace_id` matches the user's active workspace and their role in it.
  3. Route model binding stays scoped, so IDs from another workspace return 404.
  4. Feature tests assert that data cannot be read or written across workspaces.
- Roles inside a workspace will use Spatie Laravel Permission with its *teams* feature (team = workspace) once roles are needed.

None of this is implemented in Milestone 1. The current `users` table is intentionally untouched.
