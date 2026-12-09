<?php
/**
 * Plugin Name: Headless CMS (bhusalshiva.com.np)
 * Description: Headless setup for the Next.js frontend: ACF post fields, Rank Math SEO in GraphQL with frontend URLs, CMS noindex, preview + revalidation hooks, hardening.
 * Version:     1.0.0
 *
 * Every constant below can be overridden in wp-config.php (or WORDPRESS_CONFIG_EXTRA).
 *
 *   HEADLESS_FRONTEND_URL      Public site origin.                 Default https://bhusalshiva.com.np
 *   HEADLESS_BLOG_PATH         Blog base path on the frontend.     Default /blog
 *   HEADLESS_PREVIEW_SECRET    Enables "Preview" -> {frontend}/api/preview?secret=..&id=..   (off when undefined)
 *   HEADLESS_REVALIDATE_URL    Enables publish/update webhook (POST JSON) to Next.js.       (off when undefined)
 *   HEADLESS_REVALIDATE_SECRET Sent as the x-revalidate-secret header.
 */

defined( 'ABSPATH' ) || exit;

defined( 'HEADLESS_FRONTEND_URL' ) || define( 'HEADLESS_FRONTEND_URL', 'https://bhusalshiva.com.np' );
defined( 'HEADLESS_BLOG_PATH' ) || define( 'HEADLESS_BLOG_PATH', '/blog' );
defined( 'DISALLOW_FILE_EDIT' ) || define( 'DISALLOW_FILE_EDIT', true );

/* -------------------------------------------------------------------------
 * URL helpers
 * ---------------------------------------------------------------------- */

function headless_frontend_url( string $path = '' ): string {
	$base = rtrim( HEADLESS_FRONTEND_URL, '/' );
	$path = trim( $path, '/' );
	return '' === $path ? $base : $base . '/' . $path;
}

function headless_blog_url( string $path = '' ): string {
	return headless_frontend_url( trim( HEADLESS_BLOG_PATH, '/' ) . '/' . trim( $path, '/' ) );
}

function headless_post_url( $post ): string {
	$post = get_post( $post );
	if ( ! $post ) {
		return headless_frontend_url();
	}
	if ( 'page' === $post->post_type ) {
		return headless_frontend_url( get_page_uri( $post ) );
	}
	return headless_blog_url( $post->post_name ? $post->post_name : (string) $post->ID );
}

function headless_term_url( $term ): string {
	$term = get_term( $term );
	if ( ! $term || is_wp_error( $term ) ) {
		return headless_blog_url();
	}
	$base = 'post_tag' === $term->taxonomy ? 'tag' : $term->taxonomy;
	return headless_blog_url( $base . '/' . $term->slug );
}

/* -------------------------------------------------------------------------
 * ACF: Post Details (only fields WordPress core / Rank Math don't already have)
 *   Core covers: title, slug, excerpt, content, featured image (+ sizes), author,
 *   dates, categories, tags, sticky (= featured post).
 *   Rank Math covers: SEO title/description, canonical, OG/Twitter image.
 * ---------------------------------------------------------------------- */

add_action(
	'acf/include_fields',
	static function () {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			return;
		}
		acf_add_local_field_group(
			array(
				'key'                                  => 'group_headless_post_details',
				'title'                                => 'Post Details',
				'fields'                               => array(
					array(
						'key'                => 'field_headless_subtitle',
						'label'              => 'Subtitle',
						'name'               => 'subtitle',
						'type'               => 'text',
						'instructions'       => 'Optional line shown under the post title.',
						'maxlength'          => 160,
						'show_in_graphql'    => 1,
						'graphql_field_name' => 'subtitle',
					),
					array(
						'key'                => 'field_headless_reading_time_override',
						'label'              => 'Reading time override (minutes)',
						'name'               => 'reading_time_override',
						'type'               => 'number',
						'instructions'       => 'Leave empty to calculate automatically from the content (~200 words/min).',
						'min'                => 1,
						'step'               => 1,
						'show_in_graphql'    => 1,
						'graphql_field_name' => 'readingTimeOverride',
					),
					array(
						'key'                => 'field_headless_show_toc',
						'label'              => 'Show table of contents',
						'name'               => 'show_table_of_contents',
						'type'               => 'true_false',
						'instructions'       => 'Frontend builds the TOC from the H2/H3 headings in the content.',
						'ui'                 => 1,
						'default_value'      => 0,
						'show_in_graphql'    => 1,
						'graphql_field_name' => 'showTableOfContents',
					),
				),
				'location'                             => array(
					array(
						array(
							'param'    => 'post_type',
							'operator' => '==',
							'value'    => 'post',
						),
					),
				),
				'position'                             => 'side',
				'style'                                => 'default',
				'active'                               => true,
				'show_in_rest'                         => 0,
				'show_in_graphql'                      => 1,
				'graphql_field_name'                   => 'postDetails',
				'map_graphql_types_from_location_rules' => 0,
				'graphql_types'                        => array( 'Post' ),
			)
		);
	}
);

