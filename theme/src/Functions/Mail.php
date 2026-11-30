<?php
/**
 * Outgoing mail.
 *
 * @package ZB\Theme
 */

declare(strict_types=1);

namespace ZB\Theme\Functions;

use PHPMailer\PHPMailer\PHPMailer;
use ZB\Theme\Registrable;

/**
 * Sends the mail of WordPress through an SMTP server instead of PHP mail(),
 * when wp-config.php names one. Without ZB_SMTP_HOST nothing changes.
 *
 * Constants in wp-config.php (the repository is public: never put them in the theme):
 *
 *   define( 'ZB_SMTP_HOST', 'smtp.example.com' );   // required, switches SMTP on
 *   define( 'ZB_SMTP_PORT', 587 );                  // default 587
 *   define( 'ZB_SMTP_SECURE', 'tls' );              // 'tls' (STARTTLS, default), 'ssl' or '' for none
 *   define( 'ZB_SMTP_USER', 'user' );               // with a user the theme logs in
 *   define( 'ZB_SMTP_PASSWORD', 'secret' );
 *   define( 'ZB_SMTP_FROM', 'website@example.com' ); // sender address, most servers require their own
 *   define( 'ZB_SMTP_FROM_NAME', 'Zerobits' );      // sender name, default: the site title
 *
 * The local stack sets them to its mail catcher (docker-compose.yml, service "mailpit").
 */
final class Mail implements Registrable {

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		if ( '' === self::setting( 'ZB_SMTP_HOST' ) ) {
			return;
		}

		add_action( 'phpmailer_init', array( $this, 'configure' ) );
		add_filter( 'wp_mail_from', array( $this, 'from' ) );
		add_filter( 'wp_mail_from_name', array( $this, 'from_name' ) );
	}

	/**
	 * Point the mailer of WordPress at the SMTP server.
	 *
	 * @param PHPMailer $mailer Mailer of wp_mail().
	 */
	public function configure( PHPMailer $mailer ): void {
		$secure = strtolower( self::setting( 'ZB_SMTP_SECURE', 'tls' ) );
		$user   = self::setting( 'ZB_SMTP_USER' );

		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's property names.
		$mailer->isSMTP();
		$mailer->Host        = self::setting( 'ZB_SMTP_HOST' );
		$mailer->Port        = (int) self::setting( 'ZB_SMTP_PORT', '587' );
		$mailer->SMTPSecure  = in_array( $secure, array( 'tls', 'ssl' ), true ) ? $secure : '';
		$mailer->SMTPAutoTLS = '' !== $mailer->SMTPSecure;
		$mailer->SMTPAuth    = '' !== $user;
		$mailer->Username    = $user;
		$mailer->Password    = self::setting( 'ZB_SMTP_PASSWORD' );
		// phpcs:enable
	}

	/**
	 * Sender address.
	 *
	 * @param string $address Default of WordPress (wordpress@host).
	 */
	public function from( string $address ): string {
		$from = sanitize_email( self::setting( 'ZB_SMTP_FROM' ) );

		return '' !== $from ? $from : $address;
	}

	/**
	 * Sender name: the constant, else the site title instead of "WordPress".
	 *
	 * @param string $name Default of WordPress.
	 */
	public function from_name( string $name ): string {
		$from = self::setting( 'ZB_SMTP_FROM_NAME', wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );

		return '' !== $from ? $from : $name;
	}

	/**
	 * Value of a wp-config.php constant as a string.
	 *
	 * @param string $name     Constant name.
	 * @param string $fallback Value when it is not defined.
	 */
	private static function setting( string $name, string $fallback = '' ): string {
		if ( ! defined( $name ) ) {
			return $fallback;
		}

		$value = constant( $name );

		return is_scalar( $value ) ? trim( (string) $value ) : $fallback;
	}
}
