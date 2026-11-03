# Sync package spec

Status: draft for review, Nov 2026. Place at `.ai/specs/sync.md` in the sync package repo.

A small Laravel package that keeps a NativePHP app's local SQLite in sync with a server's MySQL. Universal: first used by ITP, designed so the Cura program can adopt it unchanged.

## Goals

- Plain Eloquent on both sides. A model opts in with a trait and one line of config; Livewire code doesn't know sync exists.
- The phone works fully offline for everything except features that need the server.
- The user's own data syncs both ways. Shared library content only comes down, refreshed on its own interval.
- Correct under clock skew, flaky networks, app kills mid-sync and multiple devices per user.

## Non-goals

- Real-time collaboration or field-level merging.
- File and blob transfer. Records carry a file reference; the app downloads files itself (ITP: audio). The package fires an event per pulled record so the app can queue those downloads.
- Syncing anything not explicitly registered.

## Roles

One package, two roles, chosen by config (`sync.role`):

- **`server`**: in `itp-server`, the web build of `itp-app`, and the Cura program's web build. Assigns change numbers on every write and exposes the push/pull endpoints.
- **`client`**: in the mobile build only. Tracks local changes, pushes and pulls.

Server-role behaviour must run wherever server-side writes happen. If the web build edits a record, the phone has to see it, so the web build stamps change numbers too.

## Registering models

```php
// config/sync.php
'models' => [
    'itps'        => ['model' => Itp::class,        'scope' => 'user',   'fields' => [...]],
    'activations' => ['model' => Activation::class, 'scope' => 'user',   'fields' => [...]],
    'universals'  => ['model' => UniversalItp::class, 'scope' => 'global', 'pull_every' => '1 day'],
],
```

- `scope: user`: two-way, filtered by `user_id` on the server. The server sets `user_id` from the token and never trusts the client's value.
- `scope: global`: pull-only, same for every user. Pulled at most every `pull_every` (ITP universals: daily; Cura ingredients: weekly).
- `fields`: server-side allowlist of what a client may write. Anything else in a push is dropped.

Models use the `Syncable` trait (ULIDs, soft deletes, the hooks below).

## Schema

A Blueprint macro, `$table->syncable()`, adds to every synced table, identically on MySQL and SQLite:

| Column | Purpose |
|---|---|
| `id` ULID primary key | Created wherever the record is born. Never remapped. Foreign keys reference ULIDs. |
| `sync_seq` unsigned bigint, nullable, indexed | Server change number. Set by the server on every accepted write. On the client, the last server number seen for this row. |
| `sync_dirty` boolean, default false | Client only: changed locally, not yet acknowledged. Unused on the server. |
| `sync_rev` unsigned int, default 0 | Client only: bumped on every local write. Lets a push acknowledgement tell whether the row changed again mid-push. |
| `deleted_at` | Soft delete = tombstone that syncs. |

Plus one server table, `sync_sequence`, holding a single atomic counter, and one client table, `sync_cursors` (model type → last `sync_seq` pulled, last pull time).

## Why server change numbers, not timestamps

Phone clocks are wrong often enough to matter. Ordering by client `updated_at` silently loses writes. Instead, the server gives every accepted write the next number from one counter, inside the write's transaction. Pulls ask for "everything with `sync_seq` greater than my cursor", which can't skip or double-count regardless of anyone's clock. `updated_at` stays as ordinary data.

## Push (client → server)

1. Select dirty rows per user-scoped type, in batches (default 100), oldest first. Remember each row's `sync_rev`.
2. `POST /sync/push` with `{type, records: [{id, ...fields, deleted}]}`.
3. Server, per record, in a transaction: upsert by `id` within the user's scope (restore or soft-delete as needed), keep only allowlisted fields, stamp the next `sync_seq`. Respond with `{id, sync_seq}` per record.
4. Client, per acknowledged record: store `sync_seq`; clear `sync_dirty` **only if** `sync_rev` still equals the remembered value. Otherwise it changed during the push and stays dirty for the next round.
5. Push is idempotent. Re-sending a record after a crash produces the same end state.

**Conflict rule:** the write that reaches the server last wins, per record. That's right for this data, which is almost all written by one person, usually on one device. A model can override `resolveSyncConflict($incoming, $existing)` if it ever needs to.

## Pull (server → client)

1. `GET /sync/pull?type=itps&after={cursor}&limit=200`.
2. Server returns rows with `sync_seq > cursor`, ordered by `sync_seq` (user-scoped: the user's rows only; tombstones included), plus `next_cursor` and `has_more`.
3. Client applies each row in a transaction. Upsert, or soft-delete for tombstones. **Skip any row that is locally dirty**: the local change will be pushed and win.
4. Advance the cursor only after the page is committed. Loop while `has_more`.
5. Fire `SyncRecordPulled` (type, model, wasDeleted) after commit, for app-side work like audio downloads.

**Order of a sync run:** push, then pull. Global types are pulled only when `pull_every` has elapsed.

## When sync runs (client)

- App boot and return to foreground.
- Shortly after a local write (debounced, e.g. 5 seconds).
- When the network comes back (NativePHP network plugin).
- On a manual "sync now", if the app shows one.

One run at a time, using a cache lock. Failures back off and retry. Sync never blocks the UI.

## Accounts and devices

- Sign-in on a new device: full pull of every type, starting from cursor 0.
- Sign-out: delete local user-scoped rows and cursors. Keep global content.
- Several devices per user work without special handling, because pulls are cursor-based and pushes are per record.
- Tombstones are kept indefinitely for now (cheap). Purging can be added later with a "full resync required" response for stale cursors.

## API surface (server role)

- A route macro, `Route::sync()`, registers `POST /sync/push` and `GET /sync/pull` under whatever prefix and middleware the host app chooses (ITP: `api.` + `auth:sanctum`).
- Validation, the field allowlist, user scoping and rate limiting are handled by the package.

## Client transport

- HTTP via Laravel's `Http` client, with a base URL and token supplied by the host app through a small resolver (ITP: the API host + token from SecureStorage).
- Timeouts and retries are configurable.

## Testing (package)

- Testbench with **two SQLite connections in one process**, one acting as the server and one as the client, with the HTTP transport faked to call the server role in-process.
- Required scenarios:
  - create, update and delete round trips
  - edit during push (stays dirty)
  - crash after server ack but before local commit (idempotent re-push)
  - pull skipping dirty rows
  - pagination across `has_more`
  - two clients for the same user converging
  - `global` types honouring `pull_every`
  - a pushed `user_id` being ignored
  - a non-allowlisted field being dropped
  - sign-out wipe

## Open questions

- Package name and namespace.
- Whether the Cura program needs anything beyond `user` and `global` scopes (e.g. data shared between a practitioner and a client). If so, design the scope as a pluggable query hook now.
