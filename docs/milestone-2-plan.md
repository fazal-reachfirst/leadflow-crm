# Milestone 2 — Workspace Architecture and Implementation Plan

- **Status:** Proposed. Awaiting approval. Nothing is implemented yet.
- **Date:** 2026-11-14
- **Scope:** workspaces, onboarding, workspace context, multi-tenant security, initial roles, CI fix.

Legend: **Existing** means it's in the codebase today. **Proposed** means this plan would add or change it.

---

## 1. Current architecture findings (existing)

| Area | What exists | Change needed for workspaces |
| --- | --- | --- |
| **Registration** | Fortify `POST /register` calls `app/Actions/Fortify/CreateNewUser.php`, which validates and runs `User::create`. There's no transaction. | Wrap the user and its workspace in one transaction. |
| **Fortify config** | Registration, password reset, email verification, 2FA and passkeys are on. `home` is `/dashboard`. Views are wired in `FortifyServiceProvider`. | No config change. Keep Fortify's flow untouched. |
| **User model** | `#[Fillable(['name','email','password'])]`, `MustVerifyEmail`. No relationships. | Add `workspaces()`, `memberships()`, `currentWorkspace()`. Keep `current_workspace_id` out of `$fillable`. |
| **users migration** | id, name, unique email, verified-at, password, remember token. | Add a nullable `current_workspace_id` in a new migration. |
| **Email verification** | Registering sends the verification email. `/dashboard` uses `auth` + `verified`. The verify link redirects to `/dashboard?verified=1`. | No change. The workspace check runs after `verified`. |
| **Layout** | `layouts/app/sidebar.blade.php` shows the user only. | Show the workspace name, plus a switcher later. |
| **Routes** | `/dashboard` (`auth`, `verified`) and `routes/settings.php`. | Add a workspace middleware to the app route group. |
| **Livewire** | Only `RequirePassword` is a persistent middleware, meaning it also runs on Livewire's `/livewire/update` requests. | **Important:** the workspace middleware must be registered the same way, or Livewire actions would run without a workspace set. |
| **Delete account** | Settings → delete account removes the user. | **Gap:** this would strand a workspace whose only owner is deleted. Needs a rule (decision D3). |
| **Middleware** | None is registered. `bootstrap/app.php` is empty. | Register a `workspace` middleware alias. |
| **Tests** | 38 tests, PHPUnit-class style run by Pest. `tests/Pest.php` applies `RefreshDatabase` to all Feature tests. They use in-memory SQLite (`phpunit.xml`). | `DashboardTest` will need users that belong to a workspace. New tests will be written in Pest style. |
| **Database** | MySQL 8.0.46 locally. Sessions, cache and queue all use the database. | — |
| **CI** | `tests.yml` runs `composer setup`, then `composer ci:check`. | Broken. See section 10. |

## 2. Recommended database schema (proposed)

### `workspaces`

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint PK | |
| name | varchar(120) | required |
| slug | varchar(140), **unique** | Generated, URL-safe. Reserved for future public lead-capture form URLs, not used for routing. Unique even across soft-deleted rows. |
| timezone | varchar(64), default `UTC` | Validated against PHP's timezone list. |
| country | char(2), nullable | ISO 3166-1 alpha-2 code |
| industry | varchar(50), nullable | Free text for now; an enum later. |
| website | varchar(255), nullable | Validated as a URL. |
| onboarded_at | timestamp, nullable | Marks when details were completed and drives the "finish setup" prompt. |
| timestamps, deleted_at | | Soft deletes: workspace deletion should be recoverable, and later billing needs history. |

### `workspace_user` (membership)

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint PK | A real id lets it be a model (`WorkspaceMembership`) with events, and makes invitations and audit easier later. |
| workspace_id | FK → workspaces, cascade on delete | |
| user_id | FK → users, cascade on delete | |
| role | varchar(20) | Cast to a `WorkspaceRole` enum (`owner`, `admin`, `member`). A string rather than a MySQL ENUM, so adding roles needs no schema change. |
| joined_at | timestamp | |
| timestamps | | |
| **unique(workspace_id, user_id)** | | One membership per user per workspace. This also serves as the workspace-side index. |
| **index(user_id)** | | For "list my workspaces". |

