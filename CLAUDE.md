# LeadFlow CRM — Project Instructions

**Tagline:** Never lose a lead. Never miss a follow-up.

LeadFlow CRM is a lightweight, modern, multi-tenant SaaS CRM for small service businesses. The first target market is small digital marketing and web development agencies. Contractors and other service businesses come next.

The product helps businesses:
- capture enquiries from their websites
- organise and manage leads, and track them through sales pipelines
- assign leads to team members
- schedule follow-ups and reminders
- manually record calls, emails, WhatsApp conversations and notes
- create and manage quotations
- track sales performance and conversions

## Current state

- **Milestone 1 (foundation) is done:** Laravel 13 with the Livewire starter kit (Fortify auth, Flux UI, Pest), branded layout, MySQL, Herd site at `http://leadflow.test`.
- **Milestone 2 (workspaces and tenancy) is done:** row-level tenancy as described under Architecture.
- **Milestone 3 (team collaboration) is implemented:**
  - invitations
  - members page (change role, remove, leave)
  - ownership transfer (in the app and through `workspace:transfer-ownership`)
  - workspace switcher and stale-tab protection
  - architecture tests
  - MySQL concurrency suite
  - Plan and status: `docs/milestone-3-plan.md`.
- **Early CRM work exists** (MVP delivery): dashboard, leads, pipeline view, tasks, activity log, workspace settings, sample data. It still needs the full module work listed under Modules.
- **Not built yet:** Spatie Permission, Filament, Sanctum, configurable pipelines, quotations, lead-capture forms, reports, billing.
- See `README.md` for setup, team features and the operations runbook.

## Technology stack

| Concern | Choice |
| --- | --- |
| Backend | Laravel 13 (PHP 8.4 via Herd) |
| Frontend | Livewire 4 + Flux UI (free edition) |
| Styling | Tailwind CSS 4 |
| Database | MySQL 8 (tests use in-memory SQLite) |
| Auth | Livewire starter kit / Laravel Fortify |
| Permissions | Spatie Laravel Permission, when roles are needed |
| Admin operations | Filament, where appropriate |
| API | Laravel Sanctum, for a future mobile app |
| Background work | Laravel Queue (database driver) and Laravel Scheduler |
| Email | SMTP, Brevo-compatible, configured through `.env` |
| Icons | Lucide |
| Local development | Laravel Herd |
| Version control | Git and GitHub |

- **No React, Vue or separate frontend app** unless explicitly approved.
- **Before installing a package:**
  - check the Laravel version and the existing dependencies
  - choose compatible versions
  - explain why the package is needed
- **Avoid unnecessary packages.**

## Commands

Run all of these from `leadflow/`.

```bash
php artisan test               # Pest suite (SQLite in memory, no MySQL needed)
composer test:mysql            # MySQL concurrency suite (needs the leadflow_testing database)
vendor/bin/pint                # code style; run before finishing
vendor/bin/phpstan analyse     # static analysis (Larastan)
php artisan migrate            # MySQL connection settings come from .env
npm run build                  # production assets
npm run dev                    # Vite dev server (writes public/hot)
php artisan flux:icon <name>   # import a Lucide icon into resources/views/flux/icon
```

**Environment notes**
- In Git Bash, PHP isn't on the PATH. Prefix commands with:
  ```bash
  export PATH="$HOME/.config/herd/bin/php84:$PATH"
  ```
  PowerShell finds it through Herd automatically.
- In Git Bash, run PHPStan from `/D/...` (uppercase drive letter). From `/d/...` it reports false `env()` errors for every config file.
- If `http://leadflow.test` doesn't respond, the Herd desktop app isn't running.
- If MySQL refuses connections, the `MySQL80` Windows service is stopped. Starting it needs an admin terminal.

## Architecture

The app is a **modular monolith**, not microservices.

### Multi-tenancy (shared database, row-level, built in-house)

Install no tenancy package without approval.

**Data model**
- Each business is a workspace, the tenant.
- Users join workspaces through a membership pivot that stores their role. One user can belong to several workspaces.
- Every business-owned table has an indexed, non-null `workspace_id` foreign key.

**Isolation rules**
- Use a global scope plus auto-fill of `workspace_id`, for example a `BelongsToWorkspace` trait.
- Write tenant-aware policies for every business resource.
- Prevent cross-tenant access through:
  - direct URLs (IDOR)
  - API requests
  - queued jobs (pass and re-check the workspace explicitly)
  - relationship queries
- Never rely on frontend filtering for tenant security.
- Add automated tenant-isolation tests for every business-owned resource.
- Use proper indexes and foreign keys.

