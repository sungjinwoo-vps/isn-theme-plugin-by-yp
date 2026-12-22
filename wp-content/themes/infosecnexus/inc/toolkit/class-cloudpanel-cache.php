<?php
/**
 * Keep the CloudPanel page cache in sync with editorial changes.
 *
 * @package InfoSecNexus
 */

declare(strict_types=1);

namespace InfoSecNexus\Theme\Toolkit;

/** CloudPanel injects its controller into web requests, but not WP-CLI cron. */
final class CloudPanel_Cache {
	private const RETRY = 'infosecnexus_retry_varnish_purge';
	private static string $tag = '';
	private static bool $pending = false;

	/** Use the active CloudPanel controller, or its site settings in WP-CLI. */
	public static function boot(): void {
		if ( ( defined( 'ISN_DESIGN_PREVIEW' ) && ISN_DESIGN_PREVIEW ) || 'production' !== wp_get_environment_type() ) {
			return;
		}

		$controller = $GLOBALS['clpVarnish'] ?? null;
		if ( defined( 'VARNISH_WORDPRESS_CONTROLLER_VERSION' ) && $controller instanceof \ClpVarnish ) {
			if ( ! $controller->isEnabled() ) {
				return;
			}
			$server = (string) $controller->getServer();
			$tag    = $controller::getCacheTagPrefix();
		} elseif ( defined( 'WP_CLI' ) && WP_CLI ) {
			// Only use the current site's standard CloudPanel document root.
			if ( 'htdocs' !== basename( dirname( ABSPATH ) ) || basename( ABSPATH ) !== wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) {
				return;
			}
			$path = dirname( ABSPATH, 2 ) . '/.varnish-cache/settings.json';
			if ( ! is_readable( $path ) ) {
				return;
			}
			$settings = wp_json_file_decode( $path, array( 'associative' => true ) );
			if ( true !== ( $settings['enabled'] ?? false ) ) {
				return;
			}
			$server = $settings['server'] ?? '';
			$tag    = $settings['cacheTagPrefix'] ?? '';
		} else {
			return;
		}

		if ( ! is_string( $server ) || ! preg_match( '~^(?:http://)?(?:127\.0\.0\.1|localhost):6081/?$~iD', $server )
			|| ! is_string( $tag ) || ! preg_match( '/^[a-zA-Z0-9_-]{4,64}$/D', $tag ) ) {
			return;
		}
		// Bound staleness even if purging fails. Never enable or extend caching.
		if ( $controller instanceof \ClpVarnish && $controller::getCacheLifetime() > 5 * MINUTE_IN_SECONDS ) {
			$controller::setCacheLifetime( 5 * MINUTE_IN_SECONDS );
		}
		self::$tag = $tag;
		add_action( 'transition_post_status', array( __CLASS__, 'post_changed' ), 10, 3 );
		add_action( 'deleted_post', array( __CLASS__, 'post_deleted' ), 10, 2 );
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 100 );
		add_action( self::RETRY, array( __CLASS__, 'queue' ) );
	}

	/** Cover manual edits, scheduled posts, publishing and unpublishing. */
	public static function post_changed( string $new, string $old, \WP_Post $post ): void {
		if ( ( 'publish' === $old || 'publish' === $new ) && in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
			self::queue();
		}
	}

	/** A permanent delete can skip the transition to trash. */
	public static function post_deleted( int $id, \WP_Post $post ): void {
		self::post_changed( 'deleted', $post->post_status, $post );
	}

	/** Coalesce changes to articles, listings, feeds and artwork in one purge. */
	public static function queue(): bool {
		self::$pending = '' !== self::$tag;
		return self::$pending;
	}

	/** Only contact loopback. A site tag covers listings missing the changed post's tag. */
	public static function flush(): void {
		if ( ! self::$pending ) {
			return;
		}
		self::$pending = false;
		$response = wp_remote_request(
			'http://127.0.0.1:6081/',
			array(
				'method'      => 'PURGE',
				'timeout'     => 2,
				'redirection' => 0,
				'headers'     => array( 'X-Cache-Tags' => self::$tag ),
			)
		);
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( ( $code < 200 || $code >= 300 ) && ! did_action( self::RETRY ) && ! wp_next_scheduled( self::RETRY ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::RETRY );
		}
	}
}
