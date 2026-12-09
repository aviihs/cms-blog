# Task: Add a WordPress-powered blog to my existing Next.js portfolio

Act as a senior Next.js engineer. My portfolio at `https://bhusalshiva.com.np` (deployed on Vercel) must
get a `/blog` section whose content comes from my headless WordPress CMS via GraphQL.

The WordPress side is **already fully set up and tested**. Your job is only the Next.js side.

---

## 0. Rules (mandatory)

1. **Inspect the repo first.** Report: Next.js version, App Router vs Pages Router, TypeScript or not,
   styling system (Tailwind, CSS modules…), existing `sitemap`/`robots`, existing `/blog` route, `next.config`,
   existing data-fetching helpers, existing `<head>`/metadata setup. Then propose a plan and **wait for my approval**.
2. Do not break or restyle existing pages. Match the existing design system and components.
3. **Do not deploy, push to `main`, or change Vercel settings/env vars without my approval.** Work on a new branch.
4. Never commit secrets. Secrets go in `.env.local` (git-ignored) and in Vercel env vars (I'll add them).
5. All WordPress fetching happens **server-side only** (Server Components / route handlers). Never expose
   `WORDPRESS_APP_PASSWORD` or secrets with `NEXT_PUBLIC_`.
6. Do not modify anything on the WordPress server.
7. Verify with `npm run build` (and lint/typecheck) before saying you're done.

If the repo uses the Pages Router, adapt everything below to `getStaticProps` / `getStaticPaths` /
`next-seo` equivalents instead of forcing an App Router migration.

---

## 1. Backend facts (already done — do not redo)

| Item | Value |
|---|---|
| GraphQL endpoint | `https://cms.shiva69.com.np/graphql` (public, POST JSON) |
| Introspection | Public → codegen can read the schema directly from the URL |
| Media host | `https://cms.shiva69.com.np/wp-content/uploads/...` |
| Blog URL pattern (frontend) | `https://bhusalshiva.com.np/blog/<slug>` |
| Category URL pattern | `/blog/category/<slug>` |
| Tag URL pattern | `/blog/tag/<slug>` |
| CMS domain | Sends `noindex` and has no sitemap. **Never link to or canonicalize to cms.shiva69.com.np.** |

All SEO URLs returned by GraphQL (`seo.canonicalUrl`, `openGraph.url`, JSON-LD) already point to
`https://bhusalshiva.com.np/blog/...`. Use them as-is.

### Post content model

| Need | GraphQL field |
|---|---|
| Title / slug / excerpt (HTML) / content (HTML) | `title slug excerpt content` |
| Dates (site-local, no TZ) / GMT | `date modified` / `dateGmt modifiedGmt` |
| Featured image | `featuredImage { node { sourceUrl(size: LARGE) altText mediaDetails { width height } } }` |
| Author | `author { node { name slug description avatar { url } } }` |
| Categories / tags | `categories { nodes { name slug } }` / `tags { nodes { name slug } }` |
| Featured post | `isSticky` (Boolean) |
| Subtitle | `postDetails { subtitle }` (nullable) |
| Show table of contents | `postDetails { showTableOfContents }` (Boolean) |
| Reading time (minutes) | `readingTime` (Int, always set) |
| Public URL | `frontendUrl` |
| SEO | `seo { title description canonicalUrl robots focusKeywords openGraph { title description url type siteName locale image { url width height alt type } } twitter { card title description image } article { publishedTime modifiedTime author section tags } jsonLd }` |

`seo.robots` is an array like `["index","follow"]`. `seo.jsonLd` is a **stringified** JSON-LD graph
(WebSite + Person + BlogPosting + BreadcrumbList) to output in a `<script type="application/ld+json">` tag.

Categories and tags also have `frontendUrl` and `seo { title description canonicalUrl robots openGraph {...} twitter {...} }`.

Site-wide values: `headlessSite { frontendUrl blogUrl siteName alternateName description locale personName socialProfiles twitterCard defaultOgImage { url width height } }`.

---

## 2. Environment variables

`.env.local` (and later Vercel → Project → Settings → Environment Variables; I'll add them myself):

```env
WORDPRESS_GRAPHQL_URL=https://cms.shiva69.com.np/graphql

# Phase 2 (preview + on-demand revalidation). Leave empty until I provide them.
WORDPRESS_AUTH_USER=
WORDPRESS_APP_PASSWORD=
WORDPRESS_PREVIEW_SECRET=
REVALIDATE_SECRET=
```

Add a `.env.example` with the same keys and empty values.

---

## 3. What to build — Phase 1 (public blog)

### 3.1 `next.config`
- Add `images.remotePatterns`: `{ protocol: 'https', hostname: 'cms.shiva69.com.np', pathname: '/wp-content/uploads/**' }`.
  Keep existing config intact.

### 3.2 Data layer: `lib/wordpress/` (adapt path to repo conventions)
- `client.ts`: a typed `wpFetch<T>(query, variables, { revalidate?, tags?, preview? })` that:
  - POSTs to `WORDPRESS_GRAPHQL_URL` with `Content-Type: application/json`
  - Uses `next: { revalidate: 3600, tags: ['wordpress', ...tags] }` by default
  - If `preview` is true: `cache: 'no-store'` and `Authorization: Basic base64(WORDPRESS_AUTH_USER:WORDPRESS_APP_PASSWORD)`
  - Throws on HTTP errors **and** on a GraphQL `errors` array (log query name + message, never credentials)
  - Has a timeout (~10s), so a CMS outage fails the request instead of hanging the build
- `queries.ts`: the queries in §5.
- `types.ts`: TypeScript types. **Preferred:** `@graphql-codegen/cli` + `client-preset` (or `typescript-operations`)
  using schema URL `https://cms.shiva69.com.np/graphql`, with an `npm run codegen` script. Commit the generated types.
  If adding codegen is too heavy for this repo, write hand-written types matching §1 exactly.
- `api.ts`: functions such as `getPosts({ first, after, category, tag })`, `getAllPostSlugs()`
  (loops `hasNextPage`/`endCursor`), `getPostBySlug(slug)`, `getCategories()`, `getTags()`,
  `getCategoryBySlug(slug)`, `getSite()`, `getPreviewPost(id)`.

### 3.3 Routes (App Router)
| Route | Content |
|---|---|
| `app/blog/page.tsx` | Listing: sticky/featured post(s) highlighted at the top, then a grid of cards (image, title, subtitle, excerpt, date, reading time, category chips). Pagination. Category filter links. |
| `app/blog/page/[page]/page.tsx` (or `?page=`) | Numbered pagination. GraphQL is cursor-based: fetch all slugs/cursors once (cached) and map page N → `after` cursor, **or** use "Load more"/"Older posts" with cursors. Pick the cleanest for the existing UI and explain. |
| `app/blog/[slug]/page.tsx` | Single post: title, subtitle, author (avatar + name), published + updated date, reading time, categories, tags, featured image (`next/image`, priority), content, optional TOC, JSON-LD. `generateStaticParams` from `getAllPostSlugs()`; `dynamicParams = true`; `notFound()` when the post is missing. |
| `app/blog/category/[slug]/page.tsx` | Posts in category (`where: { categoryName: $slug }`) + term SEO |
| `app/blog/tag/[slug]/page.tsx` | Posts with tag (`where: { tag: $slug }`) + term SEO. Respect `seo.robots` (tags are `noindex` by my Rank Math config). |

Add a "Blog" link in the existing site navigation (ask me first if the nav structure is unclear).

### 3.4 Rendering post content
- `content` is WordPress block HTML. Render it inside a styled prose container (e.g. Tailwind `prose` if
  Tailwind Typography is present, otherwise a scoped stylesheet). Cover headings, lists, code blocks, quotes,
  images, tables, embeds.
- Sanitize HTML before rendering (e.g. `isomorphic-dompurify` or `sanitize-html`). Allow `iframe` only from
  YouTube/Vimeo/CodePen.
- Rewrite internal links that point to `https://cms.shiva69.com.np/<slug>/` → `/blog/<slug>`.
  Leave `/wp-content/uploads/` URLs untouched.
- Code highlighting: use whatever the repo already uses; otherwise `shiki` at render time (server-side).
- **Table of contents:** only when `postDetails.showTableOfContents` is true. Parse H2/H3 from the HTML
  server-side, add `id` slugs to the headings, render a TOC (sticky sidebar on desktop, collapsible on mobile).

### 3.5 SEO
- `generateMetadata` on post/category/tag pages, mapping from `seo`:
  - `title` ← `seo.title` (already includes " - Shiva Bhusal"; use `title: { absolute: seo.title }` so the root layout template doesn't double it)
  - `description` ← `seo.description`
  - `alternates.canonical` ← `seo.canonicalUrl`
  - `robots` ← `{ index: !robots.includes('noindex'), follow: !robots.includes('nofollow') }`
  - `openGraph` ← `{ type: 'article', title, description, url, siteName, locale, images: [{ url, width, height, alt }], publishedTime, modifiedTime, authors: [article.author], section: article.section, tags: article.tags }`
  - `twitter` ← `{ card, title, description, images: image ? [image] : undefined }`
- Output `seo.jsonLd` as `<script type="application/ld+json" dangerouslySetInnerHTML={{ __html: seo.jsonLd }} />`
  (it's already a JSON string; don't re-stringify).
- Blog index metadata: title "Blog - Shiva Bhusal", canonical `https://bhusalshiva.com.np/blog`, OG from `headlessSite`.
- **Sitemap:** extend the existing sitemap (or create `app/sitemap.ts`) to add `/blog`, every post
  (`lastModified` ← `modifiedGmt` + `Z`), and non-empty categories. Exclude tag pages (they're noindex).
  Keep all existing sitemap entries.
- **robots:** keep the existing robots config; make sure `/blog` is allowed and the sitemap is referenced.
  Do NOT reference anything on `cms.shiva69.com.np`.
- Optional: `app/blog/feed.xml/route.ts` RSS feed.

### 3.6 Caching
- Default: ISR with `revalidate: 3600` and tag `wordpress` (+ `post:<slug>` on single posts).
- Build must not fail completely if the CMS is temporarily down: catch errors in `generateStaticParams`
  and return `[]` (pages then render on demand).

### 3.7 States
- `loading.tsx` skeletons, `not-found.tsx` for unknown slugs, empty state when there are no posts.
- Dates: format with `Intl.DateTimeFormat` (en, Asia/Kathmandu) from the GMT fields.

---

## 4. Phase 2 — preview + on-demand revalidation (build now, active once env vars are set)

### 4.1 Draft preview
WordPress's **Preview** button will open:
`https://bhusalshiva.com.np/api/preview?secret=<WORDPRESS_PREVIEW_SECRET>&id=<postId>&type=post`

Create `app/api/preview/route.ts`:
1. Return 401 if `secret` ≠ `WORDPRESS_PREVIEW_SECRET` or env is empty.
2. `(await draftMode()).enable()`
3. Redirect to `/blog/preview/<id>` (drafts may have no slug yet).

Create `app/blog/preview/[id]/page.tsx`: if draft mode is off → `notFound()`. Fetch with
`post(id: $id, idType: DATABASE_ID, asPreview: true)` using Basic auth (`preview: true` in `wpFetch`),
render with the same post component, `robots: { index: false }`, and show a "Preview mode — exit" banner
linking to `app/api/preview/disable/route.ts` (disables draft mode, redirects to `/blog`).

### 4.2 On-demand revalidation
WordPress will POST on every publish/update/unpublish to `https://bhusalshiva.com.np/api/revalidate` with
header `x-revalidate-secret: <REVALIDATE_SECRET>` and JSON body:

```json
{ "event": "post", "type": "post", "id": 12, "slug": "my-post", "status": "publish", "previousStatus": "draft", "url": "https://bhusalshiva.com.np/blog/my-post" }
{ "event": "term", "taxonomy": "category", "id": 3 }
```

Create `app/api/revalidate/route.ts`:
1. 401 unless the header matches `REVALIDATE_SECRET` (constant-time compare).
2. `revalidateTag('wordpress')`; for posts also `revalidateTag('post:' + slug)` and `revalidatePath('/blog/' + slug)`.
3. Return `{ revalidated: true, now: Date.now() }`.

When done, tell me the exact values to put in WordPress (I'll set them on the server in `docker-compose.yml`
under `WORDPRESS_CONFIG_EXTRA`: `HEADLESS_PREVIEW_SECRET`, `HEADLESS_REVALIDATE_URL`,
`HEADLESS_REVALIDATE_SECRET`) — generate strong random secrets with `openssl rand -hex 32` and show me
the commands, not the values committed anywhere.

---

## 5. Queries (tested against the live endpoint)

```graphql
fragment PostCard on Post {
  databaseId slug title excerpt date dateGmt modifiedGmt readingTime isSticky
  postDetails { subtitle }
  featuredImage { node { sourceUrl(size: LARGE) altText mediaDetails { width height } } }
  categories { nodes { name slug } }
  author { node { name slug avatar { url } } }
}

fragment Seo on HeadlessSeo {
  title description canonicalUrl robots
  openGraph { title description url type siteName locale image { url width height alt } }
  twitter { card title description image }
  article { publishedTime modifiedTime author section tags }
  jsonLd
}

query PostList($first: Int = 10, $after: String, $category: String, $tag: String) {
  posts(first: $first, after: $after, where: { status: PUBLISH, categoryName: $category, tag: $tag, orderby: { field: DATE, order: DESC } }) {
    pageInfo { hasNextPage endCursor }
    nodes { ...PostCard }
  }
}

query StickyPosts {
  posts(first: 3, where: { isSticky: true, status: PUBLISH }) { nodes { ...PostCard } }
}

query PostBySlug($slug: ID!) {
  post(id: $slug, idType: SLUG) {
    ...PostCard
    content
    postDetails { subtitle showTableOfContents }
    heroImage: featuredImage { node { sourceUrl altText mediaDetails { width height } } }   # full size; alias avoids a field conflict with the card's size:LARGE
    author { node { name slug description avatar { url } } }
    tags { nodes { name slug } }
    seo { ...Seo }
  }
}

query AllPostSlugs($after: String) {
  posts(first: 100, after: $after, where: { status: PUBLISH }) {
    pageInfo { hasNextPage endCursor }
    nodes { slug modifiedGmt }
  }
}

query Taxonomies {
  categories(first: 100, where: { hideEmpty: true }) { nodes { name slug count description frontendUrl } }
  tags(first: 100, where: { hideEmpty: true }) { nodes { name slug count } }
}

query CategoryBySlug($slug: ID!) {
  category(id: $slug, idType: SLUG) { name slug description count seo { ...Seo } }
}

query TagBySlug($slug: ID!) {
  tag(id: $slug, idType: SLUG) { name slug description count seo { ...Seo } }
}

query Site {
  headlessSite { frontendUrl blogUrl siteName alternateName description locale personName socialProfiles twitterCard defaultOgImage { url width height } }
}

# Requires Authorization: Basic base64(user:application-password)
query PreviewPost($id: ID!) {
  post(id: $id, idType: DATABASE_ID, asPreview: true) {
    databaseId slug title content date modified readingTime
    postDetails { subtitle showTableOfContents }
    featuredImage { node { sourceUrl altText mediaDetails { width height } } }
    author { node { name avatar { url } } }
    categories { nodes { name slug } }
    tags { nodes { name slug } }
  }
}
```

Notes:
- `postDetails.readingTimeOverride` exists but you don't need it — use `readingTime`.
- Empty categories return `count: null`.
- The endpoint sits behind Cloudflare: Node/undici/Next.js `fetch` is allowed (verified), but Python's
  default `Python-urllib` user agent gets 403 — set a User-Agent if you test with Python scripts.
- `PreviewPost` works without auth for already-published posts; drafts need the Basic auth header.
- Currently the CMS has only a sample "hello-world" post; real posts come later. Don't hardcode slugs.

---

## 6. Deliverables

1. Repo inspection summary + plan (wait for approval).
2. Implementation on a feature branch, small logical commits.
3. `npm run build` passing; list of new/changed files.
4. A short `docs/blog.md` (or README section): env vars, how content flows, how to add a post, preview, revalidation.
5. A checklist of what **I** must do: add Vercel env vars, set the WordPress constants, merge/deploy.
