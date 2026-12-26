# Sync package spec

Status: draft for review, Nov 2026. Package `lightwalkernet/sync`, namespace `Lightwalker\Sync`. Lives at `.ai/rules/sync.md` in the sync package repo. ITP's `platform.md` links here.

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

One package, three roles, chosen by config (`sync.role`):

- **`server`**: in `itp-server`, the web build of `itp-app`, and the Cura program's web build. Assigns change numbers on every write and exposes the push/pull endpoints.
- **`client`**: in the mobile build only. Tracks local changes, pushes and pulls.
- **`off`**: sync does nothing. A synced model writes as a plain model does (no change number, no dirty mark, no counter), so its table needs none of the sync columns; `updateSynced()` is a plain update; `Route::sync()`'s endpoints answer a bare 503; `SyncClient` refuses to run, as it does in the server role. For a host that carries the package before its sync migration, or keeps sync switched off (the Cura programme's websites until Aaron turns it on). A missing role is still `server`.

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
- `fields`: server-side allowlist of what a client may write. Anything else in a push is dropped. An empty list makes a `user` type pull-only: the client never marks its rows dirty, and a push for it is rejected.
- `owner_key` (`user` scope only, default `user_id`): the column the server filters and stamps with the token's user. ITP's `users` type uses `id`, so a user pulls only their own row. It must exist on the **server's** table; it need not exist on the client's.
- `seeding` (default false, `user` types with fields only): the type keeps the **seeding mark** (below). A pull-only type with it throws when the registry is built.
- `key` (default `ulid`): the primary key's kind, `ulid` or `uuid`. Any other value throws when the registry is built. ITP uses ULIDs. The Cura program uses UUIDs, because it calculates some ids (a UUIDv5 of a row's natural key) so that two devices creating the same row offline arrive at the same id.

