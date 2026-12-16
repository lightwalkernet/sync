# Refusing a pushed record, one record at a time, and child tables

Written 16 December 2026 by Claude from a conversation with Aaron, for
whoever builds: Polyscope. It is the step "Before Phase 4: the sync package"
in the curaprogram repo's `.ai/specs/phone-app.md`, and it builds what that
repo's Phase 0 report found the package still needs (`.ai/specs/reports/phone-app.md`,
finding 3, *Fitting the sync package*). Read from the package at `46bd49c`.

**Status: built, 16 December 2026**, in one commit with this file. Aaron
read the spec first and changed four things: part 3 is kept; a deadlock in the
row write is a `DeadlockException`, not a `QueryException`, so both are caught;
a hook answers false for a missing parent and never throws; the rules say the
hook covers every column pointing at another owned row. The suite went from
117 to 143 tests, all green, none of the 117 edited.

**Follow-up, 16 December 2026**, after Fable's review of `51da3c2`, in one
more commit with this file (section *Follow-up after review* below): a pull
skips a row only for an integrity-constraint error; a failed page leaves the
connection at the transaction level it started at; the push and pull
endpoints answer a bare 500 when the server's sync work throws; more hook
tests. The suite went from 143 to 156; of the 143, only the move test was
changed, as asked, to compare the whole row and the change counter.

## Why

The Cura programme will sync 11 tables through this package: a person's
days, entries, meal items, fasts, metrics, schedules, module settings and
personal recipes. Three things stand in the way, and all three were agreed in
principle on 4 December 2026.

1. **A phone can push a record into someone else's data.** The server checks
   only that a pushed `id` is not someone else's row. Every other column is an
   opaque value from the allowlist. So a phone can push a new `daily_entries`
   row whose `daily_record_id` is another person's day, or move its own day
   onto another person's enrolment. The row is new, or the phone's own, so the
   ownership check passes. Cura's ids are guessable: a day's id is a UUIDv5 of
   an enrolment id and a date, under a public namespace.
2. **One bad record stops a phone syncing for good.** A pushed record the
   database refuses (a missing parent, a clash on a natural key, a value too
   long) throws inside `SyncServer::applyPushedRecord()`. The whole request
   returns 500. `SyncClient::push()` throws `SyncFailed`, `run()` stops before
   pulling, and the next run starts from the same dirty row. That phone never
   pushes or pulls again.
3. **Eight of Cura's tables have no owner column.** `module_settings`,
   `schedule_times`, `daily_records`, `daily_entries`, `daily_meal_items`,
   `daily_fasts`, `enrolment_parts` and `personal_recipe_items` reach their
   owner through a parent. A `user` type needs its owner column on the
   server's table: pull filters on it, push compares and writes it. Aaron
   chose (finding 3, option A) to give those eight tables a `user_id` **on the
   server only**. The phone's tables do not have it. That works with the
   package as it is, but nothing proves it.

## What changes

Nothing about the protocol's shape: the same two endpoints, the same request,
the same response keys. `rejected` gains two new reasons. A client that knows
only `not_found` still works, because the client treats every rejection the
same way (the row stays dirty and `SyncRecordRejected` fires).

### 1. A hook that refuses a pushed record

`Syncable` gains one method, which a model overrides:

```php
/**
 * Whether the server takes this pushed record from this user.
 *
 * Called on the model as it would be saved: the pushed values applied over the server's row
 * (or a new row with its key and owner set), after the owner check and `resolveSyncConflict()`,
 * before anything is written, inside the record's transaction. `exists` says whether the row is
 * new; `getOriginal()` holds the server's values. A tombstone is offered too.
 */
public function acceptsSyncPush(string|int $userId): bool
{
    return true;
}
```

- In `SyncServer::applyPushedRecord()`, after the incoming values are set on
  the model and before any `save()`, `delete()` or `restore()`: if the hook
  returns false, write nothing and reject the record with reason **`refused`**.
- The default accepts everything, so ITP is unchanged.
- An instance method, not a static one like `resolveSyncConflict()`. The hook
  needs the values that will actually be written, and the model already holds
  them, with its relations ready to ask (`$this->dailyRecord()->...`).
- Not a config entry. A closure in `config/sync.php` breaks `config:cache`.

What Cura will put in it, for the builder's understanding only (it is core's
code, in Phase 4): "the row this record points at belongs to this user", for
**every** column that points at another owned row. That is not only the
tables that reach their owner through a parent: a `daily_records` row has its
own `user_id` on the server, and is still taken only if its `enrolment_id` is
the token user's enrolment. A `daily_entries` row is taken only if its
`daily_record_id` is a day whose server-only `user_id` is the token's user.
The parent query must include trashed rows (`withTrashed()`, or no scopes),
since a tombstoned day still owns its entries.

