# Milestone 3 — Team Collaboration & Workspace Management

- **Status (2026-12-05):** Steps 1–9 implemented (see §13, Implementation status). The MySQL suite is green locally and in GitHub Actions. **Remaining for completion (§10):** the manual browser walkthrough with two real accounts (Step 9).

  Approved 2026-12-04 with the review amendments (§13); all 17 decisions in §12 are approved.
- **Baseline:** commit `280ed1e` (MVP). 140 tests passing, Pint passing, PHPStan level 7 with 0 errors.
- **Builds on:** `docs/milestone-2-plan.md` (Revision 3 + 2026-11-16 amendment). Where this plan refers to "M2 §x", it means that document.
- **Scope:** team invitations, member management, ownership transfer, a proper workspace switcher, and the deferred hardening work that becomes necessary once workspaces have more than one member.
- **Out of scope:** billing, quotations, third-party integrations, Spatie Permission, custom roles.

Legend: **Existing** = in the codebase at `280ed1e`. **Proposed** = this plan would add or change it.

---

## 1. Current architecture assessment (existing)

### 1.1 What is in place

| Area | Implementation | Notes for M3 |
| --- | --- | --- |
| Schema | `workspaces` (soft deletes, unique slug incl. trashed), `workspace_user` (`id`, `role` string, unique `(workspace_id, user_id)`, index `(workspace_id, role)`), `users.current_workspace_id` (nullable FK, `nullOnDelete`) | No change needed for members/ownership. Invitations need one new table. |
| Roles | `App\Enums\WorkspaceRole` (`owner`, `admin`, `member`) with `canEditWorkspace()` (Owner only), `canManageMember($target)`, `canAssignRole($role)`, `canTransferOwnership()` | Matches the M3 rules exactly. Reused, not changed. |
| Models | `Workspace`, `WorkspaceMembership` (custom pivot with real id), `User::workspaces() / memberships() / currentWorkspace() / membershipFor()` (memoised per instance, `forgetMemberships()`) | `forgetMemberships()` must be called after role changes in the same request. |
| Context | `App\Support\WorkspaceContext` (scoped binding, workspace only, `runAs`) | Unchanged. |
| Middleware | `EnsureWorkspace` (`workspace` alias): re-checks membership every request, falls back to oldest membership, redirects to onboarding; persistent for Livewire; runs before `SubstituteBindings` | Unchanged. Already handles removed members and deleted workspaces on their next request. |
| Tenant isolation | `BelongsToWorkspace` + `WorkspaceScope` (fails closed), `WorkspaceRules::exists()/member()`, `AuthorizesWorkspaceRecords` policy concern | Invitations interact with this (see §4.6). |
| Switching | `POST /workspaces/{workspace}/switch` → `SwitchWorkspace` (policy `switchTo`) + a dropdown in the sidebar listing other workspaces | Exists but basic (§6). |
| Ownership | `DeleteUserAccount` implements M2 §7.4 with `FOR UPDATE` locks in ascending workspace-id order, throws `OwnershipTransferRequired` | Locking logic is **inline**, not shared. |
| Exceptions | `LastOwnerException(Workspace)`, `OwnershipTransferRequired(list<Workspace>)`, `CrossWorkspaceWriteException`, `MissingWorkspaceContext` | `LastOwnerException` exists but **nothing throws it yet**. |
| Tests | Pest; `RefreshDatabase`; in-memory SQLite; Livewire component tests; `User::factory()->withWorkspace($role)` | SQLite ignores `FOR UPDATE`, so it cannot prove concurrency (§8.4). |

### 1.2 Gaps and deviations from the M2 plan

These were planned in M2 but not built in the MVP. M3 must close them before adding UI on top.

1. **No shared ownership service.** M2 §7.1 specified `App\Support\WorkspaceOwnership` plus the actions `ChangeMemberRole`, `RemoveMember`, `LeaveWorkspace`, `TransferOwnership`. None exist. `DeleteUserAccount` has its own copy of the locking protocol.
2. **No `workspace:transfer-ownership` command** (M2 §7.5). The delete-account error tells users to "contact support", but support has no safe tool.
3. **No MySQL concurrency suite or CI job** (M2 §9.9, §10). Acceptable while every workspace had exactly one member; **not acceptable once invitations make multi-Owner workspaces real**.
4. **No architecture tests** (M2 §9.6) for scope bypasses, membership writes, or tenant-model rules.
5. **No queued-job infrastructure** (M2 §4.6). Nothing is queued today, so this is still not needed (§5.2).
6. **Registration is not rate-limited.** Fortify throttles login and 2FA only.
7. **Email failures:** the verification email is sent synchronously after the registration transaction commits. If SMTP fails, the account exists but the user sees an error page.
8. **Docs are stale:** `CLAUDE.md` still says tenancy is "not built"; `README.md` describes multi-tenancy as "planned".

### 1.3 A risk found during inspection: stale tabs after switching

Livewire update requests re-run `EnsureWorkspace` and resolve the **current** workspace. If a user has two tabs open, switches workspace in tab 1, then submits a form in tab 2 (e.g. "Add lead"), the record is created in the **new** workspace, not the one tab 2 was showing. It is not a cross-tenant leak (the user is a member of both), but it is silent data misplacement. Record-specific actions are already safe (a lead id from the old workspace returns 404). M3 fixes this in §6.4.

---

## 2. Proposed database changes

All migrations are **additive**. No existing column is altered or dropped, no data is deleted.

### 2.1 `workspace_invitations` (new)

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint PK | |
| workspace_id | FK → workspaces, `cascadeOnDelete` | Hard delete only. |
| email | varchar(255) | Stored lower-cased and trimmed. |
| role | varchar(20) | `admin` or `member`. **Never `owner`** (§3, D-M3-1). |
| token_hash | char(64), **unique** | `hash('sha256', $plainToken)`. The plain token is never stored. |
| invited_by | FK → users, nullable, `nullOnDelete` | |
| pending_email | varchar(255), nullable | Equals `email` while the invitation is pending, `NULL` otherwise. Backs the uniqueness rule below. |
| expires_at | timestamp | Default `now() + 7 days` (D-M3-4). |
| accepted_at | timestamp, nullable | |
| accepted_by | FK → users, nullable, `nullOnDelete` | |
| revoked_at | timestamp, nullable | |
| last_sent_at | timestamp, nullable | For resend throttling and showing "sent 2 hours ago". |
| send_count | unsigned smallint, default 1 | |
| timestamps | | |
| **unique(workspace_id, pending_email)** | | At most one *pending* invitation per email per workspace. MySQL allows many `NULL`s in a unique index, so accepted/revoked/expired rows don't collide. This is the database backstop; the action checks first (§4.3). |
| index(workspace_id, accepted_at, revoked_at) | | Pending list. |
| index(email) | | "Invitations for me" lookup. |

