<?php
/**
 * Callback requests from the contact card.
 *
 * @package ZB\Theme
 */

declare(strict_types=1);

namespace ZB\Theme\Functions;

use ZB\Theme\Content\Store;
use ZB\Theme\I18n\Languages;
use ZB\Theme\Registrable;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The contact card on the service and project pages (views/components/contact-card.twig)
 * has a short form "Request a callback". main.js posts it to the REST route
 * `zb/v1/callback`. A request is
 *
 * - stored as a post of the private type `zb_callback` (wp-admin › Callback requests,
 *   administrators only, read and delete only), so it survives a mail problem, and
 * - sent by e-mail to the contact address of content/site.json.
 *
 * Protection against misuse without a third-party service: a hidden field that
 * only bots fill in, and a limit of requests per hour and IP address (stored as
 * a salted hash). Stored requests are deleted after RETENTION_DAYS days; the
 * privacy policy names this period, change both together.
 */
final class CallbackRequests implements Registrable {

	public const POST_TYPE      = 'zb_callback';
	public const REST_NAMESPACE = 'zb/v1';
	public const REST_ROUTE     = '/callback';
	public const RETENTION_DAYS = 90;

	private const CLEANUP_HOOK    = 'zb_theme_callback_cleanup';
	private const LIMIT_PER_HOUR  = 10;
	private const TIMES           = array( 'morning', 'afternoon', 'any' );
	private const META_NAME       = '_zb_callback_name';
	private const META_TIME       = '_zb_callback_time';
	private const META_PAGE       = '_zb_callback_page';
	private const META_LANG       = '_zb_callback_lang';
	private const ADMIN_CAP       = 'manage_options';
	private const COLUMN_NAME     = 'zb_callback_name';
	private const COLUMN_TIME     = 'zb_callback_time';
	private const COLUMN_PAGE     = 'zb_callback_page';
	private const MIN_DIGITS      = 6;
	private const MAX_DIGITS      = 20;
	private const MAX_NAME_LENGTH = 80;

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'init', array( $this, 'schedule_cleanup' ) );
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		add_action( self::CLEANUP_HOOK, array( $this, 'cleanup' ) );
		add_action( 'switch_theme', array( $this, 'unschedule_cleanup' ) );

		add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( $this, 'columns' ) );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( $this, 'column' ), 10, 2 );
		add_filter( 'bulk_actions-edit-' . self::POST_TYPE, array( $this, 'bulk_actions' ) );
	}

	/**
	 * The private post type that holds the requests. Administrators can read and
	 * delete them; nobody creates or edits one in wp-admin.
	 */
	public function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'               => __( 'Callback requests', 'zb-theme' ),
					'singular_name'      => __( 'Callback request', 'zb-theme' ),
					'menu_name'          => __( 'Callback requests', 'zb-theme' ),
					'search_items'       => __( 'Search callback requests', 'zb-theme' ),
					'not_found'          => __( 'No callback requests.', 'zb-theme' ),
					'not_found_in_trash' => __( 'No callback requests in the trash.', 'zb-theme' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				'show_in_rest'        => false,
				'menu_position'       => 26,
				'menu_icon'           => 'dashicons-phone',
				'supports'            => array( 'title' ),
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'can_export'          => false,
				'map_meta_cap'        => false,
				'capabilities'        => array(
					'edit_post'              => 'do_not_allow',
					'read_post'              => self::ADMIN_CAP,
					'delete_post'            => self::ADMIN_CAP,
					'create_posts'           => 'do_not_allow',
					'edit_posts'             => self::ADMIN_CAP,
					'edit_others_posts'      => self::ADMIN_CAP,
					'edit_private_posts'     => self::ADMIN_CAP,
					'edit_published_posts'   => self::ADMIN_CAP,
					'publish_posts'          => 'do_not_allow',
					'read_private_posts'     => self::ADMIN_CAP,
					'delete_posts'           => self::ADMIN_CAP,
					'delete_others_posts'    => self::ADMIN_CAP,
					'delete_private_posts'   => self::ADMIN_CAP,
					'delete_published_posts' => self::ADMIN_CAP,
				),
			)
		);
	}

	/**
	 * The route the form posts to.
	 */
	public function register_route(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				// A public form: visitors are not logged in.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Store a callback request and send it by e-mail.
	 *
	 * @param WP_REST_Request $request Form fields: phone, name, time, lang, page, website (trap).
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle( WP_REST_Request $request ) {
		$done = new WP_REST_Response( array( 'ok' => true ) );

		// Only bots fill in the hidden field. They get the same answer as everyone else.
		if ( '' !== trim( self::param( $request, 'website' ) ) ) {
			return $done;
		}

		$phone = self::phone( self::param( $request, 'phone' ) );

		if ( '' === $phone ) {
			return new WP_Error( 'zb_callback_phone', __( 'The phone number is not valid.', 'zb-theme' ), array( 'status' => 400 ) );
		}

		if ( ! $this->within_limit() ) {
			return new WP_Error( 'zb_callback_limit', __( 'Too many requests. Please try again later.', 'zb-theme' ), array( 'status' => 429 ) );
		}

		$time = self::param( $request, 'time' );
		$lang = self::param( $request, 'lang' );
		$data = array(
			'phone' => $phone,
			'name'  => mb_substr( sanitize_text_field( self::param( $request, 'name' ) ), 0, self::MAX_NAME_LENGTH ),
			'time'  => in_array( $time, self::TIMES, true ) ? $time : 'any',
			'lang'  => in_array( $lang, Languages::all(), true ) ? $lang : Languages::default(),
			'page'  => self::own_url( self::param( $request, 'page' ) ),
		);

		$id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => $data['phone'],
				'meta_input'  => array(
					self::META_NAME => $data['name'],
					self::META_TIME => $data['time'],
					self::META_PAGE => $data['page'],
					self::META_LANG => $data['lang'],
				),
			),
			true
		);

		if ( is_wp_error( $id ) ) {
			return new WP_Error( 'zb_callback_store', __( 'The request could not be stored.', 'zb-theme' ), array( 'status' => 500 ) );
		}

		// The request is stored; a mail problem must not look like a failure to the visitor.
		$this->notify( $data );

		return $done;
	}

	/**
	 * Run the cleanup once a day.
	 */
	public function schedule_cleanup(): void {
		if ( false === wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
	}

	/**
	 * Stop the cleanup when another theme is activated.
	 */
	public function unschedule_cleanup(): void {
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
	}

	/**
	 * Delete requests older than RETENTION_DAYS days for good, including those in the trash.
	 */
	public function cleanup(): void {
		$ids = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => 'any,trash',
				'numberposts'      => 100,
				'fields'           => 'ids',
				'suppress_filters' => true,
				'date_query'       => array(
					array( 'before' => self::RETENTION_DAYS . ' days ago' ),
				),
			)
		);

		foreach ( $ids as $id ) {
			wp_delete_post( (int) $id, true );
		}
	}

	/**
	 * Columns of the list in wp-admin: phone number, name, preferred time, page, date.
	 *
	 * @param array<string, string> $columns Default columns.
	 * @return array<string, string>
	 */
	public function columns( array $columns ): array {
		$date = $columns['date'] ?? __( 'Date', 'zb-theme' );

		unset( $columns['date'] );

		$columns['title']             = __( 'Phone number', 'zb-theme' );
		$columns[ self::COLUMN_NAME ] = __( 'Name', 'zb-theme' );
		$columns[ self::COLUMN_TIME ] = __( 'Preferred time', 'zb-theme' );
		$columns[ self::COLUMN_PAGE ] = __( 'Sent from', 'zb-theme' );
		$columns['date']              = $date;

		return $columns;
	}

	/**
	 * Print the value of one column.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Request.
	 */
	public function column( string $column, int $post_id ): void {
		switch ( $column ) {
			case self::COLUMN_NAME:
				echo esc_html( (string) get_post_meta( $post_id, self::META_NAME, true ) );
				break;
			case self::COLUMN_TIME:
				echo esc_html( self::time_label( (string) get_post_meta( $post_id, self::META_TIME, true ) ) );
				break;
			case self::COLUMN_PAGE:
				$page = (string) get_post_meta( $post_id, self::META_PAGE, true );

				if ( '' !== $page ) {
					printf( '<a href="%s">%s</a>', esc_url( $page ), esc_html( (string) wp_parse_url( $page, PHP_URL_PATH ) ) );
				}
				break;
		}
	}

	/**
	 * Requests cannot be edited, so there is no bulk edit.
	 *
	 * @param array<string, string> $actions Bulk actions.
	 * @return array<string, string>
	 */
	public function bulk_actions( array $actions ): array {
		unset( $actions['edit'] );

		return $actions;
	}

	/**
	 * A form field as a string.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $key     Field name.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function param( WP_REST_Request $request, string $key ): string {
		$value = $request->get_param( $key );

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * A phone number reduced to digits and the usual separators, '' when it is
	 * not one (anything other than these characters, too few or too many digits).
	 *
	 * @param string $input What the visitor typed.
	 */
	private static function phone( string $input ): string {
		$phone  = trim( (string) preg_replace( '/\s+/', ' ', $input ) );
		$digits = strlen( (string) preg_replace( '/\D/', '', $phone ) );

		if ( 1 !== preg_match( '/^[0-9+()\/. -]+$/', $phone ) || $digits < self::MIN_DIGITS || $digits > self::MAX_DIGITS ) {
			return '';
		}

		return $phone;
	}

	/**
	 * The address of a page of this site without its query string, '' for any other URL.
	 *
	 * @param string $url URL sent by the form.
	 */
	private static function own_url( string $url ): string {
		$parts = wp_parse_url( $url );
		$host  = wp_parse_url( home_url(), PHP_URL_HOST );

		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) || ! is_string( $host ) || strtolower( $parts['host'] ) !== strtolower( $host ) ) {
			return '';
		}

		return esc_url_raw( home_url( mb_substr( (string) ( $parts['path'] ?? '/' ), 0, 200 ) ) );
	}

	/**
	 * Count this request against the limit per hour and IP address.
	 */
	private function within_limit(): bool {
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key     = 'zb_callback_' . substr( wp_hash( $address ), 0, 20 );
		$count   = (int) get_transient( $key );

		if ( $count >= self::LIMIT_PER_HOUR ) {
			return false;
		}

		set_transient( $key, $count + 1, HOUR_IN_SECONDS );

		return true;
	}

	/**
	 * Send the request to the contact address of content/site.json.
	 *
	 * @param array{phone: string, name: string, time: string, lang: string, page: string} $data Request.
	 */
	private function notify( array $data ): void {
		$recipient = sanitize_email( (string) Store::get( Store::site(), 'contact.email' ) );

		if ( '' === $recipient ) {
			$recipient = (string) get_option( 'admin_email' );
		}

		$lines = array(
			__( 'Phone number', 'zb-theme' ) . ': ' . $data['phone'],
			__( 'Name', 'zb-theme' ) . ': ' . ( '' !== $data['name'] ? $data['name'] : '-' ),
			__( 'Preferred time', 'zb-theme' ) . ': ' . self::time_label( $data['time'] ),
			__( 'Language', 'zb-theme' ) . ': ' . $data['lang'],
			__( 'Sent from', 'zb-theme' ) . ': ' . ( '' !== $data['page'] ? $data['page'] : '-' ),
			'',
			__( 'All requests', 'zb-theme' ) . ': ' . admin_url( 'edit.php?post_type=' . self::POST_TYPE ),
		);

		wp_mail(
			$recipient,
			/* translators: %s: phone number */
			sprintf( __( 'Callback request: %s', 'zb-theme' ), $data['phone'] ),
			implode( "\n", $lines )
		);
	}

	/**
	 * Preferred time as shown in wp-admin and in the e-mail.
	 *
	 * @param string $time One of TIMES.
	 */
	private static function time_label( string $time ): string {
		switch ( $time ) {
			case 'morning':
				return __( 'Morning', 'zb-theme' );
			case 'afternoon':
				return __( 'Afternoon', 'zb-theme' );
			default:
				return __( 'Any time', 'zb-theme' );
		}
	}
}