**A hook answers false for a parent that does not exist, and never throws.**
Anything a hook throws is a fault in the server's code (part 2): it fails the
whole request, and the phone that sent it stops syncing until the server is
fixed. A missing parent also gets the same answer as another user's, so a push
cannot tell the two apart.

### 2. Push: one record at a time

In `SyncServer::push()`, each record already has its own transaction. A
database error in one record no longer fails the request:

- Catch `Illuminate\Database\QueryException` and
  `Illuminate\Database\DeadlockException` around each record's transaction.
  The transaction has already rolled back. Pass the exception to `report()`,
  so the host's log has it, and reject the record with reason **`invalid`**.
- **Never send the database's message to the phone.** It can name tables,
  columns or another person's values. The reason is the whole answer.
- Carry on with the next record. The response is 200 with the rest
  acknowledged.
- Only those two. Any other exception is a bug in the server's code (a hook
  that throws, a type error) and still fails the request, now with a bare 500
  (follow-up, item 4). Fixing the server unblocks every phone, whereas a bad
  record would never fix itself.
- **A deadlock is not always a `QueryException`.** The row write runs at
  transaction level 2: the record's transaction in `applyPushedRecord()`, then
  `Syncable::writeSynced()`'s around the write. At a level above 1, Laravel's
  `ManagesTransactions::handleTransactionException()` rolls back and throws
  `Illuminate\Database\DeadlockException`, which extends `PDOException`, not
  `QueryException`. A deadlock is rejected like any other database error,
  and the row is offered again on the next run. A lost connection mostly
  escapes as a `PDOException` (Laravel's rollback on the dead connection
  throws it, not a `QueryException`), so the request answers 500 and the
  whole batch is offered again. Nothing is lost either way.

The three reasons become named constants on `SyncServer`, each said in one
place:

| Constant | Value | When |
| --- | --- | --- |
| `REJECTED_NOT_FOUND` | `not_found` | the id is someone else's row (unchanged) |
| `REJECTED_REFUSED` | `refused` | `acceptsSyncPush()` said no |
| `REJECTED_INVALID` | `invalid` | the database refused the write |

On the client nothing changes in code: a rejected row stays dirty, is offered
once per run, and fires `SyncRecordRejected` with its reason. Correct that
event's docblock, which says the only reason is an id the user doesn't own.

### 3. Pull: one record at a time (added here; kept by Aaron, 16 December)

Not in the three items agreed on 4 December, but it is the same promise from
the other side. The phone's own SQLite has unique indexes on synced tables
(curaprogram's `database/migrations/mobile`: `daily_records (enrolment_id, date)`,
`schedule_times (schedule_id, section)` and `week_plans (enrolment_id, starts_on)`).
A pulled row that clashes with a local row under another id throws inside
`SyncClient::applyPage()`, the page rolls back, the cursor never moves, and
every run fails on the same page. Cura's calculated ids make a clash unlikely
(days, schedules, schedule times, module settings and the entries a template
makes all have a `StableId`, the converted legacy rows too), so this is a
guard, not a known fault.

- In `applyPage()`, write each row inside its own savepoint (a nested
  `transaction()`), so one refusal does not undo the others.
- A failed page leaves the connection at the transaction level it started
  at: `applyPage()` reads `transactionLevel()` first and, on any `Throwable`,
  rolls back to it before rethrowing (follow-up, item 2).
- A row the local database refuses with an integrity-constraint error
  (SQLSTATE class 23: unique, primary key, not null, check, foreign key, a
  trigger's `RAISE()`) is skipped. The page still commits and the cursor
  still advances. Every other database error (a full disk, an I/O fault, a
  schema fault, a locked database) is not a refusal: it fails the page,
  nothing of it is written, the cursor stays, and the next run offers it
  again. Fire a new event,
  **`SyncRecordNotApplied`** (`type`, `id`, the exception), after the page
  commits, so the host can log it.
- The skipped row is not fetched again until it changes on the server. That
  is the price of never blocking. The event is how a host notices.
- `SyncReport` gains `notApplied` (a count), after the existing three
  arguments with a default of 0, so existing callers are unchanged.

### 4. A server-only owner column on child tables

No change to the package's code. The package already allows it:

- Push sends only the type's `fields`, plus `id` and `deleted`
  (`SyncClient::push()`). The owner column is never in `fields`.
- Pull keeps only the columns the local table has (`SyncClient::applyPage()`),
  so the server's `user_id` is dropped on the phone.
- On the server, a new pushed row gets the owner from the token
  (`SyncServer::applyPushedRecord()`). Rows the host creates on the server
  must set it themselves. That is the host's job (in Cura, core fills it from
  the parent), and the package does not check it.

