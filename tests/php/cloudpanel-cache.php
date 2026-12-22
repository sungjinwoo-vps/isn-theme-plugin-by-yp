<?php
/** Standalone cache checks. No HTTP or WordPress database connections. */
declare(strict_types=1);

use InfoSecNexus\Theme\Toolkit\CloudPanel_Cache;
use InfoSecNexus\Theme\Toolkit\Demo_Content;

define( 'MINUTE_IN_SECONDS', 60 );
define( 'ABSPATH', '/home/fixture/htdocs/example.test/' );
define( 'VARNISH_WORDPRESS_CONTROLLER_VERSION', '0.0.1' );

final class ClpVarnish {
	public static int $ttl = 604800;
	public static string $tag = 'abcd';
	public string $server = '127.0.0.1:6081';
	public bool $enabled = true;
	public function isEnabled(): bool { return $this->enabled; }
	public function getServer(): string { return $this->server; }
	public static function getCacheTagPrefix(): string { return self::$tag; }
	public static function getCacheLifetime(): int { return self::$ttl; }
	public static function setCacheLifetime( int $ttl ): void { self::$ttl = $ttl; }
}
final class WP_Post {
	public function __construct( public string $post_type, public string $post_status ) {}
}
function check( bool $ok, string $message ): void {
	if ( ! $ok ) { throw new RuntimeException( $message ); }
}
function wp_get_environment_type(): string { return $GLOBALS['environment']; }
function home_url( string $path ): string { return 'https://example.test' . $path; }
function wp_parse_url( string $url, int $component ) { return parse_url( $url, $component ); }
function get_option( string $key ) { return false; }
function get_page_by_path( string $path ) { return null; }
function wp_cache_flush(): void {}
function apply_filters( string $hook, $value ) { return $value; }
function absint( int $value ): int { return abs( $value ); }
function add_action( string $hook, $callback ): void { $GLOBALS['hooks'][ $hook ] = $callback; }
function do_action( string $hook, ...$args ): void {
	if ( isset( $GLOBALS['hooks'][ $hook ] ) ) { $GLOBALS['hooks'][ $hook ]( ...$args ); }
}
function wp_remote_request( string $url, array $args ): int {
	$GLOBALS['requests'][] = array( $url, $args );
	return $GLOBALS['status'];
}
function wp_remote_retrieve_response_code( int $response ): int { return $response; }
function did_action( string $hook ): int { return $GLOBALS['retrying']; }
function wp_next_scheduled( string $hook ): bool { return false; }
function wp_schedule_single_event( int $when, string $hook ): void { $GLOBALS['scheduled'][] = $hook; }

require_once dirname( __DIR__, 2 ) . '/wp-content/themes/infosecnexus/inc/toolkit/class-demo-content.php';

$environment = 'production';
$requests = $hooks = $scheduled = array();
$status = 200;
$retrying = 0;
CloudPanel_Cache::boot();
check( ! CloudPanel_Cache::queue(), 'No controller' );
Demo_Content::purge_public_cache( array() );
check( array_column( $requests, 0 ) === array( 'https://example.test/', 'https://example.test/llms.txt' ), 'Existing non-CloudPanel path' );
$requests = array();
$clpVarnish = new ClpVarnish();
$environment = 'staging';
CloudPanel_Cache::boot();
$environment = 'production';
$clpVarnish->enabled = false;
CloudPanel_Cache::boot();
$clpVarnish->enabled = true;
$clpVarnish->server = 'other.example.test:6081';
CloudPanel_Cache::boot();
$clpVarnish->server = '127.0.0.1:6081';
ClpVarnish::$tag = "abcd\r\nInvalid: second";
CloudPanel_Cache::boot();
check( ! $hooks && ! CloudPanel_Cache::queue() && ClpVarnish::$ttl === 604800, 'Unrelated or invalid configurations must be untouched' );
ClpVarnish::$tag = 'abcd';
foreach ( array( 0 => 0, 60 => 60, 604800 => 300 ) as $before => $expected ) {
	ClpVarnish::$ttl = $before;
	CloudPanel_Cache::boot();
	check( ClpVarnish::$ttl === $expected, 'Never enable or extend caching' );
}
do_action( 'transition_post_status', 'draft', 'new', new WP_Post( 'post', 'draft' ) );
do_action( 'transition_post_status', 'publish', 'new', new WP_Post( 'attachment', 'publish' ) );
do_action( 'shutdown' );
check( ! $requests, 'No purges for drafts, attachments or reads' );
do_action( 'transition_post_status', 'publish', 'publish', new WP_Post( 'post', 'publish' ) );
do_action( 'shutdown' );
check( 1 === count( $requests ), 'Manual edit' );
do_action( 'transition_post_status', 'publish', 'future', new WP_Post( 'post', 'publish' ) );
Demo_Content::purge_public_cache( array() );
Demo_Content::purge_public_cache( array() );
do_action( 'shutdown' );
do_action( 'shutdown' );
check( 2 === count( $requests ), 'One purge for all changed articles and listings' );
foreach ( $requests as [ $url, $args ] ) {
	check( 'http://127.0.0.1:6081/' === $url && 'PURGE' === $args['method'] && 0 === $args['redirection'], 'Loopback only' );
	check( array( 'X-Cache-Tags' => 'abcd' ) === $args['headers'], 'Only the current site tag' );
}
check( ! $scheduled, 'Successful purge' );
$status = 503;
do_action( 'transition_post_status', 'trash', 'publish', new WP_Post( 'page', 'trash' ) );
do_action( 'shutdown' );
check( array( 'infosecnexus_retry_varnish_purge' ) === $scheduled, 'Retry after failure' );
$retrying = 1;
do_action( $scheduled[0] );
do_action( 'shutdown' );
check( 4 === count( $requests ) && 1 === count( $scheduled ), 'One retry, no infinite loop' );
echo "PASS CloudPanel invalidation, TTL, fallback, batching and retry.\n";
