# Accounts and private workspaces

[← Project overview](../README.md)

## Using Settings

Every account is an administrator. Each signs in with its own username and password, and has its own Finance, Focus, Goals, Growth, Kanban, calendar-derived tasks, habits, notes, uploaded attachments, themes and currency preferences.

Settings has four sections:

- **Email:** each account connects its own mailbox and AI key; nobody else can see them. See [Email and daily summary](email.md).
- **Preferences:** appearance, display currency and calendar. Currency changes labels without converting amounts; the calendar (Gregorian or Jalali) only changes how Habittify shows dates.
- **My account:** change your own username or password after confirming your current password; sign out of this browser.
- **Accounts:** create administrators, change another account's username, reset its password, deactivate or reactivate access. All changes require the acting administrator's current password. New passwords must be 12–72 bytes. Duplicate usernames are rejected.
- **About:** project and issue links.

Deactivation preserves records and rejects both login and existing sessions. Password or username changes invalidate that account's other sessions. Your own account is edited through My account; it cannot be deactivated through account management. No permanent account deletion is provided.

Administrators can reset each other's passwords. Invite only trusted people: private workspaces restrict ordinary data access, but do not prevent a trusted administrator with password-reset privileges from taking over another account. The account list exposes usernames, role, active status and creation time, never password hashes or personal records. There is no public sign-up.

## Migration and storage

Schema version 3 runs under the existing MySQL migration lock:

1. Creates `app_users` and copies the original username/password hash to administrator `id=1`. Existing sign-in details are retained.
2. Adds `user_id` to `app_state`, `habits`, `habit_logs`, `categories` and `card_attachments`. Existing rows belong to `id=1`.
3. Changes state-document uniqueness to `(user_id, state_key)` and category-name uniqueness to `(user_id, name)`. Globally unique habit and attachment IDs remain unchanged.

DDL steps check existing columns/indexes so a partially applied migration can resume. MySQL DDL is not one atomic transaction. Coordinate application uploads and use your normal database migration/recovery process. Older application versions must not run against this schema: their unscoped reads would expose every user's rows. Do not roll back code alone after migrating.

`app_credentials` remains for historical bootstrap compatibility. Restore `app_users` and the ownership columns with a database backup when recovering a version 3 installation. No account deletion or data-copy step runs during migration. SQLite import is an operator maintenance command for the original account; it is not an account-management endpoint.

All browser and API personal-data queries filter by the authenticated account. A guessed habit, category, board or attachment ID cannot access another account's data. Attachment deletion checks ownership before removing the underlying file.

Browser synchronization channels are separated by account ID. A storage refresh that detects a different signed-in account clears its cache and reloads. Unscoped legacy localStorage import runs only for the original account; new accounts never inherit old browser records.

## API and deployment

The existing operator API/MCP bearer token is bound to `config.php`'s `api_user_id`, default `1`. It never aggregates accounts. An inactive or invalid API account is rejected. New browser accounts do not receive API tokens automatically.

The browser account-management endpoint is `/users.php`: GET lists account metadata, POST accepts `create` or `update`, a username, optional target `id`, password/confirmation, optional boolean `active`, and the administrator's `current_password`. POST requires the session CSRF header. New accounts are always active administrators. The self-service `/credentials.php` endpoint updates only the signed-in account and returns its username, user ID, role and CSRF token on GET.

Deploy the complete Laravel release and its matching browser assets together. The existing account-management URLs are served by Laravel.

## Couples (schema version 6)

Two people can share a household. Each keeps a private workspace ("Mine"); the household also owns a hidden
**Ours** account row (`app_users.kind = 'household'`, inactive, no usable password) that stores shared data with the
same tables and `StateStore` as any account. A request chooses its space with the `X-Space: mine|ours` header
(default `mine`). `Access::resolve` in `lib/access.php` runs in the browser-auth middleware before any controller:
it accepts only those two names, checks household membership against the database on every request, and refuses
everything else with 403. Ours is allowed only on `state.php`, `kanban.php`, `attachments.php`,
`finance-obligations.php` and `habittify/api.php`; mail, credentials, users, time logs, notepad history, weather and
`household.php` refuse it.

Endpoints: `/household.php` (GET summary; POST `create`, `invite`, `leave`) and the public `/join/{token}` page.
An invite token is 32 random bytes shown once, stored only as a SHA-256 hash, single use, valid seven days. A
person without an account creates one at the join page and becomes a plain member (`role = 'user'`), not an
administrator. The person who runs the install stays administrator and can reset any password.

A household holds two people; one person belongs to at most one (`household_members.user_id` is the primary key).
Leaving removes access at once, revokes that person's unused invite links, and moves or deletes no rows.

Rollback for version 6 is restoring the `mysqldump` taken before upgrading (older code must not run on this schema).
Tests: `tests/household_test.php` (MySQL) and the household section of `laravel/tests/http-contract.mjs`.

## API tokens (schema version 8)

Each person can make one API token under Settings → My account. `/api-token.php` (session only, refused in Ours)
returns whether one exists (GET) and creates or revokes it (POST with the CSRF header and `current_password`). The
token is shown once and only its SHA-256 is stored in `api_tokens`. It stops working when replaced or revoked, when
the password changes or is reset, and while the account is disabled.

`/api/v1` accepts that token or the server's configured one (`api_token` / `LIFEOS_API_TOKEN`, acting as
`api_user_id`). The `X-Space: mine|ours` header works as it does in the browser, with membership checked on every
request, so leaving a household closes Ours to the token at once. Secret notes are never served from Ours.

## Implementation validation

Validate account/schema changes on a disposable database before production deployment. Automated coverage: `tests/api_test.php` (second account cannot read or change the first account's API resources), `laravel/tests/http-contract.mjs` (account creation, deactivation, password changes, and a route walk as the second account), `tests/migrations_test.php` (legacy-owner migration) and `tests/user_context_test.php` (CLI has no default account). Mail, Kanban attachments and the API bearer token are covered by the HTTP contract only for the routes it walks.