What changes is that this becomes a documented, tested arrangement:

- `.ai/rules/sync.md`, *Registering models*: a `user` type's owner column must
  exist on the server's table. It need not exist on the client's. For a table
  that reaches its owner through a parent, give it the owner column on the
  server only, fill it on every server-side create, and index it with
  `sync_seq`. Separately, a type needs `acceptsSyncPush()` for **every**
  column that points at another owned row, whether or not the table has its
  own owner column (a day pointing at an enrolment as much as an entry
  pointing at a day); it answers false for a missing row and never throws.
- The open question about a pluggable owner query is answered: no. A
  server-only owner column keeps pulls one indexed query, where a query hook
  would join up to three tables deep on every pull and scan the whole table on
  a first one.

### 5. The rules document

Update `.ai/rules/sync.md`:

- *Push*, step 3: the three rejection reasons, the hook, and that a database
  error rejects one record instead of failing the request.
- *Pull*, step 3: a row the local database refuses is skipped and announced.
- *Registering models*: the owner column as above.
- *Testing*: the new scenarios.
- *Open questions*: the owner-query question settled as in part 4.

## Rules

- **ITP must not need a single edit.** Every existing test passes unchanged;
  that is the proof. Do not rewrite an existing test to make it pass. (Checked
  on 16 December 2026: itp-core, itp-server, itp-app and itpmobile override no
  sync hook and listen to no sync event, so a new method and new reasons
  touch nothing of theirs.) ITP's behaviour does change once it takes this
  commit: a record its database refuses is rejected and the sync goes on,
  where today the sync stops. ITP listens to no rejection event, so such a
  record is only seen in the server's log. An ITP phone also now skips a
  pulled row its own database refuses with an integrity-constraint error,
  seen only through `SyncRecordNotApplied`, which ITP does not listen to.
- **The existing tests' setup stays as it is.** Register the new fixture types
  inside the new tests (`TestCase::setUpChildTypes()`, called from their
  `beforeEach`), not in `TestCase::defineEnvironment()`, so the old tests run
  against exactly the types they ran against before.
- No new dependency.
- One commit. The package has no version tags; consumers pick the change up
  deliberately. Do not update any consumer here.
- Every number is a named constant; every reason is a constant.

## Tests to add

In the scenario style (`tests/SyncScenariosTest.php`): SQLite as the server and
as two phones, in one process, through the real endpoints. Over both key kinds
where the existing scenarios are.

A fixture pair for this: **`Notebook`** (two-way, owner `user_id` on both sides)
and **`Page`** (two-way, a `notebook_id` and a body, with `user_id` **on the
server's table only**). Its `acceptsSyncPush()` takes a page only if its
notebook, trashed or not, belongs to the user. The server-only column needs
its own fixture migration that runs only on the `server` connection.

**The hook**

- A phone pushes a new page into another user's notebook: rejected `refused`,
  no row on the server, `SyncRecordRejected` fires with `refused`, the page
  stays dirty on the phone.
- A phone pushes a page whose notebook does not exist on the server:
  rejected `refused`, the same reason, so a push cannot tell the two apart.
  The fixture's hook answers false and does not throw.
- A phone moves its own page onto another user's notebook: rejected
  `refused`, the server's whole row and the change counter unchanged.
- The same for a tombstone (the user's own page, moved onto another user's
  notebook and deleted), a restore (the user's tombstoned page, moved and
  restored) and a new tombstone (a new page in another user's notebook,
  deleted before it was ever pushed): each rejected `refused`, the server's
  row as it was (or none), the counter unchanged.
- A phone pushes a page into its own notebook, both new in the same run:
  accepted (parents are pushed first, so the notebook is there).
- A model without an override accepts everything (the existing scenarios
  already prove this; no new test needed).

**One record at a time, push**

- In one batch of three, the middle record breaks a database constraint:
  the other two are acknowledged and clean, the middle one is rejected
  `invalid` and stays dirty, the run goes on to pull, and `report()` received
  the exception.
- The response for that record carries `invalid` and nothing of the
  database's message.
- A `DeadlockException` thrown during one record's row write (a model event
  inside `writeSynced()`'s transaction throwing a deadlock, which Laravel
  turns into a `DeadlockException`): that record is rejected `invalid` and
  reported, the rest are acknowledged.