**As built (M2 and M3), follow these:**
- New business-owned models use `BelongsToWorkspace`. Never put `workspace_id` in `$fillable`.
- Validate ids with `WorkspaceRules::exists()` / `WorkspaceRules::member()`, never raw `exists:` rules on tenant tables.
- Workspace-aware Livewire components extend `App\Livewire\WorkspaceComponent`, which pins them and protects stale tabs.
- **Scope bypass:** `withoutWorkspaceScope()` (or `withoutGlobalScope(s)`) is allowed only in:
  - `BelongsToWorkspace`
  - `FindInvitationByToken`
  - `app/Console/Commands/`

  Every use needs a `// workspace-scope-bypass: <reason>` comment on the line above. `tests/Feature/Arch/WorkspaceRulesTest.php` enforces this.
- **Membership writes:** `workspace_user` (`WorkspaceMembership`) is written only in:
  - `app/Actions/Workspaces`
  - `app/Actions/Invitations`
  - `DeleteUserAccount`
  - `App\Support\WorkspaceOwnership`

  They take locks through `WorkspaceOwnership::lock()`, in one global order (workspaces → memberships → invitations, each ascending id), and check rules on the locked rows. Every workspace keeps at least one Owner.
- **Invitations:** tokens are bearer credentials.
  - Store only the SHA-256 hash.
  - Never log the token, flash it, or put it in a public Livewire property.
  - Ownership is never granted by invitation, only by an Owner (with password re-entry) to an existing member.
- Membership/locking changes need a race test in `tests/MySql` as well as SQLite tests.
- Queued jobs that touch workspace data must carry and re-check the workspace (deferred until the first such job, milestone-3-plan §11).

### Code organisation

- Follow Laravel conventions.
- Validate with Form Requests, or Livewire form objects with rules.
- Authorize through policies.
- Add service classes only when business logic warrants them.
- Keep controllers and Livewire components small.
- Wrap multi-step writes in database transactions.
- Don't duplicate logic.
- Document important architectural decisions in `README.md`, or in `docs/` if they grow.

## Modules (build progressively, in this order)

1. Authentication and onboarding
2. Workspace and team management
3. Roles and permissions
4. Dashboard
5. Leads management
6. Sales pipelines
7. Tasks and follow-ups
8. Communication activity timeline
9. Quotations
10. Website lead capture forms
11. Reports and analytics
12. Subscription and billing management
13. Responsive PWA experience

## Domain rules

### Default pipeline

New → Contacted → Qualified → Quotation Sent → Negotiation → Won / Lost

- Stages will eventually be configurable per workspace.
- Always record stage-change history.

### Lead fields

- name, company, email, phone, country
- lead source, service interested in
- pipeline stage, assigned team member
- estimated value, next follow-up date
- description, tags
- timestamps

### Money

Store money in `decimal` columns, never float.

### Communication history

- Logged manually: phone calls, WhatsApp, emails, meetings, notes and other interactions.
- Never build unofficial WhatsApp Web automation.
- The official WhatsApp API is outside the MVP.

## Design system

### Colours

Use the tokens defined in `resources/css/app.css`, never raw hex values.

| Token | Value | Use |
| --- | --- | --- |
| `brand-navy` | `#172554` | sidebar |
| `brand-blue` | `#2563EB` | primary colour and Flux accent |
| `brand-sky` | `#38BDF8` | highlights |
| `surface` | `#F1F5F9` | page background |
| `card` | `#FFFFFF` | cards |
| `brand-success` | `#16A34A` | success states |

### Typography

Inter.

### Reuse before building

- Flux components
- `<x-page-header>`
- `<x-card>`
- the layouts in `resources/views/layouts`

### Principles

- Interfaces are clean and spacious.
- Spacing and typography are consistent.
- Cards and tables look modern.
- Navigation is clear.
- Layouts are mobile-first and responsive.
- Forms and controls are accessible.
- Loading, empty, success and error states are meaningful.

**Avoid:** unnecessary gradients, excessive animation and clutter.

## Security and quality

- Validate all user input.
- Protect against SQL injection, XSS, CSRF, IDOR and mass assignment. Use `$fillable` or guarded models, and never pass raw request data into a mass create.
- Never expose secrets or credentials.
- Keep `.env` out of version control.
- Write meaningful Pest tests for every feature, including authorization and tenant isolation.

## Out of scope for the MVP (needs explicit approval)

- Official WhatsApp API
- Facebook and Instagram integrations
- AI lead scoring
- Advanced workflow automation
- Native Android or iOS apps
- Voice calling
- Advanced marketing automation

## Development workflow

Work in small, reviewable milestones. Before a major feature:

1. Inspect the existing project.
2. Explain the proposed implementation.
3. Identify the affected files and database changes.
4. Implement the feature.
5. Run the relevant tests, plus Pint.
6. Report the changed files and test results.
7. Identify any remaining issues.

**Ground rules**
- Never overwrite existing work without inspecting it first.
- Never change the stack or the major architecture without approval.
- Keep the app stable and production-oriented.
- Never claim a test passed without running it.
