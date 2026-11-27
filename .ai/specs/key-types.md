# Let a synced type choose its key: ULID or UUID

Written 27 November 2026 by Claude from a conversation with Aaron, for
whoever builds: Polyscope. This settles the first open question at the end
of `.ai/rules/sync.md` ("Fit with the Cura program … string-key type").

## Why

This package is meant to be universal: ITP uses it now, and the Cura
program and the reader app are meant to. But it insists on ULID keys, and
the Numinous world is built on UUIDs for a reason that cannot be given up:

- The Cura program gives template-created rows a **calculated** id, a UUIDv5
  of their natural key (a day is the UUIDv5 of its enrolment and date). A
  phone and the server that each create the same day offline arrive at the
  same id, so the sync is an update and never a duplicate row. A ULID cannot
  be calculated this way. See `.ai/specs/daily-records.md` in the
  curaprogram repo, section *Mobile readiness*, and `StableId` in
  numinous/core.
- Eight Cura tables already exist with UUID keys.

For syncing itself neither kind is better. A key has to be made on the
device without asking the server, be unique, and never change. Both do that.
So the package should stop caring which one a host uses.

**Decision:** ITP keeps ULIDs and changes nothing. Numinous keeps UUIDs. The
package accepts either, chosen per synced type, with ULID as the default.

## What changes

The package insists on ULIDs in exactly three places:

1. `SyncServiceProvider::registerBlueprintMacro()`: `$this->ulid('id')`.
2. `Concerns\Syncable`: `use HasUlids`.
3. `PushController`: the `'ulid'` validation rule on `records.*.id`.

Nothing else depends on the key's form. Ordering by key in `SyncableScope`
and `SyncClient` is only a stable tie-break and works for any string.

### 1. The registry

Each entry in `sync.models` may carry `'key' => 'ulid' | 'uuid'`. Missing
means `'ulid'`, so every existing configuration is unchanged. Any other value
throws when the registry is built, as an unknown scope does.

### 2. The trait

`Syncable` no longer pulls in `HasUlids`. It generates the key itself,
according to the type's registered `key`:

- `ulid`: exactly what `HasUlids` produces today.
- `uuid`: what Laravel's `HasUuids` produces in the installed version (a
  time-ordered UUID). Read the installed framework's traits before writing
  this; do not assume.

In both cases a key the host has already set is never replaced. That is what
lets the Cura program put a calculated UUIDv5 on a row before saving it.

The docblock's instruction changes to: use `Syncable` instead of
`SoftDeletes`, `HasUlids` and `HasUuids`, never alongside them.

### 3. The Blueprint macros

- `$table->syncable()` is unchanged: a ULID key, the sync columns, soft
  deletes.
- `$table->syncable('uuid')`: the same with a UUID key.
- **New: `$table->syncableColumns()`**, for a table that already exists with
  its own key. It adds only `sync_seq`, `sync_dirty` and `sync_rev`, and adds
  `deleted_at` only if the table lacks it. The Cura tables need this: they
  are already there, with UUID keys and soft deletes. Identical on MySQL and
  SQLite, as the existing macro is.

### 4. Push validation

`records.*.id` is validated as a ULID or a UUID according to the pushed
type's `key`. A UUID sent to a ULID type, or the reverse, is rejected as a
malformed id is today.

### 5. The spec

Update `.ai/rules/sync.md`: the `Syncable` line, the schema table (`id` is a
ULID or UUID primary key), the new macro, and the open question, which
becomes: key type is settled; what remains for the Cura program is replacing
its planned `updated_at` ordering and outbox with this package's change
numbers. Leave that second part open. It is not this work.

## Rules

- **ITP must not need a single edit.** Every existing test passes unchanged.
  That is the proof. Do not rewrite an existing test to make it pass.
- No new dependency.
- One commit. The package has no version tags; consumers pick the change up
  deliberately (platform.md, section 1). Do not update any consumer here.

## Tests to add

- The scenario suite (`SyncScenariosTest`) runs once for each key kind, as a
  dataset, over the same scenarios.
- A UUID type generates a valid UUID, and keeps a key set by the host.
- **The reason this exists:** two clients each create a row with the same
  calculated UUIDv5 while offline and push it. The server ends with one row,
  the later write wins by the package's normal rule, and neither client ends
  with a duplicate.
- Push validation accepts and rejects by the type's `key`.
- `syncableColumns()` on a table that already has a UUID key and
  `deleted_at` adds the three columns and nothing else, on both databases.
- An unknown `key` throws when the registry is built.

## Done when

All of the above pass, the existing suite is untouched and green, and the
report says so with counts.

## Not in this work, but note it in the report

A pull-only type whose rows keep a server-assigned integer key. In Numinous
`users` has integer ids, and a signed-in phone will need to pull its own
user row, as ITP's `users` type does with a ULID. Say what supporting that
would take (no key generation, pushes always rejected for such a type), and
whether you would add it as `'key' => 'integer'`. Do not build it.