- An exception that is neither, thrown from the host's code (a model event
  here), still fails the request with 500 and changes nothing on the phone.
- With `app.debug` on and a planted message, the push and pull endpoints
  answer a bare 500 whose body does not contain it, and report the
  exception; validation and authentication answer as before
  (`tests/ServerErrorsTest.php`).

**One record at a time, pull**

- A pulled page clashes with a local row on a unique index: the other rows on
  the page are written, the cursor advances past it, `SyncRecordNotApplied`
  fires once for it, and the next run does not fetch it again.
- A trigger raising a database error that is not a constraint (`json_extract`
  on bad JSON) on one row: `run()` throws `QueryException`, no row of the page
  is written, the cursor is unchanged, `SyncRecordNotApplied` does not fire.
  With the trigger dropped, the next run writes all three.
- A full disk (`PRAGMA max_page_count`, on a file database) fails a page:
  afterwards `transactionLevel()` is 0, and a row written on that connection
  in a transaction is visible from a second connection.

**The server-only owner column**

- A page created on a phone arrives on the server with the token's
  `user_id`, and the phone's table still has no `user_id` column.
- A page created on the server (with its `user_id` set there) is pulled by
  its owner's phone and not by another user's.
- A page edited on the server reaches both of its owner's phones; a page
  deleted on a phone crosses to the other phone as a tombstone.
- A pushed `user_id` on a page is ignored (it is not in `fields`, and the
  phone has no such column; push one by hand in the request).

Built as `tests/RefusalsTest.php` (the hook, push and pull one at a time) and
`tests/ChildTypesTest.php` (the server-only owner column), with the fixtures
`Notebook`, `Page` and `tests/Fixtures/child-migrations/`, registered by
`TestCase::setUpChildTypes()`.

## Follow-up after review

Fable reviewed `51da3c2` and found two faults in `SyncClient::applyPage()`.
Built in one more commit, with this file and `.ai/rules/sync.md`:

1. **A pull skipped too much.** It skipped a row for good on any
   `QueryException`, so a fault on the phone (a full disk, an I/O error, a
   schema fault) made rows go missing for good. It now skips only an
   integrity-constraint error (`errorInfo[0]` starting `23`,
   `SyncClient::INTEGRITY_CONSTRAINT_CLASS`) and rethrows every other.
2. **A failed page could leave the connection unable to commit.** On a full
   disk SQLite ends the whole transaction itself; Laravel's rollback to the
   row's savepoint then fails with "no such savepoint" and its count of open
   transactions stays at 2, so no later write on that connection commits.
   `applyPage()` now reads `transactionLevel()` before the page, and on any
   `Throwable` calls `rollBack()` to that level and rethrows.
3. **Hook tests:** a refused tombstone, a refused restore and a refused new
   tombstone; the move test compares the whole row and the change counter.
4. **The 500 body.** `PushController` and `PullController` wrap only the call
   to `push()` / `pull()`: on any `Throwable` they `report()` it and answer a
   bare 500, no message and no trace, whatever `app.debug` says
   (`Http\Controllers\ServerError`). With `APP_DEBUG` on, the database's words
   used to reach the phone inside `SyncFailed`'s previous exception.

Every new test was run without its fix and failed.

## Done when

All of the above pass, the existing suite is untouched and green, Pint is
clean, and the report (the builder's reply to Aaron) says so with counts.

## Not in this work, but note it in the report

- **A rejected record never goes away.** It stays dirty on the phone, is
  offered once per run, and while it is dirty the server's version of that
  row is not pulled over it. That is right for a record a phone should never
  have sent, and harmless for a deadlock (the next run succeeds). For a
  record that is permanently `invalid`, the phone and the server stay apart
  on that one row, and **the server reports the same error on every run from
  that phone** until something discards the record. A later change could let
  the host discard the local change on a given reason (mark it clean and
  fetch the server's row). Say whether you would, and how. Do not build it.
- **A row whose owner changes on the server** (Cura's `MoveOrderToAccount`,
  moving an enrolment to another account) is pulled by the new owner once it
  is stamped again, but the old owner's phone never learns it has gone: its
  pulls no longer include the row, tombstone or not. Say what that would take.
  It is rare (an order moved between accounts, usually before any phone is
  used) and the host's to handle.
- A server-side check that every created row of a `user` type has its owner
  set. Considered and left out: a row the host forgets to own is never pulled
  by anyone, which a host's own test catches, and a guard in `performInsert`
  risks ITP's tests.
