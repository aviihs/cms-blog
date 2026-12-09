# Headless WordPress CMS — cms.shiva69.com.np

WordPress only manages content. The public blog is rendered by Next.js at
`https://bhusalshiva.com.np/blog/<slug>` (base path set in the mu-plugin).

## Stack

| Piece | Version | Role |
|---|---|---|
| WordPress | 7.2 (docker `wordpress:php8.3-apache`) | Admin / content |
| WPGraphQL | 2.30 | `https://cms.shiva69.com.np/graphql` |
| ACF (free) | 6.8 | Custom fields |
| WPGraphQL for ACF | 3.3 | Exposes ACF in GraphQL |
| Rank Math (free) | 1.0.284 | SEO editing in wp-admin |
| `wp-content/mu-plugins/headless-cms.php` | 1.0.0 | ACF field group, `seo`/`readingTime`/`frontendUrl`/`headlessSite` GraphQL fields, CMS noindex, preview + revalidate hooks, hardening |

## Content model (Post)

| Need | Source | GraphQL |
|---|---|---|
| Title, slug, excerpt, content | core | `title slug excerpt content` |
| Featured image / thumbnail | core (image sizes) | `featuredImage { node { sourceUrl(size: LARGE) altText mediaDetails { width height } } }` |
| Author | core | `author { node { name slug avatar { url } description } }` |
| Published / updated date | core | `date modified` (`dateGmt modifiedGmt`) |
| Categories / tags | core | `categories { nodes { name slug } } tags { nodes { name slug } }` |
| Featured post | core **Sticky** ("Stick to the top of the blog") | `isSticky` |
| Subtitle | ACF | `postDetails { subtitle }` |
| Table of contents toggle | ACF | `postDetails { showTableOfContents }` |
| Reading time | computed (ACF override) | `readingTime` |
| SEO title/description, canonical, OG/Twitter, robots, JSON-LD | Rank Math → mu-plugin | `seo { ... }` |
| Public URL | mu-plugin | `frontendUrl` |

The ACF group "Post Details" is registered in PHP (mu-plugin), so it does not appear as editable
under ACF → Field Groups. Edit the mu-plugin to change it. Add new content types (Projects, Case
Studies) only when you actually need them — tutorials etc. are categories, not post types.

## Next.js env

```env
WORDPRESS_GRAPHQL_URL=https://cms.shiva69.com.np/graphql
# only for drafts/preview (server-side only, never NEXT_PUBLIC_):
WORDPRESS_AUTH_USER=shiva_admin
WORDPRESS_APP_PASSWORD=xxxx xxxx xxxx xxxx xxxx xxxx   # Users → Profile → Application Passwords
WORDPRESS_PREVIEW_SECRET=...      # same value as HEADLESS_PREVIEW_SECRET
REVALIDATE_SECRET=...             # same value as HEADLESS_REVALIDATE_SECRET
```

Add `cms.shiva69.com.np` to `images.remotePatterns` in `next.config`.
Codegen: public introspection is on → `graphql-codegen` can point at the URL directly.

## Queries

