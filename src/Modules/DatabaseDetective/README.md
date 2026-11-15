# DatabaseDetective

Table-level database health that no PHP error surfaces. Detection only —
Ravnsight never repairs, cleans or optimises the database.

- `db.table_crashed` (critical): runs `CHECK TABLE ... QUICK` against MyISAM
  tables only (InnoDB does not crash the same way) and reports any MySQL marks
  not-OK. Context: `tables[]`.
- `db.table_growth` (warning): snapshots per-table size from
  `information_schema` daily; flags the single worst table that grew fast since
  the last snapshot (≥250 MB), else the largest table over 1 GB. Context:
  `bytes`, `grew_bytes`.
- `db.orphan_data` (warning): counts orphaned `postmeta` rows (parent post
  gone) over 20 000. Context: `orphans`.

Cost: heavy queries — throttled to once a day (`ravndet_db_checked` transient),
never during a cron run. Snapshot lives in `ravndet_db_table_sizes`.
