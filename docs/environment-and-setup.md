# Environment report and setup

Inspected 2026-12-16 on Ubuntu 26.04 (WSL2).

## Environment

| Item | Found | Status |
|---|---|---|
| PHP CLI / Apache module | 8.5.4 / 8.5 | OK. All Composer platform requirements pass |
| PHP extensions | pdo_mysql, gd, curl, mbstring, openssl, intl, opcache, sodium | OK. APCu is absent (optional, improves caching) |
| PHP web limits | memory 128M, execution 30 s, upload 2M | Enough for now. Raise the upload limit in Phase 4 if evidence files need it |
| Composer | 2.9.5 | OK |
| MySQL | 8.4.13, running on 127.0.0.1 | OK. Database and user `avichal` created |
| Apache | Running, `mod_rewrite` on, `AllowOverride All` | OK. Virtual host `avichal.localhost` enabled |
| Cron service | Running, no crontab for this user | Needed from Phase 2 |
| Other Drupal sites | `biginners-mind` (11.4.10), `project-management-system` (11.4.5) | Not modified |

`/var/www/html/avichal` did not exist before this task.

## Project status

| Item | Status |
|---|---|
| Codebase | `drupal/recommended-project`, Drupal core **11.5.1**, web root `web/` |
| Added package | `drush/drush` 13.8.1. Drush 13 must be installed inside each project |
| Security | `composer/installers` updated 2.3.0 to 2.4.0 to fix GHSA-cq4x-wmwc-7frq. `composer audit` is clean |
| Version limit | Composer constraints are `^11.5`, so updates cannot move the project to Drupal 12 |
| Drupal site | Installed 2026-12-16 with the Standard profile at <http://avichal.localhost> |
| Custom module | `avichal` enabled, with the tables of Phases 1 to 3 |
| Development tools | `drupal/core-dev` (PHPUnit, PHPCS, PHPStan), development only |
| Git repository | Not created |

## Setup steps

All five steps were completed on 2026-12-16. They are kept here for setting up
another machine.

### 1. Create the database

Run `sudo mysql`, then, with your own password:

```sql
CREATE DATABASE avichal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'avichal'@'localhost' IDENTIFIED BY 'choose-a-strong-password';
GRANT ALL PRIVILEGES ON avichal.* TO 'avichal'@'localhost';
```

### 2. Add a virtual host

By default Apache serves everything under `/var/www/html`, so files such as
`http://localhost/avichal/composer.json` are readable in a browser. This
configuration exposes only `web/` and does not affect other projects.

Create `/etc/apache2/sites-available/avichal.conf`:

```apache
<VirtualHost *:80>
  ServerName avichal.localhost
  DocumentRoot /var/www/html/avichal/web
  php_admin_value pcre.jit 0
  ErrorLog ${APACHE_LOG_DIR}/avichal-error.log
  CustomLog ${APACHE_LOG_DIR}/avichal-access.log combined
</VirtualHost>

<Directory /var/www/html/avichal>
  Require all denied
</Directory>
<Directory /var/www/html/avichal/web>
  Options -Indexes +FollowSymLinks
  AllowOverride All
  Require all granted
</Directory>
```

```bash
sudo a2ensite avichal
sudo apache2ctl configtest && sudo systemctl reload apache2
```

`pcre.jit` is off because Ubuntu's Apache service blocks executable memory
(`MemoryDenyWriteExecute`). Otherwise PHP prints a warning that breaks the
Drupal installer.

Browsers treat `*.localhost` as a secure address, so push notifications can be
developed without HTTPS. Production needs HTTPS.

### 3. Prepare writable paths

```bash
cd /var/www/html/avichal
cp web/sites/default/default.settings.php web/sites/default/settings.php
mkdir -p web/sites/default/files private config/sync
sudo chgrp www-data web/sites/default/settings.php web/sites/default/files private
chmod 664 web/sites/default/settings.php
chmod 2775 web/sites/default/files
chmod 2770 private
```