Models use the `Syncable` trait (a ULID or UUID key per the type's `key`, soft deletes, the hooks below), instead of `SoftDeletes`, `HasUlids` and `HasUuids`, never alongside them. It generates the key when a row is first saved, as `HasUlids` (a lowercase ULID) or `HasUuids` (a UUIDv7) would, and never replaces a key the host has already set. Pushed ids are validated as the type's kind; a UUID pushed to a ULID type, or the reverse, is rejected as malformed.

### Tables that reach their owner through a parent

A child table with no owner column of its own (a day's entries, say) gets one **on the server only**: fill it on every server-side create (from the parent), index it with `sync_seq`, and leave it off the client's table. Push never sends it (it is not in `fields`, and the server takes the owner from the token), and pull drops it on a client whose table lacks it. This keeps every pull one indexed query. A pluggable owner query was considered and turned down: it would join up to three tables deep on every pull and scan the whole table on a first one.

### Refusing a pushed record: `acceptsSyncPush()`

The owner check covers only the record's own id. Every other column is an opaque value, so without more a phone could push a row that points at another user's data: a new entry in someone else's day, or its own day moved onto someone else's enrolment. A model guards this by overriding `acceptsSyncPush(string|int $userId): bool`, which the server calls on the model as it would be saved (pushed values applied, before anything is written, inside the record's transaction). False rejects the record as `refused` and writes nothing. The default takes everything.

- Override it for **every column that points at another owned row**, whether or not the table has its own owner column: a day pointing at an enrolment as much as an entry pointing at a day. Query the parent with trashed rows included.
- **Answer false for a parent that does not exist; never throw.** Anything a hook throws is a fault in the server's code: it fails the whole push, and the phone that sent it stops syncing until the server is fixed. A missing parent also gets the same answer as another user's, so a push cannot tell the two apart.

### Rows a device makes for itself: the seeding mark

A host whose devices make rows for themselves, with calculated ids (Cura: a day's rows from its template, a default schedule), must not let such a row replace one a person changed on the server meanwhile. Last write wins would do exactly that. A type opts in with `'seeding' => true`; its client table gets `$table->syncableSeedingMark()` (a client-only boolean, `sync_seeded`), and the code that makes or writes those rows runs inside `Sync::seeding(fn () => …)`.

- **On the client**, for a type with the mark: a write inside the block to a new row, or to a row with nothing unsent, sets `sync_seeded`; a write inside it to a row already unsent leaves the mark as it is; any write outside the block clears it. `updateSynced()` marks the same way. "Already unsent" is read in the write's own statement (`CASE WHEN sync_dirty …`), so an acknowledgement landing in between cannot leave it out of date.
- **The push** sends two more values per record of such a type: `seeded` (the mark) and `known_seq` (the `sync_seq` the phone holds for the row; null when it made the row). A type without the mark sends exactly what it always did.
- **On the server**, after the owner check and before anything else: a marked record whose row exists with a `sync_seq` other than `known_seq` (or none known, or none on the server's row) is not written. It is acknowledged with `{id, sync_seq, row}`, `row` being the server's row as a pull sends it. A record without `seeded` (an older client) is unmarked. A record whose id is another user's row is still `not_found`, and no row is sent: a push never fetches someone else's row.
- **The client** writes a returned `row` as it writes a pulled row (the local table's columns, without the client-only ones), clears `sync_dirty` and the mark, and fires `SyncRecordPulled`, but only if the row's `sync_rev` is still the one it pushed. If the row changed during the push, nothing of the answer is kept, not even its `sync_seq`, so the next push asks again from the number the phone last knew. The answer must carry the row: a pull running while a page seeds would skip the row (dirty) and move its cursor past the server's version for good.
- **What a host must remember:** a new column needs nothing; a new table that seeds opts in and gets the column; new seeding code must run inside the block, or it behaves as last write wins.

### Writes must go through the model

`Syncable` stamps `sync_seq` (server) and `sync_dirty` / `sync_rev` (client) from Eloquent model events. Query-builder writes fire no model events: `DB::table()`, `Model::query()->update()`, `insert()`, `upsert()`, and `delete()` on a builder. They change the row without stamping it. On the server, a pull never sees that change. On the client, it is never pushed. Hosts must write synced tables through model instances.

A model write always writes its stamps (`sync_seq` on the server; `sync_dirty`, `sync_rev` and, for a type with the seeding mark, `sync_seeded` on the client), even where the instance's own copy already holds the same value: that copy can be out of date (an acknowledgement, a returned row or seeding may have written the row since it was read), and a stamp left out as unchanged would leave a changed row clean, or keep a mark it should lose. So on a client save `getChanges()`, `wasChanged()` and, in an `updating` listener, `isDirty()` and `getDirty()` always list those columns. A host that asks whether anything a person sees changed names its columns, or leaves out the sync columns, rather than asking the bare question. A save with nothing changed still writes nothing.

For batch writes, `Syncable` adds a builder method that stamps correctly:

```php
Itp::query()->where('user_id', $user->id)->updateSynced(['background_id' => $id]);
```

- **Server:** in one transaction, it locks the counter (`SequenceCounter::lock()`, *How the counter is taken*), then the matching rows, reserves one number per row from the counter (`seq = seq + N`), and gives each row its own `sync_seq`, in `id` order. Rows never share a number, because pull pagination cuts between numbers.
- **Client:** it sets `sync_dirty = true` and increments `sync_rev` on every matching row.
- It fires no per-row model events. Anything that listens for `saved` must not rely on it.

## Schema

A Blueprint macro, `$table->syncable()`, adds to every new synced table, identically on MySQL and SQLite (`$table->syncable('uuid')` for a UUID key):

| Column | Purpose |
|---|---|
| `id` ULID or UUID primary key | Created wherever the record is born. Never remapped. Foreign keys reference it. |
| `sync_seq` unsigned bigint, nullable, indexed | Server change number. Set by the server on every accepted write. On the client, the last server number seen for this row. |
| `sync_dirty` boolean, default false | Client only: changed locally, not yet acknowledged. Unused on the server. |
| `sync_rev` unsigned int, default 0 | Client only: bumped on every local write. Lets a push acknowledgement tell whether the row changed again mid-push. |
| `deleted_at` | Soft delete = tombstone that syncs. |

For a table that already exists with its own ULID or UUID key, `$table->syncableColumns()` adds only `sync_seq`, `sync_dirty` and `sync_rev`, and `deleted_at` only if the table lacks it. Identical on MySQL and SQLite. (The Cura tables need this: they exist already, with UUID keys and soft deletes.)

`$table->syncableSeedingMark()` adds the client-only `sync_seeded` (boolean, default false), for a type with `'seeding' => true`, on the client's table only. Neither of the other macros adds it.

Plus one server table, `sync_sequence`, holding a single atomic counter, and one client table, `sync_cursors` (model type → last `sync_seq` pulled, last pull time). The package ships both migrations. The host loads the one for its role.

## Why server change numbers, not timestamps

Phone clocks are wrong often enough to matter. Ordering by client `updated_at` silently loses writes. Instead, the server gives every accepted write the next number from one counter, inside the write's transaction. Pulls ask for "everything with `sync_seq` greater than my cursor", which can't skip or double-count regardless of anyone's clock. `updated_at` stays as ordinary data.

### How the counter is taken

The number comes from an update on the counter row inside the write's own transaction, not from a separate query or an auto-increment:

```sql
UPDATE sync_sequence SET seq = seq + 1;   -- then read seq back in the same transaction
```

The `UPDATE` takes a row lock on the counter. That lock is held until the write's transaction **commits**. A second synced write blocks on the counter until the first commits, and only then gets the next number.

- Numbers are therefore **committed in order**. Whenever a pull can see row N, every row numbered below N is already committed. A pull with `sync_seq > cursor` can't read 7, advance its cursor to 7, and miss a 6 that commits a moment later. An auto-increment or a `SELECT MAX()` can't guarantee this.
- The cost is that all synced writes on the server are serialized on one row. That's fine at ITP's volume (a person's own writes, plus generation results).
- Take the number as the **last statement before commit**, to keep the lock short. Never make an HTTP call or do slow work inside a synced write transaction.
- On SQLite (tests, any server-role SQLite host) writes are already serialized by the database lock, and the same code is correct.
- **Every synced write takes the counter's lock before its row's.** A model write reserves the number and then writes the row. A push locks the row (`FOR UPDATE`) to compare it, so its transaction locks the counter first (`SequenceCounter::lock()`, a `SELECT … FOR UPDATE` that takes no number) and holds it for the record. `updateSynced()` locks its rows to number them, so it takes `SequenceCounter::lock()` first too. In the other order either deadlocks against a website write of the same row on MySQL: before this, `tests/LockOrderTest.php` saw 99 to 100 of 100 pushes deadlock, and 99 to 100 of 100 batch updates. Any new code that locks a synced row before writing it takes the counter first too.
  - The package's server writes and the order each takes: a model's insert, update, soft delete, restore, increment and decrement, counter (reserve) then row; a push, counter (`lock()`), then the row's `FOR UPDATE`, then the model's write (reserve, the same lock again); `updateSynced()`, counter (`lock()`), then the rows' `FOR UPDATE`, then reserve. `forceDelete()` is not numbered and takes no counter. A pull reads only.
- **A host's transaction that locks a synced row (`lockForUpdate()`, `sharedLock()`) or writes one through the builder, and then makes a numbered write in the same transaction, takes the counter first** (`app(SequenceCounter::class)->lock($connection)`, before the lock or the builder write). Otherwise it holds the row while it waits for the counter, which is the deadlock above. A transaction that only makes model writes needs nothing: each takes the counter before its row.
- **The push hooks run while the counter is held.** `acceptsSyncPush()` and `resolveSyncConflict()` run inside the record's transaction, after `SequenceCounter::lock()`, so every synced write on the server waits for them. They must be quick: a few queries, each on an index (a primary key, or an indexed parent column), never a scan, an HTTP call or other slow work.
- **A server row never numbered always stands.** A row with no `sync_seq` (written before the package, or by a builder write the backfill has not reached) is a row the phone never saw, so a record marked as seeding's alone never replaces it, and is acknowledged with `sync_seq` 0 and the server's row. Harmless once the backfill has numbered every row; until then such a row is not pulled either (`sync_seq > cursor` never matches null), so run the backfill before a phone syncs.

## Push (client → server)

1. Select dirty rows per user-scoped type, in batches (default 100), oldest first. Remember each row's `sync_rev`.
2. `POST /sync/push` with `{type, records: [{id, ...fields, deleted}]}`.
3. Server, per record, in a transaction that locks the counter first (*How the counter is taken*): upsert by `id` within the user's scope (restore or soft-delete as needed), keep only allowlisted fields, stamp the next `sync_seq`. The owner key always comes from the token, even if it is allowlisted. Respond with `{id, sync_seq}` per record.
   - A record whose `id` belongs to another user's row is **rejected** (`rejected: [{id, reason: "not_found"}]`), the same answer a probe for a missing id would get.
   - A record the model's `acceptsSyncPush()` refuses is rejected as `refused`, and nothing is written.
   - A record the database refuses (`QueryException`), or whose write deadlocks (`DeadlockException`: the row write runs in a transaction inside the record's own, and there Laravel raises a deadlock as that, not as a `QueryException`), is rejected as `invalid` and passed to `report()`. The database's message is never sent back. The other records go on: one bad record must not stop a phone syncing. Any other exception is a fault in the server's code and fails the whole request with a bare 500 (see *API surface*). A lost connection mostly escapes as a `PDOException` (Laravel's rollback on the dead connection throws it), so it answers 500 too and the batch is offered again; nothing is lost either way.
   - For every rejection the client keeps the row dirty and fires `SyncRecordRejected` with the reason (`SyncServer::REJECTED_*`). The row is offered again on every run, and while it is dirty the server's version is not pulled over it.
   - **`refused` is not always permanent.** A child is refused in the run its parent was turned away (the parent is not on the server yet), and taken on the next once the parent is. A host must not give up on a first `refused`, nor on a first `invalid` (a deadlock is `invalid` once).
   - **A tombstone for a row whose parent is gone from the server is refused for good.** The hook sees the model before the delete, so it cannot tell a tombstone from an edit, and the missing parent makes it answer false. It matters only if a server hard-deletes a parent; soft-deleted parents are found, because the hook asks with trashed rows.
   - A record marked as seeding's alone that the server's row stands over is acknowledged with that row (*Rows a device makes for itself*).
4. Client, per acknowledged record: store `sync_seq`; clear `sync_dirty` **only if** `sync_rev` still equals the remembered value. Otherwise it changed during the push and stays dirty for the next round. An acknowledgement carrying a row is applied whole or not at all, by the same revision check.
   - Each returned row is written in its own savepoint, as a pulled row is. One the local database refuses with an integrity-constraint error (a clash on a unique index under another id, say) is skipped: the phone's row keeps everything it had, still unsent, and `SyncRecordNotApplied` (`returned` true) announces it after the acknowledgements commit. The other acknowledgements are kept and the run goes on to the pull. The row is offered again on every run, and announced again each time it is refused (decided by Aaron, 18 December 2026).
   - Any other database error writing the acknowledgements (a full disk, say) fails the run with nothing of the batch's acknowledgements kept, the connection put back to the transaction level it started at, as for a failed pulled page. The rows stay unsent; the next run pushes them again, and the push is idempotent.
5. Push is idempotent. Re-sending a record after a crash produces the same end state: an unchanged record is not saved again and keeps its `sync_seq`.
6. Each batch starts after the last key of the one before, so a row that stays dirty is offered once per run, never in a loop. Types are pushed in registration order, parents first.

Records travel as **raw column values**, exactly as the database stores them, in both directions. Neither side applies casts or mutators to them. The server reads the push from the raw JSON body, so request middleware (`TrimStrings`, `ConvertEmptyStringsToNull`) can't alter pushed values.

**Conflict rule:** the write that reaches the server last wins, per record. That's right for this data, which is almost all written by one person, usually on one device. A model can override `resolveSyncConflict($incoming, $existing)` if it ever needs to.

## Pull (server → client)

1. `GET /sync/pull?type=itps&after={cursor}&limit=200`.
2. Server returns rows with `sync_seq > cursor`, ordered by `sync_seq` (user-scoped: the user's rows only; tombstones included), plus `next_cursor` and `has_more`. The client-only columns (`sync_dirty`, `sync_rev`, `sync_seeded`) are never sent.
3. Client applies each row in a transaction. Upsert, or soft-delete for tombstones. **Skip any row that is locally dirty**: the local change will be pushed and win. Ignore columns the local table doesn't have: an older app version on an older schema must still apply pulls from a newer server. Each row is written in its own savepoint: a row the local database refuses with **an integrity-constraint error** (SQLSTATE class 23, e.g. a clash on a unique index under another id) is skipped, the page still commits and the cursor moves past it, and `SyncRecordNotApplied` announces it after the commit (`SyncReport::$notApplied` counts them). It is not fetched again until it changes on the server. Every other database error (a full disk, an I/O fault, a schema fault, a locked database) fails the page: nothing of it is written, the cursor stays, and the next run offers it again. A failed page always leaves the connection at the transaction level it started at: on a full disk SQLite ends the whole transaction itself, and without that rollback no later write on the connection would commit.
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

- A route macro, `Route::sync()`, registers `POST /sync/push` and `GET /sync/pull` (named `sync.push` / `sync.pull`) under whatever prefix and middleware the host app chooses (ITP: `api.` + `auth:sanctum`).
- Validation, the field allowlist, user scoping and rate limiting (`sync.server.requests_per_minute` per user) are handled by the package.
- Responses are `{"data": {...}}`: push returns `{type, records, rejected}` (a record `{id, sync_seq}`, with `row` when a seeded record was stood over), pull returns `{type, records, next_cursor, has_more}`. In the off role both answer a bare 503. The client reads only `data`, so a host may add keys around it.
- When the server's sync work throws, the endpoint reports the exception and answers a **bare 500**, no message and no trace, whatever `app.debug` says (`Http\Controllers\ServerError`): a message can carry the database's words and another person's values. Validation and authentication answer as Laravel does.

## Client transport

- HTTP via Laravel's `Http` client. The host binds `Lightwalker\Sync\Client\ServerEndpoint` to supply the base URL, the token and any extra headers (ITP: the API host, the token from SecureStorage, `X-App-Version`). The default reads `sync.client.*` config.
- Timeouts and retries are configurable. Connection failures and 5xx are retried (push is idempotent); a 4xx is not.
- **One connection for a run.** `HttpTransport` sends every request through one Guzzle handler, made with its first request (`Utils::chooseHandler()`, the one Laravel would choose), so a run keeps its connection to the server open between its pulls and push batches rather than opening one for each (Cura, 26 Dec 2026: from a phone in New Zealand, 0.71 s a request with a new connection, 0.27 s on one kept open). The transport is bound fresh for each `SyncClient`, so a run's handler is its own. The handler sits under Laravel's layers: `Http::fake()`, its recording and global middleware work as before. No change to the protocol or the server.
- A failed request throws `SyncFailed` with the server's status (`null` if unreachable), so the host can act on 401 (signed out elsewhere) or 426 (update required). Nothing local changes for the failed batch or page.
- **`SyncClient::run()` can also throw a database exception** from the client's own database, when a pulled page, or a push's acknowledgements, fail on something other than an integrity constraint. A host's sync runner catches both, not only `SyncFailed`. After a full disk the error may read "no such savepoint": SQLite ended the transaction itself, and the connection has been put back to its level.
- `SyncClient::run()` pushes then pulls under the `sync:run` cache lock, and returns null at once if another run holds it. `push()`, `pull()` and `signOut()` are also callable on their own. Scheduling runs (boot, foreground, debounce, network) is the host's job.

## Testing (package)

- Testbench with **SQLite connections in one process**, one acting as the server and two as phones, with the HTTP transport faked to call the real `Route::sync()` endpoints in-process (`tests/SyncScenariosTest.php`; the endpoints alone in `tests/SyncEndpointsTest.php`). The scenarios run once with ULID keys and once with UUID keys. Key kinds, including two phones creating the same calculated UUID offline, are in `tests/KeyTypesTest.php`; its schema tests also run on MySQL when one is reachable (`SYNC_TEST_MYSQL_*`, default Herd's local server), and skip otherwise.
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
- Refusals (`tests/RefusalsTest.php`, `.ai/specs/refusals-and-child-tables.md`): `acceptsSyncPush()` refusing a record pointing at another user's row, and one pointing at a row that does not exist, with the same reason; a database error and a `DeadlockException` each rejecting one record while the rest are acknowledged and the run goes on to pull; the database's message never sent; any other exception still failing the request; a pulled row the client's database refuses being skipped once and not fetched again.
- Server errors (`tests/ServerErrorsTest.php`): with `app.debug` on, a planted message never reaches the body of the bare 500, the exception is reported, and validation and authentication answer as before. The pull's faults (`tests/RefusalsTest.php`): a database error that is not a constraint fails the whole page and the next run takes it all; a full disk on a file database leaves the connection at level 0, able to commit.
- The off role (`tests/OffRoleTest.php`): create, update, delete, restore, increment and `updateSynced()` on a table with no sync columns and no counter; both endpoints a bare 503; the client refusing to run.
- The lock order (`tests/LockOrderTest.php`, MySQL only, skipped without one): a push, and the real `updateSynced()`, each against a website write to the same row, a hundred times each in two processes, with no deadlock on either side.
- Stamps on an out-of-date instance (`tests/SeedingMarkTest.php`): a person's save through an instance read before seeding marked the row clears the mark; seeding writing through one read before a returned row landed marks the row unsent; a person's save through one read before an acknowledgement landed marks the row unsent. What must not change (`tests/ClientStampingTest.php`, `tests/ServerStampingTest.php`): a save with nothing changed writes nothing, also through an instance read before an acknowledgement; after a write that throws, the instance is left usable on both roles.
- A returned row the phone refuses (`tests/SeedingMarkTest.php`): a real unique-index clash skips that row, keeps it unsent, acknowledges the batch's other record, pulls, and fires `SyncRecordNotApplied` once a run, three runs in a row without throwing; a full disk on a file database fails the run, leaves the connection at level 0, and the next run takes the server's row.
- The seeding mark (`tests/SeedingMarkTest.php`, its fixture type registered by `TestCase::setUpSeedingType()`): the mark set, kept and cleared on the client; a seeded row not replacing a changed server row, nor undoing a change to a row the phone had seen, nor deleting a newer row; a marked record taken when the server's row is the one the phone saw or there is none; a person's change and the same weigh-in from two phones still last write wins; a returned row not applied over a row that changed during the push; the returned row filtered as a pull; another user's id answered `not_found` with no row; a type without the mark and an older client's record pushing as before.
- Child tables (`tests/ChildTypesTest.php`): an owner column on the server's table only, with creates, edits, tombstones and two phones crossing over it. Their fixture types are registered by `TestCase::setUpChildTypes()` in those tests alone.

## Open questions

- Fit with the Cura program. Cura's `platform.md` currently specifies its own engine (`app/Sync/`, UUID keys, an outbox, last-write-wins on `updated_at`). The key type is settled: a type may use UUID keys (`'key' => 'uuid'`, `.ai/specs/key-types.md`). What remains is replacing Cura's planned `updated_at` ordering and outbox with this package's server change numbers.
- Whether the Cura program needs anything beyond `user` and `global` scopes (e.g. data shared between a practitioner and a client). If so, design the scope as a pluggable query hook now. (Tables that reach their owner through a parent are settled without one: a server-only owner column, under *Registering models*.)
