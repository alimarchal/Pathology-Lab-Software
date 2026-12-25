# Running on MariaDB

PostgreSQL is the main database. MariaDB 10.11 or newer works too, with the same application code, the same rules and the same tests. MySQL is not supported (the schema uses MariaDB's `uuid` type and invisible columns).

## Install

```sql
CREATE DATABASE pathlab CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin;
```

`.env`:

```ini
DB_CONNECTION=mariadb
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=pathlab
DB_USERNAME=lab
DB_PASSWORD=...
```

```bash
php artisan migrate --seed      # an empty database; add :fresh to wipe it first
```

If the installation stops half way, run `php artisan db:wipe` and start again.

The browser installer sets up PostgreSQL only. On MariaDB write `.env` by hand as above.

Server settings that matter: `innodb_buffer_pool_size` of 1 GB or more for a working lab (XAMPP ships 16 MB, which is slow), and with binary logging on, `log_bin_trust_function_creators = 1` while installing, or a user with `SUPER`, because the schema has triggers.

For countries with summer time, load the zone names once (`mariadb-tzinfo-to-sql /usr/share/zoneinfo | mariadb mysql`). Without them the application uses today's offset of the lab's zone for every date, which is exact for Pakistan and other zones without summer time.

## How it works

| Part | Where |
|---|---|
| The schema, written from the PostgreSQL migrations | `database/schema/mariadb-schema.sql` (`migrate` loads it into an empty database) |
| Columns that may be empty, for the order of lists | `database/schema/mariadb-nullable.php` |
| Triggers, written by hand | `database/schema/mariadb-triggers.sql` |
| Translation of the application's SQL | `App\Support\Database\MariaDb\SqlTranslator` |
| Rows typed like PostgreSQL's (booleans, `+00` on moments) | `App\Support\Database\MariaDb\Statement` |
| The few places that must know the engine | `App\Support\Database\Engine::isMariaDb()` |

After adding a migration, renew the schema from a PostgreSQL database that is migrated but **not** seeded, and commit the file:

```bash
php artisan db:mariadb-schema
```

A new trigger goes into the migration and into `mariadb-triggers.sql`.

An installation that already runs on MariaDB does not get later migrations automatically: they are PostgreSQL SQL. Each one needs a MariaDB branch (`Engine::isMariaDb()`), or a new installation.

## Differences

- `audit_logs` and `stock_movements` are ordinary tables, not yearly partitions. The partition commands say so and do nothing.
- Patient search finds parts of a name but does not forgive spelling mistakes (that is PostgreSQL's `pg_trgm`).
- Names sort in dictionary order; other text (codes, numbers) by character, so capital letters come before small ones.
- Named locks (`GET_LOCK`) stand in for PostgreSQL's advisory locks and end with the transaction.
- `lab:backup` uses `mariadb-dump` and `mariadb` (`LAB_MARIADB_BIN_DIR` when they are not in the PATH). A backup restores only into the engine it was made on. There is no tool to move data from one engine to the other.
- `lab:load-seed` (load testing) needs PostgreSQL.

## Tests

```bash
DB_CONNECTION=mariadb DB_PORT=3306 DB_DATABASE=pathlab_test DB_USERNAME=root DB_PASSWORD= php artisan test
```
