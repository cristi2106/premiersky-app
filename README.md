# premiersky-app

## MySQL in the Codespace

Development uses **MariaDB 10.6**, the same as production on Hostico. It runs
in Docker as the container `premiersky-mysql`, on `127.0.0.1:3306`.

- The data is kept in `/workspaces/.premiersky-mysql`, which survives
  Codespace rebuilds.
- The database name, user and passwords are only in `my-app/.env`
  (`DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_ROOT_PASSWORD`), never in
  git. See `my-app/.env.example`.
- On every rebuild, `.devcontainer/install-php-mysql.sh` installs PHP's MySQL
  driver. On every start, `.devcontainer/start-mysql.sh` starts the database.

### Tests

`php artisan test` runs against a separate database, `premiersky_testing`
(set in `my-app/phpunit.xml`), never the real one: the tests drop and
recreate every table. `start-mysql.sh` creates it on every start. As a safety
net, `tests/TestCase.php` stops the tests if the database name doesn't end in
`_testing`. If that happens with a cached config, run
`php artisan config:clear`.

### If the app can't reach the database after a rebuild or restart

1. **Is it running?**
   ```bash
   docker ps --filter name=premiersky-mysql
   ```
   If nothing is listed, start it (safe to run any time):
   ```bash
   bash .devcontainer/start-mysql.sh
   ```
2. **Did it fail to start?** Read its log:
   ```bash
   docker logs --tail 50 premiersky-mysql
   ```
   If Docker itself isn't running yet, wait a minute after the Codespace
   starts and run the start script again.
3. **"could not find driver"** in the app or in `php artisan` means PHP's
   MySQL driver is missing (the install failed during the rebuild; the script
   prints apt's errors). Install it:
   ```bash
   bash .devcontainer/install-php-mysql.sh
   php -m | grep pdo_mysql    # should print pdo_mysql
   ```
4. **Check the connection:**
   ```bash
   cd my-app && php artisan db:show
   ```

Don't delete `/workspaces/.premiersky-mysql`: it is the database. If the
container is broken but the data folder is fine, you can recreate the
container without losing data:
```bash
docker rm -f premiersky-mysql && bash .devcontainer/start-mysql.sh
```