**Status is derived, not stored:** `accepted` if `accepted_at`, else `revoked` if `revoked_at`, else `expired` if `expires_at <= now()`, else `pending`. A cast/accessor exposes an `InvitationStatus` enum.

**Expired-but-not-closed rows:** an expired invitation still holds `pending_email` until something closes it. `InviteMember` closes it (sets `pending_email = NULL`) inside the locked transaction before inserting a new one, so re-inviting after expiry works. No scheduled job is needed.

### 2.2 No other schema changes

- `workspace_user` already has everything member management and transfer need.
- **No audit table in M3** (D-M3-7): membership changes are written as structured log entries, matching M2 §7.5's approach. A `workspace_audit_events` table is a candidate for a later milestone.

---

## 3. Role and permission matrix

This **preserves** the approved matrix (M2 §6.1 + 2026-11-16 amendment). The only additions are rows for actions that didn't exist before; each follows directly from the existing `canManageMember()` / `canAssignRole()` rules.

| Capability | Owner | Admin | Member | Source |
| --- | --- | --- | --- | --- |
| Use CRM data (all leads in workspace, D4) | ✓ | ✓ | ✓ | M2 |
| View workspace, switch into it | ✓ | ✓ | ✓ | M2 |
| Edit workspace details | ✓ | – | – | M2 amendment |
| **View member list** (name, email, role, joined date only; §3.1) | ✓ | ✓ | ✓ (read-only) | New (D-M3-2) |
| Invite as **Admin** | ✓ | – | – | `canAssignRole(Admin)` |
| Invite as **Member** | ✓ | ✓ | – | `canAssignRole(Member)` |
| Invite as **Owner** | – | – | – | D-M3-1: ownership only via transfer/promotion of an existing member |
| View pending invitations | ✓ | ✓ | – | |
| Resend / revoke an invitation | ✓ (any) | ✓ (Member-role invitations only) | – | mirrors `canAssignRole` |
| Change a member's role | ✓ (any, subject to last-Owner rule) | Members only, and only to Member (i.e. no-op) → effectively **none** | – | `canManageMember` + `canAssignRole` |
| Promote a member to Owner | ✓ **+ password confirmation** | – | – | `canAssignRole(Owner)`; §3.2 |
| Remove a member | ✓ (any, subject to last-Owner rule) | Members only | – | `canManageMember` |
| Leave the workspace | Only if another Owner remains | ✓ | ✓ | M2 §6.1 |
| Transfer ownership | ✓ **+ password confirmation** | – | – | `canTransferOwnership`; §3.2 |
| Delete workspace, billing | ✓ | – | – | Later milestone |

**Notes**
- Admins cannot change roles at all in practice: the only role they may assign is Member, and the only people they may manage are already Members. The UI hides role controls for Admins rather than showing a pointless dropdown.
- **Nobody can act on themselves through "manage member"** paths. Changing your own role is done by "Leave" or by another Owner. An Owner may demote themselves only through the ownership-transfer flow (§5), which guarantees another Owner exists.
- All checks are enforced in policies **and** re-checked inside the locked action (the role read under lock is authoritative; the policy check before the lock is for fast UI feedback).
- **Preserved permissions (approved, unchanged):** only Owners edit workspace settings; Admins manage Members but never Owners or other Admins; Members have read-only access to the member list; **only Owners can grant Owner privileges**, and only to an existing member.

### 3.1 Member-list privacy

The member list shows exactly four fields per member: **name, email, role, joined date** (`workspace_user.joined_at`). It never shows or loads anything else from the user account: no 2FA/passkey status, email-verification state, last login, other workspace memberships, `current_workspace_id`, timestamps of the user record, or any personal data added to profiles later. The query selects only `users.id, users.name, users.email` plus the membership's `id, role, joined_at`, so extra columns can't leak through serialisation into Livewire payloads.

### 3.2 Password confirmation for granting Owner privileges

Any action that **grants Owner** requires the acting Owner to re-enter their current password:
- promoting an existing member to Owner (`ChangeMemberRole` with `newRole = owner`), and
- transferring ownership (`TransferOwnership`).

Both use the **same mechanism**: the confirmation modal contains a password field validated server-side with Laravel's `current_password` rule, inside the Livewire action, on every attempt (no reuse of an earlier confirmation, no client-side check). A wrong password writes nothing. Password confirmation is checked **before** the locked transaction starts, so a slow password hash never holds row locks. The password is never logged (§9.12).

**Policy methods (proposed)** on `WorkspacePolicy`: `viewMembers`, `invite(User, Workspace, WorkspaceRole $role)`, `manageInvitation(User, WorkspaceInvitation)`, `changeRole(User, WorkspaceMembership $target, WorkspaceRole $newRole)`, `removeMember(User, WorkspaceMembership $target)`, `leave(User, Workspace)`, `transferOwnership(User, Workspace)`. Existing `view`, `switchTo`, `update` are unchanged.

---

## 4. Invitation lifecycle

### 4.1 States

```text
            InviteMember
                 │
                 ▼
             ┌────────┐  ResendInvitation (new token, new expiry)
             │pending │◄──────────────┐
             └───┬────┘───────────────┘
   accept ┌──────┼──────────┬───────────────┐ time passes
          ▼      ▼ revoke   │               ▼
     ┌────────┐ ┌───────┐   │          ┌───────┐
     │accepted│ │revoked│   │          │expired│──► can be re-invited (old row closed)
     └────────┘ └───────┘   │          └───────┘
                           (terminal states are never reopened)
```

### 4.2 Tokens

- Generated with `Str::random(48)` (cryptographically secure, ~285 bits). Only `hash('sha256', $token)` is stored.
- The link is `GET /invitations/{token}`. Lookup is `where('token_hash', hash('sha256', $token))` — an indexed equality on a hash, so no timing side-channel on the stored value.
- **Single use:** acceptance locks the invitation row (`FOR UPDATE`), checks `pending`, and sets `accepted_at` in the same transaction that creates the membership.
- **Resend rotates the token** and resets `expires_at`; the previous link stops working immediately.
- The notification URL is built from the plain token only at send time.
- The invitation page sets `Referrer-Policy: no-referrer` so the token can't leak to third-party links on that page.

**Invitation tokens are bearer credentials.** Anyone holding a live token can see the invitation, so the plain token is handled like a password:

| Where | Rule |
| --- | --- |
| Database | Only the SHA-256 hash. Never the plain token, in any table or column (including `jobs`, `failed_jobs`, `sessions` payloads beyond the short-lived `invitation.token` login hand-off, which is removed as soon as it is used). |
| Application logs | Never logged. Log entries identify an invitation by `id` only. Exceptions thrown around token handling must not include the token in their message or context. |
| Error reporting | The `{token}` route parameter and the hidden registration field are added to Laravel's `dontFlash`/exception-context scrubbing so stack traces and request dumps never contain it; the same applies to any future error-reporting service (Sentry, Flare, etc.), configured to scrub `token` fields and `/invitations/*` paths. |
| Web server / proxy access logs | Where we control them (production nginx/Apache, load balancer), configure log formats to strip or mask the path segment of `/invitations/{token}`. Documented in the deployment runbook (Step 9). Where not configurable (shared hosting), this is a known residual risk mitigated by single use, 7-day expiry and rotation. |
| Analytics / third parties | The invitation and registration-with-invitation pages load **no** third-party scripts, fonts, pixels or analytics; with `no-referrer` the token is never sent in a `Referer` header. |
| Livewire | The token is never put in a public Livewire property (which would round-trip in snapshots); acceptance uses a plain POST route or keeps the token server-side. |
| Email | The token appears only in the invitation email link, which is its intended channel. |

Preserved guarantees: SHA-256 at rest · single use · rotation on resend · 7-day expiry · `no-referrer`.

### 4.3 Creating an invitation (`InviteMember`)

Inside `DB::transaction()`, following the global lock order in §5.1:
1. Lock the workspace row (`lockForUpdate`), then the inviter's membership row — the same mutex and order as every membership change.
2. Re-check authorization **inside the lock**: `canAssignRole($role)` for the inviter's **locked** membership; reject `owner`.
3. Normalise the email (`Str::lower(trim())`), validate `email:rfc` and max length.
4. Reject if a user with that email is **already a member** ("already a member").
5. Close any **expired** pending row for that email (`pending_email = NULL`).
6. If a **live** pending invitation exists → reject with "already invited — use Resend" (no silent duplicate).
7. Insert, with the unique index as a final backstop (a race returns the same friendly error).
8. **After commit**, send `WorkspaceInvitationNotification` to `Notification::route('mail', $email)` (§4.7).

Rate limits: per inviter **20 invitations/hour**, per workspace **50/day**; resend at most **once per minute per invitation** (D-M3-5).

**Resend (`ResendInvitation`) and revoke (`RevokeInvitation`)** use the same transaction shape: lock workspace row → lock the actor's membership row → lock the invitation row; re-check inside the lock that the actor may manage invitations of that role (Owner: any; Admin: Member-role only) and that the invitation is still `pending` (resend also allows an expired-but-open one, which it renews). Resend writes a new `token_hash`, `expires_at`, `last_sent_at`, `send_count`; revoke sets `revoked_at` and `pending_email = NULL`. Email for resend is sent after commit (§4.7).

### 4.4 Accepting — existing user

1. `GET /invitations/{token}` (public route, `web` only). Shows workspace name, inviter name, role, and status. Invalid/expired/revoked/accepted tokens show a clear explanation page (no distinction that would help guess tokens beyond "this link is not valid or has expired").
2. If not logged in → "Log in to accept" (stores the token in the session as `invitation.token`, redirects to login, then back). If logged in → "Accept invitation" button (POST, CSRF).
3. **Email match rule (D-M3-3):** the logged-in user's email must equal the invitation email (case-insensitive). Otherwise: "This invitation was sent to j***@example.com. Log in with that account to accept." No membership is created.
4. Email must be verified (`verified` middleware on the POST).
5. `AcceptInvitation` (one transaction, §5.1 lock order): lock workspace row → lock that workspace's membership rows → lock invitation row → require `pending` and workspace not trashed → if already a member, mark invitation accepted and no-op → create `WorkspaceMembership(role, joined_at)` → set `accepted_at/accepted_by`, `pending_email = NULL` → set the user's `current_workspace_id` to this workspace → `forgetMemberships()`.
6. Redirect to the dashboard of the new workspace with a toast.

### 4.5 Accepting — new user

1. `GET /invitations/{token}` → "Create an account to join *Acme*".
2. Links to `/register?invitation={token}`. The registration page pre-fills and **locks** the email field to the invitation email (displayed, not editable) and keeps the token in a hidden field.
3. `CreateNewUser` (existing, transactional) changes as follows when a token is submitted:
   - **Server-side validation, in this order, inside one `DB::transaction()`:** look up the invitation by token hash; lock the workspace row, then the invitation row (§5.1 lock order); require status `pending`, `expires_at > now()`, workspace not soft-deleted; normalise the submitted email (`Str::lower(trim())`) and require it to **equal** the invitation's stored (already normalised) email.
   - If all checks pass: create the user, **do not create the personal "{Name}'s Workspace"** (D-M3-6), run `AcceptInvitation` (creates the `WorkspaceMembership`, marks the invitation accepted), and only then set `email_verified_at` (D-M3-8).
   - **Email is verified only after every one of these has succeeded:** valid token, `pending` status, not expired, normalised email match, and successful membership creation. If any step fails, nothing is marked verified.
   - **Atomic:** the user row, the membership, the invitation's `accepted_at` and `email_verified_at` are all written in that one transaction. Any failure rolls back everything — no user without membership, no membership without user, no half-accepted invitation.
   - **Never trust the client:** the hidden token field and the read-only email field are conveniences only. They prove nothing. A tampered hidden field just fails the server-side lookup; an edited email just fails the match. Neither path can verify an email.
4. If validation fails (token unknown, revoked, accepted, expired, or email mismatch): the token is ignored, the account is created through **normal** registration (personal workspace, `email_verified_at = NULL`, verification email sent), and a flash explains that the invitation could not be used. (Validation errors on the registration fields themselves still block as today.)
5. The `Registered` event (and therefore any verification email) fires only after the transaction commits, as today.

### 4.6 Tenant-isolation design for invitations (needs approval, D-M3-9)

Invitations are workspace-owned, but **acceptance happens by someone who is not (yet) a member**, so there is no workspace context when the token is looked up.

**Proposal:**
- `WorkspaceInvitation` **uses `BelongsToWorkspace`**, so the members/invitations screens are scoped exactly like CRM data.
- The token lookup in `App\Actions\Invitations\FindInvitationByToken` uses the sanctioned bypass `withoutWorkspaceScope()` **with a `// workspace-scope-bypass:` comment**, because the unguessable token hash *is* the authorization. That class is added to the M2 §5.1 allowlist, and the architecture test (Step 7) enforces that no other HTTP-path class bypasses the scope.
- Acceptance then runs inside `WorkspaceContext::runAs($invitation->workspace)` so all writes go through normal scoped paths.

**Alternative** (if the allowlist change is not approved): make `WorkspaceInvitation` a non-tenant model with explicit `where('workspace_id', …)` filters and a policy on every management query. This is more error-prone, so it is not recommended.

### 4.7 Email delivery