/* -------------------------------------------------------------------------
 * SEO data built from Rank Math settings / per-post meta
 * ---------------------------------------------------------------------- */

function headless_rm_setting( string $key, $default = '' ) {
	if ( class_exists( '\RankMath\Helper' ) ) {
		$v = \RankMath\Helper::get_settings( $key, $default );
		return ( null === $v || '' === $v ) ? $default : $v;
	}
	return $default;
}

function headless_rm_vars( string $template, $context ): string {
	if ( '' === $template ) {
		return '';
	}
	if ( class_exists( '\RankMath\Helper' ) ) {
		// Rank Math registers its %variables% on the `wp` hook, which never fires for
		// GraphQL/REST requests. setup() is public and idempotent.
		if ( function_exists( 'rank_math' ) && isset( rank_math()->variables ) && method_exists( rank_math()->variables, 'setup' ) ) {
			rank_math()->variables->setup();
		}
		$template = \RankMath\Helper::replace_vars( $template, $context );
	}
	return trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( html_entity_decode( $template, ENT_QUOTES, 'UTF-8' ) ) ) );
}

function headless_image( $attachment_id ): ?array {
	$attachment_id = (int) $attachment_id;
	if ( ! $attachment_id ) {
		return null;
	}
	$src = wp_get_attachment_image_src( $attachment_id, 'full' );
	if ( ! $src ) {
		return null;
	}
	return array(
		'url'    => $src[0],
		'width'  => (int) $src[1],
		'height' => (int) $src[2],
		'alt'    => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
		'type'   => (string) get_post_mime_type( $attachment_id ),
	);
}

function headless_robots( $meta_robots, $default_robots, bool $force_noindex = false ): array {
	$robots = is_array( $meta_robots ) && ! empty( $meta_robots ) ? $meta_robots : ( is_array( $default_robots ) ? $default_robots : array() );
	$robots = array_values( array_unique( array_filter( array_map( 'strval', $robots ) ) ) );
	if ( $force_noindex ) {
		$robots = array_values( array_diff( $robots, array( 'index' ) ) );
		$robots[] = 'noindex';
	}
	if ( ! in_array( 'noindex', $robots, true ) && ! in_array( 'index', $robots, true ) ) {
		array_unshift( $robots, 'index' );
	}
	if ( ! in_array( 'nofollow', $robots, true ) && ! in_array( 'follow', $robots, true ) ) {
		$robots[] = 'follow';
	}
	return array_values( array_unique( $robots ) );
}

function headless_reading_time( int $post_id ): int {
	$override = (int) get_post_meta( $post_id, 'reading_time_override', true );
	if ( $override > 0 ) {
		return $override;
	}
	$words = str_word_count( wp_strip_all_tags( strip_shortcodes( (string) get_post_field( 'post_content', $post_id ) ) ) );
	return max( 1, (int) ceil( $words / 200 ) );
}

function headless_site_name(): string {
	return (string) headless_rm_setting( 'titles.website_name', get_bloginfo( 'name' ) );
}

