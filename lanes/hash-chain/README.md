# Hash-chain database reference

`hash-chain-storage-v1` is a zero-paid PHP reference for
`particle-academy/fancy-hash-chain`. It uses the selected retained candidate,
never a released substitute. The migration requests independent approval; it
does not approve, benchmark, run or certify anything.

After approval, install the exact candidate and run the reference:

```sh
php artisan lab:install-candidate fancy-hash-chain <commit>
php artisan lab:run hash-chain-storage-v1 --review-policy=checks --no-learnings
php artisan lab:certify fancy-hash-chain 0.1.0 <commit> --plan
```

Set `FLABS_REPORT_LAB_ERRORS=false` and `FLABS_FILE_LEARNINGS=false` for private
validation. The final command above is read-only. A candidate without a release
version is honestly recorded as `dev-lab-candidate`; the exact commit and source
bytes remain mandatory.

The host is an independent Composer consumer with scripts and plugins disabled.
Its cache identity includes the candidate, manifest, lock and fixture bytes.
Each append and verification executes in a separate PHP process, opening its
own PDO connection. Verification receives a generator over `PDOStatement::fetch`,
not the observation array saved in the report. The recorded fetch count also
checks early termination on a failed row.

The four authored rows in `host/cases.json` have independently calculated
canonical bytes and SHA-256 values. They exercise empty objects versus lists,
numeric-looking object keys, nested properties, emoji and the exact integer
9007199254740993. Stored text is decoded as objects, preserving JSON types.
Float and strict-integer refusals must leave the stored head and row count
unchanged.

The intact chain must pass. A changed payload, removed interior row, reordered
row and changed previous hash must return the exact first problem and sequence.
Removing the newest row deliberately passes `verify`: a valid prefix cannot
prove that its suffix ever existed. A head/count retained outside the table
before modification detects that loss. The fixture does not claim that an
unkeyed hash chain proves an author's identity.

SQLite always runs on a new capture-owned file. PostgreSQL is attempted in this
order:

1. If `FLABS_HASH_CHAIN_POSTGRES_BIN` contains `initdb` and `pg_ctl`, create a
   private loopback cluster.
2. Otherwise, use the explicit maintenance transport to create one database
   named `flabs_hash_chain_<16 random hex digits>`. Credentials come from
   `FLABS_HASH_CHAIN_POSTGRES_HOST`, `PORT`, `USERNAME` and `PASSWORD`, with the
   corresponding process `DB_*` values as fallbacks. The maintenance connection
   names `postgres`, never the application database.
3. If neither route is available, the report says PostgreSQL was **not covered**
   and retains the reason. A failed create is never retried.

Every PostgreSQL worker binds its public job to the exact name retained privately
by its creator, then checks `current_database()` before any write. The factory
drops only a database it actually created, reads back its absence, and never
terminates other sessions. Failed cleanup makes the run red and preserves the
exact database name for inspection. No DSN, password or transport is saved in
job files, reports or logs; workers receive it through stdin. The application
continues using its existing database connection.

PostgreSQL covers `text`, `json` and `jsonb`. Text and json must retain the
original representation. Jsonb may reorder properties and normalize spacing;
the report demonstrates that change while decoded, canonicalized values still
verify. This is not permission to hash PostgreSQL's rendered jsonb text directly.

All time, polling and byte bounds live in `lab.hash_chain` and have
`FLABS_HASH_CHAIN_*` environment overrides. Existing capture files are preserved,
never replaced by a retry. Settlement rechecks the saved matrix, Composer lock,
installed metadata and loaded candidate source before awarding the package's
exact commit any credit. Model lanes, incomplete receipts and non-zero exits
earn none.

`scripts/hash-chain-controls.php` proves the checker using independent package
copies, an unchanged control, and eight planted defects: missing sequence/link/
payload checks, eager stream materialization, lost empty-object or large-integer
types, and removed float/strict-integer refusals. It uses SQLite only; the normal
native matrix covers PostgreSQL separately. Mutated copies never enter the
candidate registry or certification history. Their expected byte maps are local
to the diagnostic, so a provenance refusal alone cannot count as a detected
behavioral defect.

```sh
php scripts/hash-chain-controls.php <verified-host> <capture-job.json> <new-output-directory>
```
