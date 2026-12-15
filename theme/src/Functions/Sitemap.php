<?php
/**
 * XML sitemap.
 *
 * @package ZB\Theme
 */

declare(strict_types=1);

namespace ZB\Theme\Functions;

use ZB\Theme\I18n\Languages;
use ZB\Theme\Registrable;
use ZB\Theme\Routing\Urls;
use WP_Post_Type;
use WP_Sitemaps_Provider;

/**
 * Content of /wp-sitemap.xml: the blog articles, listed by WordPress, and the
 * pages of the site, which come from the theme and are unknown to WordPress.
 * Its lists of authors and categories are dropped, as those addresses only
 * redirect to the blog.
 */
final class Sitemap implements Registrable {

	/**
	 * Name of the list of the theme's pages, part of its address: /wp-sitemap-site-1.xml.
	 */
	private const PROVIDER = 'site';

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_filter( 'wp_sitemaps_add_provider', array( $this, 'providers' ), 10, 2 );
		add_filter( 'wp_sitemaps_post_types', array( $this, 'only_articles' ) );
		add_action( 'wp_sitemaps_init', array( $this, 'add_site' ) );
		add_action( 'template_redirect', array( $this, 'not_found' ), 11 );
	}

	/**
	 * Keep the articles and the theme's pages, drop authors and taxonomies.
	 *
	 * @param WP_Sitemaps_Provider|false $provider Provider.
	 * @param string                     $name     Provider name.
	 * @return WP_Sitemaps_Provider|false
	 */
	public function providers( $provider, string $name ) {
		return in_array( $name, array( self::PROVIDER, 'posts' ), true ) ? $provider : false;
	}

	/**
	 * Of the posts in the database, only the blog articles belong to the site.
	 *
	 * @param array<string, WP_Post_Type> $post_types Post types by name.
	 * @return array<string, WP_Post_Type>
	 */
	public function only_articles( array $post_types ): array {
		return array_intersect_key( $post_types, array( 'post' => true ) );
	}

	/**
	 * Add the list of the theme's pages.
	 */
	public function add_site(): void {
		wp_register_sitemap_provider(
			self::PROVIDER,
			new class( self::PROVIDER ) extends WP_Sitemaps_Provider {

				/**
				 * Constructor.
				 *
				 * @param string $name Provider name.
				 */
				public function __construct( string $name ) {
					$this->name        = $name;
					$this->object_type = $name;
				}

				/**
				 * Entries of the list.
				 *
				 * @param int    $page_num       Page of the list.
				 * @param string $object_subtype Unused.
				 * @return array<int, array{loc: string}>
				 */
				public function get_url_list( $page_num, $object_subtype = '' ) {
					return 1 === (int) $page_num ? Sitemap::entries() : array();
				}

				/**
				 * Number of pages of the list.
				 *
				 * @param string $object_subtype Unused.
				 */
				public function get_max_num_pages( $object_subtype = '' ) {
					return 1;
				}
			}
		);
	}

	/**
	 * WordPress prints a sitemap at priority 10 and ends the request. A request
	 * that is still here asks for a list that does not exist (authors, categories).
	 */
	public function not_found(): void {
		if ( '' === (string) get_query_var( 'sitemap' ) ) {
			return;
		}

		$GLOBALS['wp_query']->set_404();
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Every page of the theme in every language.
	 *
	 * @return array<int, array{loc: string}>
	 */
	public static function entries(): array {
		$urls = array();

		foreach ( Languages::all() as $lang ) {
			$urls[] = Urls::home( $lang );

			foreach ( Router::service_ids() as $id ) {
				$urls[] = Urls::service( $lang, $id );
			}

			foreach ( Router::project_ids() as $id ) {
				$urls[] = Urls::project( $lang, $id );
			}

			$urls[] = Urls::about( $lang );
			$urls[] = Urls::blog( $lang );

			foreach ( Router::legal_keys() as $key ) {
				$urls[] = Urls::legal( $lang, $key );
			}
		}

		// Without a slug, Urls falls back to a section of the homepage, which is no page of its own.
		$urls = array_filter( $urls, static fn( string $url ): bool => ! str_contains( $url, '#' ) );

		return array_map( static fn( string $url ): array => array( 'loc' => $url ), array_values( array_unique( $urls ) ) );
	}
}
