# The off role, the counter's lock first, and the seeding mark

Written 17 December 2026 by Claude from Aaron's brief, for whoever builds: Polyscope. It is the step "Before 4a: changes to the sync package" in the curaprogram repo's `.ai/specs/phone-sync.md` (section 10, all three points), with the seeding mark as that file's section 7 describes it, option (b), which Aaron chose on 17 December (decisions 3 and 7). Read from the package at `f7c64c5`.

**Status: built, 17 December 2026**, in one commit with this file and `.ai/rules/sync.md` brought up to date. The suite went from 156 to 179 tests, all green; none of the 156 was edited (the MySQL connection helper moved from `tests/KeyTypesTest.php` to `tests/Pest.php` so the lock-order test can share it). Pint clean. Nothing pushed; no consumer updated. ITP needs no edit: its role is still `server` by default, and a type that does not ask for the mark pushes and is answered exactly as before.

**Fable's review, 18 December 2026:** three faults in `294e45e`, all reproduced, fixed in one follow-up commit (*4. Fable's review of 294e45e*, below). The suite went from 179 to 188 tests, all green; none of the 179 was edited (`tests/LockOrderTest.php`'s opening comment now names the batch update too). Pint clean. Nothing pushed; no consumer updated; ITP needs no edit.

## 1. A third role, `off`

**Why.** The Cura programme's core will carry the package and its models the trait before the sync migration has run anywhere, and its websites will run with sync switched off until Aaron turns it on (curaprogram `phone-sync.md`, sections 12 to 14). In the server role a synced model needs the sync columns and the counter on every write; in the client role it marks rows dirty. Neither is "as today".

**What it does.** `sync.role = off`:

- `Syncable` writes as a plain model: no change number, no dirty mark, no counter. The table needs none of the sync columns, only `deleted_at` (the trait still soft-deletes).
- `updateSynced()` is a plain Eloquent update.
- `Route::sync()`'s endpoints answer a bare 503, before anything else.
- `SyncClient` refuses to run, as in the server role.
- A missing or empty role is still `server`.

**Test** (`tests/OffRoleTest.php`): on a database with no `sync_sequence` and a table with none of the sync columns, create, update, increment, delete, restore and `updateSynced()` all work; both endpoints answer a bare 503; the client throws.

## 2. A push takes the counter's lock before the row's

**Why.** Every synced write took the counter's lock (`reserve()`) and then the row's. A push took the row's first (`SELECT … FOR UPDATE`, to compare it) and the counter's only in the save. Two writers taking two locks in opposite orders can deadlock. The likely case: a phone pushes a day it made while the person opens the website and the same day is made there, with the same calculated id.

**The change.** `SequenceCounter::lock()` takes the counter's row lock without taking a number (`SELECT … FOR UPDATE`). Each pushed record's transaction calls it first, then locks the row. The counter is held for the record's transaction, which is short.

**Test** (`tests/LockOrderTest.php`, MySQL, Herd's local server here; skipped where none answers): a second PHP process writes the row as a server-side model write does (counter, a 2 ms pause, row) a hundred times, while this process pushes the same row a hundred times through `SyncServer`, whose refusal hook takes 2 ms as a real one's query does (`Fixtures\CheckedNote`). **Reproduced before the change:** 99 to 100 of the 100 pushes were turned away as `invalid` by a `DeadlockException`, in each of three runs; the website's writes never lost. **After it:** none, in each of three runs.

## 3. The seeding mark

**Why.** curaprogram's `phone-sync.md`, section 7: a row a device makes for itself (a day's rows from a template, a default schedule, a week's plan) must never replace a row a person changed on the server meanwhile. The server cannot tell from the values, so the phone says so.

**What it does.**

- **Opt-in per type:** `'seeding' => true` in `sync.models` (`SyncRegistry::marksSeeding()`). Only a two-way `user` type may; a pull-only one throws.
- **The block:** `Sync::seeding(fn () => …)` runs the code and returns what it returns; blocks nest. It means nothing on the server, in the off role, or for a type without the mark.
- **The column:** `$table->syncableSeedingMark()` adds the client-only `sync_seeded` (boolean, default false). The host calls it on the phone's table only. `syncable()` and `syncableColumns()` do not add it, so ITP's tables are unchanged. `sync_seeded` joins `SyncServer::CLIENT_ONLY_COLUMNS`, so it never leaves a server and a pulled row never writes it.
- **The mark, on the client:** set by a write inside the block to a new row or to a row with nothing unsent; left as it is by a write inside it to a row already unsent; cleared by any write outside it. Model writes and `updateSynced()` alike. For a row that exists the mark is worked out in the write's own statement (`CASE WHEN sync_dirty THEN sync_seeded ELSE TRUE END`), assigned before `sync_dirty` (MySQL reads a column assigned earlier in a `SET` as its new value).
- **The push:** for such a type, each record also carries `seeded` and `known_seq` (the row's `sync_seq` on the phone, null when the phone made it). Validated as a boolean and a nullable whole number.
- **The server:** after the owner check, a record with `seeded` true whose row exists with a `sync_seq` other than `known_seq` (or with none known, or none on the server's row) is not written. It is acknowledged `{id, sync_seq, row}`, `row` being the server's row as a pull sends it. A record with no `seeded` is unmarked. A record whose id is another user's row is `not_found` first, so no row is ever fetched for it.
- **The client:** a `row` in an acknowledgement is written as a pulled row is (the local table's columns, without the client-only ones), with `sync_dirty` and the mark cleared and `SyncRecordPulled` fired, but only if the row's `sync_rev` is still the one pushed. If the row changed during the push, nothing of the answer is kept, not even its `sync_seq`: the next push asks again from the number the phone last knew. Without the row in the answer, a pull running while a page seeds would skip the dirty row and move its cursor past the server's version for good.

**Tests** (`tests/SeedingMarkTest.php`, on the fixture type `entries`, registered by `TestCase::setUpSeedingType()`, with the mark on the phones and a server-only column `reviewed_by` on the server). Pushes are asserted without a pull after them where a pull would hide whether the answer carried the row.

- The mark: set for a row made in the block and for a clean row the block writes; cleared by a write and by a delete outside it; left as it is on an unsent row the block writes (unmarked stays unmarked; a row the block makes and writes again stays marked); the same for `updateSynced()`.
- Section 7's cases on the fixture: a row seeded offline (made, then written again) does not replace one the website has, and the phone takes the website's; seeding does not undo a change made on the website to a row the phone had seen; a person's change on the phone still replaces the website's row; the same weigh-in logged on two phones ends as the last to arrive.
- A marked record is taken when the server's row is the one the phone last saw, and when the server has none.
- A marked tombstone does not delete a newer server row.
- The phone does not take the returned row onto a row that changed during the push, keeps its own `sync_seq`, and the next push sends the person's change.
- The returned row leaves the server without the client-only columns and with a server-only one; the phone writes it exactly as another phone's pull writes the same row.
- A marked record whose id is another user's row answers `not_found`, with no row and nothing of that row in the response.
- A type without the mark sends exactly the keys it always did, inside the block or not, and last write wins; a record with no mark, as an older client sends, is unmarked.
- The registry refuses the mark on a pull-only type.

## 4. Fable's review of 294e45e

### A returned row the phone's database refuses

**The fault.** The acknowledgements were written in one transaction with no savepoints. A returned row the phone's database refused (a clash on a unique index under another id) threw out of `SyncClient::run()`: the batch's other acknowledgements were lost, the pull never ran, and the same push failed the same way on every run after, so the phone stopped syncing.

**The change.** `SyncClient::applyAcknowledgements()` writes each returned row in its own savepoint, as `writePage()` writes a pulled row. On an integrity-constraint error (SQLSTATE class 23) that record is skipped, the other acknowledgements are kept, the run goes on to the pull, and `SyncRecordNotApplied` fires after the commit with `returned` true (a new property, false for a pulled row). The phone's row keeps everything it had, still unsent, and is offered again on the next run. Decided by Aaron, 18 December: a returned row the phone refuses stays unsent and is retried each run. On any other error the connection is rolled back to the transaction level it started at and the error is rethrown, as a failed pulled page is.

**Tests** (`tests/SeedingMarkTest.php`). A real unique index on the phone's table, and another row already holding the value: the batch's other record is acknowledged, the refused row keeps its own values, unsent and still marked, the pull runs (a row made on the website arrives), the connection is at level 0, the event fires once with `returned`, and three runs in a row do not throw. A full disk on a file database: the run throws, the connection is at level 0 and the row is unchanged and unsent; with room again the next run takes the server's row.

**Checked.** Before the change the clash test failed with the `UniqueConstraintViolationException` thrown out of `run()`. The full-disk test passed before the change too: the old code had no savepoint, so its single transaction rolled back cleanly. It guards the rollback the change brings with it: with that rollback taken out, it fails with the connection left at transaction level 2.

### Stamped columns dropped when the instance is out of date

**The fault.** `stampSyncColumns()` set each stamp as an attribute, and Eloquent writes only attributes that differ from the instance's original. An instance read before an acknowledgement, a returned row or seeding wrote the row held an out-of-date original, so a stamp equal to it was left out: a person's save left the row clean (never pushed), or kept a seeding mark it should have lost.

**The change.** `stampSyncColumns()` forgets each stamped column's original, so the update always writes it.

**Tests.** One for each of Fable's three cases (`tests/SeedingMarkTest.php`): a person's change saved through an instance read before seeding marked the row clears the mark; seeding writing through an instance read before a returned row landed marks the row unsent; a person's change saved through an instance read before an acknowledgement landed marks the row unsent. What must not change: a save with nothing changed writes nothing and leaves the row clean, also through an instance read before an acknowledgement (`tests/ClientStampingTest.php`); after a write that throws, the instance is left usable, on the client (`tests/ClientStampingTest.php`) and the server (`tests/ServerStampingTest.php`).

**Checked.** The three cases each failed before the change. The three guards passed before and after: they guard what the change must not break.

**What a host sees.** On a client save, `getChanges()` and `wasChanged()` now always list `sync_dirty`, `sync_rev` and, for a type with the mark, `sync_seeded`; inside an `updating` listener so do `isDirty()` and `getDirty()`. Before, `sync_rev` was always among them and the other two only when they differed from the instance's original. `isDirty()` before a save is unchanged, and a save with nothing changed still does nothing. On the server `sync_seq` was always among them.

### `updateSynced()` on the server deadlocks against a push

**The fault.** On the server `updateSynced()` locked its rows (`FOR UPDATE`) and then reserved from the counter: the order part 2 removed from the push. Against a website write of the same row (counter, then row) it deadlocked on MySQL.

**The change.** It takes `SequenceCounter::lock()` first, inside its transaction, before the rows' `lockForUpdate()`.

**Test** (`tests/LockOrderTest.php`, MySQL). A second case that calls the real `CheckedNote::query()->whereKey($id)->updateSynced(...)` a hundred times while the website writer writes the same row a hundred times: every update applied, no deadlock on either side. **Before the change:** 100, 99 and 100 of the 100 batch updates deadlocked in three runs, the website's writes never. **After it:** none, in each of three runs.

**The other server write paths**, each checked for the order it takes: a model's insert, update, soft delete, restore, increment and decrement (`Syncable::writeSynced()`): counter (reserve), then the row. A push (`SyncServer::applyPushedRecord()`): counter (`lock()`), then the row's `FOR UPDATE`, then the model's write (reserve). `updateSynced()`: now counter (`lock()`), rows, reserve. `forceDelete()`: not numbered, takes no counter. A pull: reads only. None other locks a row before the counter.

**Rules added** (`.ai/rules/sync.md`, *How the counter is taken*): a host transaction that locks or builder-writes a synced row before a numbered write takes the counter first; the push hooks run while the counter is held, so they must be quick and indexed; a server row never numbered always stands and is acknowledged with `sync_seq` 0, harmless once the backfill has numbered every row.

## How each new test was checked

Each change was taken out, or the behaviour a test guards deliberately broken, one at a time, and the tests for it run: 22 breaks, every one failing its tests, the source restored after each. The lock-order test was also run against the code before part 2 (above). The two tests that guard a person's own write (a person's change wins; the weigh-in) were checked by sending every record as seeding's, and by a write outside the block not clearing the mark.

## Not in this change

- No consumer is updated. numinous/core takes this in Phase 4a (curaprogram `phone-sync.md`, section 11): the six types opt in, its seeding code runs inside the block, and the phone tables get the column.
- The mark is not cleared on an ordinary acknowledgement: on a row with nothing unsent it is never read, and the next write sets or clears it.
