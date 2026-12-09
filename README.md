# CMS Blog: Headless WordPress + Docker

Headless WordPress CMS for my portfolio blog. WordPress manages the content and a separate
Next.js site renders it at `https://bhusalshiva.com.np/blog`.

- **CMS (admin + GraphQL):** `https://cms.shiva69.com.np` (noindex, not public-facing)
- **GraphQL endpoint:** `https://cms.shiva69.com.np/graphql`
- **Public blog:** `https://bhusalshiva.com.np/blog` (Next.js on Vercel)

## Stack

| Piece | Role |
|---|---|
| WordPress (`wordpress:php8.3-apache`) | Content management |
| MariaDB 11.4 | Database |
| WPGraphQL | GraphQL API |
| Advanced Custom Fields + WPGraphQL for ACF | Custom post fields |
| Rank Math SEO | SEO editing, exposed to the frontend through GraphQL |
| `mu-plugins/headless-cms.php` | Headless glue: ACF fields, `seo`/`readingTime`/`frontendUrl`/`headlessSite`, noindex, preview + revalidate hooks |
| Docker + Cloudflare Tunnel | Self-hosted on an Ubuntu home server |

## Docs

- [HEADLESS.md](HEADLESS.md): how the CMS is set up, the content model, GraphQL queries, SEO rules and operations
- [NEXTJS-INTEGRATION-PROMPT.md](NEXTJS-INTEGRATION-PROMPT.md): full spec for building the `/blog` section in the Next.js portfolio

## Run locally

1. Replace the placeholder passwords in `docker-compose.yml` (`CHANGE_THIS_DB_PASSWORD`, `CHANGE_THIS_ROOT_PASSWORD`).
2. Start the containers:
   ```bash
   docker compose up -d
   ```
3. Open http://localhost:8080 and finish the WordPress setup, then activate the plugins.

## Repo layout

```
docker-compose.yml          WordPress + MariaDB services
wp-data/wp-content/
  mu-plugins/               headless-cms.php (always loaded)
  plugins/                  WPGraphQL, ACF, WPGraphQL for ACF, Rank Math
  themes/ipsum/             theme (only used by wp-admin; the public site is Next.js)
  uploads/                  media
```

**Not committed:** `db-data/` (database files), WordPress core (it comes from the Docker image),
`wp-config.php` (contains secret keys) and `.env` files.