### `users.current_workspace_id`

A nullable FK → workspaces, set to null when the workspace is deleted.

### Should there be an `owner_id`? Recommendation: no.

- With both `owner_id` and an Owner membership role, there are two sources of truth that can drift. For example, an ownership transfer that updates one and not the other leaves an "owner" who isn't a member, or a member who can't be removed.
- Safest design: the membership role is the only source of truth.
- The rule "every workspace has at least one Owner" is enforced in the actions that change roles or remove members, and covered by tests.
- When billing arrives, the workspace itself is the billable entity, so `owner_id` isn't needed for that either.
- If a fast "the owner" lookup is wanted, the fallback is `owner_id` with restrict-on-delete, kept in sync only inside the transfer-ownership action. This isn't recommended.

**Naming:** every business-owned table uses `workspace_id`. Nothing is called `tenant_id`.

## 3. Registration and onboarding flow (proposed)

1. The user submits `/register`. Fortify calls `CreateNewUser::create()`.
2. Input is validated exactly as today.
3. Inside one database transaction:
   - create the user
   - create the workspace through a `CreateWorkspace` action. Default name is "{First name}'s Workspace", with a unique slug and `UTC` timezone.
   - add the user as a member with role `owner`
   - set the user's `current_workspace_id`
4. The user is returned. Fortify then logs them in and fires its `Registered` event, which sends the verification email. That happens *after* the transaction has committed, so no email goes out for a rolled-back account.
5. **If workspace creation fails:** the whole transaction rolls back. No orphan user remains and the email can be registered again; the user sees an error page and can retry. The exception is logged.
6. Email verification works as today: verification notice, then the link, then `/dashboard?verified=1`.
7. The dashboard shows a "Finish setting up your workspace" card while `onboarded_at` is empty, linking to the new **Workspace settings** page (name, timezone, country, industry, website). It **doesn't block** use of the app, so details can be completed later.
8. **User with no workspace** (for example the existing seeded test user, someone removed from every workspace, or a future invited user who left): the middleware redirects them to `/onboarding/workspace`, a small "Create your workspace" page. They never get a 500 error or a page with no workspace set.

Fortify's own classes, routes and responses stay unchanged. The only edit is inside `CreateNewUser`.

## 4. Workspace context design (proposed)

`App\Support\WorkspaceContext` is registered with `$app->scoped()`. Laravel resets scoped services automatically at the end of every request and every queued job, which keeps one workspace from leaking into the next.

| Method | Purpose |
| --- | --- |
| `current(): Workspace` | Returns the active workspace. **Throws `MissingWorkspaceContext`** if none is set (fails closed). |
| `id(): int` | Same, returning the id. |
| `role(): WorkspaceRole` | The current user's role in this workspace. |
| `has(): bool` | Whether a workspace is set. |
| `set(Workspace, ?WorkspaceRole)` | Used only by the middleware and `runAs`. |
| `runAs(Workspace, Closure)` | Runs code inside a workspace and restores the previous one in a `finally` block. Used by CLI commands, jobs and tests. |
| `forget()` | Clears the context. |

### Where the active workspace is stored

In the `users.current_workspace_id` column, not only in the session.

- It survives across devices and logins, and logging out doesn't need to clear anything.
- It's never trusted: every request re-checks membership against the database.
- The session holds nothing related to the workspace.

### `EnsureWorkspace` middleware

Alias `workspace`. It runs after `auth` and `verified`, and is added to the app route group *and* registered as a Livewire persistent middleware.

1. Look up the workspace through the user's own memberships, i.e. `$user->workspaces()->whereKey($user->current_workspace_id)->first()`. This is a join through the membership table, so it covers "is a member" and "workspace not deleted" in one query.
2. If that fails: fall back to the user's first membership and update the stored value. If the user has no memberships, redirect to `/onboarding/workspace`.
3. Set the context, then continue with the request.

### Switching

Built now, used by the switcher UI later.

