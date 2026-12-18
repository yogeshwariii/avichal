# Avichal AI

A Drupal 11 site that helps a person set goals, plan their days, get reminders,
learn with an AI mentor, and stay accountable.

All custom code is in `web/modules/custom/avichal`.

## Docs

- `docs/roadmap.md`: phases and what each one has built
- `docs/architecture.md`: services, background work and security rules
- `docs/database-design.md`: tables
- `docs/environment-and-setup.md`: how to set up a local copy

## Quick start

```bash
composer install
# Create a MySQL database, then:
vendor/bin/drush site:install standard --db-url=mysql://USER:PASS@127.0.0.1/DBNAME
vendor/bin/drush en avichal -y
```

Secrets such as `settings.php`, the Claude API key and uploaded evidence files
are not in this repository. Each developer makes their own.