```graphql
query PostList($first: Int = 10, $after: String, $category: String) {
  posts(first: $first, after: $after, where: { status: PUBLISH, categoryName: $category, orderby: { field: DATE, order: DESC } }) {
    pageInfo { hasNextPage endCursor }
    nodes {
      slug title excerpt date modified readingTime isSticky
      postDetails { subtitle }
      featuredImage { node { sourceUrl(size: LARGE) altText mediaDetails { width height } } }
      categories { nodes { name slug } }
      author { node { name slug avatar { url } } }
    }
  }
}

query PostBySlug($slug: ID!) {
  post(id: $slug, idType: SLUG) {
    databaseId slug title content date modified readingTime
    postDetails { subtitle showTableOfContents }
    featuredImage { node { sourceUrl altText mediaDetails { width height } } }
    author { node { name slug description avatar { url } } }
    categories { nodes { name slug } }
    tags { nodes { name slug } }
    seo {
      title description canonicalUrl robots
      openGraph { title description url type siteName locale image { url width height alt } }
      twitter { card title description image }
      article { publishedTime modifiedTime author section tags }
      jsonLd
    }
  }
}

query Taxonomies {
  categories(first: 100, where: { hideEmpty: true }) { nodes { name slug count description seo { title description canonicalUrl robots } } }
  tags(first: 100, where: { hideEmpty: true }) { nodes { name slug count } }
}

query AllSlugs($after: String) {            # sitemap.ts + generateStaticParams
  posts(first: 100, after: $after, where: { status: PUBLISH }) {
    pageInfo { hasNextPage endCursor }
    nodes { slug modified }
  }
}

query Site { headlessSite { frontendUrl blogUrl siteName alternateName description locale personName socialProfiles twitterCard defaultOgImage { url width height } } }

# preview (send Authorization: Basic base64(user:app-password))
query Preview($id: ID!) { post(id: $id, idType: DATABASE_ID, asPreview: true) { title content slug postDetails { subtitle } } }
```

Paginate with `first/after` cursors (`pageInfo.endCursor`). For numbered pages, fetch slugs once and slice.

## SEO rules

- CMS domain: every response has `X-Robots-Tag: noindex, nofollow`; CMS sitemaps are disabled.
- Frontend: use `seo.robots` (`["index","follow"]` for published posts), `seo.canonicalUrl`
  (already `https://bhusalshiva.com.np/blog/...`), `seo.jsonLd` in `<script type="application/ld+json">`.
- Public sitemap/robots: generate in Next.js (`app/sitemap.ts`, `app/robots.ts`) from `AllSlugs`.
- **Never** enable Settings → Reading → "Discourage search engines" — Rank Math would then report
  `noindex` for every post to the frontend.

## Preview & revalidation (off until the Next.js routes exist)

Add to the `wordpress` service environment in `docker-compose.yml` (then `docker compose up -d wordpress`):

```yaml
      WORDPRESS_CONFIG_EXTRA: |
        define('HEADLESS_PREVIEW_SECRET', '...');
        define('HEADLESS_REVALIDATE_URL', 'https://bhusalshiva.com.np/api/revalidate');
        define('HEADLESS_REVALIDATE_SECRET', '...');
```

- Preview button → `https://bhusalshiva.com.np/api/preview?secret=…&id=<postId>&type=post`
  → verify secret, `draftMode().enable()`, redirect to `/blog/<slug>?preview=<id>`, fetch with `asPreview: true` + app password.
- On publish/update/unpublish → `POST HEADLESS_REVALIDATE_URL` with header `x-revalidate-secret` and JSON
  `{event:"post", type, id, slug, status, previousStatus, url}` (terms: `{event:"term", taxonomy, id}`)
  → `revalidateTag('posts')` / `revalidatePath('/blog/'+slug)`.
- Baseline caching: `fetch(url, { next: { revalidate: 3600, tags: ['posts'] } })`.

## Operations

- Backups: `~/server/backups/backup-wordpress.sh` (DB + wp-content, 14-day retention).
  Schedule: `crontab -e` → `30 3 * * * /home/shiva/server/backups/backup-wordpress.sh >> /home/shiva/server/backups/backup.log 2>&1`
- Pre-headless snapshot: `~/server/backups/pre-headless-*`.
- WP-CLI (no install needed):
  `docker run --rm -it --user 33:33 --volumes-from portfolio-wordpress --network container:portfolio-wordpress --env-file <(docker inspect portfolio-wordpress --format '{{range .Config.Env}}{{println .}}{{end}}' | grep ^WORDPRESS_) wordpress:cli-php8.3 wp plugin list`
- `.htaccess` has a "Headless hardening" block above the WordPress block (denies readme.html, license.txt, xmlrpc.php, wp-config-*.php).
