The normal install works again, `pdo_mysql` is loaded, and the app now runs on MariaDB with all your data copied over.

## 1. The exact error and the cause

The script sends apt's output to `/dev/null`, so you only saw "attempt N failed". The real error is:

```
E: Repository 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu noble InRelease'
   changed its 'Label' value from 'PPA for PHP' to 'PPA for PHP (deprecated)'
...
Err: .../pool/main/p/php8.4/php8.4-mysql_8.4.24-1+ubuntu24.04.1+deb.sury.org+1_amd64.deb
  404  Not Found
```

- **Which server:** the ondrej/php PPA. The Ubuntu servers were fine.
- **DNS and connection:** both work. curl got HTTP 200, and the signing key and repository entry are correct.
- **Package name:** correct for Ubuntu 24.04.
- **Real cause:** on Nov 20 the PPA changed its Label to "deprecated". apt refuses that kind of change unless told to accept it, so it kept its old package list. That list still pointed to `8.4.24`, which the PPA no longer has, hence the 404. No amount of waiting would have fixed it.

## 2. The fix
- I ran `apt-get update --allow-releaseinfo-change-label`, which accepts only the new Label and nothing else, then installed `php8.4-mysql`.
- This also moved your other PHP 8.4 packages from 8.4.24 to 8.4.28. That's a patch update within 8.4, and nothing was removed.
- No source build was needed.
- `.devcontainer/install-php-mysql.sh` now accepts the Label change, re-runs `apt-get update` on every attempt, and prints apt's real error lines when an attempt fails.

The PPA now calls itself deprecated, so it may stop getting updates or disappear at some point. If that happens, future rebuilds will fail in this script, and the error will now show up.

## 3. `php -m`
`mysqlnd`, `pdo_mysql`, `mysqli` and `pdo_sqlite` are all loaded.

## 4. SQLite to MySQL switch
- **Backup:** `.env` and a copy of the SQLite database are in `/workspaces/.premiersky-backup-20261204/`. The original `database.sqlite` is still in place.
- **Migrations:** one migration failed on MariaDB. The automatic name for the photos table's foreign key is 68 characters, and MariaDB allows at most 64. I gave it a short explicit name in `database/migrations/2026_11_11_120000_create_aircraft_speed_reference_photos_table.php`. This doesn't affect the existing database. All 35 migrations now run on MariaDB.
- **Data:** I copied all 21 tables, and every row count matches SQLite (for example 4,973 airports, 1,383 tails, 2 users and your passkey).
- **`.env`:** now `DB_CONNECTION=mariadb`, and the SQLite `DB_URL` line is gone. `php artisan db:show` reports MariaDB 10.6.28 with 22 tables.
- **Tests:** all 149 pass. They still run on in-memory SQLite because of `phpunit.xml`.

Nothing is committed yet. Next, I can either make the tests run on a MariaDB test database or commit this as it stands. Which would you like?