- `WorkspaceInvitationNotification` (mail only): subject "You're invited to join {workspace} on LeadFlow CRM", inviter name, role, button with the link, expiry date, "If you didn't expect this, ignore this email."
- **Sent synchronously after commit** (D-M3-10), wrapped in `try/catch`: on a transport failure the invitation stays `pending`, the error is logged without the token, and the UI shows "Invitation created, but the email could not be sent — use Resend or copy the link." Owners/Admins get a **"Copy invite link"** action only immediately after creation/resend (the plain token exists only in that request; it is never retrievable later).
- This avoids requiring a queue worker in production (§5.2).

### 4.8 Routes and components (proposed)

| Route | Middleware | Purpose |
| --- | --- | --- |
| `GET /invitations/{token}` → `pages::invitations.show` | `web`, `throttle:invitations` | Landing page for every state. |
| `POST /invitations/{token}/accept` | `web, auth, verified, throttle:invitations` | Accept as existing user (Livewire action on the page). |
| `GET /settings/members` → `pages::workspace.members` | `web, auth, verified, workspace` | Members + pending invitations. |

**Files**
- `app/Models/WorkspaceInvitation.php`, `app/Enums/InvitationStatus.php`, `database/factories/WorkspaceInvitationFactory.php`
- `app/Actions/Invitations/{InviteMember, ResendInvitation, RevokeInvitation, AcceptInvitation, FindInvitationByToken}.php`
- `app/Notifications/WorkspaceInvitationNotification.php`
- `app/Policies/WorkspaceInvitationPolicy.php` (or methods on `WorkspacePolicy`)
- `resources/views/pages/invitations/⚡show.blade.php`
- `resources/views/pages/workspace/⚡members.blade.php` (+ `⚡invite-form` modal component)
- `resources/views/pages/auth/register.blade.php` and `app/Actions/Fortify/CreateNewUser.php` (invitation-aware)
- `app/Providers/FortifyServiceProvider.php` or `AppServiceProvider` (rate limiters)

---

## 5. Ownership-transfer design

### 5.1 Shared service: `App\Support\WorkspaceOwnership` (proposed)

One class owns the locking protocol from M2 §7.2 so every membership change uses identical rules:

```php
// Locks workspaces (ascending id), then their membership rows (ascending id),
// runs $decide on the locked data, and returns its result. Must be called
// inside DB::transaction().
public function withLockedMemberships(array $workspaceIds, Closure $decide): mixed;

// Throws LastOwnerException if the change would leave $workspace with 0 Owners.
public function assertOwnerRemains(Workspace $workspace, Collection $lockedRows, Closure $afterChange): void;
```

**Global lock order (applies to every membership- or invitation-changing action):**

1. `workspaces` rows — ascending `id`
2. `workspace_user` rows of those workspaces — ascending `id`
3. `workspace_invitations` rows — ascending `id`
4. (`users` rows are never locked; user-level changes happen after the checks)

An action may skip a level it doesn't need, but **never** locks a lower level before a higher one and never goes back up. Because every transaction acquires locks in the same global order, two transactions can't wait on each other in a cycle (no deadlock). Authorization and invariants are **always re-checked on the locked rows** inside the transaction; the pre-lock policy check is only for UI feedback.

All membership writers go through it:

| Action (proposed unless noted) | Rule enforced on locked data |
| --- | --- |
| `ChangeMemberRole(actor, membership, newRole)` | actor `canManageMember(target.role)` and `canAssignRole(newRole)`; actor ≠ target; demoting an Owner requires ≥1 other Owner. |
| `RemoveMember(actor, membership)` | actor `canManageMember(target.role)`; actor ≠ target (use Leave); removing an Owner requires ≥1 other Owner. Clean-up per §5.1.1. Clears their `current_workspace_id` if it pointed here. |
| `LeaveWorkspace(user, workspace)` | Owner may leave only if ≥1 other Owner remains. Same clean-up as Remove (§5.1.1). |
| `ResendInvitation` / `RevokeInvitation` | Lock order levels 1 → 2 → 3; re-check the actor's locked role (§4.3). |
| `TransferOwnership(owner, workspace, recipient, demoteSelfTo)` | §5.2. |
| `AcceptInvitation` | Uses the same workspace lock (adds a member; can't break the invariant, but must not race with removal). |
| `DeleteUserAccount` (**existing**) | Refactored to call `withLockedMemberships()` (D-M3-12). **Behaviour preserved exactly:** it locks every workspace the user belongs to (ascending id) and all their membership rows, evaluates every workspace first, and is **all-or-nothing across multiple workspaces** — if any workspace is blocked, `OwnershipTransferRequired` lists all blocking workspaces and nothing changes. Existing tests stay unmodified and green. |

#### 5.1.1 Clean-up when a member is removed or leaves

Inside the same locked transaction as the membership deletion, and **only in the affected workspace** (all queries run inside `WorkspaceContext::runAs($workspace)`, so `WorkspaceScope` limits them to that workspace):
- **Open leads** assigned to that user — leads whose stage is still open (`LeadStatus::isOpen()`, i.e. not Won/Lost) — get `assigned_to = NULL`.
- **Open tasks** (`completed_at IS NULL`) assigned to that user get `assigned_to = NULL`.
- **Unchanged:** Won/Lost leads (keep their historical assignee), completed tasks, all activity history and authorship (`created_by`, `activities.user_id`), and anything in the user's other workspaces.
- If any step fails, the whole removal rolls back (membership, unassignments and `current_workspace_id` change together or not at all).
- One activity entry per affected lead ("Unassigned: {name} left the workspace") is recorded so the change is visible on the timeline.

`LastOwnerException` (existing) is thrown by `assertOwnerRemains`. `OwnershipTransferRequired` (existing) stays specific to account deletion. No changes to their signatures are needed.

### 5.2 `TransferOwnership`

**Inputs:** acting Owner, workspace, recipient membership, and what the current Owner becomes afterwards (`Admin` by default, or stay `Owner` — D-M3-13).

One `DB::transaction()`:
1. **Lock** the workspace row (`SELECT … FOR UPDATE`), then **all** its `workspace_user` rows ordered by `id`. Workspace-then-memberships, ascending ids — the same order as `DeleteUserAccount`, so no two operations can deadlock on lock order.
2. **Re-read under lock:** the actor's membership must exist and be `owner`; the recipient's membership must exist in **the same workspace**, must not be the actor, and the workspace must not be trashed. Anything else → `AuthorizationException` / validation error, nothing written.
3. Promote recipient → `owner`.
4. If the actor chose to step down, demote actor → `admin`. Because step 3 happened first in the same transaction, `assertOwnerRemains` always holds.
5. Commit, then write the ownership audit event (§5.4) and send a notification email to both parties (sync, failure-tolerant like §4.7).

Password confirmation (§3.2) happens before step 1.

**Concurrency cases (all serialised by the workspace row lock):**
- Two Owners transfer to different people simultaneously → both succeed in sequence; invariant holds.
- Owner A demotes Owner B while B transfers to C → the second transaction re-reads after A commits; if B is no longer Owner, B's transfer is rejected.
- Transfer races with `DeleteUserAccount` of the recipient → whichever commits second sees the first's result (recipient gone → transfer rejected; or recipient is now Owner → deletion proceeds under normal rules).
- Transfer races with `RemoveMember` of the recipient → same pattern.

### 5.3 UI and support command

- **UI:** "Transfer ownership" on the Members screen (Owner only) → modal: choose an existing member, choose "make me an Admin" (default) or "keep me as Owner", **re-enter your password** (§3.2). Promoting a member to Owner from the role dropdown opens the same password-confirmation modal, so both ways of granting Owner behave identically.
- **Command (closing M2 gap):** `php artisan workspace:transfer-ownership {slug} {email} --demote-current={email} --operator= --ticket=` exactly as specified in M2 §7.5, calling the same action.
- The delete-account error message is updated to point to the transfer UI instead of "contact support".

### 5.4 Ownership audit events

Every change to who holds Owner (promotion to Owner, demotion of an Owner, transfer, removal or leaving of an Owner, and the CLI command) writes **one structured log entry after commit** on a dedicated `audit` log channel (D-M3-7: logs, not a table, in M3):

| Field | Content |
| --- | --- |
| `event` | `workspace.owner_granted`, `workspace.owner_revoked`, or `workspace.ownership_transferred` |
| `workspace_id` | int |
| `previous_owner_id` | user id who held / gave up Owner (null for a pure promotion) |
| `new_owner_id` | user id who gained Owner (null for a pure demotion/removal) |
| `actor_id` | user id who performed it (CLI: null, plus `operator` and `ticket` from the command options) |
| `occurred_at` | ISO-8601 UTC timestamp |
| `request_id` | correlation id: the `X-Request-Id` header if present, otherwise a UUID generated per request (CLI: per command run), attached to all log entries of that request via `Log::withContext()` |

**Never logged:** passwords, password-confirmation input, invitation tokens, session ids, or email contents. Tests assert both the presence of these fields and the absence of the password/token.

---

## 6. Workspace switcher design

### 6.1 Existing

A sidebar dropdown shows the current workspace name, a "Workspace settings" link, and other workspaces as POST forms to `workspaces.switch`. It is only shown on pages where the context is set (not on profile/security settings) and is not reachable from the mobile header.

### 6.2 Proposed behaviour

- **List all memberships:** current workspace first with a check mark, then the rest alphabetically, each with the user's **role badge**. Source: `auth()->user()->workspaces()` (already excludes soft-deleted workspaces and non-memberships).
- **Available everywhere in the app shell**, including user-level settings pages. There, the "current" item is resolved with the same query `EnsureWorkspace` uses (membership-checked), never by trusting `current_workspace_id` alone.
- **Mobile:** the same switcher at the top of the collapsible sidebar (already the case) and the current workspace name in the mobile header.
- Extracted into a Blade component `<x-workspace-switcher />` used by both layouts.
- "Create another workspace" is **not** added in M3 (D-M3-14): onboarding currently blocks users who already have a workspace (M2 §4.4).

### 6.3 Switching rules (unchanged server side)

- Only `POST /workspaces/{workspace}/switch` changes `current_workspace_id`; it authorises via `WorkspacePolicy::switchTo` (membership row + not trashed) → 403 otherwise.
- After switching, always redirect to the **dashboard** of the new workspace, never back to the previous URL (which could be a record from the old workspace).
- Deleted/inaccessible workspaces: the item disappears from the list on the next render; a stale form post returns 403; `EnsureWorkspace` already falls back to another membership or onboarding on the next request.

### 6.4 Stale-tab protection (new, fixes §1.3)

- **Requirement (kept):** workspace-scoped Livewire components **pin** the workspace they were rendered for, e.g. a trait `App\Livewire\Concerns\PinsWorkspace` storing `#[Locked] public int $pinnedWorkspaceId` at `mount()`.
- **Mechanism: to be validated against Livewire 4's actual request lifecycle in Step 6, not fixed here.** Before choosing, the implementation step must confirm with tests and the Livewire 4 source:
  - which hook runs **after** persistent middleware (`EnsureWorkspace`) has set the context but **before** any action method or property update is applied (candidates: `boot()`, `hydrate()`, a component hook/interceptor, or a check at the top of each action);
  - how an interrupted request is surfaced to the browser (e.g. throwing an exception that Livewire renders, `abort()`, skipping the action and dispatching a Flux toast, or `$this->skipRender()` plus a message).
  This plan does **not** mandate a specific HTTP status or "409 + toast" combination; use whatever Livewire 4 supports reliably.
- **Acceptance criteria (mandatory, whatever the mechanism):**
  1. No stale tab can write anything into another workspace (or into its own old one through the new context).
  2. When the pinned workspace differs from the current workspace, **no action runs** — no property update side effects, no method call, no database write.
  3. The user sees a clear message, e.g. "You switched to *B* in another tab. Reload this page to continue."
  4. Reloading the page restores normal behaviour (it re-mounts and pins the current workspace).
- Applied to: dashboard, leads index/form/show, pipeline, tasks index, task form, workspace settings, members.
- Tests: mount a component in workspace A, switch the user to B, call each mutating action → nothing written in A or B, message shown; a fresh mount in B works normally.

---

## 7. Ordered implementation steps

Each stage ends with a working, testable feature. Every step ends with `php artisan test`, `vendor/bin/pint --test`, `vendor/bin/phpstan analyse`, a changed-files report, and a stop for approval.

### Step 1 — Ownership service and membership domain actions (no UI)

- **Objective:** close the M2 gap (§1.2 #1); one locking implementation for every membership change.
- **Files:** `app/Support/WorkspaceOwnership.php`; `app/Actions/Workspaces/{ChangeMemberRole, RemoveMember, LeaveWorkspace, TransferOwnership}.php`; `app/Actions/Users/DeleteUserAccount.php` (refactor to the service, behaviour unchanged); `app/Policies/WorkspacePolicy.php` (new abilities); tests.
- **Dependencies:** none.
- **Database:** none.
- **Tests:** every rule in §3/§5.1 (actor role × target role × outcome); last-Owner protection for demote/remove/leave; transfer with and without stepping down; recipient must be a member of the same workspace; cross-workspace membership ids rejected; `DeleteUserAccount` existing tests still pass untouched (including all-or-nothing across multiple workspaces); removal clean-up per §5.1.1 (open leads and open tasks unassigned only in the affected workspace; Won/Lost leads, completed tasks and activity history unchanged; other workspaces untouched; rollback on failure); `current_workspace_id` cleared; granting Owner (promotion or transfer) fails without a correct current password (§3.2); audit events written with all §5.4 fields and without passwords.
- **Acceptance:** all actions follow the §5.1 lock order and enforce rules on locked data; no code outside these actions writes `workspace_user` (verified by grep now, arch test in Step 7).
- **Risks / decisions:** applies approved D-M3-11 (open-work unassignment, §5.1.1), D-M3-12 (refactor of a working action; existing tests must stay unmodified) and D-M3-13 (transfer default). Main risk: regressions in `DeleteUserAccount` — mitigated by keeping its tests untouched.

### Step 2 — Members screen (view, change role, remove, leave)

- **Objective:** first user-visible team feature.
- **Files:** `resources/views/pages/workspace/⚡members.blade.php`; `routes/web.php`; sidebar link ("Team"); tests.
- **Dependencies:** Step 1.
- **Database:** none.
- **Tests:** visibility per role; the list renders only name, email, role and joined date and the Livewire snapshot contains no other user fields (§3.1); Owner changes roles, and promotion to Owner requires password re-entry (§3.2); Admin can remove Members but sees no controls for Owners/Admins; Member sees read-only list; last Owner cannot be demoted/removed and cannot leave (clear message); "Leave workspace" works and redirects to another workspace or onboarding; locked/forged membership ids from another workspace → 404; component action re-authorises every call.
- **Acceptance:** all §3 member rows work in the browser; no cross-workspace effects.
- **Risks / decisions:** applies approved D-M3-2 with the §3.1 privacy limits.

### Step 3 — Ownership transfer UI + support command

- **Objective:** user-reachable transfer; close M2 §7.5.
- **Files:** members page (transfer modal); `app/Console/Commands/TransferWorkspaceOwnership.php`; delete-account modal message; notification `OwnershipTransferredNotification`; tests.
- **Dependencies:** Step 1, 2.
- **Database:** none.
- **Tests:** only Owners see/run it; password re-entry required and a wrong password writes nothing (§3.2); recipient must be a member of the same workspace; command success, not-a-member refusal, `--operator`/`--ticket` required; audit event contains every §5.4 field and no password; delete-account now unblocks after transfer.
- **Acceptance:** an Owner can hand over a workspace and then delete their account.

### Step 4 — Invitations: create, list, resend, revoke

- **Objective:** Owners/Admins can invite by email.
- **Files:** migration `create_workspace_invitations_table`; `WorkspaceInvitation` model, factory, `InvitationStatus`; actions `InviteMember`, `ResendInvitation`, `RevokeInvitation`; notification; invite modal + pending list on members page; rate limiters; tests.
- **Dependencies:** Step 2.
- **Database:** §2.1 (additive).
- **Tests:** role-based invite authorization (Admin→Member only, nobody→Owner); duplicate pending rejected (app check + unique index race); expired invitation can be re-invited; existing member rejected; token stored hashed (plain token not in DB); plain token absent from log output and exception context (§4.2); resend rotates token and old link fails; resend/revoke re-check authorization inside the lock (an Admin whose role changed to Member mid-request is refused); revoke; rate limits; email failure leaves a pending invitation and shows the resend/copy path; cross-workspace invitation ids → 404.
- **Acceptance:** an invitation email (log mailer locally) contains a working link; the pending list is accurate.
- **Risks / decisions:** applies approved D-M3-4/5/9/10. Main risk: token leakage — mitigated by §4.2 controls and tests.

### Step 5 — Invitations: acceptance (existing and new users)

- **Objective:** the full join flow.
- **Files:** `pages/invitations/⚡show.blade.php`; `AcceptInvitation`, `FindInvitationByToken`; `CreateNewUser`; `register.blade.php`; login redirect handling; routes; tests.
- **Dependencies:** Step 4.
- **Database:** none.
- **Tests:** existing user accepts (logged in, matching email, verified) → member with the invited role and switched to that workspace; email mismatch rejected; unauthenticated → login → back → accept; new user registers through the link → no personal workspace, joined, email verified; email verified **only** when token, status, expiry, normalised email match and membership creation all succeed; a forced failure during membership creation rolls back the user too (no partial records); tampered hidden token or edited email → normal registration, not verified; expired/revoked/accepted/unknown tokens → safe error, no membership; token reuse after acceptance fails; acceptance into a soft-deleted workspace fails; simultaneous double-accept creates one membership (SQLite logic test + MySQL test in Step 8).
- **Acceptance:** two real browser accounts complete invite → accept → both see the same leads; a third account sees nothing.
- **Risks / decisions:** applies approved D-M3-3/6/8 with the §4.5 qualifications. Main risk: touching the working registration flow — existing registration tests must stay green.

### Step 6 — Workspace switcher and stale-tab protection

- **Objective:** §6.
- **Files:** `resources/views/components/workspace-switcher.blade.php`; both sidebar/header layouts; `app/Livewire/Concerns/PinsWorkspace.php`; affected page components; tests.
- **Dependencies:** Step 5 (makes multi-workspace users real).
- **Database:** none.
- **Tests:** lists exactly the user's live memberships with roles; switch to own → 302 dashboard; to foreign/trashed → 403, no change; removed member's next request falls back; stale-tab actions blocked per the four §6.4 criteria.
- **Acceptance:** switcher works on desktop and mobile, including from settings pages; the §6.4 mechanism was chosen after verifying Livewire 4's lifecycle, and all four §6.4 acceptance criteria pass.
- **Risks:** the right Livewire 4 hook must be confirmed first; if no hook can stop an action before it runs, fall back to an explicit guard call at the top of every mutating action plus an arch test that enforces it.

### Step 7 — Hardening: architecture tests, registration throttle, email failures

- **Objective:** close §1.2 #4, #6, #7 with minimal code.
- **Files:** `tests/Arch/WorkspaceRulesTest.php`; rate limiter + route middleware for `register.store`; registration flow catches mail transport failures; tests.
- **Dependencies:** Steps 1–6 (arch tests encode their rules).
- **Database:** none.
- **Tests (arch, using Pest `arch()`):**
  - no `withoutGlobalScope(`/`withoutGlobalScopes(`/`withoutWorkspaceScope(` in `app/` outside the allowlist, and each allowed use has the reason comment;
  - `WorkspaceMembership` is created/updated/deleted only in `App\Actions\Workspaces`, `App\Actions\Invitations`, `App\Actions\Users\DeleteUserAccount`, `App\Support\WorkspaceOwnership`;
  - every model with a `workspace_id` column uses `BelongsToWorkspace` (except `WorkspaceMembership`/`WorkspaceInvitation` exceptions documented);
  - no tenant model lists `workspace_id` in `$fillable`;
  - no raw `exists:` validation strings referencing tenant tables.
- **Registration throttle:** e.g. 5 registrations per IP per hour (D-M3-15).
- **Email failure:** if the verification email throws, the user still lands on the "verify your email" page with a "we couldn't send the email — try Resend" message; the failure is logged.
- **Acceptance:** arch suite passes and fails when a rule is deliberately broken (verified once locally).

### Step 8 — MySQL concurrency suite and CI job

- **Objective:** prove the Owner invariant under real concurrent transactions (M2 §9.9) now that multi-Owner workspaces exist.
- **Files:** `phpunit.mysql.xml`; `tests/MySql/*`; a small artisan/test helper that runs one action in a **separate process**; `.github/workflows/tests.yml` (new `mysql-integration` job with a MySQL 8 service; existing SQLite job unchanged).
- **Dependencies:** Steps 1, 3, 5.
- **Database:** test database only.
- **Tests:** racing removals of two Owners; racing demotions; racing transfers; transfer vs. recipient account deletion; double invitation acceptance; multi-workspace lock-order (no deadlock). Each asserts "≥1 Owner" and exactly one success where required.
- **Acceptance:** suite green locally against MySQL and in GitHub Actions on a real run.
- **Risks / decisions:** applies approved D-M3-16 (CI job adds ~1–2 min per run). Flaky timing must be avoided by using lock-wait checks, not sleeps.

### Step 9 — Documentation and final checks

- **Files:** `README.md` (team features, Operations runbook incl. transfer command, SMTP, deployment checklist), `CLAUDE.md` (current state, tenancy now built, invitation rules), `docs/milestone-3-plan.md` (status).
- **Acceptance:** full suite, Pint, PHPStan, MySQL suite and a browser walkthrough of: register → invite → accept (new and existing user) → change role → transfer ownership → leave → switch → delete account.

---

## 8. Testing strategy

### 8.1 Conventions

Pest functional tests (as in `tests/Feature/Crm`), `RefreshDatabase`, factories (`withWorkspace($role)`, new `WorkspaceInvitationFactory` with `expired()/revoked()/accepted()` states), Livewire component tests with `Livewire::actingAs()`, and explicit `WorkspaceContext::set()` where component tests bypass route middleware.

### 8.2 Test matrix (minimum)

| Area | Cases |
| --- | --- |
| Invitation authorization | Owner→Admin ✓, Owner→Member ✓, Admin→Member ✓, Admin→Admin ✗, anyone→Owner ✗, Member→anything ✗; Admin resend/revoke only Member-role invitations |
| Token security | plain token absent from DB; lookup by hash; resend invalidates old token; accepted token can't be reused; token absent from log output and exception context; invitation pages load no third-party assets and send `Referrer-Policy: no-referrer` |
| Owner grants | promotion to Owner and transfer both require the correct current password; wrong password → nothing written; Admin/Member can never grant Owner |
| Member-list privacy | rendered HTML and Livewire snapshot contain only name, email, role, joined date |
| Audit | ownership events contain workspace, previous/new Owner, actor, timestamp, request id; never a password or token |
| Lock order / in-lock authorization | resend/revoke/role change re-check the actor's locked role; an actor demoted between page load and submit is refused |
| Registration atomicity | invitation registration: failure at any step leaves no user, membership or verified flag |
| Expiry | expired → not acceptable; expired → re-invite allowed; boundary at `expires_at` (time travel) |
| Duplicates | live pending duplicate rejected; already-member rejected; unique index catches a forced race |
| Acceptance | existing user (match, mismatch, unverified, logged-out round trip); new user (no personal workspace, verified, wrong-email ignores token); revoked/accepted/unknown tokens |
| Cross-workspace | invitation/membership ids from another workspace → 404 in every Livewire action; accepting never touches another workspace; removal unassigns only in its workspace |
| Role escalation | Admin attempts promote-to-Admin/Owner via forged Livewire payload → 403, nothing written; Member attempts any management → 403 |
| Member removal | per role matrix; self-removal via manage path blocked; leave works; removed user loses access on next request; only the member's open leads and open tasks in that workspace are unassigned; completed tasks, Won/Lost leads, activity history and other workspaces unchanged; transactional rollback |
| Last Owner | demote/remove/leave/transfer paths all throw `LastOwnerException` or are rejected; account deletion still blocked/allowed per M2 §7.4 |
| Concurrency | SQLite: logic tests of each decision table. MySQL (Step 8): separate-process races listed in Step 8 |
| Switching | own ✓, foreign 403, trashed 403, stale tab blocked, redirect to dashboard |
| Tenant isolation | existing `TenantIsolationTest` unchanged and green; new members/invitations pages show only the current workspace's people |
| Regression | all 140 existing tests stay green without weakening |

### 8.3 Browser checks (manual, end of Steps 2, 5, 6, 9)

Two accounts in separate browser profiles; log mailer link extraction for invitations.

### 8.4 Why SQLite isn't enough

SQLite ignores `lockForUpdate()`. The SQLite suite proves the **decision logic**; only the MySQL suite (Step 8) proves the **locking**. M3 is not complete without it (§10).

---

## 9. Security considerations

1. **Token handling — tokens are bearer credentials:** 48-char random tokens, SHA-256 at rest, single use under row lock, 7-day expiry, rotation on resend, `no-referrer` on the landing page, throttled landing/accept routes, and never present in application logs, configurable web-server/proxy access logs, error reporting, analytics or third-party requests (§4.2).
2. **Email binding:** invitations bind to an email; acceptance requires the logged-in account's verified email to match. Prevents a forwarded link from being used by a different account. For new users, email verification is granted only after full server-side validation and successful, atomic membership creation; hidden fields and client-side locking are never trusted (§4.5).
3. **No Owner invitations:** ownership is only ever granted to an existing member by an Owner (promotion or transfer), and **both require password re-entry** (§3.2).
4. **Role escalation:** all role/target checks repeated inside the locked transaction using the actor's **locked** membership; Livewire properties holding ids are `#[Locked]` and re-resolved through scoped queries every request.
5. **Last-Owner invariant:** single service, ordered locks, MySQL-proven.
6. **Tenant isolation:** invitations use `BelongsToWorkspace`; the single token-lookup bypass is allowlisted and arch-tested; membership lists come from the current workspace only.
7. **Enumeration:** the invite form says "Invitation sent" for any valid email (does not reveal whether a LeadFlow account exists); the landing page uses one generic message for unknown tokens.
8. **Abuse:** invite and resend rate limits; registration throttle; invitation email content contains no user-supplied HTML (workspace/inviter names escaped by the mail template).
9. **Session safety:** after removal, the user's next request (including Livewire) falls back via `EnsureWorkspace`; stale tabs can't write into a different workspace (§6.4).
10. **CSRF:** all state changes are POST/Livewire; no GET-based accept.
11. **Data retention:** removing a member does not delete their authored activity history (authorship stays as historical record; `user_id` FKs are `nullOnDelete` only on account deletion). Only their open leads and open tasks in that workspace are unassigned (§5.1.1).
12. **Audit and secrets in logs:** ownership changes produce structured audit events (§5.4) with a request/correlation id; passwords, password-confirmation input and invitation tokens are never logged.
13. **Consistent locking:** every membership/invitation change follows one global lock order and re-checks authorization on locked rows (§5.1); `DeleteUserAccount` keeps its all-or-nothing behaviour across workspaces.
14. **Member-list privacy:** only name, email, role and joined date are exposed (§3.1).

---

## 10. Completion criteria

Milestone 3 is complete only when all of these hold:

1. Steps 1–9 done and approved.
2. `php artisan test` (SQLite) green, including all pre-existing tests unmodified in intent.
3. `vendor/bin/pint --test` passes; `vendor/bin/phpstan analyse` reports 0 errors.
4. Architecture tests green.
5. MySQL concurrency suite green **locally and in a real GitHub Actions run**.
6. Browser walkthrough (Step 9) completed with two real accounts.
7. Every row in the §3 matrix has at least one passing test.
8. README and CLAUDE.md updated; no secrets committed.
9. No destructive migrations; existing data untouched.

---

## 11. Deferred features (not in M3)

- Workspace-aware queued jobs (`WorkspaceAware`, `SetWorkspaceContext`, `after_commit`) — **defer until the first queued workspace job exists**. M3 sends mail synchronously after commit, so no worker is required. When needed, implement exactly as M2 §4.6.
- Audit-log table and an activity feed for membership changes (M3 uses structured logs).
- Creating additional workspaces from the switcher; deleting/restoring workspaces; permanent purge (M2 §7.6 launch-blocker remains open).
- Custom roles / per-user permissions / Spatie Permission.
- Bulk invitations, invitation links without email, domain-based auto-join, SSO.
- Billing, seats and plan limits on members.
- Quotations, reports, integrations (WhatsApp, Facebook, Instagram, Gmail).
- In-app notifications (bell); M3 uses email only.

---

## 12. Product-owner decisions

**All 17 decisions were approved on 2026-12-04**, with the qualifications from the review amendments (§13) applied where noted.

| # | Decision | Approved outcome | Qualification (2026-12-04) |
| --- | --- | --- | --- |
| D-M3-1 | Can invitations grant **Owner**? | **No.** Owners are made only by promoting/transferring an existing member. | Promotion and transfer both require password re-entry (§3.2). |
| D-M3-2 | Who can **see** the member list? | **All members** (read-only for Members). | Only name, email, role, joined date (§3.1). |
| D-M3-3 | Must the accepting account's email **match** the invited email? | **Yes, strictly** (normalised). | |
| D-M3-4 | Invitation **expiry** | **7 days**, renewed on resend. | Tokens are bearer credentials (§4.2). |
| D-M3-5 | **Rate limits** | 20 invites/hour per inviter, 50/day per workspace, 1 resend/min per invitation. | |
| D-M3-6 | New users joining via invitation: create a **personal workspace** too? | **No.** They join only the inviting workspace. | Only when the invitation validates; otherwise normal registration (§4.5). |
| D-M3-7 | **Audit trail** for membership changes | Structured logs in M3; audit table later. | Ownership event fields defined in §5.4; no passwords/tokens. |
| D-M3-8 | Treat accepting an emailed invitation as **email verification** for new users | **Yes.** | Only after server-side token/status/expiry/email validation and successful atomic membership creation; hidden fields never trusted (§4.5). |
| D-M3-9 | Allow the single **scope bypass** for token lookup (§4.6) | **Yes**, allowlisted + arch-tested. | |
| D-M3-10 | Invitation email **sync after commit** vs. queued | **Sync after commit** with failure handling + resend/copy link. | |
| D-M3-11 | On removal/leave, **unassign** the user's work in that workspace | **Yes.** | Only **open** leads and **open** tasks in the affected workspace; completed tasks, Won/Lost leads and activity history unchanged; transactional (§5.1.1). |
| D-M3-12 | Refactor working `DeleteUserAccount` onto the shared service | **Yes.** | All-or-nothing across multiple workspaces preserved; existing tests unchanged (§5.1). |
| D-M3-13 | Ownership transfer default for the previous Owner | **Becomes Admin** (option to stay Owner). | |
| D-M3-14 | "Create another workspace" in the switcher | **Not in M3.** | |
| D-M3-15 | Registration throttle | **5 per IP per hour.** | |
| D-M3-16 | Add the `mysql-integration` CI job now | **Yes.** | |
| D-M3-17 | Should **Admins** be able to **remove** other Admins or **invite** Admins? | **No** (approved matrix unchanged). | Preserved permissions restated in §3. |

**Still open:** none. Any change to the §3 permissions in later work requires a documented reason and new approval.

---

## 13. Revision log

### Implementation status (2026-12-05)

- **Steps 1–7:** implemented in `afafec1`. 317 SQLite tests, Pint and PHPStan (0 errors) green.
- **Step 8:** done; `mysql-integration` green in GitHub Actions on PR #1.
  - Added `tests/MySql` (7 races behind a deterministic lock-wait gate), `phpunit.mysql.xml`, `composer test:mysql` and the `mysql-integration` CI job.
  - Green locally on MySQL 8.0.46.
  - Verified to fail when the workspace row lock is removed.
- **Step 9:** README and CLAUDE.md updated.
  - README: team features, operations runbook, SMTP, and a deployment checklist including access-log masking.
  - CLAUDE.md: current state and tenancy rules.
- **Open:** the browser walkthrough with two real accounts.

### Review amendments (2026-12-04)

1. **Owner privilege confirmation:** promotion to Owner and ownership transfer both require current-password re-entry with one shared mechanism (§3.2; §3 matrix; §5.2; §5.3; Steps 1–3; §8; §9).
2. **Invitation tokens as bearer credentials:** never in application logs, configurable web-server/proxy logs, error reporting, analytics or third-party requests; SHA-256, single use, rotation, 7-day expiry and `no-referrer` preserved (§4.2; §8; §9).
3. **Email verification during invitation registration:** granted only after server-side validation and successful membership creation; account and membership created atomically; hidden fields and client-side locking never trusted (§4.5; Step 5; §8).
4. **Stale-tab protection:** pinning kept; mechanism to be validated against Livewire 4's lifecycle; four acceptance criteria replace the fixed "409 + toast" design (§6.4; Step 6).
5. **Consistent locking:** one global lock order (workspaces → memberships → invitations, each ascending id) for all membership and invitation changes, including resend and revoke; authorization re-checked inside the lock; `DeleteUserAccount` all-or-nothing preserved (§4.3; §4.4; §5.1; Steps 1, 4).
6. **Member removal scope:** only open leads and open tasks in the affected workspace are unassigned, transactionally; completed tasks and history unchanged (§5.1.1; D-M3-11).
7. **Member-list privacy:** only name, email, role, joined date (§3.1; Step 2).
8. **Ownership audit events:** fields defined; passwords and tokens never logged (§5.4; §9).
9. **Decisions:** D-M3-1 to D-M3-17 recorded as approved with qualifications; preserved permissions restated (§3; §12).

### Initial version (2026-12-01)

First draft of the Milestone 3 plan.
