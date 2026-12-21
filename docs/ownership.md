# Ownership and isolation

Life OS keys data by account. State documents (`app_state`), habits, categories, habit logs and attachments each
carry a `user_id`, and every read, write and file download is scoped to the signed-in account through
`life_os_user_id()` in `lib/user_context.php`. The first account created at install is user 1, the original
owner. [accounts.md](accounts.md) covers creating more accounts. The API/MCP bearer token acts for one account
(`api_user_id`, default 1).

## History

Life OS began as a single-owner installation (decision for #19). Multi-account support replaced it and added the
user IDs, owner keys, migration and administrator endpoints that decision listed as prerequisites.

## What is guaranteed and tested

* A second account cannot read, edit or delete the first account's goals, tasks, notes, finance, habits or
  attachments, and its own writes never change the first account's rows
  (`tests/api_test.php`, the isolation sweep; `laravel/tests/http-contract.mjs`, the route walk).
* In CLI there is no default account. `life_os_user_id()` throws unless the script sets the user it acts for, as
  `tools/mail-digest.php` does for each active account (`tests/user_context_test.php`).

## Limits to know about

* Isolation is enforced by `WHERE user_id = ...` in PHP. There is no database-level backstop, so every new query
  must scope by user and a missed filter is a leak.
* Accounts created in Settings are administrators and can reset other accounts' passwords. A partner who joins
  through a household invite is a plain member, but the person who runs the install can still reset their
  password. Invite only people you trust.
* Mail credentials and AI keys are stored per account and must never be shared between accounts.