- `POST /workspaces/{workspace}/switch` checks the `switchTo` policy (is the user a member?).
- It returns 403 for non-members and only then updates `current_workspace_id`.
- A workspace ID from the browser is never used without that membership check.

### CLI

No workspace is set by default, so any tenant query throws. Commands must loop through workspaces explicitly with `runAs()`.

### Queued jobs

- Workspace-aware jobs store `workspaceId` when they're dispatched.
- A `SetWorkspaceContext` job middleware loads the workspace, failing the job if it no longer exists or was deleted, and runs the job inside `runAs()`.
- When Laravel restores models into a job (`SerializesModels`), it **skips global scopes**. So the job middleware also checks that each restored model's `workspace_id` matches the job's workspace.

## 5. Security design (proposed)

Five independent layers, so a mistake in one doesn't expose data.

**1. Schema**
- Every business-owned table has a non-null `workspace_id` FK and composite indexes that start with `workspace_id`.
- Per-workspace uniqueness uses `unique(workspace_id, …)`.

**2. `BelongsToWorkspace` trait and `WorkspaceScope`**
- On create, it fills `workspace_id` from the context.
- It throws if there's no context, or if an explicitly passed id doesn't match.
- `workspace_id` is never mass-assignable.
- The global scope filters every query by the current workspace and **throws if no workspace is set**, instead of silently returning all rows.
- Bypassing it requires an explicit, easy-to-search `withoutWorkspaceScope()`, reserved for future platform-admin code.

**3. Policies (required, not optional)**
- Every model policy checks `$record->workspace_id === context->id()` *and* the user's role.
- Controllers, Livewire actions and `mount()` methods call `authorize`. Global scopes are a safety net, not the authorization system.

**4. URLs and route model binding**
- Implicit route model binding goes through the global scope, so another workspace's record ID returns **404**, without revealing that it exists. Policies then check again.
- Livewire components lock model properties (`#[Locked]`) and re-authorize in each action.

**5. Validation and relationships**
- Laravel's `exists:` rule **skips Eloquent scopes**. That's a classic IDOR hole, where a user attaches another workspace's record by ID.
- A `WorkspaceRules::exists('leads')` helper adds `where workspace_id = current` to the check.
- "Assigned user" is validated against membership of the current workspace.
- Relationships between records are always resolved through the scoped parent (`$lead->notes()`), never by a raw ID.

**Also:**
- **Raw queries:** `DB::table()` on tenant tables is banned unless it filters by `workspace_id`. A **Pest architecture test** checks that every model in `App\Models` uses `BelongsToWorkspace`, except an allowlist (User, Workspace, WorkspaceMembership).
- **Cache keys** include the workspace id.
- **API (later, with Sanctum):** the same middleware runs. The workspace comes from a header and is membership-checked exactly like the web flow; a token is never trusted to carry the workspace.
- **Missing context:** throws, which shows as a 403 page or a failed job. Never "all rows".
- **Future super-admin:** an `is_platform_admin` flag on users, completely separate from workspace roles. It's used only in a separate Filament panel that uses `withoutWorkspaceScope()` explicitly and is audit-logged. It's **never** a blanket allow-everything rule in the main app (no `Gate::before`). Support access goes through impersonation.

### How Workspace A is kept out of Workspace B

- Lists don't show B's records (scope).
- Typing B's record URL gives 404 (binding plus scope).
- A forged form or Livewire payload is rejected (locked properties, policy, and the context set by the persistent middleware).
- Attaching B's IDs fails validation (scoped exists rule).
- Switching into B gives 403 (`switchTo` policy).
- Jobs can't drift (job middleware plus the model check).
- Each of these gets its own test.

## 6. Initial roles (proposed)

| Capability | Owner | Admin | Member |
| --- | --- | --- | --- |
| Use CRM data (leads, tasks, notes, quotes) | ✓ | ✓ | ✓ *(scope: D4)* |
| Edit workspace details | ✓ | ✓ | – |
| Invite and remove Members | ✓ | ✓ | – |
| Promote or demote Admins, remove Admins | ✓ | – | – |
| Configure pipelines (future) | ✓ | ✓ | – |
| Billing (future), delete workspace, transfer ownership | ✓ | – | – |
| Leave workspace | Only if another Owner exists | ✓ | ✓ |