### 4. Install Drupal

Open <http://avichal.localhost/core/install.php>. Choose English, the Standard
profile and the database from step 1. Using the browser keeps the password out
of your shell history.

### 5. Finish `settings.php`

Drupal makes this file read-only after installation. Unlock it with
`chmod u+w web/sites/default/settings.php`, then add these lines at the end:

```php
$settings['trusted_host_patterns'] = ['^avichal\.localhost$'];
$settings['file_private_path'] = '../private';
$settings['config_sync_directory'] = '../config/sync';
```

Then protect the file and check the result:

```bash
chmod 440 web/sites/default/settings.php
vendor/bin/drush cache:rebuild
vendor/bin/drush status
vendor/bin/drush core:requirements
```

Expected: `status` shows the database as connected and Drupal bootstrap as
successful. The installer already sets the recommended transaction isolation
level. Visitors get 403 on the home page because Drupal's default is an
admin-only welcome page; step 6 replaces it.

### 6. Enable Avichal

```bash
vendor/bin/drush pm:install avichal -y
vendor/bin/drush theme:enable olivero
vendor/bin/drush config:set system.theme default olivero -y
vendor/bin/drush config:set system.site page.front /home -y
```

### 7. Set up reminders

Create signing keys once per site:

```bash
vendor/bin/drush php:eval 'print_r(Minishlink\WebPush\VAPID::createVapidKeys());'
```

Add them to `settings.php` (unlock and lock it as in step 5). The subject is a
contact address, as `https:` or `mailto:`:

```php
$settings['avichal_vapid'] = [
  'subject' => 'https://avichal.localhost',
  'publicKey' => '...',
  'privateKey' => '...',
];
```

Run Drupal cron every five minutes. Open `crontab -e` and add this line. To stop
it, delete the line again:

```cron
*/5 * * * * cd /var/www/html/avichal && vendor/bin/drush cron -q
```

### 8. Turn on the AI mentor (optional, costs money)

1. In the [Claude Console](https://platform.claude.com), add credit, set a
   monthly spending limit and create an API key.
2. Save the key in a file that only you can read. In the editor, write one line:
   `ANTHROPIC_API_KEY=` followed by the key.

   ```bash
   mkdir -p -m 700 ~/.config/avichal
   (umask 077; touch ~/.config/avichal/env)
   nano ~/.config/avichal/env
   ```

3. Open `crontab -e` and add this line. To stop it, delete the line again:

   ```cron
   * * * * * cd /var/www/html/avichal && set -a && . $HOME/.config/avichal/env && set +a && flock -n /tmp/avichal-ai.lock vendor/bin/drush queue:run avichal_ai --time-limit=50 --lease-time=600 -q
   ```

4. Turn on the AI mentor at `/admin/config/people/avichal`. Problems with the key
   or credit are shown at `/admin/reports/status`.

## Checking the code

```bash
vendor/bin/phpcs --standard=Drupal,DrupalPractice --extensions=php,install,yml,css,twig web/modules/custom/avichal
vendor/bin/phpstan analyse web/modules/custom/avichal --level=5
```

Tests create temporary tables with a `test` prefix and remove them afterwards.
Start a test server in one terminal:

```bash
cd /var/www/html/avichal/web && php -S 127.0.0.1:8899 .ht.router.php
```

Then run the tests in another. Type the database password when asked; if it
contains symbols, they must be URL-encoded (`#` becomes `%23`):

```bash
cd /var/www/html/avichal
read -rsp 'Database password: ' DBPASS
export SIMPLETEST_DB="mysql://avichal:$DBPASS@localhost/avichal"
export SIMPLETEST_BASE_URL=http://127.0.0.1:8899
vendor/bin/phpunit -c web/core/phpunit.xml.dist --testdox web/modules/custom/avichal/tests
```

### Needed later

| Phase | Item |
|---|---|
| 3 | Claude API key and API credit (step 8) |
| 6 | Production host with HTTPS, exported site configuration |