function headless_person(): array {
	$profiles = array();
	foreach ( array( 'titles.social_url_facebook', 'titles.social_url_linkedin', 'titles.social_url_github' ) as $k ) {
		$v = headless_rm_setting( $k );
		if ( $v ) {
			$profiles[] = $v;
		}
	}
	$extra = (string) headless_rm_setting( 'titles.social_additional_profiles' );
	foreach ( preg_split( '/\s+/', $extra ) as $v ) {
		if ( filter_var( $v, FILTER_VALIDATE_URL ) ) {
			$profiles[] = $v;
		}
	}
	return array(
		'@type'  => 'Person',
		'@id'    => headless_frontend_url() . '/#person',
		'name'   => (string) headless_rm_setting( 'titles.knowledgegraph_name', get_bloginfo( 'name' ) ),
		'url'    => headless_frontend_url(),
		'sameAs' => array_values( array_unique( $profiles ) ),
	);
}

function headless_post_seo( int $post_id ): array {
	$post = get_post( $post_id );
	if ( ! $post ) {
		return array();
	}
	$type = $post->post_type;
	$meta = static function ( string $key ) use ( $post_id ) {
		return get_post_meta( $post_id, 'rank_math_' . $key, true );
	};

	$title_tpl = $meta( 'title' ) ?: headless_rm_setting( "titles.pt_{$type}_title", '%title% %sep% %sitename%' );
	$desc_tpl  = $meta( 'description' ) ?: headless_rm_setting( "titles.pt_{$type}_description", '%excerpt%' );
	$title     = headless_rm_vars( (string) $title_tpl, $post );
	$desc      = headless_rm_vars( (string) $desc_tpl, $post );
	if ( function_exists( 'mb_strimwidth' ) ) {
		$desc = mb_strimwidth( $desc, 0, 160, '…' );
	}

	$url       = headless_post_url( $post );
	$canonical = $meta( 'canonical_url' ) ?: $url;

	$default_robots = headless_rm_setting( "titles.pt_{$type}_robots", array( 'index' ) );
	$robots         = headless_robots( $meta( 'robots' ), $default_robots, 'publish' !== $post->post_status || ! empty( $post->post_password ) );

	// Open Graph image: Rank Math social image -> featured image -> Rank Math default OG image.
	$og_image = headless_image( $meta( 'facebook_image_id' ) )
		?: headless_image( get_post_thumbnail_id( $post ) )
		?: headless_image( headless_rm_setting( 'titles.open_graph_image_id', 0 ) );

	$og_title = $meta( 'facebook_title' ) ? headless_rm_vars( (string) $meta( 'facebook_title' ), $post ) : $title;
	$og_desc  = $meta( 'facebook_description' ) ? headless_rm_vars( (string) $meta( 'facebook_description' ), $post ) : $desc;

	$tw_use_fb = 'off' !== $meta( 'twitter_use_facebook' );
	$tw_title  = $tw_use_fb || ! $meta( 'twitter_title' ) ? $og_title : headless_rm_vars( (string) $meta( 'twitter_title' ), $post );
	$tw_desc   = $tw_use_fb || ! $meta( 'twitter_description' ) ? $og_desc : headless_rm_vars( (string) $meta( 'twitter_description' ), $post );
	$tw_image  = $tw_use_fb ? $og_image : ( headless_image( $meta( 'twitter_image_id' ) ) ?: $og_image );
	$tw_card   = $meta( 'twitter_card_type' ) ?: headless_rm_setting( 'titles.twitter_card_type', 'summary_large_image' );

	$primary_cat = (int) $meta( 'primary_category' );
	$cats        = get_the_category( $post_id );
	$section     = $primary_cat ? get_cat_name( $primary_cat ) : ( $cats ? $cats[0]->name : '' );
	$tag_terms   = get_the_tags( $post_id );
	$tags        = is_array( $tag_terms ) ? wp_list_pluck( $tag_terms, 'name' ) : array();
	$author_name = get_the_author_meta( 'display_name', $post->post_author );
	$published   = get_post_time( 'c', true, $post );
	$modified    = get_post_modified_time( 'c', true, $post );
	$is_article  = 'post' === $type;

	$person = headless_person();
	$graph  = array(
		array(
			'@type'         => 'WebSite',
			'@id'           => headless_frontend_url() . '/#website',
			'url'           => headless_frontend_url(),
			'name'          => headless_site_name(),
			'alternateName' => (string) headless_rm_setting( 'titles.website_alternate_name', '' ),
			'publisher'     => array( '@id' => $person['@id'] ),
			'inLanguage'    => get_bloginfo( 'language' ),
		),
		$person,
	);
	if ( $is_article ) {
		$article = array(
			'@type'            => headless_rm_setting( 'titles.pt_post_default_article_type', 'BlogPosting' ),
			'@id'              => $canonical . '#article',
			'headline'         => wp_strip_all_tags( get_the_title( $post ) ),
			'description'      => $desc,
			'url'              => $canonical,
			'mainEntityOfPage' => array( '@id' => $canonical ),
			'datePublished'    => $published,
			'dateModified'     => $modified,
			'author'           => $author_name === $person['name'] ? array( '@id' => $person['@id'] ) : array( '@type' => 'Person', 'name' => $author_name ),
			'publisher'        => array( '@id' => $person['@id'] ),
			'isPartOf'         => array( '@id' => headless_frontend_url() . '/#website' ),
			'inLanguage'       => get_bloginfo( 'language' ),
			'wordCount'        => str_word_count( wp_strip_all_tags( (string) $post->post_content ) ),
		);
		if ( $og_image ) {
			$article['image'] = array( '@type' => 'ImageObject', 'url' => $og_image['url'], 'width' => $og_image['width'], 'height' => $og_image['height'] );
		}
		if ( $section ) {
			$article['articleSection'] = $section;
		}
		if ( $tags ) {
			$article['keywords'] = implode( ', ', $tags );
		}
		$graph[] = $article;
		$graph[] = array(
			'@type'           => 'BreadcrumbList',
			'@id'             => $canonical . '#breadcrumb',
			'itemListElement' => array(
				array( '@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => headless_frontend_url() ),
				array( '@type' => 'ListItem', 'position' => 2, 'name' => 'Blog', 'item' => headless_blog_url() ),
				array( '@type' => 'ListItem', 'position' => 3, 'name' => wp_strip_all_tags( get_the_title( $post ) ), 'item' => $canonical ),
			),
		);
	}

	$focus = array_values( array_filter( array_map( 'trim', explode( ',', (string) $meta( 'focus_keyword' ) ) ) ) );

	return array(
		'title'         => $title,
		'description'   => $desc,
		'canonicalUrl'  => $canonical,
		'robots'        => $robots,
		'focusKeywords' => $focus,
		'openGraph'     => array(
			'title'       => $og_title,
			'description' => $og_desc,
			'url'         => $canonical,
			'type'        => $is_article ? 'article' : 'website',
			'siteName'    => headless_site_name(),
			'locale'      => str_replace( '-', '_', get_bloginfo( 'language' ) ),
			'image'       => $og_image,
		),
		'twitter'       => array(
			'card'        => $tw_card,
			'title'       => $tw_title,
			'description' => $tw_desc,
			'image'       => $tw_image ? $tw_image['url'] : null,
		),
		'article'       => $is_article ? array(
			'publishedTime' => $published,
			'modifiedTime'  => $modified,
			'author'        => $author_name,
			'section'       => $section,
			'tags'          => array_values( $tags ),
		) : null,
		'jsonLd'        => wp_json_encode( array( '@context' => 'https://schema.org', '@graph' => $graph ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
	);
}

function headless_term_seo( int $term_id ): array {
	$term = get_term( $term_id );
	if ( ! $term || is_wp_error( $term ) ) {
		return array();
	}
	$tax       = $term->taxonomy;
	$meta      = static function ( string $key ) use ( $term_id ) {
		return get_term_meta( $term_id, 'rank_math_' . $key, true );
	};
	$title     = headless_rm_vars( (string) ( $meta( 'title' ) ?: headless_rm_setting( "titles.tax_{$tax}_title", '%term% %sep% %sitename%' ) ), $term );
	$desc      = headless_rm_vars( (string) ( $meta( 'description' ) ?: headless_rm_setting( "titles.tax_{$tax}_description", '%term_description%' ) ), $term );
	$canonical = $meta( 'canonical_url' ) ?: headless_term_url( $term );
	$empty_ni  = 'on' === headless_rm_setting( 'titles.noindex_empty_taxonomies', 'off' ) && 0 === (int) $term->count;
	$robots    = headless_robots( $meta( 'robots' ), headless_rm_setting( "titles.tax_{$tax}_robots", array( 'index' ) ), $empty_ni );
	$og_image  = headless_image( $meta( 'facebook_image_id' ) ) ?: headless_image( headless_rm_setting( 'titles.open_graph_image_id', 0 ) );

	return array(
		'title'         => $title,
		'description'   => $desc,
		'canonicalUrl'  => $canonical,
		'robots'        => $robots,
		'focusKeywords' => array(),
		'openGraph'     => array(
			'title'       => $title,
			'description' => $desc,
			'url'         => $canonical,
			'type'        => 'website',
			'siteName'    => headless_site_name(),
			'locale'      => str_replace( '-', '_', get_bloginfo( 'language' ) ),
			'image'       => $og_image,
		),
		'twitter'       => array(
			'card'        => headless_rm_setting( 'titles.twitter_card_type', 'summary_large_image' ),
			'title'       => $title,
			'description' => $desc,
			'image'       => $og_image ? $og_image['url'] : null,
		),
		'article'       => null,
		'jsonLd'        => null,
	);
}

/* -------------------------------------------------------------------------
 * GraphQL schema additions
 * ---------------------------------------------------------------------- */

add_action(
	'graphql_register_types',
	static function () {
		register_graphql_object_type(
			'HeadlessSeoImage',
			array(
				'description' => 'Image used for social sharing.',
				'fields'      => array(
					'url'    => array( 'type' => 'String' ),
					'width'  => array( 'type' => 'Int' ),
					'height' => array( 'type' => 'Int' ),
					'alt'    => array( 'type' => 'String' ),
					'type'   => array( 'type' => 'String', 'description' => 'MIME type.' ),
				),
			)
		);
		register_graphql_object_type(
			'HeadlessOpenGraph',
			array(
				'fields' => array(
					'title'       => array( 'type' => 'String' ),
					'description' => array( 'type' => 'String' ),
					'url'         => array( 'type' => 'String' ),
					'type'        => array( 'type' => 'String' ),
					'siteName'    => array( 'type' => 'String' ),
					'locale'      => array( 'type' => 'String' ),
					'image'       => array( 'type' => 'HeadlessSeoImage' ),
				),
			)
		);
		register_graphql_object_type(
			'HeadlessTwitter',
			array(
				'fields' => array(
					'card'        => array( 'type' => 'String' ),
					'title'       => array( 'type' => 'String' ),
					'description' => array( 'type' => 'String' ),
					'image'       => array( 'type' => 'String' ),
				),
			)
		);
		register_graphql_object_type(
			'HeadlessArticleMeta',
			array(
				'fields' => array(
					'publishedTime' => array( 'type' => 'String', 'description' => 'ISO 8601, UTC.' ),
					'modifiedTime'  => array( 'type' => 'String', 'description' => 'ISO 8601, UTC.' ),
					'author'        => array( 'type' => 'String' ),
					'section'       => array( 'type' => 'String', 'description' => 'Primary category name.' ),
					'tags'          => array( 'type' => array( 'list_of' => 'String' ) ),
				),
			)
		);
		register_graphql_object_type(
			'HeadlessSeo',
			array(
				'description' => 'SEO metadata from Rank Math, with all URLs rewritten to the public frontend.',
				'fields'      => array(
					'title'         => array( 'type' => 'String' ),
					'description'   => array( 'type' => 'String' ),
					'canonicalUrl'  => array( 'type' => 'String' ),
					'robots'        => array( 'type' => array( 'list_of' => 'String' ), 'description' => 'e.g. ["index","follow"]. Unpublished content is always noindex.' ),
					'focusKeywords' => array( 'type' => array( 'list_of' => 'String' ) ),
					'openGraph'     => array( 'type' => 'HeadlessOpenGraph' ),
					'twitter'       => array( 'type' => 'HeadlessTwitter' ),
					'article'       => array( 'type' => 'HeadlessArticleMeta' ),
					'jsonLd'        => array( 'type' => 'String', 'description' => 'schema.org JSON-LD (stringified), ready for <script type="application/ld+json">.' ),
				),
			)
		);

		foreach ( array( 'Post', 'Page' ) as $type ) {
			register_graphql_field(
				$type,
				'seo',
				array(
					'type'    => 'HeadlessSeo',
					'resolve' => static fn( $node ) => headless_post_seo( (int) $node->databaseId ),
				)
			);
			register_graphql_field(
				$type,
				'frontendUrl',
				array(
					'type'        => 'String',
					'description' => 'Absolute URL of this content on the public Next.js site.',
					'resolve'     => static fn( $node ) => headless_post_url( (int) $node->databaseId ),
				)
			);
		}

		register_graphql_field(
			'Post',
			'readingTime',
			array(
				'type'        => 'Int',
				'description' => 'Reading time in minutes: ACF override if set, otherwise calculated (~200 wpm).',
				'resolve'     => static fn( $node ) => headless_reading_time( (int) $node->databaseId ),
			)
		);

		foreach ( array( 'Category', 'Tag' ) as $type ) {
			register_graphql_field(
				$type,
				'seo',
				array(
					'type'    => 'HeadlessSeo',
					'resolve' => static fn( $node ) => headless_term_seo( (int) $node->databaseId ),
				)
			);
			register_graphql_field(
				$type,
				'frontendUrl',
				array(
					'type'    => 'String',
					'resolve' => static fn( $node ) => headless_term_url( (int) $node->databaseId ),
				)
			);
		}

		register_graphql_object_type(
			'HeadlessSite',
			array(
				'description' => 'Site-wide values for the frontend layout / default metadata.',
				'fields'      => array(
					'frontendUrl'    => array( 'type' => 'String' ),
					'blogUrl'        => array( 'type' => 'String' ),
					'siteName'       => array( 'type' => 'String' ),
					'alternateName'  => array( 'type' => 'String' ),
					'description'    => array( 'type' => 'String' ),
					'locale'         => array( 'type' => 'String' ),
					'personName'     => array( 'type' => 'String' ),
					'socialProfiles' => array( 'type' => array( 'list_of' => 'String' ) ),
					'twitterCard'    => array( 'type' => 'String' ),
					'defaultOgImage' => array( 'type' => 'HeadlessSeoImage' ),
				),
			)
		);
		register_graphql_field(
			'RootQuery',
			'headlessSite',
			array(
				'type'    => 'HeadlessSite',
				'resolve' => static function () {
					$person = headless_person();
					return array(
						'frontendUrl'    => headless_frontend_url(),
						'blogUrl'        => headless_blog_url(),
						'siteName'       => headless_site_name(),
						'alternateName'  => (string) headless_rm_setting( 'titles.website_alternate_name', '' ),
						'description'    => get_bloginfo( 'description' ),
						'locale'         => str_replace( '-', '_', get_bloginfo( 'language' ) ),
						'personName'     => $person['name'],
						'socialProfiles' => $person['sameAs'],
						'twitterCard'    => headless_rm_setting( 'titles.twitter_card_type', 'summary_large_image' ),
						'defaultOgImage' => headless_image( headless_rm_setting( 'titles.open_graph_image_id', 0 ) ),
					);
				},
			)
		);
	}
);

/* -------------------------------------------------------------------------
 * The CMS domain itself must never be indexed. (Headers don't travel through
 * GraphQL, so the frontend's metadata is unaffected.) Do NOT turn on
 * Settings > Reading > "Discourage search engines": Rank Math would then report
 * noindex for every post to the frontend.
 * ---------------------------------------------------------------------- */

add_action(
	'send_headers',
	static function () {
		header( 'X-Robots-Tag: noindex, nofollow', true );
	}
);
// The public sitemap is generated by Next.js from GraphQL; the CMS publishes none.
add_filter( 'wp_sitemaps_enabled', '__return_false' );

add_filter(
	'rest_post_dispatch',
	static function ( $response ) {
		if ( $response instanceof WP_REST_Response ) {
			$response->header( 'X-Robots-Tag', 'noindex, nofollow' );
		}
		return $response;
	}
);
add_filter(
	'graphql_response_headers_to_send',
	static function ( array $headers ): array {
		$headers['X-Robots-Tag'] = 'noindex, nofollow';
		return $headers;
	}
);

/* -------------------------------------------------------------------------
 * Draft preview (enabled only when HEADLESS_PREVIEW_SECRET is defined)
 * ---------------------------------------------------------------------- */

add_filter(
	'preview_post_link',
	static function ( $link, $post ) {
		if ( ! defined( 'HEADLESS_PREVIEW_SECRET' ) || ! HEADLESS_PREVIEW_SECRET ) {
			return $link;
		}
		return add_query_arg(
			array(
				'secret' => rawurlencode( HEADLESS_PREVIEW_SECRET ),
				'id'     => $post->ID,
				'type'   => $post->post_type,
			),
			headless_frontend_url( 'api/preview' )
		);
	},
	10,
	2
);

/* -------------------------------------------------------------------------
 * On-demand revalidation webhook (enabled only when HEADLESS_REVALIDATE_URL is defined)
 * ---------------------------------------------------------------------- */

function headless_revalidate( array $payload ): void {
	if ( ! defined( 'HEADLESS_REVALIDATE_URL' ) || ! HEADLESS_REVALIDATE_URL ) {
		return;
	}
	wp_remote_post(
		HEADLESS_REVALIDATE_URL,
		array(
			'blocking' => false,
			'timeout'  => 3,
			'headers'  => array(
				'Content-Type'        => 'application/json',
				'x-revalidate-secret' => defined( 'HEADLESS_REVALIDATE_SECRET' ) ? HEADLESS_REVALIDATE_SECRET : '',
			),
			'body'     => wp_json_encode( $payload ),
		)
	);
}

add_action(
	'transition_post_status',
	static function ( $new_status, $old_status, $post ) {
		if ( ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
			return;
		}
		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		headless_revalidate(
			array(
				'event'          => 'post',
				'type'           => $post->post_type,
				'id'             => $post->ID,
				'slug'           => $post->post_name,
				'status'         => $new_status,
				'previousStatus' => $old_status,
				'url'            => headless_post_url( $post ),
			)
		);
	},
	20,
	3
);

foreach ( array( 'created_term', 'edited_term', 'delete_term' ) as $headless_hook ) {
	add_action(
		$headless_hook,
		static function ( $term_id, $tt_id = 0, $taxonomy = '' ) {
			if ( in_array( $taxonomy, array( 'category', 'post_tag' ), true ) ) {
				headless_revalidate( array( 'event' => 'term', 'taxonomy' => $taxonomy, 'id' => (int) $term_id ) );
			}
		},
		10,
		3
	);
}
unset( $headless_hook );

/* -------------------------------------------------------------------------
 * Hardening
 * ---------------------------------------------------------------------- */

// Don't advertise PHP / WordPress versions.
if ( ! headers_sent() ) {
	header_remove( 'X-Powered-By' );
}
remove_action( 'wp_head', 'wp_generator' );
add_filter( 'the_generator', '__return_empty_string' );

// XML-RPC is not used by a headless setup.
add_filter( 'xmlrpc_enabled', '__return_false' );
add_filter(
	'wp_headers',
	static function ( $headers ) {
		unset( $headers['X-Pingback'] );
		return $headers;
	}
);

// Hide the REST user list from anonymous visitors (GraphQL only exposes authors of published posts).
add_filter(
	'rest_endpoints',
	static function ( $endpoints ) {
		if ( ! is_user_logged_in() ) {
			unset( $endpoints['/wp/v2/users'], $endpoints['/wp/v2/users/(?P<id>[\d]+)'] );
		}
		return $endpoints;
	}
);

// "View post" links in wp-admin open the public frontend.
add_filter(
	'post_row_actions',
	static function ( $actions, $post ) {
		if ( 'publish' === $post->post_status && isset( $actions['view'] ) ) {
			$actions['view'] = sprintf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( headless_post_url( $post ) ), esc_html__( 'View on site' ) );
		}
		return $actions;
	},
	10,
	2
);