### Spatie Permission: not now

- Three fixed roles fit cleanly in a `WorkspaceRole` enum with `can…()` helpers that the policies call. That's no new package, no extra tables, and easy to test.
- Spatie becomes worth installing when there's a concrete need for **custom roles or per-user permissions defined by each workspace**. At that point it would use its teams mode with team = workspace, and the enum maps over directly.
- Nothing in the MVP scope needs that yet.

## 7. Files to create or modify (proposed)

### Create

*Models and roles*
- `app/Models/Workspace.php`
- `app/Models/WorkspaceMembership.php` (pivot model)
- `app/Enums/WorkspaceRole.php`

*Actions*
- `app/Actions/Workspaces/CreateWorkspace.php`
- `app/Actions/Workspaces/UpdateWorkspace.php`
- `app/Actions/Workspaces/SwitchWorkspace.php`

*Workspace context and tenant scoping*
- `app/Support/WorkspaceContext.php`
- `app/Exceptions/MissingWorkspaceContext.php`
- `app/Http/Middleware/EnsureWorkspace.php`
- `app/Jobs/Middleware/SetWorkspaceContext.php`
- `app/Models/Concerns/BelongsToWorkspace.php`
- `app/Models/Scopes/WorkspaceScope.php`
- `app/Rules/WorkspaceRules.php`

*Policies*
- `app/Policies/WorkspacePolicy.php`

*Pages*
- `resources/views/pages/onboarding/⚡create-workspace.blade.php`
- `resources/views/pages/settings/⚡workspace.blade.php`
- a setup card on the dashboard

*Migrations, factories, tests*
- 3 migrations (section 8)
- `database/factories/WorkspaceFactory.php`
- Pest tests (section 9) and an architecture test

### Modify

- `CreateNewUser.php`: transaction and workspace creation
- `User.php`: relationships and helpers
- `UserFactory.php`: a `withWorkspace()` state
- `DatabaseSeeder.php`: give the test user a workspace
- `bootstrap/app.php`: middleware alias
- `AppServiceProvider` / `FortifyServiceProvider`: register the scoped context and the Livewire persistent middleware
- `routes/web.php`, `routes/settings.php`: add the `workspace` middleware
- `layouts/app/sidebar.blade.php`: workspace name
- the delete-account component: sole-owner rule (D3)
- `DashboardTest.php`: users with workspaces
- `.github/workflows/tests.yml`: CI fix
- `README.md` and `CLAUDE.md`: record the decisions

## 8. Proposed migrations

1. `2026_11_xx_000001_create_workspaces_table`
2. `2026_11_xx_000002_create_workspace_user_table`
3. `2026_11_xx_000003_add_current_workspace_id_to_users_table`

All three are purely additive, so no existing data changes. Existing users simply get sent to the "create workspace" page.

## 9. Automated tests (Pest, proposed)

**Registration**
- Registering creates a workspace with default name, slug and UTC timezone.
- The registering user is the **Owner**, and `current_workspace_id` is set.
- **Transactional:** with `CreateWorkspace` forced to throw, there's no user, no workspace and no membership afterwards, and the email can register again.
- No verification email is sent when registration rolls back.
- Duplicate first names get unique slugs.

**Access**
- A member can see their workspace's dashboard and settings.
- A non-member gets 403 on the workspace settings and switch routes.
- A user with no workspace is redirected to `/onboarding/workspace` and can create one.
- An invalid or deleted `current_workspace_id` falls back to another membership, or to onboarding. It never fails open.

**Switching**
- Switching to a workspace you belong to works.
- Switching to someone else's workspace gives 403, and the stored value is unchanged.

**Isolation** (using a test-only model with `BelongsToWorkspace`)
- Workspace A's queries never return B's rows.
- A's URL for B's record gives 404.
- Updating or deleting B's record through a policy is denied.
- The scoped exists rule rejects B's IDs.
- Creating a record sets `workspace_id` automatically, and a forged `workspace_id` is ignored or rejected.

