# Milestone 2 — Workspace Architecture and Implementation Plan

- **Status:** Approved (Revision 3, with the 2026-11-16 amendment). Implementation in progress: Steps 1 (CI fix) and 2 (database and model foundation) are complete; Steps 3–12 are not started.
- **Revision:** 3 (2026-11-14). Incorporates two rounds of review feedback; see the [revision log](#13-revision-log) at the end.
- **Scope:**
  - workspaces and membership
  - non-blocking onboarding
  - workspace context
  - multi-tenant security foundations
  - ownership invariants, including account deletion
  - the CI fix
- **Out of scope:**
  - invitations and member-management UI (deferred, see §6.3)
  - all CRM modules

Legend: **Existing** means it's in the codebase today. **Proposed** means this plan would add or change it.

---

## 1. Current architecture findings (existing)

| Area | What exists | Change needed for workspaces |
| --- | --- | --- |
| **Registration** | Fortify `POST /register` calls `app/Actions/Fortify/CreateNewUser.php`, which validates and runs `User::create`. There's no transaction. | Wrap the user and its workspace in one transaction. |
| **Fortify config** | Registration, password reset, email verification, 2FA and passkeys are on. `home` is `/dashboard`. Views are wired in `FortifyServiceProvider`. | No config change. Keep Fortify's flow untouched. |
| **User model** | `#[Fillable(['name','email','password'])]`, `MustVerifyEmail`. No relationships. | Add `workspaces()`, `memberships()`, `currentWorkspace()`, `membershipFor()`. Keep `current_workspace_id` out of `$fillable`. |
| **users migration** | id, name, unique email, verified-at, password, remember token. | Add a nullable `current_workspace_id` in a new migration. |
| **Email verification** | Registering sends the verification email. `/dashboard` uses `auth` + `verified`. The verify link redirects to `/dashboard?verified=1`. | No change. The workspace check runs after `verified`. |
| **Layout** | `layouts/app/sidebar.blade.php` shows the user only. | Show the workspace name, plus a switcher later. |
| **Routes** | `/dashboard` (`auth`, `verified`). `routes/settings.php`: profile (`auth`), appearance and security (`auth`, `verified`). | Add a `workspace` middleware to workspace routes only. User-level settings stay workspace-independent (§4.4). |
| **Livewire** | Only `RequirePassword` is registered as a persistent middleware, meaning it also runs on Livewire's `/livewire/update` requests. | The workspace middleware must be registered the same way (§4.4). |
| **Delete account** | Settings → delete account (a Livewire modal) deletes the user directly. | **Gap:** this would strand workspaces whose last Owner is deleted. Replaced by the `DeleteUserAccount` action (§7.4). |
| **Middleware** | None is registered. `bootstrap/app.php` is empty. | Register a `workspace` middleware alias. |
| **Queue** | `QUEUE_CONNECTION=database`. `after_commit` isn't enabled. No jobs exist yet. | Workspace jobs dispatch after commit and take scalar IDs (§4.6). |
| **Tests** | 38 tests, PHPUnit-class style run by Pest. `tests/Pest.php` applies `RefreshDatabase` to all Feature tests. They use in-memory SQLite (`phpunit.xml`). | `DashboardTest` will need users that belong to a workspace. New tests will be written in Pest style. |
| **Database** | MySQL 8.0.46 locally. Sessions, cache and queue all use the database. | — |
| **CI** | `tests.yml` runs `composer setup`, then `composer ci:check`. | Broken. See §10. |

## 2. Database schema (proposed)

### 2.1 `workspaces`

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint PK | |
| name | varchar(120) | required |
| slug | varchar(140), **unique** | Generated, URL-safe. Reserved for future public lead-capture form URLs, not used for routing. Unique even across soft-deleted rows. |
| timezone | varchar(64), default `UTC` | Validated against PHP's timezone list. |
| country | char(2), nullable | ISO 3166-1 alpha-2 code |
| industry | varchar(50), nullable | Free text for now; an enum later. |
| website | varchar(255), nullable | Validated as a URL. |
| onboarded_at | timestamp, nullable | Marks when details were completed and drives the dashboard setup card. |
| timestamps, deleted_at | | Soft deletes: workspace deletion should be recoverable, and later billing needs history. |

### 2.2 `workspace_user` (membership)

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint PK | A real id lets it be a model (`WorkspaceMembership`) with events, and makes invitations and audit easier later. |
| workspace_id | FK → workspaces, cascade on delete | Cascades only on a *hard* delete; soft deletes leave memberships in place. |
| user_id | FK → users, cascade on delete | The account-deletion action removes memberships explicitly first (§7.4). The cascade is a backstop. |
| role | varchar(20) | Cast to a `WorkspaceRole` enum (`owner`, `admin`, `member`). A string rather than a MySQL ENUM, so adding roles needs no schema change. |
| joined_at | timestamp | |
| timestamps | | |
| **unique(workspace_id, user_id)** | | One membership per user per workspace. This also serves as the workspace-side index. |
| **index(user_id)** | | For "list my workspaces". |
| **index(workspace_id, role)** | | Fast "count Owners in workspace" for the invariant checks in §7. |

### 2.3 `users.current_workspace_id`

A nullable FK → workspaces, set to null when the workspace is deleted. Not mass-assignable.

### 2.4 D1: no `owner_id`

- Ownership is represented **only** by the Owner role in `workspace_user`.
- Having both `owner_id` and an Owner role would create two sources of truth that can drift.
- The rule "every workspace that isn't deleted has at least one Owner" is enforced by the ownership service (§7) and covered by tests.
- When billing arrives, the workspace itself is the billable entity.

**Naming:** every business-owned table uses `workspace_id`. Nothing is called `tenant_id`.

## 3. Registration and onboarding flow (proposed)

1. The user submits `/register`. Fortify calls `CreateNewUser::create()`.
2. Input is validated exactly as today.
3. Inside one database transaction (`DB::transaction`):
   - create the user
   - create the workspace through a `CreateWorkspace` action. Default name is "{First name}'s Workspace", with a unique slug and `UTC` timezone.
   - add a `WorkspaceMembership` with role `owner` and `joined_at = now()`
   - set the user's `current_workspace_id` with `forceFill` and `save`
4. The user is returned. Fortify then logs them in and fires its `Registered` event, which sends the verification email. That happens *after* the transaction has committed, so no email goes out for a rolled-back account.
5. **If workspace creation fails:** the whole transaction rolls back. No orphan user remains and the email can be registered again; the user sees an error page and can retry. The exception is logged.
6. **Slug collisions:** the slug is generated with a uniqueness check (suffixes `-2`, `-3`, and so on). The unique index is the final guarantee; on a duplicate-key race, `CreateWorkspace` retries with a new suffix (at most 3 attempts).
7. Email verification works as today: verification notice, then the link, then `/dashboard?verified=1`.
8. **D5 (non-blocking onboarding):**
   - The dashboard shows a "Finish setting up your workspace" card while `onboarded_at` is null.
   - The card links to the **Workspace settings** page (name, timezone, country, industry, website).
   - Saving that page sets `onboarded_at`. Only Owners can save workspace details (§6.1).
   - Nothing blocks use of the app.
9. **User with no workspace** (for example the existing seeded test user, or a user whose only workspace was deleted): the `workspace` middleware redirects them to `/onboarding/workspace`, a "Create your workspace" page that runs `CreateWorkspace` with the user as Owner.

Fortify's own classes, routes and responses stay unchanged. The only edit is inside `CreateNewUser`.

## 4. Workspace context and middleware (proposed)

### 4.1 `WorkspaceContext` (`App\Support\WorkspaceContext`)

Registered with `$app->scoped()`. Laravel resets scoped services automatically at the end of every request and every queued job.

| Method | Purpose |
| --- | --- |
| `current(): Workspace` | Returns the active workspace. **Throws `MissingWorkspaceContext`** if none is set (fails closed). |
| `id(): int` | Same, returning the id. |
| `has(): bool` | Whether a workspace is set. |
| `set(Workspace $workspace): void` | Used only by the `workspace` middleware, the job middleware and `runAs`. |
| `runAs(Workspace $workspace, Closure $callback): mixed` | Runs code inside a workspace and restores the previous one in a `finally` block. |
| `forget(): void` | Clears the context. |

**Change from revision 1:** the context **holds no role**. It answers one question only: *which workspace is this code operating in?*

- **Who is acting, and what may they do?** This is answered by policies, from verified membership. Policies call `$user->membershipFor($workspace)`, which runs a real query against `workspace_user` and is memoised on the user instance for the rest of the request.
- **CLI commands and system jobs** usually have no authenticated user. They run trusted code inside `runAs()`, and policies aren't invoked for them. If a job acts *on behalf of* a user, it passes `actingUserId` and re-checks that user's membership inside the job (§4.6).
- **No context role means no stale role:** a role changed mid-request can't be acted on from a cached copy.

### 4.2 Where the active workspace is stored (D2)

- **Storage:** `users.current_workspace_id`, not the session.
  - It survives across devices and logins.
  - Logging out needs no clean-up.
  - The session holds nothing related to the workspace.
- **Revalidation:** the stored value is a *preference*, never a grant. Membership is re-checked against the database on **every request**, including Livewire update requests.
- **Clearing:**
  - The context itself is cleared automatically at the end of each request or job (scoped binding).
  - The stored preference is set to null by its FK when the workspace is hard-deleted.
  - It's replaced by the middleware's fallback when membership or the workspace is gone.

### 4.3 `EnsureWorkspace` middleware (alias `workspace`)

1. Requires an authenticated user. It's only ever placed after `auth`.
2. Resolves the workspace through the user's own memberships:
   ```php
   $user->workspaces()->whereKey($user->current_workspace_id)->first()
   ```
   The `workspaces()` relation joins `workspace_user`, so this single query means *member AND workspace not soft-deleted*.
3. On failure:
   - fall back to the user's oldest remaining membership (ordered by `joined_at`) and update `current_workspace_id`
   - if the user has no memberships at all, redirect to `route('onboarding.workspace')`
   - for JSON or Livewire requests with no memberships, return 403 instead of a redirect
4. `WorkspaceContext::set($workspace)`, then continue with the request.

A browser-supplied workspace ID is never used to set the context. Only the switch endpoint accepts one, and it checks membership first (§4.5).

### 4.4 Middleware order and route groups

```text
web (session, CSRF, …)  →  auth  →  verified  →  workspace
```

| Route group | Middleware | Routes |
| --- | --- | --- |
| Public | `web` | `/`, Fortify auth routes |
| User-level settings | `web, auth` (profile) / `web, auth, verified` (appearance, security) | **Unchanged.** These are about the user, not a workspace, so they don't use `workspace`. Delete account lives here and never relies on a workspace context (§7.4). |
| **Onboarding** | `web, auth, verified`, **no `workspace`** | `GET /onboarding/workspace` (name `onboarding.workspace`). It's explicitly excluded from `workspace`, which prevents a redirect loop. Its `mount()` redirects to the dashboard if the user already has a valid membership, which avoids duplicate workspaces in M2. |
| **Workspace app** | `web, auth, verified, workspace` | `/dashboard`, `/settings/workspace`, `POST /workspaces/{workspace}/switch`, and all future CRM routes |

**Livewire persistent middleware:**
- `EnsureWorkspace` is added with `Livewire::addPersistentMiddleware([...])` (next to the existing `RequirePassword`).
- On every `/livewire/update` request, Livewire re-applies the persistent middleware that were on the *original page's* route, in their original order.
- So workspace pages get `auth → verified → workspace` re-run on every component action, while onboarding and user-settings components correctly don't.
- A test covers this (§9.4).

**Guard against loops:** `EnsureWorkspace` never redirects to a route that carries `workspace` itself. A test asserts that `/onboarding/workspace` returns 200 for a user with no workspace.

### 4.5 Switching

- `POST /workspaces/{workspace}/switch` runs the `SwitchWorkspace` action.
- It's authorised by `WorkspacePolicy::switchTo`, which checks for a membership row and that the workspace isn't trashed.
- It returns 403 for non-members, and only then updates `current_workspace_id`.
- Route binding for `{workspace}` uses the plain `Workspace` model, not tenant-scoped; the policy is the gate.
- The switcher UI is out of scope for M2. The endpoint and its tests are in scope.

### 4.6 CLI commands and queued jobs

**CLI**
- No context is set by default, so tenant queries throw.
- Commands that touch tenant data loop over workspaces explicitly:
  ```php
  Workspace::query()->each(fn ($w) => $context->runAs($w, fn () => ...))
  ```

**Jobs: scalar IDs, never tenant models**
- Workspace-sensitive jobs implement a `WorkspaceAware` interface. Their constructors take **only scalars**:
  - `int $workspaceId`
  - the record IDs (`int $leadId`)
  - optionally `?int $actingUserId`
- **No tenant-owned Eloquent models as job properties.** That avoids `SerializesModels` restoration, which skips global scopes.
- The `SetWorkspaceContext` job middleware:
  1. loads `Workspace::find($workspaceId)`, excluding trashed ones. If it's missing, the job fails and isn't retried (`$this->fail()`).
  2. runs `handle()` inside `runAs($workspace)`.
- Inside `handle()`, records are **loaded again** through the scoped model:
  ```php
  Lead::query()->findOrFail($this->leadId)
  ```
  A record ID from another workspace raises `ModelNotFoundException`, so the job fails closed.
- If `actingUserId` is set, the job re-checks that user's current membership with `membershipFor()`, and their permission through the policy, before acting.

**Dispatch after commit**
- Workspace jobs implement Laravel's `ShouldQueueAfterCommit`, so a job dispatched inside a transaction only enqueues after the commit, and never if it rolls back.
- In addition, `after_commit => true` is set on the `database` queue connection in `config/queue.php`, as a belt-and-braces default.
- Queued listeners and notifications that are workspace-sensitive follow the same rule (`ShouldQueueAfterCommit` or `afterCommit()`).

**Enforcement**
- An architecture test (§9.6) fails if any class implementing `WorkspaceAware` has a constructor parameter or property typed as an Eloquent model, or is missing `ShouldQueueAfterCommit`.

## 5. Multi-tenant security design (proposed)

Five independent layers, so a mistake in one doesn't expose data.

**1. Schema**
- Every business-owned table has a non-null `workspace_id` FK and composite indexes that start with `workspace_id`.
- Per-workspace uniqueness uses `unique(workspace_id, …)`.

**2. `BelongsToWorkspace` trait and `WorkspaceScope`**
- **`creating`:** fills `workspace_id` from the context. It throws `MissingWorkspaceContext` if there's no context, and `CrossWorkspaceWriteException` if a different `workspace_id` was set explicitly.
- **`updating`:** `workspace_id` is **immutable**. Any change throws `CrossWorkspaceWriteException`, so records can never be moved between workspaces.
- `workspace_id` is never in `$fillable`.
- **`WorkspaceScope`** adds `where {table}.workspace_id = ?` to every Eloquent query, and **throws if no context is set**, instead of returning all rows.
- **`workspace()` relation:** a `belongsTo(Workspace::class)` relation is provided.

**3. Policies (required, not optional)**
- Every model policy checks both of these:
  - `$record->workspace_id === $context->id()`
  - the acting user's role from `$user->membershipFor($context->current())`
- Controllers, Livewire `mount()` methods and every Livewire action call `authorize`. Global scopes are a safety net, not the authorization system.

**4. URLs and route model binding**
- Implicit route model binding goes through the global scope, so another workspace's record ID returns **404**, without revealing that it exists. The policy then checks again.
- Livewire components:
  - use `#[Locked]` on every model-ID property
  - re-authorize in each action, not only in `mount()`
  - let the persistent `workspace` middleware re-establish context on every update request

**5. Validation and relationships**
- Laravel's `exists:` rule **skips Eloquent scopes**. That's a classic IDOR hole, where a user attaches another workspace's record by ID.
  - `WorkspaceRules::exists('leads', 'id')` returns `Rule::exists(...)->where('workspace_id', $context->id())`.
  - `WorkspaceRules::member()` validates a user ID against `workspace_user` for the current workspace, for example an assigned team member.
- Relationships between records are resolved through the scoped parent (`$lead->notes()`), never by a raw ID from input.
- Child models also use `BelongsToWorkspace`, so eager-loading (`with('notes')`) is scoped too.

### 5.1 Restrictions on bypassing `WorkspaceScope`

| Rule | Detail |
| --- | --- |
| **One sanctioned bypass** | `Model::withoutWorkspaceScope()`, a named scope that calls `withoutGlobalScope(WorkspaceScope::class)`. It's easy to search for. |
| **Banned** | Calling `withoutGlobalScope(WorkspaceScope::class)` or `withoutGlobalScopes()` on a tenant model anywhere in `app/`. |
| **Allowed only in** | `App\Console\Commands\*` (cross-workspace maintenance), `database/seeders`, and the future platform-admin panel under `App\Filament\Admin\*` (when it exists). |
| **Never in** | HTTP controllers, Livewire components, Form Requests, policies, jobs that run for a user. |
| **Must be documented** | Every bypass call has a `// workspace-scope-bypass: <reason>` comment on the line above. |
| **Enforced by** | An architecture test that scans `app/` for `withoutWorkspaceScope`, `withoutGlobalScope(WorkspaceScope` and `withoutGlobalScopes(`, and fails outside the allowlisted namespaces or without the reason comment (§9.6). |

### 5.2 Raw queries

- `DB::table()`, `DB::select()` and `DB::statement()` bypass Eloquent scopes entirely.
- For tenant tables they're banned in `app/` except in allowlisted classes, which must filter by `workspace_id` explicitly.
- An architecture test (`expect('Illuminate\Support\Facades\DB')->not->toBeUsedIn('App\…')` with an allowlist) enforces this. Today the allowlist is empty.

### 5.3 Other rules

- **Cache keys** include the workspace id.
- **API (later, with Sanctum):** the same `workspace` middleware runs. The workspace is resolved from a header and is membership-checked exactly like the web flow; a token is never trusted to carry the workspace.
- **Missing context:** throws, which shows as a 403 page or a failed job. Never "all rows".
- **Future super-admin:**
  - an `is_platform_admin` flag on users, completely separate from workspace roles
  - used only in a separate admin panel, through the sanctioned bypass, with audit logging
  - **never** a `Gate::before` blanket allow in the main app
  - support access goes through impersonation

### 5.4 How Workspace A is kept out of Workspace B

| Attack | Stopped by |
| --- | --- |
| Lists or searches show B's data | `WorkspaceScope` |
| Typing B's record URL | Scoped route binding (404), then the policy |
| A forged form, API or Livewire payload with B's record ID | `#[Locked]`, the policy, and the context set by the persistent middleware |
| A forged `workspace_id` on create or update | `BelongsToWorkspace` throws on mismatch; the field is immutable and not fillable |
| Attaching B's IDs (foreign keys in input) | `WorkspaceRules::exists` / `member()` |
| Relationship traversal or eager loads | Child models are scoped too |
| Raw queries | Architecture test ban and allowlist |
| Switching into B | `WorkspacePolicy::switchTo` (403) |
| Jobs drifting into B | Scalar IDs, records reloaded inside `runAs`, job middleware |

## 6. Roles (proposed)

### 6.1 Role capabilities

| Capability | Owner | Admin | Member | Delivered in |
| --- | --- | --- | --- | --- |
| Use CRM data. **D4: all members see all leads in the workspace** | ✓ | ✓ | ✓ | CRM milestones |
| View the workspace and switch into it | ✓ | ✓ | ✓ | **M2** |
| Edit workspace details (settings page) | ✓ | – | – | **M2** |
| Change roles, remove members, transfer ownership | ✓ (all) | Members only | – | **M2 domain actions only, no UI** (§6.3) |
| Leave a workspace | Only if another Owner remains | ✓ | ✓ | **M2 action only, no UI** |
| Invite members | ✓ | ✓ | – | **Deferred** (§6.3) |
| Configure pipelines | ✓ | ✓ | – | Later |
| Billing, delete workspace | ✓ | – | – | Later |

### 6.2 Spatie Permission: not now

- Three fixed roles fit cleanly in a `WorkspaceRole` enum with `can…()` helpers that the policies call. That's no new package, no extra tables, and easy to test.
- Spatie becomes worth installing when there's a concrete need for custom roles or per-user permissions defined by each workspace. At that point it would use its teams mode with team = workspace, and the enum maps over directly.
- Nothing in the MVP scope needs that yet.

### 6.3 Invitations and member management: deferred

- **Deferred to the next milestone ("Team management"):**
  - the invitation flow (create, email, accept, expire, revoke)
  - the members list UI
  - the role-change, removal and leave UI
  - the workspace switcher UI
- **Still in M2:**
  - the membership **domain actions**, because account deletion (§7.4) and the ownership invariant depend on them
  - their tests

  The actions are `ChangeMemberRole`, `RemoveMember`, `LeaveWorkspace` and `TransferOwnership`. M2 adds no routes or UI for them.
- **Architecture readiness:** invitations will add a separate `workspace_invitations` table and create a `WorkspaceMembership` on acceptance through the same ownership service. Nothing in M2's schema needs to change for that.
- **Consequence for M2:** without invitations, a workspace has exactly one member in production. The multi-member paths in §7 can only be reached through the actions and tests, and become user-reachable once Team management ships.

## 7. Ownership invariants and concurrency (proposed)

**Invariant:** every workspace that isn't soft-deleted has **at least one Owner**.

### 7.1 Single entry point

All membership changes go through `App\Actions\Workspaces\*`, which use `App\Support\WorkspaceOwnership`.
- No other code updates `workspace_user.role` or deletes membership rows.
- An architecture test checks that `WorkspaceMembership` writes only happen in `App\Actions\Workspaces` and `CreateNewUser`.

### 7.2 Locking protocol

Every operation that can reduce the number of Owners runs inside `DB::transaction()` and follows these steps:

1. **Lock the affected workspace rows** with `Workspace::whereKey($ids)->orderBy('id')->lockForUpdate()->get()`.
   - Always in **ascending id order**, so two transactions locking several workspaces can't deadlock.
   - The workspace row acts as the mutex for all membership changes in that workspace.
2. **Re-read** the relevant memberships *after* taking the lock (`lockForUpdate()` on `workspace_user` rows too).
   - Decisions are never made on data read before the lock.
3. **Check** the invariant on the locked data:
   ```php
   ownersAfterChange >= 1
   ```
   If the check fails, throw `LastOwnerException` and roll back.
4. **Write** the changes, then commit.

Transactions use MySQL's default `REPEATABLE READ`. Locking reads (`FOR UPDATE`) always read the latest committed rows. With two concurrent "remove an Owner" requests, the second one blocks until the first commits, then sees one Owner left and fails cleanly.

### 7.3 Operations covered

| Action | Rule |
| --- | --- |
| `ChangeMemberRole` | Demoting an Owner requires another Owner to remain. Admins can't change Owners or Admins. |
| `RemoveMember` | Removing an Owner requires another Owner to remain. Clears `current_workspace_id` if it pointed at this workspace. |
| `LeaveWorkspace` | Same as `RemoveMember`, for yourself. |
| `TransferOwnership(from, to)` | Promotes the target to Owner, then optionally demotes the source, in one locked transaction. The target must already be a member. |
| `DeleteUserAccount` | See §7.4. |

### 7.4 D3: account deletion

The `DeleteUserAccount` action replaces the direct `$user->delete()` in the existing delete-account Livewire modal. Password confirmation in the modal stays as it is.

All of this runs in **one transaction**.

1. **Lock** every workspace the user belongs to, in ascending id order, then lock all their membership rows.
2. **For each workspace**, decide using the locked data:

   | User's role in that workspace | Other Owners left | Other members left | Result |
   | --- | --- | --- | --- |
   | Member or Admin | — | — | Remove the membership |
   | Owner | ≥ 1 | — | Remove the membership |
   | Owner (last Owner) | 0 | ≥ 1 | **Block:** ownership transfer required |
   | Owner (only Owner, only member) | 0 | 0 | **Soft-delete the workspace**, then remove the membership |

3. **Multiple workspaces:**
   - All decisions are evaluated first.
   - If **any** workspace is blocked, **nothing** changes: the transaction is aborted and `OwnershipTransferRequired` is thrown, listing every blocking workspace by name.
   - The modal shows: "Transfer ownership of: A, B before deleting your account."
   - So the deletion is all-or-nothing, never partial.
4. Otherwise, apply all removals and soft-deletes, then delete the user. The user row is **hard-deleted**, which is the existing behaviour. Then log the user out and invalidate the session, as today.
5. **Soft-deleted orphan workspaces** keep their data, but have no members and can't be resolved by anyone.
   - Restoring one is a future platform-admin operation.
   - **M2 implements no permanent deletion.** Keeping them indefinitely is a **temporary development default only** (Q3, §7.6).
6. Any other user whose `current_workspace_id` points at a now-deleted workspace is handled by the middleware fallback on their next request.

In M2, the "transfer required" path can only be reached in tests, because invitations are deferred (§6.3). The transfer UI ships with Team management. Until then, the error message tells the user to contact support, and support follows §7.5.

### 7.5 Interim ownership-transfer procedure (until the Team management UI ships)

**User-facing message** (shown by the delete-account modal on `OwnershipTransferRequired`):

> You are the last Owner of: *A, B*. Ownership must be transferred to another member before your account can be deleted. Please contact support at the address in Settings → Help, and we'll arrange the transfer.

The support address comes from a `SUPPORT_EMAIL` env value, shown through config.

**Support procedure** (operator runbook, to be copied into `README.md` → "Operations"):

1. **Verify the requester.** The request must come from the current Owner's account email address. If it doesn't, reply to that address and wait for confirmation from it.
2. **Confirm the target.**
   - The new Owner must already be a member of that workspace.
   - Get written consent from the new Owner (a reply from their account email).
   - Never promote someone who isn't a member.
3. **Run the transfer** with the M2 command:
   ```bash
   php artisan workspace:transfer-ownership {workspace-slug} {new-owner-email} \
       --demote-current={current-owner-email} \
       --operator={operator-email} \
       --ticket={ticket-reference}
   ```
   - `--operator` and `--ticket` are **required**. The command refuses to run without them (see step 4).
   - The command calls the same `TransferOwnership` action as the future UI, so it gets the same locking and invariant checks (§7.2).
   - It shows a summary and asks for confirmation unless `--force` is passed.
   - It refuses if the target isn't a member, or if the workspace is soft-deleted.
4. **Audit.** The command writes a structured log entry recording:
   - the workspace id
   - the old and new Owner ids
   - who ran it (`--operator=` is required)
   - the ticket reference (`--ticket=` is required)
   - the time
5. **Notify both parties** by email that the transfer is done. The former Owner can then delete their account normally.
6. **Never** edit `workspace_user` rows directly in SQL. That would bypass the invariant.

**Scope:**
- Until invitations exist, no production workspace can have a second member, so this procedure is a safety net, not an expected workflow.
- The command stays useful as an admin tool after the UI ships.
- It needs one feature test: success, the not-a-member refusal, the invariant still enforced, and the audit log written.

### 7.6 Retention of soft-deleted workspaces (Q3)

- **M2 behaviour:**
  - Soft-deleted workspaces and their data are kept.
  - **No purge job, command or scheduled deletion is built in M2.**
- **Temporary default:** indefinite retention is a **development default only**, not a product policy.
- **Required before public launch:**
  - a written retention and permanent-deletion policy covering how long deleted workspaces and their data are kept, user-requested erasure, backups, and what customers are told
  - this policy must take privacy and customer-data obligations into account (for example GDPR for international customers, and Pakistan's data-protection requirements)
  - the purge implementation follows from that policy
- **Launch-blocker:** this is a launch-blocking item in the project backlog.

## 8. Files to create or modify (proposed)

### 8.1 Create

*Models, enum and model plumbing*
- `app/Models/Workspace.php`
- `app/Models/WorkspaceMembership.php` (pivot model)
- `app/Enums/WorkspaceRole.php`
- `app/Models/Concerns/BelongsToWorkspace.php`
- `app/Models/Scopes/WorkspaceScope.php`

*Context and middleware*
- `app/Support/WorkspaceContext.php`
- `app/Http/Middleware/EnsureWorkspace.php`
- `app/Jobs/Concerns/WorkspaceAware.php` (interface)
- `app/Jobs/Middleware/SetWorkspaceContext.php`

*Ownership*
- `app/Support/WorkspaceOwnership.php` (the locking and invariant helper)

*Exceptions*
- `app/Exceptions/MissingWorkspaceContext.php`
- `app/Exceptions/CrossWorkspaceWriteException.php`
- `app/Exceptions/LastOwnerException.php`
- `app/Exceptions/OwnershipTransferRequired.php`

*Actions*
- `app/Actions/Workspaces/CreateWorkspace.php`
- `UpdateWorkspace.php`
- `SwitchWorkspace.php`
- `ChangeMemberRole.php`
- `RemoveMember.php`
- `LeaveWorkspace.php`
- `TransferOwnership.php`
- `app/Actions/Users/DeleteUserAccount.php`

*Commands*
- `app/Console/Commands/TransferWorkspaceOwnership.php` (`workspace:transfer-ownership`, §7.5)

*Rules and policies*
- `app/Rules/WorkspaceRules.php`
- `app/Policies/WorkspacePolicy.php`

*Pages*
- `resources/views/pages/onboarding/⚡create-workspace.blade.php`
- `resources/views/pages/settings/⚡workspace.blade.php`
- a dashboard setup-card partial

*Migrations and factories*
- 3 migrations (§8.3)
- `database/factories/WorkspaceFactory.php`
- `database/factories/WorkspaceMembershipFactory.php`

*Tests*
- the Pest files in §9. The isolation tests use a test-only `TestRecord` model and migration, kept under `tests/`.
- `tests/Integration/MySql/OwnershipConcurrencyTest.php` and its worker script `tests/Integration/MySql/bin/ownership-worker.php` (§9.9)
- `phpunit.mysql.xml`: a separate PHPUnit config for the MySQL suite only

### 8.2 Modify

- `app/Actions/Fortify/CreateNewUser.php`: transaction and workspace creation
- `app/Models/User.php`: relationships, `membershipFor()`, memoisation
- `database/factories/UserFactory.php`: `withWorkspace(role)` state
- `database/seeders/DatabaseSeeder.php`: give the test user a workspace
- `bootstrap/app.php`: `workspace` middleware alias
- `app/Providers/AppServiceProvider.php`: scoped `WorkspaceContext` binding, Livewire persistent middleware
- `config/queue.php`: `after_commit => true` on the database connection
- `routes/web.php`: onboarding group and workspace group (§4.4)
- `resources/views/layouts/app/sidebar.blade.php`: workspace name
- `resources/views/dashboard.blade.php`: setup card
- `resources/views/pages/settings/⚡delete-user-modal.blade.php` (and `⚡delete-user-form` if needed): call `DeleteUserAccount` and show `OwnershipTransferRequired`
- `tests/Feature/DashboardTest.php`: use `withWorkspace()`
- `tests/Feature/Settings/ProfileUpdateTest.php`: existing delete-account tests use users that have a workspace
- `.github/workflows/tests.yml`: SQLite CI fix and the new `mysql-integration` job (§10)
- `phpunit.xml`: exclude `tests/Integration/MySql` from the default (SQLite) suites
- `.env.example` and `config/app.php` (or a small `config/leadflow.php`): `SUPPORT_EMAIL`
- `README.md` and `CLAUDE.md`: record the final decisions and the §5.1 bypass rules

`routes/settings.php` (user-level settings) stays **unchanged**.

### 8.3 Proposed migrations

1. `2026_11_xx_000001_create_workspaces_table`
2. `2026_11_xx_000002_create_workspace_user_table` (including `index(workspace_id, role)`)
3. `2026_11_xx_000003_add_current_workspace_id_to_users_table`

All three are purely additive, so no existing data changes. Existing users simply get sent to `/onboarding/workspace`.

## 9. Automated tests (Pest, proposed)

### 9.1 Registration and onboarding

- Registering creates a workspace with default name, unique slug and UTC timezone.
- The registering user is the **Owner**, and `current_workspace_id` is set.
- **Transactional:** with `CreateWorkspace` bound to a throwing fake, the registration fails and leaves no user, no workspace and no membership, and the same email can register again.
- No verification email (`Notification::fake`) is sent when registration rolls back.
- Duplicate names get unique slugs.
- A user with no workspace who visits `/dashboard` is redirected to `/onboarding/workspace`, which returns **200 (no loop)**. Creating a workspace there makes them its Owner.
- A user with a workspace who visits `/onboarding/workspace` is redirected to the dashboard.
- The setup card is shown while `onboarded_at` is null and hidden after saving workspace settings.

### 9.2 Context and middleware

- When unauthenticated, `WorkspaceContext::current()` throws, `has()` is false, and querying a tenant model throws `MissingWorkspaceContext`.
- A member can reach the dashboard, and the context is set to their workspace.
- Saving workspace details succeeds for an Owner and is denied (403) for an Admin or a Member (§6.1).
- A `current_workspace_id` pointing at a workspace they're not a member of, or a deleted one, falls back to another membership and is corrected in the database. It never fails open.
- `runAs` restores the previous context even when the callback throws.
- The context is empty again at the start of the next request or job (scoped reset).

### 9.3 Switching

- A member can switch, and `current_workspace_id` is updated.
- A non-member switching gets **403**, and `current_workspace_id` is unchanged.
- Switching to a soft-deleted workspace gets 403.

### 9.4 Tenant isolation (test-only `TestRecord` and `TestRecordChild` models)

| Area | Test |
| --- | --- |
| Queries | In workspace A, `TestRecord::all()` / `count()` / `find(B's id)` never return B's rows. |
| Route binding / URLs | A test route bound to `{testRecord}`: A requesting B's ID gets **404**. |
| Policy | Updating or deleting B's record is denied even when called with the model directly. |
| **Relationship access** | `$recordA->children` and `TestRecord::with('children')` only include A's children. A child of B can't be reached through A's parent. `$workspaceA->members` never includes B's members. |
| **Forged workspace IDs** | Creating with `workspace_id = B` while in A throws `CrossWorkspaceWriteException`. Changing `workspace_id` on update throws. Mass-assigning `workspace_id` through `fill()` is ignored. |
| **Cross-workspace validation** | `WorkspaceRules::exists('test_records')` rejects B's ID and accepts A's. `WorkspaceRules::member()` rejects a user who is only in B. |
| **Raw queries** | An architecture test fails if `DB` is used in `app/` outside the allowlist. A behaviour test documents that `DB::table('test_records')` *is* unscoped, which is why it's banned. |
| **Livewire authorization** | A test component with a `#[Locked]` record ID: mounting with B's ID gives 404 or 403. Tampering with the locked property throws. After the user's membership is removed, the next component action gives **403** (persistent middleware re-runs). The workspace context is set during `/livewire/update` requests. |

### 9.5 Ownership and account deletion (the concurrency invariant)

**Membership actions**
- `ChangeMemberRole`:
  - demoting the last Owner throws `LastOwnerException`
  - demoting an Owner when another remains succeeds
  - an Admin can't change an Owner or Admin
- `RemoveMember` / `LeaveWorkspace`: the last Owner can't leave or be removed; Members and Admins can.
- `TransferOwnership`: the target becomes Owner; the source is optionally demoted; the target must be a member.

**`DeleteUserAccount`**
- A Member or Admin is deleted and their memberships are removed.
- An Owner with a co-Owner is deleted, and the workspace remains with the other Owner.
- The last Owner with other members is **blocked** with `OwnershipTransferRequired`, and nothing changes.
- The only Owner and only member: the workspace is soft-deleted and the user deleted.
- **Multiple workspaces:** a user who is the sole member of W1, Member of W2 and last Owner of W3 (which has members) is blocked. W1, W2 and W3 are all unchanged (all-or-nothing). Once W3's issue is resolved, deletion soft-deletes W1 and removes the W2 membership.
- The delete-account modal shows the transfer-required message.

**Sequential logic (SQLite, fast suite)**
- These tests check the invariant *logic* only: each action, called one after another, re-reads the memberships and rejects removing the last Owner.
- They are **not** concurrency tests. SQLite ignores `lockForUpdate()`, and a nested call or `DB::afterCommit()` callback runs on one connection in one transaction, so it can't show that two real transactions are serialised.
- Real concurrency is covered only by the MySQL integration suite in §9.9.

**Command**
- `workspace:transfer-ownership`:
  - succeeds for a member
  - refuses a non-member and a soft-deleted workspace
  - still enforces the invariant
  - requires `--operator` and `--ticket`
  - writes the audit log entry

### 9.6 Architecture tests (`tests/Arch`)

- Every model in `App\Models` uses `BelongsToWorkspace`, except User, Workspace and WorkspaceMembership.
- `WorkspaceScope` bypass calls appear only in the allowlisted namespaces, each with a `// workspace-scope-bypass:` comment.
- `Illuminate\Support\Facades\DB` isn't used in `App\Http`, `App\Livewire`, `App\Policies`, `App\Jobs` or `App\Actions` (except the allowlist).
- Classes implementing `WorkspaceAware`:
  - have no Eloquent-model-typed constructor parameters or properties
  - implement `ShouldQueueAfterCommit`
- `WorkspaceMembership` writes only happen in `App\Actions\Workspaces`, `App\Actions\Users` and `CreateNewUser`.

### 9.7 Jobs

- A workspace job dispatched inside a transaction that rolls back is never pushed (`Queue::fake`).
- `SetWorkspaceContext` runs `handle()` inside the right workspace.
- It fails the job if the workspace is missing or deleted.
- A record ID from another workspace raises `ModelNotFoundException` inside the job.

### 9.8 Regression

- All 38 existing login, registration, email-verification and settings tests still pass.
- Changes to them are limited to giving users a workspace through `withWorkspace()`.

### 9.9 MySQL ownership-concurrency integration suite (required for M2 completion)

**Purpose:** prove the at-least-one-Owner invariant holds under **real concurrent transactions** on MySQL/InnoDB, where `SELECT … FOR UPDATE` actually takes and waits on row locks.

**Setup**
- Location: `tests/Integration/MySql/`. It runs only through `phpunit.mysql.xml`, and is excluded from the default `phpunit.xml`.
- **Database:** a dedicated `leadflow_testing` MySQL database. It's never the development `leadflow` database.
  - The suite refuses to run if `DB_DATABASE` doesn't end in `_testing`.
  - It **fails** (it doesn't skip) if the connection driver isn't `mysql`.
- **No `RefreshDatabase`.** That wraps each test in a transaction that other processes can't see. Instead the suite runs `migrate:fresh` once per run, and each test truncates the workspace tables in `setUp`. Data is committed so independent connections can see it.
- `innodb_lock_wait_timeout` is set per session to 10s, so a broken test fails instead of hanging.

**Independent transactions: separate OS processes**
- Two connections inside one PHP process can't wait on each other's locks, because PHP would block on the first one.
- So the competing transactions run in **separate PHP processes**, started with Laravel's `Process` facade (Symfony Process, already installed; no new package).
- Each worker bootstraps the app, opens its **own** MySQL connection, and runs the **real** action:
  ```bash
  php tests/Integration/MySql/bin/ownership-worker.php {action} {args…}
  ```
  It prints a JSON result (`ok`, or an exception class) and exits.

**Test cases**

1. **Lock contention is real (holder pattern).**
   - Set up a workspace with Owners O1 and O2.
   - The test process opens its own transaction and runs `SELECT … FROM workspaces WHERE id = ? FOR UPDATE`, simulating a transaction that's in progress.
   - Start two workers at the same time: *remove O1* and *remove O2*.
   - Assert both workers are **still running** after 1s. Confirm in `performance_schema.data_lock_waits` that they're waiting on the workspace row lock.
   - Commit the holder transaction. Wait for both workers.
   - **Assert:**
     - exactly one worker returned `ok`
     - exactly one returned `LastOwnerException`
     - exactly **one** Owner remains in the database
2. **Racing demotions.** Same holder pattern, with `ChangeMemberRole` demoting O1 and O2 to Admin at the same time. Exactly one succeeds and one Owner remains.
3. **Racing account deletions.**
   - O1 and O2 co-own workspace W, and W also has Member M.
   - Both run `DeleteUserAccount` at the same time.
   - Exactly one account is deleted. The other gets `OwnershipTransferRequired` and is unchanged. W keeps exactly one Owner and is **not** soft-deleted.
4. **Leave vs. transfer.**
   - In workspace W, O1 is the only Owner and A is an Admin.
   - Start `LeaveWorkspace(O1)` and `TransferOwnership(O1 → A, demote O1)` at the same time.
   - Whatever the order, W ends up with at least one Owner, and no worker leaves W with none.
5. **Multi-workspace lock ordering (no deadlock).**
   - Two users each belong to workspaces W1 and W2. Each worker deletes or leaves in a way that locks both workspaces.
   - Start both at the same time, 20 iterations.
   - Assert there's no deadlock error (`1213`), every worker finishes within the timeout, and the invariant holds in both workspaces after every iteration.
6. **Free-running stress.**
   - 20 iterations with no holder.
   - Two workers line up with a MySQL `GET_LOCK('race_start')` barrier, so they enter their transactions at the same instant.
   - The invariant (`owners >= 1` in every non-deleted workspace) is asserted after every iteration.

**Commands**

Local run (needs MySQL80 running and a `leadflow_testing` database):

```bash
php artisan test --configuration=phpunit.mysql.xml
```

In CI, see the `mysql-integration` job in §10.

## 10. CI corrections (D6)

### Finding

- `composer setup` copies `.env.example`, whose `DB_CONNECTION=mysql` points at `127.0.0.1:3306`, then runs `php artisan migrate --force`.
- `tests.yml` defines no MySQL service, so the migration fails before any tests run.
- The tests themselves force in-memory SQLite (`phpunit.xml`).
- This hasn't been confirmed against an actual run log yet (`gh` wasn't logged in).

### Fix

SQLite for CI. Add to the `ci` job in `tests.yml`:

```yaml
    env:
      DB_CONNECTION: sqlite
      DB_DATABASE: ${{ github.workspace }}/database/database.sqlite
    steps:
      # ...after Setup Node, before Setup Application:
      - name: Create SQLite database
        run: touch database/database.sqlite
```

Real environment variables take precedence over `.env`, so setup's `migrate` uses SQLite. Local MySQL is unaffected.

### Second job: `mysql-integration` (runs the MySQL suite from §9.9)

The fast `ci` job stays on SQLite. A separate job runs the MySQL concurrency suite against a real MySQL 8.0 service container:

```yaml
  mysql-integration:
    runs-on: ubuntu-latest
    services:
      mysql:
        image: mysql:8.0
        env:
          MYSQL_DATABASE: leadflow_testing
          MYSQL_ROOT_PASSWORD: password
        ports: ['3306:3306']
        options: >-
          --health-cmd="mysqladmin ping -h 127.0.0.1 -ppassword"
          --health-interval=5s --health-timeout=5s --health-retries=20
    env:
      DB_CONNECTION: mysql
      DB_HOST: 127.0.0.1
      DB_PORT: 3306
      DB_DATABASE: leadflow_testing
      DB_USERNAME: root
      DB_PASSWORD: password
    steps:
      # checkout, setup-php 8.4 (pdo_mysql), composer install, cp .env.example .env, key:generate
      - run: php artisan test --configuration=phpunit.mysql.xml --fail-on-skipped
```

- The password is a throwaway value for an ephemeral CI container, not a secret.
- `--fail-on-skipped` makes sure the suite can't "pass" by quietly skipping.

### Acceptance criteria for the CI fix

The CI fix is **not done** until there's a real, successful GitHub Actions run.
1. Commit the workflow change on its own and push it, which needs your approval to push.
2. The `tests` workflow run on GitHub must finish **green**: `composer setup` and `composer ci:check` (Pint, PHPStan, Pest) all pass. Once the MySQL suite exists (step 9 of §11), the `mysql-integration` job must be green as well.
3. Record the run URL and its conclusion in the milestone report. Verify it with `gh run view <id>` (after `gh auth login`) or by checking the Actions tab.
4. If it fails, fix it and repeat. Don't claim success from local runs.

## 11. Implementation order and dependencies

1. **CI fix**, then a successful GitHub Actions run (§10). It's independent, so do it first.
2. Migrations, `WorkspaceRole`, models, factories, and User relationships with `membershipFor()`.
3. `WorkspaceContext` and the exceptions, with unit tests (§9.2 context parts).
4. `CreateWorkspace` and the transactional `CreateNewUser`, with registration tests (§9.1).
5. `EnsureWorkspace`, the route groups (§4.4), Livewire persistent middleware, and the onboarding page, with middleware and onboarding tests.
6. `WorkspacePolicy` and `SwitchWorkspace`, with switching tests (§9.3).
7. `BelongsToWorkspace`, `WorkspaceScope`, `WorkspaceRules`, the bypass rules, and the test-only models, with isolation and architecture tests (§9.4, §9.6).
8. Job infrastructure: `WorkspaceAware`, `SetWorkspaceContext`, `after_commit`, with job tests (§9.7).
9. `WorkspaceOwnership` and the membership actions, then `DeleteUserAccount` and the modal wiring, with the ownership tests (§9.5).
10. **MySQL concurrency suite (§9.9)** and the `mysql-integration` CI job, plus the `workspace:transfer-ownership` command and runbook (§7.5).
11. Workspace settings page, dashboard setup card, sidebar workspace name.
12. Docs (README including the Operations runbook, CLAUDE.md), Pint, PHPStan, the full suite and a browser check.

**Dependencies**
- Steps 3–10 each build on the previous one.
- Step 10 needs step 9.
- Step 11 needs steps 5 and 6.
- Step 1 is independent.

### 11.1 Milestone 2 completion criteria

Milestone 2 is complete **only when all of these hold**, each backed by an actual run (output or run URL recorded in the milestone report):

1. **SQLite CI passes.**
   - The GitHub Actions `ci` job is green: Pint, PHPStan and the full Pest suite.
2. **The MySQL concurrency integration test passes.**
   - The `mysql-integration` job is green on GitHub Actions.
   - It also passes locally, through `php artisan test --configuration=phpunit.mysql.xml` against `leadflow_testing`.
3. **The Owner invariant is verified under actual concurrent transactions.**
   - All six §9.9 cases pass, using separate OS processes with their own MySQL connections.
   - The holder test confirms real lock waits.
   - Nested calls or `afterCommit` simulations do **not** count towards this criterion.
4. **All existing and new functional tests pass:**
   - registration and authentication: the 38 existing tests plus §9.1
   - context, middleware and switching (§9.2, §9.3)
   - workspace isolation (§9.4)
   - ownership and account deletion (§9.5)
   - architecture (§9.6) and jobs (§9.7)
5. **No regressions in the browser:** registration, then verification, then the dashboard with the setup card, then workspace settings and account deletion.
6. **Docs updated:** README (including the §7.5 runbook and the §7.6 launch-blocker note) and CLAUDE.md (§5.1 bypass rules).

## 12. Decisions and open questions

### 12.1 Decisions (approved in principle)

| # | Decision | Resolution |
| --- | --- | --- |
| D1 | `owner_id` column | **No `owner_id`.** Ownership is represented only by the Owner membership role. |
| D2 | Current workspace | **`users.current_workspace_id`**, with membership revalidated on every request (including Livewire updates). |
| D3 | Account deletion | Members and Admins: memberships removed, then the account deleted. Owner with another Owner remaining: allowed. Last Owner with other members: **ownership transfer required first**. Only Owner and only member: **workspace soft-deleted** with the account. Multiple workspaces are evaluated all-or-nothing. Enforced transactionally with ordered row locks (§7). |
| D4 | Member visibility | **All workspace members see all workspace leads** in the MVP. |
| D5 | Onboarding | **Non-blocking**, with a dashboard setup card. |
| D6 | CI database | **SQLite for the fast CI suite**, done only after a **real successful GitHub Actions run**. **Plus a required MySQL integration job** for ownership concurrency (§9.9, §10). |

### 12.2 Open questions

| # | Question | Default if not answered |
| --- | --- | --- |
| Q1 | Interim handling of ownership transfer before the Team management UI | **Resolved:** a "contact support" message plus a documented support runbook and the `workspace:transfer-ownership` command (§7.5) |
| Q2 | MySQL concurrency testing | **Resolved: required in M2.** The §9.9 MySQL integration suite (separate processes, real row locks) and the `mysql-integration` CI job must pass before M2 is complete. SQLite stays for the fast suite. |
| Q3 | Retention of soft-deleted workspaces | **Resolved for M2:** keep them, with no permanent deletion implemented. Indefinite retention is a *temporary development default*. A privacy-aware retention and purge policy is **required before public launch** (§7.6). |
| Q4 | Should account deletion soft-delete the user too, for audit? Today it's a hard delete, as in the starter kit. | Keep the hard delete |
| Q5 | May a user own several workspaces, by creating more from the onboarding page? In M2, onboarding only runs for users with no workspace. | One-by-default in M2; multi-workspace creation comes with the switcher UI |

### 12.3 Risks

- Any new tenant model or raw query must follow §5. Architecture tests reduce, but can't remove, the chance of a mistake.
- Livewire persistent middleware must be kept in mind for every new workspace route group.
- The `exists:` validation hole needs reviewer attention on every Form Request. `WorkspaceRules` is the only sanctioned way.
- Process-based concurrency tests can be flaky if they rely on timing. The holder pattern, the `GET_LOCK` barrier, `performance_schema` lock-wait checks and the 10s lock-wait timeout keep them deterministic. Any flakiness is a bug to fix, not a test to skip.
- The MySQL suite must never point at a development or production database. It's guarded by the `_testing` name check.
- Data-retention obligations (Q3) are an open launch-blocker.

## 13. Revision log

### Revision 3 amendment (2026-11-16)

- **Workspace details are Owner-only.** §6.1 previously allowed Admins to edit workspace details; the confirmed decision is Owner only. Updated §6.1, the onboarding note in §3 and the §9.2 tests to match. No other role capabilities changed.

### Revision 3 (2026-11-14)

1. **Q2, MySQL concurrency testing:**
   - Changed from "defer" to **required in M2**.
   - Added the §9.9 MySQL integration suite: separate OS processes, each with its own MySQL connection, the holder pattern with real lock-wait checks, a `GET_LOCK` barrier for stress runs, and six cases (racing removals, demotions, account deletions, leave vs. transfer, multi-workspace lock order, stress).
   - Added `phpunit.mysql.xml` and the `mysql-integration` CI job (MySQL 8.0 service, `--fail-on-skipped`).
   - Removed the claim that nested calls or `DB::afterCommit()` simulate concurrency. The SQLite ownership tests are now described as logic tests only.
2. **Q3, retention:** keep soft-deleted workspaces with no permanent deletion in M2. Indefinite retention is now marked a temporary development default. A privacy-aware retention and purge policy is a launch-blocker (§7.6).
3. **Q1, ownership transfer:** kept the "contact support" message. Documented the interim support runbook (identity check, member check, written consent, audit, notification) and the `workspace:transfer-ownership` command that uses the same locked action, with a feature test (§7.5).
4. **Completion criteria:** added §11.1. M2 is complete only when SQLite CI passes, the MySQL concurrency suite passes (on CI and locally), the Owner invariant is verified under real concurrent transactions, and all registration, authentication, isolation and ownership tests pass. Updated the implementation order, the files list, D6 and the risks to match.

### Revision 2 (2026-11-14)

1. **D1:** kept. Clarified that ownership is represented only by the Owner role (§2.4).
2. **D2:** kept. Spelled out revalidation on every request, including Livewire updates, and how the value is cleared (§4.2).
3. **D3:** replaced with the new account-deletion rules: per-role outcomes, the last-Owner transfer requirement, soft-delete for sole-member workspaces, all-or-nothing handling across multiple workspaces, and transactional locking (§7.4).
4. **D4:** kept. All members see all workspace leads (§6.1).
5. **D5:** kept. Non-blocking onboarding with a setup card (§3).
6. **D6:** kept SQLite. Added acceptance criteria that require a real successful GitHub Actions run (§10).
7. **Queued jobs:** scalar workspace and record IDs only, records reloaded inside `runAs`, `ShouldQueueAfterCommit` plus `after_commit`, and architecture enforcement (§4.6).
8. **`WorkspaceContext`:** role removed from the context. Authorization comes from policies and verified membership through `membershipFor()`. Defined how CLI and system jobs behave (§4.1).
9. **Middleware:** onboarding explicitly excluded from `workspace`, with a loop-guard test. Documented the order `web → auth → verified → workspace`, the route-group table, and Livewire persistent middleware behaviour. User settings stay workspace-independent (§4.4).
10. **Tenant security tests:** added raw-query, relationship, forged-ID, cross-workspace validation and Livewire authorization tests (§9.4). Documented the `WorkspaceScope` bypass restrictions and their enforcement (§5.1, §5.2). `workspace_id` is now immutable on update.
11. **Invitations:** deferred, along with the member-management and switcher UI, to the Team management milestone. M2 keeps only the membership domain actions needed for invariants and deletion. Role table annotated by milestone (§6.1, §6.3).
12. **Ownership concurrency:** added the single-entry-point rule, the ordered `FOR UPDATE` locking protocol, coverage of role change, removal, leave, transfer and deletion, deterministic tests, and the `index(workspace_id, role)` index (§7, §9.5).
