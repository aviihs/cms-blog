# CMS Blog (WordPress + Docker)

A WordPress blog running on Docker with MariaDB.

## Stack
- WordPress (`wordpress:php8.3-apache`)
- MariaDB 11.4
- Theme: **Ipsum**
- Plugin: **Rank Math SEO**

## Run locally
1. Edit the passwords in `docker-compose.yml` (`CHANGE_THIS_DB_PASSWORD`, `CHANGE_THIS_ROOT_PASSWORD`).
2. Start the containers:
   ```bash
   docker compose up -d
   ```
3. Open http://localhost:8080 and finish the WordPress setup.

## Repo layout
- `docker-compose.yml` – services (WordPress + MariaDB)
- `wp-data/wp-content/` – themes, plugins and uploads

Not committed: `db-data/` (database files), WordPress core files and `wp-config.php` (contains secret keys).