**Context**
- When unauthenticated, `current()` throws and tenant queries throw.
- `runAs` restores the previous context even when the code inside throws.
- The job middleware sets the context and fails on a mismatched restored model.
- A Livewire update request still has the workspace context set (persistent middleware).

**Roles**
- The workspace's last Owner can't leave or be demoted.
- An Admin can't edit Owners.

**Architecture**
- Every tenant model uses `BelongsToWorkspace`.

**Regression**
- All 38 existing login, registration, email-verification and settings tests still pass. `DashboardTest` changes only to use `withWorkspace()`.

**SQLite caveat:** tests run on SQLite, which treats some MySQL foreign-key behaviour differently. The CI fix below keeps SQLite for speed. Running the isolation suite on MySQL can come later.

## 10. CI corrections

### Finding

- `composer setup` copies `.env.example`, whose `DB_CONNECTION=mysql` points at `127.0.0.1:3306`, then runs `php artisan migrate --force`.
- `tests.yml` defines **no `services: mysql`**, so the migration fails with "connection refused" and the job stops before any tests run.
- The tests themselves don't need MySQL: `phpunit.xml` forces in-memory SQLite.
- This hasn't been confirmed against an actual run log yet (`gh` wasn't logged in when this was written).

### Smallest reliable fix

Add job-level env to `tests.yml`, plus one step before setup:

```yaml
    env:
      DB_CONNECTION: sqlite
      DB_DATABASE: ${{ github.workspace }}/database/database.sqlite
    steps:
      # ...after Setup Node:
      - name: Create SQLite database
        run: touch database/database.sqlite
```

Real environment variables take precedence over `.env`, so setup's `migrate` uses SQLite. Nothing else changes, and local MySQL stays as it is. The alternative, adding a MySQL service container, makes CI slower and adds nothing until tests actually run on MySQL.

## 11. Implementation order

1. **CI fix.** It's independent, so do it first and get to green.
2. Migrations, `WorkspaceRole` enum, models, factories, and User relationships.
3. `WorkspaceContext`, the exception and `runAs`, with unit tests.
4. `CreateWorkspace` action and the transactional `CreateNewUser`, with registration tests.
5. `EnsureWorkspace` middleware: route groups, Livewire persistent middleware, and the onboarding page, with access tests.
6. `WorkspacePolicy`, the switch action and route, with switching tests.
7. `BelongsToWorkspace`, `WorkspaceScope`, the scoped rules helper, the job middleware and the architecture test, with isolation tests using a test-only model.
8. Workspace settings page, dashboard setup card, sidebar workspace name.
9. Delete-account sole-owner rule (D3).
10. Docs (README, CLAUDE.md), Pint, PHPStan, the full suite and a browser check.

Each step depends only on the ones before it. Steps 1 and 8 are independent of the rest.

## 12. Risks and decisions needing approval

| # | Decision | Recommendation |
| --- | --- | --- |
| D1 | `owner_id` column | **None.** The membership role is the single source of truth. |
| D2 | Where the active workspace is stored | **`users.current_workspace_id`**, re-checked against membership on every request. No workspace in the URL for now. |
| D3 | User deletes their account while they're the sole Owner | **Block the deletion** if the workspace has other members. If they're the only member, soft-delete the workspace along with the account. |
| D4 | What Members can see | **All leads in the workspace** for the MVP; "only my assigned leads" can be an option later. This only affects later CRM modules. |
| D5 | Onboarding after registration | **Non-blocking:** a setup card on the dashboard, not a mandatory wizard. |
| D6 | CI database | **SQLite env override** (above), not a MySQL service, for now. |

### Risks

- Any new tenant model or raw query must follow the rules in section 5. The architecture test and the `CLAUDE.md` rules reduce, but can't remove, the chance of a mistake.
- Livewire persistent middleware is required, and easy to forget on new route groups.
- The `exists:` validation hole needs reviewer attention on every Form Request.
