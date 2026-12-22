<?php
/**
 * Live cybersecurity source collection and daily briefing generation.
 *
 * @package InfoSecNexus
 */

declare(strict_types=1);

namespace InfoSecNexus\Theme\Toolkit;

require_once __DIR__ . '/class-reviewed-vendor-evidence.php';
require_once __DIR__ . '/class-patch-guide.php';

/**
 * Collect structured security data from authoritative public sources.
 */
final class Live_Intelligence {
	private const CACHE_KEY = 'infosecnexus_live_intelligence_cache';
	private const LAST_GOOD_OPTION = 'infosecnexus_live_intelligence_last_good';
	private const STATUS_OPTION = 'infosecnexus_live_intelligence_status';
	private const SOURCE_HEALTH_OPTION = 'infosecnexus_live_source_health';
	private const TOPIC_OPTION = 'infosecnexus_topic_updates';
	private const SOURCE_CACHE_PREFIX = 'infosecnexus_live_source_';
	private const SOURCE_LAST_GOOD_PREFIX = 'infosecnexus_live_source_last_good_';
	private const SOURCE_ALERT_PREFIX = 'infosecnexus_live_source_alert_';
	private const NVD_RETRY_KEY = 'infosecnexus_nvd_retry_after';
	private const CISA_MAXIMUM_BYTES = 12 * 1024 * 1024;
	private const CACHE_TTL = 15 * MINUTE_IN_SECONDS;
	private const CRITICAL_SOURCE_TTL = 15 * MINUTE_IN_SECONDS;
	private const GENERAL_SOURCE_TTL = 30 * MINUTE_IN_SECONDS;
	private const LOOKBACK_DAYS = 7;
	private const MAX_ITEMS = 220;
	private const CONTENT_SCHEMA_VERSION = '12';
	private static float $nvd_last_request = 0.0;

	/**
	 * Hide retired generator notes immediately while the database migration runs.
	 */
	public static function boot(): void {
		add_filter( 'the_content', array( __CLASS__, 'filter_reader_content' ), 8 );
	}

	/**
	 * Keep internal collection and validation notes out of reader-facing posts.
	 *
	 * @param string $content Filtered post content.
	 */
	public static function filter_reader_content( string $content ): string {
		if ( is_admin() || ! is_singular( 'post' ) ) {
			return $content;
		}

		return self::clean_legacy_article( $content );
	}

	/**
	 * Collect and normalize current source data.
	 *
	 * @param bool $force Ignore the short-lived source cache.
	 * @return array<string,mixed>
	 */
	public static function collect( bool $force = false ): array {
		if ( ! $force ) {
			$cached = get_transient( self::CACHE_KEY );
			if ( is_array( $cached ) && ! empty( $cached['items'] ) ) {
				return $cached;
			}
		}

		$items     = array();
		$statuses  = array();
		$health    = get_option( self::SOURCE_HEALTH_OPTION, array() );
		$health    = is_array( $health ) ? $health : array();
		$all_fresh = true;

		foreach ( self::source_definitions() as $key => $source ) {
			$collected        = self::collect_source( (string) $key, $source, $force, (array) ( $health[ $key ] ?? array() ) );
			$items            = array_merge( $items, $collected['items'] );
			$statuses[ $key ] = $collected['status'];
			$health[ $key ]   = $collected['health'];
			$all_fresh        = $all_fresh && ! empty( $collected['status']['ok'] ) && empty( $collected['status']['stale'] );
		}

		update_option( self::SOURCE_HEALTH_OPTION, $health, false );

		// A missed feed can retain its last good copy for recovery, but it cannot
		// supply new claims or reference counts to another current source.
		$items = self::normalize_items( self::current_items( $items, $statuses ) );
		if ( empty( $items ) ) {
			$last_good = get_option( self::LAST_GOOD_OPTION, array() );
			if ( is_array( $last_good ) && ! empty( $last_good['items'] ) ) {
				$last_good['stale']          = true;
				$last_good['source_status']  = $statuses;
				$last_good['refresh_failed'] = true;
				self::save_status( $last_good );
				return $last_good;
			}

			$failed = array(
				'checked_at'     => gmdate( 'Y-m-d H:i:s' ),
				'items'          => array(),
				'source_status'  => $statuses,
				'stale'          => true,
				'refresh_failed' => true,
				'fingerprint'    => '',
			);
			self::save_status( $failed );
			return $failed;
		}

		$data = array(
			'checked_at'     => gmdate( 'Y-m-d H:i:s' ),
			'items'          => self::source_pool( $items ),
			'source_status'  => $statuses,
			'stale'          => ! $all_fresh,
			'refresh_failed' => false,
		);
		$data['fingerprint'] = hash(
			'sha256',
			(string) wp_json_encode(
				array_map(
					static function ( array $item ): array {
						return array(
							'id'          => (string) ( $item['id'] ?? '' ),
							'title'       => (string) ( $item['title'] ?? '' ),
							'description' => (string) ( $item['description'] ?? '' ),
							'url'         => (string) ( $item['url'] ?? '' ),
							'published'   => (string) ( $item['published'] ?? '' ),
							'severity'    => (string) ( $item['severity'] ?? '' ),
							'score'       => $item['score'] ?? null,
							'cve'         => (string) ( $item['cve'] ?? '' ),
							'due_date'    => (string) ( $item['due_date'] ?? '' ),
							'action'      => (string) ( $item['action'] ?? '' ),
							'categories'  => (array) ( $item['categories'] ?? array() ),
							'references'  => self::item_references( $item ),
							'active'      => ! empty( $item['active_exploitation'] ),
						);
					},
					$data['items']
				)
			)
		);

		set_transient( self::CACHE_KEY, $data, self::CACHE_TTL );
		self::save_topic_updates( $items );
		update_option( self::LAST_GOOD_OPTION, $data, false );
		self::save_status( $data );

		return $data;
	}

	/**
	 * Describe every primary or authoritative newsroom source and its cadence.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function source_definitions(): array {
		$critical = self::CRITICAL_SOURCE_TTL;
		$general  = self::GENERAL_SOURCE_TTL;

		return array(
			'cisa_kev' => array(
				'label' => 'CISA Known Exploited Vulnerabilities', 'ttl' => $critical, 'critical' => true,
				'callback' => array( __CLASS__, 'collect_cisa_kev' ),
			),
			'nvd' => array(
				'label' => 'NIST National Vulnerability Database', 'ttl' => $critical, 'critical' => true,
				'callback' => array( __CLASS__, 'collect_nvd' ),
			),
			'cisa_advisory' => array(
				'label' => 'CISA Cybersecurity Advisories', 'ttl' => $critical, 'critical' => true,
				'callback' => static fn() => self::collect_feed( 'cisa_advisory', 'CISA Cybersecurity Advisories', 'https://www.cisa.gov/cybersecurity-advisories/all.xml?source=infosecnexus', 14 ),
			),
			'sonicwall_psirt' => array(
				'label' => 'SonicWall PSIRT', 'ttl' => $critical, 'critical' => true,
				'callback' => static fn() => self::collect_feed( 'sonicwall_psirt', 'SonicWall PSIRT', 'https://psirtapi.global.sonicwall.com/api/v1/feed/rss.xml', 16 ),
			),
			'paloalto_psirt' => array(
				'label' => 'Palo Alto Networks Security Advisories', 'ttl' => $critical, 'critical' => true,
				'callback' => static fn() => self::collect_feed( 'paloalto_psirt', 'Palo Alto Networks Security Advisories', 'https://security.paloaltonetworks.com/rss.xml', 16 ),
			),
			'cisco_psirt' => array(
				'label' => 'Cisco Security Advisories', 'ttl' => $critical, 'critical' => true,
				'callback' => static fn() => self::collect_feed( 'cisco_psirt', 'Cisco Security Advisories', 'https://sec.cloudapps.cisco.com/security/center/psirtrss20/CiscoSecurityAdvisory.xml', 16 ),
			),
			'wordpress_security' => array(
				'label' => 'WordPress Security Releases', 'ttl' => $critical, 'critical' => true,
				'callback' => static fn() => self::collect_feed( 'wordpress_security', 'WordPress Security Releases', 'https://wordpress.org/news/category/security/feed/', 12 ),
			),
			'github_advisory' => array(
				'label' => 'GitHub Advisory Database', 'ttl' => $general, 'critical' => false,
				'callback' => array( __CLASS__, 'collect_github_advisories' ),
			),
			'ubuntu' => array(
				'label' => 'Ubuntu Security Notices', 'ttl' => $general, 'critical' => false,
				'callback' => static fn() => self::collect_feed( 'ubuntu', 'Ubuntu Security Notices', 'https://ubuntu.com/security/notices/rss.xml', 16 ),
			),
			'github_security' => array(
				'label' => 'GitHub Security Blog', 'ttl' => $general, 'critical' => false,
				'callback' => static fn() => self::collect_feed( 'github_security', 'GitHub Security Blog', 'https://github.blog/security/feed/', 12 ),
			),
			'aws_security' => array(
				'label' => 'AWS Security Bulletins', 'ttl' => $general, 'critical' => false,
				'callback' => static fn() => self::collect_feed( 'aws_security', 'AWS Security Bulletins', 'https://aws.amazon.com/security/security-bulletins/rss/feed/', 12 ),
			),
			'chrome_security' => array(
				'label' => 'Chrome Releases', 'ttl' => $general, 'critical' => false,
				'callback' => static fn() => self::collect_feed( 'chrome_security', 'Chrome Releases', 'https://chromereleases.googleblog.com/feeds/posts/default?alt=rss', 12, '/\bsecurity (?:fix|update|issue)|\bCVE-\d{4}-/i' ),
			),
			'msrc' => array(
				'label' => 'Microsoft Security Update Guide', 'ttl' => $general, 'critical' => false,
				'callback' => static fn() => self::collect_feed( 'msrc', 'Microsoft Security Update Guide', 'https://api.msrc.microsoft.com/update-guide/rss', 16 ),
			),
			'google_threat_intelligence' => array(
				'label' => 'Google Threat Intelligence', 'ttl' => $general, 'critical' => false,
				'callback' => static fn() => self::collect_feed( 'google_threat_intelligence', 'Google Threat Intelligence', 'https://cloudblog.withgoogle.com/topics/threat-intelligence/rss/', 8 ),
			),
			'microsoft_security' => array(
				'label' => 'Microsoft Security Blog', 'ttl' => $general, 'critical' => false,
				'callback' => static fn() => self::collect_feed( 'microsoft_security', 'Microsoft Security Blog', 'https://www.microsoft.com/en-us/security/blog/feed/', 12 ),
			),
			'openai' => array(
				'label' => 'OpenAI News', 'ttl' => $general, 'critical' => false,
				'callback' => static fn() => self::collect_feed( 'openai', 'OpenAI News', 'https://openai.com/news/rss.xml', 10, '/\b(security|cyber|vulnerab|exploit|incident|safety|red[- ]?team|sandbox|containment|risk)\b/i' ),
			),
		);
	}

	/**
	 * Collect one source with an independent cache and last-good fallback.
	 *
	 * @param string              $key Source key.
	 * @param array<string,mixed> $source Source definition.
	 * @param bool                $force Skip source cache.
	 * @param array<string,mixed> $previous Previous health state.
	 * @return array{items:array<int,array<string,mixed>>,status:array<string,mixed>,health:array<string,mixed>}
	 */
	private static function collect_source( string $key, array $source, bool $force, array $previous ): array {
		$cache_key = self::SOURCE_CACHE_PREFIX . md5( $key );
		$cached    = get_transient( $cache_key );
		$label     = (string) ( $source['label'] ?? $key );
		$now       = gmdate( 'Y-m-d H:i:s' );

		if ( ! $force && (int) ( $previous['next_retry'] ?? 0 ) > time() ) {
			return self::failed_source_result( $key, $label, $previous, true );
		}

		if ( ! $force && is_array( $cached ) && empty( $previous['failure_count'] ) ) {
			$items = is_array( $cached['items'] ?? null ) ? $cached['items'] : array();
			return array(
				'items'  => $items,
				'status' => array(
					'label' => $label, 'ok' => true, 'count' => count( $items ), 'message' => '',
					'checked_at' => (string) ( $cached['checked_at'] ?? $now ), 'last_success' => (string) ( $previous['last_success'] ?? '' ),
					'duration_ms' => 0, 'cached' => true, 'stale' => false, 'failure_count' => (int) ( $previous['failure_count'] ?? 0 ),
				),
				'health' => $previous,
			);
		}

		$started = microtime( true );
		$result  = call_user_func( $source['callback'] );
		$elapsed = (int) round( ( microtime( true ) - $started ) * 1000 );
		if ( ! is_wp_error( $result ) ) {
			$items  = is_array( $result ) ? $result : array();
			// Only a successful, previously notified incident receives one recovery mail.
			if ( ! empty( $previous['failure_count'] ) && 'sent' === ( $previous['incident_notification'] ?? '' ) ) {
				wp_mail(
					Mailer::recipient_email(),
					'InfoSecNexus source recovered: ' . $label,
					sprintf( "%s is responding successfully again. The current check returned %d recent entries.\n\nPrevious failure: %s", $label, count( $items ), (string) ( $previous['last_error'] ?? '' ) )
				);
			}
			delete_transient( self::SOURCE_ALERT_PREFIX . md5( $key ) );
			$health = array(
				'label' => $label, 'last_checked' => $now, 'last_success' => $now, 'duration_ms' => $elapsed,
				'count' => count( $items ), 'failure_count' => 0, 'last_error' => '',
			);
			$payload = array( 'checked_at' => $now, 'items' => $items );
			set_transient( $cache_key, $payload, max( MINUTE_IN_SECONDS, (int) ( $source['ttl'] ?? self::GENERAL_SOURCE_TTL ) ) );
			update_option( self::SOURCE_LAST_GOOD_PREFIX . $key, $payload, false );

			return array(
				'items' => $items,
				'status' => array_merge( $health, array( 'ok' => true, 'message' => '', 'checked_at' => $now, 'cached' => false, 'stale' => false ) ),
				'health' => $health,
			);
		}

		$failures  = (int) ( $previous['failure_count'] ?? 0 ) + 1;
		$message   = self::clean_text( $result->get_error_message(), 28 );
		$last_good = get_option( self::SOURCE_LAST_GOOD_PREFIX . $key, array() );
		$fallback  = is_array( $last_good ) && is_array( $last_good['items'] ?? null ) ? $last_good['items'] : array();
		$error_data = $result->get_error_data();
		$retry_after = is_array( $error_data ) ? max( 0, (int) ( $error_data['retry_after'] ?? 0 ) ) : 0;
		$retry_delay = min( HOUR_IN_SECONDS, max( MINUTE_IN_SECONDS, (int) ( $source['ttl'] ?? self::GENERAL_SOURCE_TTL ) ) * ( 2 ** min( 3, $failures - 1 ) ) );
		$health    = array_merge(
			$previous,
			array(
				'label' => $label, 'last_checked' => $now, 'duration_ms' => $elapsed, 'count' => count( $fallback ),
				'failure_count' => $failures, 'last_error' => $message,
				'next_retry' => time() + max( $retry_delay, $retry_after ),
				'incident_started_at' => (string) ( $previous['incident_started_at'] ?? $now ),
				// Recognize old 12-hour notices once; their transport result was not recorded.
				'incident_notification' => (string) ( $previous['incident_notification'] ?? ( '1' === get_transient( self::SOURCE_ALERT_PREFIX . md5( $key ) ) ? 'legacy' : 'pending' ) ),
			)
		);
		delete_transient( $cache_key );
		if ( ! empty( $source['critical'] ) && $failures >= 3 && 'pending' === $health['incident_notification'] ) {
			if ( self::maybe_alert_source_failure( $key, $label, $message, $failures ) ) {
				$health['incident_notification'] = 'sent';
				$health['incident_notified_at'] = $now;
			}
		}

		return self::failed_source_result( $key, $label, $health );
	}

	/**
	 * Preserve last-good entries and their actual check time during an outage.
	 *
	 * @param array<string,mixed> $health Source health.
	 * @return array{items:array<int,array<string,mixed>>,status:array<string,mixed>,health:array<string,mixed>}
	 */
	private static function failed_source_result( string $key, string $label, array $health, bool $retry_pending = false ): array {
		$last_good = get_option( self::SOURCE_LAST_GOOD_PREFIX . $key, array() );
		$fallback = is_array( $last_good ) && is_array( $last_good['items'] ?? null ) ? $last_good['items'] : array();
		return array(
			'items' => $fallback,
			'status' => array_merge( $health, array( 'label' => $label, 'ok' => false, 'message' => (string) ( $health['last_error'] ?? '' ), 'checked_at' => (string) ( $health['last_checked'] ?? '' ), 'cached' => false, 'stale' => true, 'retry_pending' => $retry_pending ) ),
			'health' => $health,
		);
	}

	/**
	 * Notify once per incident; a rejected mail transport can retry after an hour.
	 */
	private static function maybe_alert_source_failure( string $key, string $label, string $message, int $failures ): bool {
		$alert_key = self::SOURCE_ALERT_PREFIX . md5( $key );
		if ( get_transient( $alert_key ) ) {
			return false;
		}
		set_transient( $alert_key, 'attempt', HOUR_IN_SECONDS );
		return wp_mail(
			Mailer::recipient_email(),
			'InfoSecNexus source warning: ' . $label,
			sprintf( "%s has failed %d consecutive checks. The last-good copy remains in use when available.\n\n%s", $label, $failures, $message )
		);
	}

	/**
	 * Return the latest source status for the setup screen.
	 *
	 * @return array<string,mixed>
	 */
	public static function status(): array {
		$status = get_option( self::STATUS_OPTION, array() );
		return is_array( $status ) ? $status : array();
	}

	/**
	 * Return the reader-facing article schema version.
	 */
	public static function content_schema_version(): string {
		return self::CONTENT_SCHEMA_VERSION;
	}

	/**
	 * Build a factual article without imposing the new-story age or quota limits.
	 * Existing managed posts can use this during an explicit content migration.
	 *
	 * @return array<string,mixed>
	 */
	public static function article_for_item( array $item, string $date ): array {
		$item = Reviewed_Vendor_Evidence::apply( self::item( $item ) );
		return array(
			'content'     => '' !== self::extract_primary_cve( $item ) ? self::render_breaking_article( $date, $item ) : self::render_news_article( $item ),
			'sources'     => self::source_pairs( array( $item ) ),
			'fingerprint' => hash( 'sha256', self::CONTENT_SCHEMA_VERSION . '|breaking-2|' . self::story_key( $item ) . '|' . self::items_fingerprint( array( $item ) ) ),
			'item'        => $item,
		);
	}

	/**
	 * Compatibility name for the guarded historical-post migration.
	 *
	 * @return array<string,mixed>
	 */
	public static function render_for_existing( array $item, string $date ): array {
		return self::article_for_item( self::enrich_cve_item( $item ), $date );
	}

	/**
	 * Enrich a valid identifier from its CNA record; never fetch a source-supplied URL.
	 * This runs only during publication/CLI, with a six-hour per-CVE cache.
	 *
	 * @return array<string,mixed>
	 */
	public static function enrich_cve_item( array $item, bool $force = false ): array {
		$item = Reviewed_Vendor_Evidence::strip( $item );
		$cve = self::extract_primary_cve( $item );
		if ( '' === $cve ) {
			return $item;
		}
		$key = 'infosecnexus_cve_evidence_' . strtolower( $cve );
		$record = $force ? false : get_transient( $key );
		if ( false === $record ) {
			$record = self::fetch_json( 'https://cveawg.mitre.org/api/cve/' . rawurlencode( $cve ) );
			if ( is_wp_error( $record ) || $cve !== (string) ( $record['cveMetadata']['cveId'] ?? '' ) || 'PUBLISHED' !== (string) ( $record['cveMetadata']['state'] ?? '' ) ) {
				set_transient( $key, array(), 15 * MINUTE_IN_SECONDS );
				return Reviewed_Vendor_Evidence::apply( $item );
			}
			set_transient( $key, $record, 6 * HOUR_IN_SECONDS );
		}
		if ( ! is_array( $record ) || empty( $record ) ) {
			return Reviewed_Vendor_Evidence::apply( $item );
		}
		return Reviewed_Vendor_Evidence::apply( self::merge_cve_evidence( $item, $record ) );
	}

	/** Preserve the CNA's exact structured claims and their provenance. */
	private static function merge_cve_evidence( array $item, array $record ): array {
		$cve = (string) ( $record['cveMetadata']['cveId'] ?? '' );
		$cna = (array) ( $record['containers']['cna'] ?? array() );
		$authority = 'CVE CNA: ' . (string) ( $cna['providerMetadata']['shortName'] ?? $record['cveMetadata']['assignerShortName'] ?? 'assigning authority' );
		$url = 'https://www.cve.org/CVERecord?id=' . rawurlencode( $cve );
		// A fresh record replaces this CNA's earlier claims instead of accumulating
		// mutually contradictory ranges and scores across historical refreshes.
		$had_cna_metrics = count( (array) ( $item['metrics'] ?? array() ) );
		foreach ( array( 'metrics', 'affected_versions' ) as $field ) {
			$item[ $field ] = array_values( array_filter( (array) ( $item[ $field ] ?? array() ), static fn( array $row ): bool => $url !== (string) ( $row['url'] ?? '' ) ) );
		}
		$had_cna_metrics = $had_cna_metrics > count( $item['metrics'] );
		if ( $url === (string) ( $item['technical_url'] ?? '' ) ) {
			unset( $item['technical_description'], $item['technical_source'], $item['technical_url'], $item['solutions'], $item['workarounds'] );
		}
		$item['cve'] = $cve;
		$item['cve_published'] = (string) ( $record['cveMetadata']['datePublished'] ?? '' );
		$item['modified'] = (string) ( $record['cveMetadata']['dateUpdated'] ?? $item['modified'] ?? '' );
		$description = self::english_value( (array) ( $cna['descriptions'] ?? array() ) );
		if ( '' !== $description ) {
			$item['technical_description'] = self::clean_text( $description, 1200 );
			$item['technical_source'] = $authority;
			$item['technical_url'] = $url;
		}
		foreach ( array( 'solutions', 'workarounds' ) as $field ) {
			$value = self::english_value( (array) ( $cna[ $field ] ?? array() ) );
			if ( '' !== $value ) {
				$item[ $field ] = self::clean_text( $value, 1000 );
			}
		}
		$weaknesses = array_values( array_diff( (array) ( $item['weaknesses'] ?? array() ), (array) ( $item['cna_weaknesses'] ?? array() ) ) );
		$item['cna_weaknesses'] = array();
		foreach ( (array) ( $cna['problemTypes'] ?? array() ) as $problem ) {
			foreach ( (array) ( $problem['descriptions'] ?? array() ) as $weakness ) {
				if ( 0 === stripos( (string) ( $weakness['lang'] ?? '' ), 'en' ) ) {
					$weakness_value = self::clean_text( (string) ( $weakness['description'] ?? $weakness['cweId'] ?? '' ), 20 );
					$weaknesses[] = $weakness_value;
					$item['cna_weaknesses'][] = $weakness_value;
				}
			}
		}
		$item['weaknesses'] = array_values( array_unique( array_filter( $weaknesses ) ) );
		$affected = (array) ( $item['affected_versions'] ?? array() );
		foreach ( (array) ( $cna['affected'] ?? array() ) as $product ) {
			$name = trim( (string) ( $product['vendor'] ?? '' ) . ' ' . (string) ( $product['product'] ?? $product['packageName'] ?? '' ) );
			if ( ! empty( $product['platforms'] ) ) {
				$name .= ' (' . implode( ', ', array_map( 'strval', (array) $product['platforms'] ) ) . ')';
			}
			if ( '' === trim( (string) ( $item['vendor'] ?? '' ) ) && ! empty( $product['vendor'] ) ) {
				$item['vendor'] = (string) $product['vendor'];
			}
			if ( '' === trim( (string) ( $item['product'] ?? '' ) ) && ! empty( $product['product'] ) ) {
				$item['product'] = (string) $product['product'];
			}
			foreach ( (array) ( $product['versions'] ?? array() ) as $version ) {
				$range = (string) ( $version['version'] ?? '' );
				if ( isset( $version['lessThan'] ) ) {
					$range .= ' to < ' . (string) $version['lessThan'];
				} elseif ( isset( $version['lessThanOrEqual'] ) ) {
					$range .= ' to <= ' . (string) $version['lessThanOrEqual'];
				}
				foreach ( (array) ( $version['changes'] ?? array() ) as $change ) {
					$range .= '; status becomes ' . (string) ( $change['status'] ?? 'unknown' ) . ' at ' . (string) ( $change['at'] ?? '' );
				}
				if ( ! empty( $version['versionType'] ) ) {
					$range .= ' (version type: ' . (string) $version['versionType'] . ')';
				}
				$affected[] = array( 'product' => $name, 'affected' => $range, 'status' => (string) ( $version['status'] ?? 'unknown' ), 'source' => $authority, 'url' => $url );
			}
			if ( ! empty( $product['defaultStatus'] ) ) {
				$affected[] = array( 'product' => $name, 'affected' => 'Versions outside the explicitly listed ranges', 'status' => (string) $product['defaultStatus'], 'source' => $authority, 'url' => $url );
			}
		}
		$item['affected_versions'] = self::unique_evidence( $affected );
		$metrics = (array) ( $item['metrics'] ?? array() );
		foreach ( (array) ( $cna['metrics'] ?? array() ) as $metric ) {
			foreach ( array( 'cvssV4_0', 'cvssV3_1', 'cvssV3_0', 'cvssV2_0' ) as $format ) {
				$data = (array) ( $metric[ $format ] ?? array() );
				if ( isset( $data['baseScore'] ) && is_numeric( $data['baseScore'] ) ) {
					$metrics[] = array( 'score' => (float) $data['baseScore'], 'version' => (string) ( $data['version'] ?? '' ), 'vector' => (string) ( $data['vectorString'] ?? '' ), 'severity' => (string) ( $data['baseSeverity'] ?? '' ), 'source' => $authority, 'url' => $url );
				}
			}
		}
		$item['metrics'] = self::unique_evidence( $metrics );
		if ( $had_cna_metrics ) {
			$item['score'] = null;
		}
		foreach ( $item['metrics'] as $metric ) {
			if ( isset( $metric['score'] ) && is_numeric( $metric['score'] ) && ( ! isset( $item['score'] ) || ! is_numeric( $item['score'] ) || (float) $metric['score'] > (float) $item['score'] ) ) {
				$item['score'] = (float) $metric['score'];
			}
		}
		$references = array();
		foreach ( (array) ( $cna['references'] ?? array() ) as $reference ) {
			$reference_url = esc_url_raw( (string) ( $reference['url'] ?? '' ) );
			if ( '' !== $reference_url ) {
				$references[] = array( 'source' => 'CNA-linked reference', 'title' => self::clean_text( (string) ( $reference['name'] ?? wp_parse_url( $reference_url, PHP_URL_HOST ) ?? 'Reference' ), 20 ), 'url' => $reference_url );
			}
		}
		// Deduplicate references by URL only after every fresh source row is added.
		// Removing identical rows first makes duplicate-URL aliases alternate their
		// winning labels on every refresh. The canonical CNA title also wins over
		// self-references included in the source's own reference array.
		$references[] = array( 'source' => $authority, 'title' => $cve . ' CNA record', 'url' => $url );
		$fresh_references = array();
		foreach ( $references as $reference ) {
			$fresh_references[ $reference['url'] ] = $reference;
		}
		$references = array();
		foreach ( self::item_references( $item ) as $reference ) {
			$reference_url = (string) ( $reference['url'] ?? '' );
			if ( isset( $fresh_references[ $reference_url ] ) ) {
				$references[] = $fresh_references[ $reference_url ];
				unset( $fresh_references[ $reference_url ] );
			} elseif ( 'CNA-linked reference' !== (string) ( $reference['source'] ?? '' ) && $url !== $reference_url ) {
				$references[] = $reference;
			}
		}
		$item['references'] = array_merge( $references, array_values( $fresh_references ) );
		return self::item( $item );
	}

	/** Pick an English CVE schema value without combining languages. */
	private static function english_value( array $rows ): string {
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && 0 === stripos( (string) ( $row['lang'] ?? '' ), 'en' ) ) {
				return (string) ( $row['value'] ?? '' );
			}
		}
		return '';
	}

	/** Remove duplicate structured source claims while preserving source order. */
	private static function unique_evidence( array $rows ): array {
		$unique = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$unique[ hash( 'sha256', (string) wp_json_encode( $row ) ) ] = $row;
			}
		}
		return array_values( $unique );
	}

	/**
	 * Build one canonical rolling brief plus conservative breaking stories.
	 *
	 * @param string              $date Human-readable site date.
	 * @param array<string,mixed> $data Normalized live source data.
	 * @return array<int,array<string,mixed>>
	 */
	public static function daily_posts( string $date, array $data ): array {
		$items = is_array( $data['items'] ?? null ) ? $data['items'] : array();
		if ( empty( $items ) || ! empty( $data['refresh_failed'] ) ) {
			return array();
		}
		$items = self::current_items( $items, (array) ( $data['source_status'] ?? array() ) );
		$selected = self::select_rolling_items( $items );
		if ( ! $selected ) {
			return array();
		}
		// Only enrich the short list shown to readers.
		foreach ( array_keys( $selected ) as $selected_index ) {
			$selected[ $selected_index ] = self::enrich_cve_item( $selected[ $selected_index ] );
		}
		$item_ids   = array_values( array_filter( array_map( static fn( array $item ): string => (string) ( $item['id'] ?? '' ), $selected ) ) );
		$excerpt = self::brief_lead( $selected );
		$source_state = array();
		foreach ( (array) ( $data['source_status'] ?? array() ) as $key => $status ) {
			$source_state[ $key ] = array( ! empty( $status['ok'] ), ! empty( $status['stale'] ) );
		}
		ksort( $source_state );
		$fingerprint = hash( 'sha256', self::CONTENT_SCHEMA_VERSION . '|rolling-6|' . $date . '|' . self::items_fingerprint( $selected ) . '|' . (string) wp_json_encode( $source_state ) . '|' . (string) wp_json_encode( self::brief_remediation_guides() ) );
		$posts = array(
			array(
				'kind'        => 'rolling',
				'story_key'   => 'rolling-live-cybersecurity',
				'title'       => sprintf( 'Live Cybersecurity Brief for %s: Active Threats, CVEs, and Vendor Advisories', $date ),
				'slug'        => 'live-cybersecurity-brief',
				'dated_slug'  => false,
				'categories'  => array( 'cybersecurity' ),
				'excerpt'     => $excerpt,
				'content'     => self::render_rolling_article( $date, $selected, $data ),
				'sources'     => self::source_pairs( $selected ),
				'fingerprint' => $fingerprint,
				'source_ids'  => $item_ids,
				'severity'    => self::brief_severity( $selected ),
				'score'       => self::brief_score( $selected ),
				'evidence'    => $selected,
			),
		);

		$stories = array();
		foreach ( $items as $item ) {
			if ( count( $stories ) >= 2 || ! self::is_breaking_item( $item ) ) {
				continue;
			}
			$story_key = self::story_key( $item );
			$title     = (string) ( $item['title'] ?? '' );
			$summary   = self::clean_text( (string) ( $item['description'] ?? '' ), 42 );
			if ( '' === $story_key || isset( $stories[ $story_key ] ) || '' === $title || '' === $summary ) {
				continue;
			}
			$stories[ $story_key ] = true;
			$item = self::enrich_cve_item( $item );
			$slug_title = trim( (string) preg_replace( '/\b' . preg_quote( $story_key, '/' ) . '\b\s*:?/i', '', $title ) );

			$posts[] = array(
				'kind'        => 'breaking',
				'story_key'   => $story_key,
				'title'       => $title,
				'slug'        => sanitize_title( $story_key . '-' . wp_trim_words( $slug_title, 7, '' ) ),
				'dated_slug'  => false,
				'categories'  => array_values( array_unique( (array) ( $item['categories'] ?? array( 'cybersecurity' ) ) ) ),
				'excerpt'     => $summary,
				'content'     => '' !== self::extract_primary_cve( $item ) ? self::render_breaking_article( $date, $item ) : self::render_news_article( $item ),
				'sources'     => self::source_pairs( array( $item ) ),
				'fingerprint' => hash( 'sha256', self::CONTENT_SCHEMA_VERSION . '|breaking-2|' . $story_key . '|' . self::items_fingerprint( array( $item ) ) ),
				'source_ids'  => array( (string) ( $item['id'] ?? $story_key ) ),
				'severity'    => (string) ( $item['severity'] ?? 'Known Exploited' ),
				'score'       => $item['score'] ?? null,
				'evidence'    => array( $item ),
			);
		}

		return $posts;
	}

	/** Exclude failed, undated, future and unrelated material before ranking. */
	private static function current_items( array $items, array $statuses ): array {
		$now = time();
		return array_values( array_filter( $items, static function ( array $item ) use ( $statuses, $now ): bool {
			$key = $item['source_key'] ?? '';
			$status = $statuses[ $key ] ?? array();
			$time = strtotime( (string) ( $item['published'] ?? '' ) );
			if ( ! empty( $status['stale'] ) || ! ( $status['ok'] ?? true ) || false === $time || $time > $now
				|| $time < $now - self::LOOKBACK_DAYS * DAY_IN_SECONDS || self::is_catalog_roundup( $item ) ) {
				return false;
			}
			$title = (string) ( $item['title'] ?? '' );
			if ( 'chrome_security' === $key && ! preg_match( '/\bstable channel\b/i', $title ) ) {
				return false;
			}
			if ( 'google_threat_intelligence' === $key ) {
				return 'cloud.google.com' === wp_parse_url( $item['url'], PHP_URL_HOST );
			}
			if ( self::is_report( $item ) && ( preg_match( '/\b(webinar|sponsored|register now|join us|awards?|customer story|announcing|introducing|meet our)\b/i', $title )
				|| preg_match( '~/customer-stories/|/customers/|/events/~i', (string) ( $item['url'] ?? '' ) ) ) ) {
				return false;
			}
			return ! self::is_report( $item ) || (bool) preg_match( '/\b(security|cyber\w*|attacks?|malware|ransomware|breach\w*|phishing|threats?|vulnerabilit\w*|exploits?|defen[cs]e\w*|passwords?|authentication|incidents?|code scanning|CodeQL)\b/i', $title );
		} ) );
	}

	/** Reserve room for smaller feeds before applying the overall storage limit. */
	private static function source_pool( array $items ): array {
		if ( count( $items ) <= self::MAX_ITEMS ) {
			return $items;
		}
		$counts = $keep = array();
		foreach ( $items as $index => $item ) {
			$key = (string) ( $item['source_key'] ?? '' );
			$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
			if ( $counts[ $key ] <= 3 ) {
				$keep[ $index ] = $item;
			}
		}
		foreach ( $items as $index => $item ) {
			if ( count( $keep ) >= self::MAX_ITEMS ) {
				break;
			}
			$keep[ $index ] = $item;
		}
		ksort( $keep );
		return array_slice( array_values( $keep ), 0, self::MAX_ITEMS );
	}

	/** The catalog already supplies the individual records behind these roundup headlines. */
	private static function is_catalog_roundup( array $item ): bool {
		return 'cisa_advisory' === ( $item['source_key'] ?? '' )
			&& 1 === preg_match( '/\bCISA adds?\b.*\bknown exploited vulnerabilit(?:y|ies)\b/i', (string) ( $item['title'] ?? '' ) );
	}

	/** Distinguish security reporting from product advisories and generic release notes. */
	private static function is_report( array $item ): bool {
		return in_array( $item['source_key'] ?? '', array( 'github_security', 'microsoft_security', 'openai', 'google_threat_intelligence' ), true );
	}

	/** A report can cover several products. Its first mentioned CVE is not its identity. */
	private static function is_grouped( array $item ): bool {
		if ( self::is_report( $item ) ) {
			return true;
		}
		if ( ! in_array( $item['source_key'] ?? '', array( 'cisa_advisory', 'ubuntu', 'cisco_psirt', 'wordpress_security', 'paloalto_psirt', 'sonicwall_psirt', 'aws_security', 'chrome_security', 'msrc' ), true ) ) {
			return false;
		}
		$text = implode( ' ', array( $item['title'] ?? '', $item['description'] ?? '', $item['technical_description'] ?? '' ) );
		preg_match_all( '/\bCVE-\d{4}-\d{4,}\b/i', strtoupper( $text ), $ids );
		return count( array_unique( $ids[0] ) ) > 1;
	}

	/** Strip feed boilerplate and Markdown formatting before escaping the visible summary. */
	private static function reader_summary( string $text ): string {
		$text = (string) preg_replace( '/\s+The post .+?(?: appeared first on |&hellip;|…).*$/iu', '', $text );
		$text = (string) preg_replace( '/^\s*(?:#{1,6}\s*)?(?:\*{2})?(?:summary|overview|description)(?:\*{2})?[\s:]+/iu', '', $text );
		$text = (string) preg_replace( '~\[([^\]]+)\]\(https?://[^)]+\)~i', '$1', $text );
		$text = (string) preg_replace( '/\s+#{1,6}\s+.*$/u', '', $text );
		$text = str_replace( array( '**', chr( 96 ) ), '', $text );
		return str_replace( '&hellip;', '…', self::clean_text( $text, 70 ) );
	}

	/** Headlines without substantive details can remain in the dated archive links. */
	private static function brief_summary( array $item ): string {
		$text = trim( (string) ( $item['description'] ?? '' ) );
		$key = $item['source_key'] ?? '';
		if ( 'aws_security' === $key ) {
			$text = (string) preg_replace( '/^Bulletin ID:.+?Description:\s*/i', '', $text );
		} elseif ( 'chrome_security' === $key ) {
			$text = (string) preg_replace( '/\s+(?:A full list of changes|If you find new issues|Security Fixes and Rewards).*/i', '', $text );
		} elseif ( 'ubuntu' === $key && preg_match( '/This update corrects flaws in the following subsystems:\s*[-–]\s*([^;]+);\s*[-–]\s*([^;]+);\s*[-–]\s*([^;]+);/ui', $text, $parts ) ) {
			$text = sprintf( 'Ubuntu lists fixes for %s, %s and %s among the affected subsystems. See the notice for the complete list and packages for each release.', $parts[1], $parts[2], $parts[3] );
		}
		$text = self::reader_summary( $text );
		if ( $text === ( $item['title'] ?? '' ) || preg_match( '/^(?:information (?:published|updated)|details unavailable|no description(?: available)?|n\/a)[. ]*$/iD', $text ) ) {
			return '';
		}
		if ( self::is_report( $item ) && ! empty( $item['source'] ) && preg_match( '/^Learn how (.+)$/i', $text, $matches ) ) {
			$text = $item['source'] . ' explains how ' . $matches[1];
		}
		// Stop before a cut-off sentence. Do not split dotted software versions.
		if ( preg_match( '/^(.+[.!?])\s+[^.!?]*(?:…|\.{3})$/u', $text, $matches ) ) {
			return $matches[1];
		}
		return $text;
	}

	/** Give the reader a dated, attributed headline before the technical details. */
	private static function brief_lead( array $items ): string {
		$lead = $items[0];
		foreach ( $items as $item ) {
			if ( self::is_report( $item ) ) {
				$lead = $item;
				break;
			}
		}
		$time = strtotime( (string) ( $lead['published'] ?? '' ) );
		$date = false !== $time ? ' · ' . wp_date( 'M j', $time ) : '';
		return trim( (string) ( $lead['source'] ?? '' ) . $date . ' — ' . (string) $lead['title'] );
	}

	/** Select a short, varied reading list and retain distinct CVEs as separate evidence. */
	private static function select_rolling_items( array $items ): array {
		$reports = $urgent = $patches = $advisories = $database = array();
		foreach ( $items as $item ) {
			if ( empty( $item['url'] ) || empty( $item['title'] ) || '' === self::brief_summary( $item ) ) {
				continue;
			}
			if ( self::is_report( $item ) ) {
				$reports[] = $item;
			} elseif ( ! empty( $item['active_exploitation'] ) ) {
				$urgent[] = $item;
			} elseif ( Patch_Guide::for_item( $item ) ) {
				$patches[] = $item;
			} elseif ( 'nvd' === ( $item['source_key'] ?? '' ) ) {
				$database[] = $item;
			} else {
				$advisories[] = $item;
			}
		}
		$recent = static fn( array $a, array $b ): int => strtotime( (string) $b['published'] ) <=> strtotime( (string) $a['published'] );
		usort( $reports, $recent );
		usort( $urgent, $recent );
		usort( $patches, $recent );
		usort( $advisories, $recent );
		$selected = $sources = $topics = array();
		foreach ( array_merge( array_slice( $urgent, 0, 3 ), $reports, $patches, $advisories, $database ) as $item ) {
			$source = (string) ( $item['source_key'] ?? '' );
			$limit  = ! empty( $item['active_exploitation'] ) || 'nvd' === $source ? 2 : 1;
			$key    = self::item_identity_key( $item );
			$topic  = self::item_topic_key( $item );
			if ( '' === $key || isset( $selected[ $key ] ) || ( $sources[ $source ] ?? 0 ) >= $limit
				|| ( '' !== $topic && isset( $topics[ $topic ] ) ) ) {
				continue;
			}
			$selected[ $key ] = $item;
			$sources[ $source ] = ( $sources[ $source ] ?? 0 ) + 1;
			$topics[ $topic ] = true;
			if ( count( $selected ) >= 8 ) {
				break;
			}
		}
		return array_values( $selected );
	}

	/**
	 * Render the cross-desk rolling article without internal debug narration.
	 *
	 * @param string                         $date Human-readable date.
	 * @param array<int,array<string,mixed>> $items Current source items.
	 * @param array<string,mixed>            $data Collection metadata.
	 */
	private static function render_rolling_article( string $date, array $items, array $data ): string {
		$sources = self::source_pairs( $items );
		$checked = strtotime( (string) ( $data['checked_at'] ?? '' ) );
		$as_of   = false !== $checked ? wp_date( 'F j, Y g:i a T', $checked ) : $date;
		$content = '<p class="isnx-live-deck">' . esc_html( self::brief_lead( $items ) ) . '</p>';
		$urgent = array();
		foreach ( $items as $item ) {
			if ( ! empty( $item['active_exploitation'] ) && ! empty( $item['product'] ) ) {
				$urgent[] = self::affected_subject( $item, '' );
			}
		}
		if ( $urgent ) {
			$content .= '<p><strong>Reported exploitation:</strong> ' . esc_html( implode( ', ', array_unique( $urgent ) ) ) . '.</p>';
		}
		$content .= '<p><strong>Source snapshot: ' . esc_html( $as_of ) . '.</strong></p><!--more-->';
		$content .= '<h2>Priority scan</h2><table><thead><tr><th scope="col">Story</th><th scope="col">Source date</th><th scope="col">Status</th></tr></thead><tbody>';
		foreach ( $items as $index => $item ) {
			$rating = self::brief_item_rating( $item );
			$label  = self::is_report( $item ) ? 'Publisher report' : ( '' !== $rating ? $rating : 'Advisory' );
			if ( ! empty( $item['active_exploitation'] ) ) {
				$label = 'Known exploited' . ( '' !== $rating ? ' · ' . $rating : '' );
			}
			$published = strtotime( (string) ( $item['published'] ?? '' ) );
			$day = false === $published ? 'Undated' : wp_date( 'M j, Y', $published );
			$content .= '<tr><td><a href="#brief-item-' . (int) $index . '">' . esc_html( self::clean_text( (string) $item['title'], 16 ) ) . '</a></td><td>' . esc_html( $day ) . '</td><td>' . esc_html( $label ) . '</td></tr>';
		}
		$content .= '</tbody></table>';
		$section = '';
		$guides_shown = array();
		foreach ( $items as $index => $item ) {
			$next_section = self::is_report( $item ) ? 'Security news' : ( ! empty( $item['active_exploitation'] ) ? 'Known-exploited priorities' : 'Product advisories' );
			if ( $section !== $next_section ) {
				$content .= '<h2>' . esc_html( $next_section ) . '</h2>';
				$section = $next_section;
			}
			$content .= '<h3 id="brief-item-' . (int) $index . '">' . esc_html( (string) $item['title'] ) . '</h3>';
			$summary = self::brief_summary( $item );
			if ( '' !== $summary && $summary !== $item['title'] ) {
				$content .= '<p>' . esc_html( $summary ) . '</p>';
			}
			$content .= '<p>' . self::source_link( (string) $item['url'], (string) ( $item['source'] ?? 'Official source' ) );
			if ( ! empty( $item['kev_added'] ) && ! empty( $item['kev_url'] ) && $item['kev_url'] !== $item['url'] ) {
				$content .= ' · ' . self::source_link( (string) $item['kev_url'], 'CISA listing on ' . $item['kev_added'] );
			}
			if ( '' !== trim( (string) ( $item['due_date'] ?? '' ) ) ) {
				$content .= ' · Deadline for covered US federal civilian agencies: ' . esc_html( (string) $item['due_date'] );
			}
			$content .= '</p>';
			if ( ! empty( $item['vendor_review']['remediation'] ) ) {
				$content .= '<p>' . esc_html( $item['vendor_review']['remediation'] ) . ' ' . self::reviewed_vendor_link( $item['vendor_review'] ) . '</p>';
			}
			$guide = Patch_Guide::for_item( $item );
			if ( $guide && ! isset( $guides_shown[ $guide['label'] ] ) ) {
				$content .= Patch_Guide::render( $item );
				$guides_shown[ $guide['label'] ] = true;
			} elseif ( ! empty( $item['kev_added'] ) ) {
				$content .= self::render_kev_scope( $item );
			}
			$article_url = self::brief_article_url( $item );
			if ( '' !== $article_url ) {
				$content .= '<p><a href="' . esc_url( $article_url ) . '">' . esc_html( (string) $item['cve'] ) . ' affected versions and remediation</a></p>';
			}
		}
		$content .= '<h2>Source availability</h2>';
		$statuses = (array) ( $data['source_status'] ?? array() );
		$unavailable = array_filter( $statuses, static fn( array $status ): bool => empty( $status['ok'] ) || ! empty( $status['stale'] ) );
		if ( empty( $statuses ) ) {
			$content .= '<p>Source availability details were not recorded for this snapshot.</p>';
		} elseif ( empty( $unavailable ) ) {
			$content .= '<p>All monitored feeds responded at the last check.</p>';
		} else {
			$content .= '<p>Feeds unavailable at the last check</p><ul>';
			foreach ( $unavailable as $status ) {
				$content .= '<li>' . esc_html( (string) ( $status['label'] ?? 'Source' ) ) . ': last successful check ' . esc_html( (string) ( $status['last_success'] ?? 'not recorded' ) ) . ' UTC.</li>';
			}
			$content .= '</ul>';
		}
		$guides = self::brief_remediation_guides();
		if ( ! empty( $guides ) ) {
			$content .= '<h2>Detailed remediation guides</h2><ul>';
			foreach ( $guides as $guide ) {
				$content .= '<li><a href="' . esc_url( $guide['url'] ) . '">' . esc_html( $guide['title'] ) . '</a></li>';
			}
			$content .= '</ul>';
		}


		$content .= self::render_references( $sources );
		return $content;
	}

	/** Keep severity independent from the known-exploitation label. */
	private static function brief_item_rating( array $item ): string {
		$rating = strtoupper( (string) ( $item['severity'] ?? '' ) );
		if ( in_array( $rating, array( 'CRITICAL', 'HIGH', 'MEDIUM', 'LOW', 'INFORMATIONAL' ), true ) ) {
			return ucfirst( strtolower( $rating ) );
		}
		if ( ! isset( $item['score'] ) || ! is_numeric( $item['score'] ) || (float) $item['score'] < 0 || (float) $item['score'] > 10 ) {
			return '';
		}
		$score = (float) $item['score'];
		return $score >= 9 ? 'Critical' : ( $score >= 7 ? 'High' : ( $score >= 4 ? 'Medium' : ( $score > 0 ? 'Low' : 'None' ) ) );
	}

	/** Resolve only an active, exact-CVE standalone article without storing a URL. */
	private static function brief_article_url( array $item ): string {
		$cve = strtoupper( (string) ( $item['cve'] ?? '' ) );
		if ( ! preg_match( '/^CVE-\d{4}-\d{4,}$/D', $cve ) || ! function_exists( 'get_posts' ) ) {
			return '';
		}
		static $urls = array();
		if ( ! array_key_exists( $cve, $urls ) ) {
			$urls[ $cve ] = '';
			$posts = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 's' => $cve, 'posts_per_page' => 10, 'has_password' => false, 'no_found_rows' => true ) );
			foreach ( $posts as $post ) {
				if ( ! self::is_catalog_roundup( array( 'source_key' => 'cisa_advisory', 'title' => $post->post_title ) )
					&& preg_match( '/\b' . preg_quote( $cve, '/' ) . '\b/i', $post->post_title ) && '' === (string) get_post_meta( $post->ID, '_infosecnexus_retirement_state', true )
					&& (int) get_post_meta( $post->ID, '_infosecnexus_newsroom_superseded_by', true ) <= 0 && 'rolling' !== (string) get_post_meta( $post->ID, '_infosecnexus_newsroom_kind', true ) ) {
					$urls[ $cve ] = get_permalink( $post );
					break;
				}
			}
		}
		return $urls[ $cve ];
	}

	/** Surface the issuing authority's scope without turning a boundary into a patch. */
	private static function render_kev_scope( array $item ): string {
		$html = '';
		$ranges = array_filter( (array) ( $item['affected_versions'] ?? array() ), static fn( $row ) =>
			'affected' === ( $row['status'] ?? '' ) && str_starts_with( $row['source'] ?? '', 'CVE CNA:' )
			&& ! empty( $row['product'] ) && ! empty( $row['affected'] ) && ! empty( $row['url'] )
		);
		if ( 1 === count( $ranges ) ) {
			$row = reset( $ranges );
			$html .= '<p><strong>Check your version</strong> · ' . esc_html( $row['product'] . ' — ' . $row['affected'] ) . ' · ' . self::source_link( $row['url'], $row['source'] ) . '</p>';
		}
		foreach ( (array) ( $item['references'] ?? array() ) as $reference ) {
			$url = (string) ( $reference['url'] ?? '' );
			if ( 'CISA-linked vendor guidance' === ( $reference['source'] ?? '' ) && str_starts_with( $url, 'https://' )
				&& ! preg_match( '/(^|\.)cisa\.gov$/i', (string) wp_parse_url( $url, PHP_URL_HOST ) ) ) {
				$html .= '<p>' . self::source_link( $url, 'Remediation guidance linked by CISA' ) . '</p>';
				break;
			}
		}
		return $html;
	}

	/** Return only explicitly selected current remediation articles. */
	private static function brief_remediation_guides(): array {
		if ( ! function_exists( 'get_posts' ) ) {
			return array();
		}
		$posts = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 4, 'orderby' => 'modified', 'meta_key' => '_infosecnexus_brief_reference', 'meta_value' => '1', 'no_found_rows' => true ) );
		$guides = array();
		foreach ( $posts as $post ) {
			if ( '' === (string) get_post_meta( $post->ID, '_infosecnexus_retirement_state', true ) && (int) get_post_meta( $post->ID, '_infosecnexus_newsroom_superseded_by', true ) <= 0 && 'rolling' !== (string) get_post_meta( $post->ID, '_infosecnexus_newsroom_kind', true ) ) {
				$guides[] = array( 'title' => (string) $post->post_title, 'url' => get_permalink( $post ) );
			}
		}
		return $guides;
	}

	/**
	 * Render a source-specific breaking article for confirmed exploitation.
	 *
	 * @param string              $date Human-readable date.
	 * @param array<string,mixed> $item Breaking source item.
	 */
	private static function render_breaking_article( string $date, array $item ): string {
		$subject = self::affected_subject( $item, 'the affected technology' );
		$actions = self::operational_actions( $item );
		$checks  = self::validation_checks( $item );
		$exploited = ! empty( $item['active_exploitation'] );
		$content = '<p class="isnx-live-deck">' . esc_html( self::reader_summary( (string) ( $item['description'] ?? $item['title'] ?? $subject ) ) ) . '</p>';
		if ( $exploited && ! empty( $item['kev_added'] ) && ! empty( $item['kev_url'] ) ) {
			$content .= '<p>On ' . esc_html( (string) $item['kev_added'] ) . ', CISA added ' . self::source_link( (string) $item['kev_url'], self::extract_primary_cve( $item ) ) . ' to its Known Exploited Vulnerabilities catalog. The listing covers ' . esc_html( $subject ) . '.</p>';
		} else {
			$content .= '<p>' . self::source_link( (string) ( $item['url'] ?? '' ), (string) ( $item['source'] ?? 'Source record' ) ) . '</p>';
		}
		$content .= '<h2>Key facts</h2>' . self::render_key_facts( $item );
		$content .= '<!--more--><h2>Who is affected and which versions are fixed</h2>';
		$content .= self::render_affected_versions( $item );
		$review = (array) ( $item['vendor_review'] ?? array() );
		if ( ! empty( $review ) ) {
			$content .= '<p><strong>Vendor applicability:</strong> ' . esc_html( (string) $review['applicability'] ) . ' ' . self::reviewed_vendor_link( $review ) . '</p>';
			$content .= '<p><strong>Vendor evidence reviewed:</strong> <time datetime="' . esc_attr( (string) $review['reviewed'] ) . '">' . esc_html( wp_date( 'F j, Y', (int) strtotime( (string) $review['reviewed'] . ' 00:00:00 UTC' ) ) ) . '</time>. ' . esc_html( (string) $review['source_revision'] ) . '</p>';
			$actions = (array) ( $review['actions'] ?? $actions );
			$checks = (array) $review['validation'];
		}
		$technical = (string) ( $item['technical_description'] ?? '' );
		if ( '' !== $technical && $technical !== (string) ( $item['description'] ?? '' ) ) {
			$content .= '<h2>How the vulnerability works</h2>';
			$content .= '<p>' . esc_html( $technical ) . ' ' . self::source_link( (string) ( $item['technical_url'] ?? $item['url'] ?? '' ), (string) ( $item['technical_source'] ?? $item['source'] ?? 'Technical record' ) ) . '</p>';
		}
		$content .= '<h2>How to check your systems</h2>';
		$content .= self::render_inventory_checks( $item );
		$content .= '<h2>How to fix</h2><h3>Permanent remediation</h3>';
		if ( ! empty( $review['remediation'] ) ) {
			$content .= '<p>' . esc_html( (string) $review['remediation'] ) . ' ' . self::reviewed_vendor_link( $review ) . '</p>';
		}
		if ( ! empty( $item['solutions'] ) ) {
			$content .= '<p>' . esc_html( (string) $item['solutions'] ) . ' ' . self::source_link( (string) ( $item['technical_url'] ?? $item['url'] ?? '' ), 'CNA remediation guidance' ) . '</p>';
		}
		if ( empty( $review['actions'] ) && Patch_Guide::for_item( $item ) ) {
			$content .= Patch_Guide::render( $item );
		} else {
			$content .= '<ol>';
			foreach ( $actions as $action ) {
				$content .= '<li>' . esc_html( $action ) . '</li>';
			}
			$content .= '</ol>';
		}
		if ( ! empty( $item['due_date'] ) || ! empty( $item['action'] ) ) {
			$content .= '<p><strong>Official remediation direction:</strong> ';
			if ( ! empty( $item['due_date'] ) ) {
				$content .= 'CISA due date: ' . esc_html( (string) $item['due_date'] ) . '. This deadline applies to covered US federal civilian agencies; other organizations should set a risk-based deadline. ';
			}
			$content .= esc_html( (string) ( $item['action'] ?? '' ) ) . ' ' . self::source_link( (string) ( $item['kev_url'] ?? $item['url'] ?? '' ), 'Official action' ) . '</p>';
		}
		$content .= '<h3>If you cannot patch yet</h3>';
		if ( ! empty( $review['workaround'] ) ) {
			$content .= '<p>' . esc_html( (string) $review['workaround'] ) . ' ' . self::reviewed_vendor_link( $review ) . '</p>';
		}
		if ( ! empty( $item['workarounds'] ) ) {
			$content .= '<p>' . esc_html( (string) $item['workarounds'] ) . ' ' . self::source_link( (string) ( $item['technical_url'] ?? $item['url'] ?? '' ), 'Published workaround' ) . '</p>';
		} elseif ( empty( $review['workaround'] ) ) {
			$content .= '<p>No product-specific workaround is established for ' . esc_html( $subject ) . ' in the linked records.</p>';
		}
		$content .= '<h2>Detection and post-fix validation</h2>';
		if ( ! empty( $review ) ) {
			$content .= '<p>Recommended post-change checks:</p>';
		}
		$content .= '<ul>';
		foreach ( $checks as $check ) {
			$content .= '<li>' . esc_html( $check ) . '</li>';
		}
		$content .= '</ul>';
		$content .= '<h2>Timeline and exploitation status</h2>' . self::render_source_timeline( $item );
		if ( ! empty( $review['exploitation_note'] ) ) {
			$content .= '<p>' . esc_html( (string) $review['exploitation_note'] ) . '</p>';
		}
		$content .= '<p>' . esc_html( $exploited ? 'The linked official record reports exploitation in the wild. This does not establish that any particular deployment has been compromised.' : 'The sources available for this article do not establish exploitation in the wild. A CVSS score, public proof of concept, or technical feasibility is not the same as confirmed attacks.' ) . '</p>';
		$content .= self::render_references( self::source_pairs( array( $item ) ) );
		return $content;
	}

	/** Vendor provenance stays independent of the CNA's technical record URL. */
	private static function reviewed_vendor_link( array $review ): string {
		return self::source_link( (string) ( $review['url'] ?? '' ), (string) ( $review['source'] ?? 'Reviewed vendor guidance' ) );
	}

	/** Apply the same evidence standard to official news without forcing CVE fields. */
	private static function render_news_article( array $item ): string {
		$content = '<p class="isnx-live-deck">' . esc_html( self::reader_summary( (string) ( $item['description'] ?? '' ) ) ) . '</p>';
		$content .= '<p>' . self::source_link( (string) ( $item['url'] ?? '' ), (string) ( $item['source'] ?? 'Official announcement' ) ) . '</p>';
		if ( ! empty( $item['technical_description'] ) && $item['technical_description'] !== ( $item['description'] ?? '' ) ) {
			$content .= '<h2>Technical context</h2><p>' . esc_html( self::reader_summary( $item['technical_description'] ) ) . ' ' . self::source_link( (string) ( $item['technical_url'] ?? $item['url'] ?? '' ), (string) ( $item['technical_source'] ?? $item['source'] ?? 'Technical source' ) ) . '</p>';
		}
		if ( ! empty( $item['affected_versions'] ) ) {
			$content .= '<h2>Affected versions and reported fixes</h2>' . self::render_affected_versions( $item );
		}
		foreach ( array( 'solutions' => 'Published implementation guidance', 'workarounds' => 'Published workaround status' ) as $field => $heading ) {
			if ( ! empty( $item[ $field ] ) ) {
				$content .= '<h2>' . esc_html( $heading ) . '</h2><p>' . esc_html( (string) $item[ $field ] ) . ' ' . self::source_link( (string) ( $item['technical_url'] ?? $item['url'] ?? '' ), 'Official guidance' ) . '</p>';
			}
		}
		if ( ! empty( $item['scoped_exploitation'] ) || ! empty( $item['active_exploitation'] ) ) {
			$content .= '<h2>Reported exploitation scope</h2><p>' . esc_html( (string) ( $item['scoped_exploitation'] ?? 'The official advisory reports exploitation for the issues it identifies. Check the advisory for the specific identifiers and conditions; this statement does not apply automatically to every item in a grouped announcement.' ) ) . ' ' . self::source_link( (string) ( $item['technical_url'] ?? $item['url'] ?? '' ), 'Official evidence' ) . '</p>';
		}
		$content .= Patch_Guide::render( $item );
		$timeline = self::render_source_timeline( $item );
		if ( '' !== $timeline ) {
			$content .= '<h2>Source timeline</h2>' . $timeline;
		}
		return $content . self::render_references( self::source_pairs( array( $item ) ) );
	}

	/**
	 * Render one concise source development with corroborating metadata.
	 *
	 * @param array<string,mixed> $item Source item.
	 * @param array{why:string,verify:string} $insight Item-specific analysis.
	 */
	private static function render_newsroom_item( array $item, array $insight ): string {
		$published = strtotime( (string) ( $item['published'] ?? '' ) );
		$date      = false !== $published ? wp_date( 'F j, Y g:i a T', $published ) : 'Publication time not supplied';
		$severity  = (string) ( $item['severity'] ?? '' );
		$score     = isset( $item['score'] ) && is_numeric( $item['score'] ) ? ' | CVSS ' . number_format_i18n( (float) $item['score'], 1 ) : '';
		$content   = '<section class="isnx-live-item"><h3>' . esc_html( (string) $item['title'] ) . '</h3>';
		$content  .= '<p class="isnx-live-item__meta">' . esc_html( (string) ( $item['source'] ?? '' ) . ' | ' . $date . ( '' !== $severity ? ' | ' . $severity : '' ) . $score ) . '</p>';
		$content  .= '<p>' . esc_html( self::clean_text( (string) ( $item['description'] ?? '' ), 75 ) ) . '</p>';
		$related_cves = array_values( array_filter( (array) ( $item['related_cves'] ?? array() ) ) );
		if ( count( $related_cves ) > 1 ) {
			$content .= '<p><strong>Related identifiers:</strong> ' . esc_html( implode( ', ', array_slice( $related_cves, 0, 12 ) ) ) . '</p>';
		}
		if ( '' !== self::extract_primary_cve( $item ) ) {
			$content .= self::render_key_facts( $item );
			if ( ! empty( $item['affected_versions'] ) ) {
				$content .= self::render_affected_versions( $item, 4 );
			}
			if ( ! empty( $item['action'] ) ) {
				$content .= '<p><strong>Official action:</strong> ' . esc_html( (string) $item['action'] ) . '</p>';
			}
		}
		if ( '' === self::extract_primary_cve( $item ) && empty( $item['active_exploitation'] ) ) {
			$technical = (string) ( $item['technical_description'] ?? '' );
			if ( strlen( $technical ) > strlen( (string) ( $item['description'] ?? '' ) ) + 80 ) {
				$content .= '<p>' . esc_html( self::clean_text( $technical, 220 ) ) . ' ' . self::source_link( (string) ( $item['technical_url'] ?? $item['url'] ?? '' ), 'Technical source' ) . '</p>';
			}
			$content .= '<p><strong>Review decision:</strong> confirm availability for the deployed product, assess permissions and integration changes, and test the documented behavior before adopting it.</p>';
		} else {
			$content .= '<p><strong>Operational impact:</strong> ' . esc_html( $insight['why'] ) . '</p>';
			$content .= '<p><strong>Exposure check:</strong> ' . esc_html( $insight['verify'] ) . '</p>';
		}
		$content  .= '<p><a href="' . esc_url( (string) $item['url'] ) . '" rel="nofollow noopener" target="_blank">Open the original source record</a></p></section>';
		return $content;
	}

	/** Render a direct, escaped citation. */
	private static function source_link( string $url, string $label ): string {
		return '' !== esc_url( $url ) ? '<a href="' . esc_url( $url ) . '" rel="noopener" target="_blank">' . esc_html( $label ) . '</a>' : esc_html( $label );
	}

	/** Render attributed facts while keeping exploitation separate from severity. */
	private static function render_key_facts( array $item ): string {
		$facts = array();
		$cve = self::extract_primary_cve( $item );
		if ( '' !== $cve ) {
			$facts['Identifier'] = esc_html( $cve );
		}
		$facts['Affected technology'] = esc_html( self::affected_subject( $item, 'See the source record' ) );
		$metrics = (array) ( $item['metrics'] ?? array() );
		if ( ! empty( $metrics ) ) {
			$scoring = array();
			foreach ( array_slice( $metrics, 0, 5 ) as $metric ) {
				if ( ! is_array( $metric ) || ! isset( $metric['score'] ) || ! is_numeric( $metric['score'] ) ) {
					continue;
				}
				$line = trim( 'CVSS ' . (string) ( $metric['version'] ?? '' ) . ' ' . number_format_i18n( (float) $metric['score'], 1 ) . ' ' . (string) ( $metric['severity'] ?? '' ) );
				$line = esc_html( $line ) . ' — ' . self::source_link( (string) ( $metric['url'] ?? $item['url'] ?? '' ), (string) ( $metric['source'] ?? 'Source record' ) );
				if ( ! empty( $metric['vector'] ) ) {
					$line .= '<br><code>' . esc_html( (string) $metric['vector'] ) . '</code>';
				}
				$scoring[] = $line;
			}
			if ( ! empty( $scoring ) ) {
				$facts['Severity and scoring authority'] = implode( '<br>', $scoring );
			}
		}
		if ( ! isset( $facts['Severity and scoring authority'] ) ) {
			$facts['CVSS'] = isset( $item['score'] ) && is_numeric( $item['score'] ) ? esc_html( number_format_i18n( (float) $item['score'], 1 ) . ' (scoring version/vector not supplied in the collected record)' ) : 'A numeric score is not supplied in the collected source record.';
		}
		if ( ! empty( $item['weaknesses'] ) ) {
			$facts['Weakness'] = esc_html( implode( '; ', array_map( 'strval', (array) $item['weaknesses'] ) ) );
		}
		$facts['Exploitation evidence'] = ! empty( $item['active_exploitation'] ) ? 'Reported by the linked official source; review exposure immediately.' : 'Exploitation in the wild is not established by the collected sources.';
		if ( ! empty( $item['due_date'] ) ) {
			$facts['CISA remediation due date'] = esc_html( (string) $item['due_date'] ) . ' (covered US federal civilian agencies)';
		}
		$facts['Primary record'] = self::source_link( (string) ( $item['technical_url'] ?? $item['url'] ?? '' ), (string) ( $item['technical_source'] ?? $item['source'] ?? 'Source record' ) );
		$content = '<table class="isnx-key-facts"><caption>Verified source facts</caption><tbody>';
		foreach ( $facts as $key => $value ) {
			$content .= '<tr><th scope="row">' . esc_html( $key ) . '</th><td>' . $value . '</td></tr>';
		}
		return $content . '</tbody></table>';
	}

	/** Render version claims with their authority; never infer a fix from a range. */
	private static function render_affected_versions( array $item, int $limit = 100 ): string {
		$rows = (array) ( $item['affected_versions'] ?? array() );
		if ( empty( $rows ) ) {
			return '<p>The collected source does not provide an exact affected-version or fixed-version matrix. Match your installed product and release channel against ' . self::source_link( (string) ( $item['url'] ?? '' ), 'the current advisory' ) . ' before treating a system as affected or remediated.</p>';
		}
		$content = '<table class="isnx-version-matrix"><caption>Affected and fixed versions reported by the sources</caption><thead><tr><th scope="col">Product or package</th><th scope="col">Affected range / status</th><th scope="col">Reported fix</th><th scope="col">Source</th></tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, $limit ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$content .= '<tr><th scope="row">' . esc_html( (string) ( $row['product'] ?? '' ) ) . '</th><td>' . esc_html( trim( (string) ( $row['affected'] ?? '' ) . ( ! empty( $row['status'] ) ? ' [' . (string) $row['status'] . ']' : '' ) ) ) . '</td><td>' . esc_html( (string) ( $row['fixed'] ?? 'Not stated in this record' ) ) . '</td><td>' . self::source_link( (string) ( $row['url'] ?? $item['url'] ?? '' ), (string) ( $row['source'] ?? $item['source'] ?? 'Source' ) ) . '</td></tr>';
		}
		$content .= '</tbody></table>';
		if ( count( $rows ) > $limit ) {
			$content .= '<p>The table shows ' . esc_html( (string) $limit ) . ' of ' . esc_html( (string) count( $rows ) ) . ' recorded ranges; consult the linked record for the complete scope.</p>';
		}
		return $content;
	}

	/** Read-only inventory examples, chosen only when their platform is identified. */
	private static function render_inventory_checks( array $item ): string {
		$checks = (array) ( $item['vendor_review']['inventory'] ?? array() );
		if ( ! empty( $checks ) ) {
			return '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $checks ) ) . '</li></ul>';
		}
		$text = strtolower( self::item_subject_text( $item ) );
		if ( 1 === preg_match( '/\bwordpress\b/', $text ) ) {
			return '<pre><code>wp core version
wp plugin list --fields=name,status,version
wp theme list --fields=name,status,version</code></pre><p>Run WP-CLI from the WordPress installation with the site account. Match the named component and its active version to the advisory; an installed but inactive extension still needs a separate reachability assessment. These are inventory checks, not exploit tests.</p>';
		}
		if ( 1 === preg_match( '/\b(linux kernel|kernel|ubuntu|debian|red hat|rhel)\b/', $text ) ) {
			return '<pre><code>uname -r
cat /etc/os-release</code></pre><p>These read-only commands report the running kernel and distribution. Compare the package build against the distribution advisory, including backports. A newly installed kernel is not active until the host boots into it. For containers and Kubernetes workloads, assess the host or node kernel; replacing a container image does not replace it.</p>';
		}
		return '<p>Find the running version of ' . esc_html( self::affected_subject( $item, 'the product' ) ) . ' in the administration console or package inventory. Match the release branch, platform and enabled features against the advisory.</p>';
	}

	/** Display source event dates, never fabricate a disclosure or first-exploit date. */
	private static function render_source_timeline( array $item ): string {
		$events = array(
			'cve_published' => 'CVE record published',
			'published' => 'Source entry published',
			'kev_added' => 'Added to CISA KEV',
			'modified' => 'Source record updated',
		);
		$dated_events = array();
		foreach ( $events as $key => $label ) {
			$raw_date = (string) ( $item[ $key ] ?? '' );
			$date_only = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw_date );
			$timestamp = strtotime( $raw_date . ( $date_only ? ' 00:00:00 UTC' : '' ) );
			if ( false === $timestamp ) {
				continue;
			}
			$dated_events[] = array( 'timestamp' => $timestamp, 'label' => $label, 'datetime' => $date_only ? $raw_date : gmdate( 'c', $timestamp ) );
		}
		if ( empty( $dated_events ) ) {
			return '';
		}
		usort( $dated_events, static fn( array $left, array $right ): int => $left['timestamp'] <=> $right['timestamp'] );
		$content = '<ul class="isnx-source-timeline">';
		foreach ( $dated_events as $event ) {
			$content .= '<li><time datetime="' . esc_attr( $event['datetime'] ) . '">' . esc_html( wp_date( 'F j, Y', $event['timestamp'] ) ) . '</time> — ' . esc_html( $event['label'] ) . '.</li>';
		}
		$note = ! empty( $item['kev_added'] ) || '' !== self::extract_primary_cve( $item ) ? 'Record publication and KEV addition dates describe those source events; they do not establish when exploitation first began.' : 'These dates describe source publication and revision, not when a feature reached every deployment.';
		return $content . '</ul><p>' . esc_html( $note ) . '</p>';
	}

	/**
	 * Render de-duplicated source references.
	 *
	 * @param array<int,string[]> $sources Source title/URL pairs.
	 */
	private static function render_references( array $sources ): string {
		if ( empty( $sources ) ) {
			return '';
		}
		$content = '<h2>Primary sources and references</h2><ul class="isnx-references">';
		foreach ( $sources as $source ) {
			$content .= '<li><a href="' . esc_url( (string) ( $source[1] ?? '' ) ) . '" rel="nofollow noopener" target="_blank">' . esc_html( (string) ( $source[0] ?? 'Source record' ) ) . '</a></li>';
		}
		return $content . '</ul>';
	}

	/**
	 * Decide whether an item deserves its own stable breaking URL.
	 */
	private static function is_breaking_item( array $item ): bool {
		if ( empty( $item['active_exploitation'] ) || self::is_grouped( $item ) || self::is_catalog_roundup( $item ) ) {
			return false;
		}
		$published = strtotime( (string) ( $item['published'] ?? '' ) );
		if ( false === $published || $published > time() || $published < time() - ( 48 * HOUR_IN_SECONDS ) ) {
			return false;
		}
		$source_key = (string) ( $item['source_key'] ?? '' );
		// A pair of reference URLs is not evidence of exploitation.
		return '' !== self::extract_primary_cve( $item ) && (
			'cisa_kev' === $source_key || ( ! empty( $item['kev_added'] ) && ! empty( $item['kev_url'] ) )
			|| in_array( $source_key, array( 'sonicwall_psirt', 'paloalto_psirt', 'cisco_psirt', 'wordpress_security', 'ubuntu', 'aws_security', 'chrome_security', 'msrc' ), true )
		);
	}

	/**
	 * Return a stable identifier for cross-refresh breaking-story deduplication.
	 */
	private static function story_key( array $item ): string {
		if ( ! empty( $item['cve'] ) ) {
			return strtolower( (string) $item['cve'] );
		}
		$url = self::canonical_source_url( (string) ( $item['url'] ?? '' ) );
		return '' !== $url ? 'advisory-' . substr( hash( 'sha256', $url ), 0, 16 ) : '';
	}

	/**
	 * Fingerprint selected source facts, references, and exploitation state.
	 */
	private static function items_fingerprint( array $items ): string {
		$facts = array_map(
			static function ( array $item ): array {
				return array(
					'id' => (string) ( $item['id'] ?? '' ), 'title' => (string) ( $item['title'] ?? '' ),
					'description' => (string) ( $item['description'] ?? '' ), 'published' => (string) ( $item['published'] ?? '' ),
					'severity' => (string) ( $item['severity'] ?? '' ), 'score' => $item['score'] ?? null,
					'action' => (string) ( $item['action'] ?? '' ), 'references' => self::item_references( $item ),
					'active' => ! empty( $item['active_exploitation'] ),
					'due_date' => (string) ( $item['due_date'] ?? '' ), 'vendor' => (string) ( $item['vendor'] ?? '' ), 'product' => (string) ( $item['product'] ?? '' ),
					'categories' => (array) ( $item['categories'] ?? array() ), 'related_cves' => (array) ( $item['related_cves'] ?? array() ),
					'scoped_exploitation' => (string) ( $item['scoped_exploitation'] ?? '' ), 'kev_url' => (string) ( $item['kev_url'] ?? '' ),
					'evidence' => array_intersect_key( $item, array_flip( array( 'metrics', 'affected_versions', 'technical_description', 'technical_source', 'technical_url', 'weaknesses', 'solutions', 'workarounds', 'modified', 'cve_published', 'kev_added', 'vendor_review' ) ) ),
				);
			},
			$items
		);
		return hash( 'sha256', (string) wp_json_encode( self::canonical_fingerprint_data( $facts ) ) );
	}

	/** Hash source facts independently of associative-key insertion order. */
	private static function canonical_fingerprint_data( array $data ): array {
		if ( ! array_is_list( $data ) ) {
			ksort( $data );
		}
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = self::canonical_fingerprint_data( $value );
			}
		}
		return $data;
	}

	/**
	 * Build item-specific response actions from the affected technology.
	 *
	 * @return string[]
	 */
	private static function operational_actions( array $item ): array {
		$product = self::affected_subject( $item, 'the affected component' );
		$cve = self::extract_primary_cve( $item );
		$actions = array(
			'Find ' . $cve . ' in the vendor advisory for your ' . $product . ' release. If no supported fix is listed for that branch, stop here and review the published mitigations.',
			'Back up the configuration and test recovery. Try the supported update on a non-production instance first.',
			'Use the vendor’s update channel for the tested release. Follow its prerequisites and restart instructions before returning the instance to service.',
		);
		if ( preg_match( '/\b(firewall|appliance|router|vpn|gateway)\b/i', $product ) ) {
			$actions[1] = 'Export the configuration, confirm console access and check the supported firmware upgrade path for the exact model. For a cluster, use the documented failover sequence.';
			$actions[2] = 'Check the firmware signature against the vendor download, apply the supported image in a maintenance window, then verify routing, policy and failover on each node.';
		} elseif ( preg_match( '/\b(plugin|extension)\b/i', $product ) ) {
			$actions[1] = 'Back up the application and its database. Test the supported extension release against the installed application version in staging.';
			$actions[2] = 'Install the verified package through the application’s extension manager. Recheck the extension version and test its permissions with a non-administrator account.';
		}
		return $actions;
	}

	/**
	 * Build validation checks for one affected technology.
	 *
	 * @return string[]
	 */
	private static function validation_checks( array $item ): array {
		$subject = self::affected_subject( $item, 'the affected component' );
		return array(
			'Confirm the installed and running version of ' . $subject . ' against the current vendor advisory.',
			'Check the service logs for ' . $subject . ' from before and after the change. Investigate unexplained access separately from the patch verification.'
		);
	}

	/**
	 * Choose the article-analysis desk best matching an item.
	 */
	private static function category_label_for_item( array $categories ): string {
		$labels = array(
			'linux-administration'    => 'Linux Security',
			'devops'                  => 'DevOps Security',
			'artificial-intelligence' => 'AI Security',
			'cloud-security'          => 'Cloud Security',
			'windows-security'        => 'Windows Security',
			'network-security'        => 'Network Security',
			'web-security'            => 'Web Security',
			'critical-cves'           => 'Critical CVE',
			'cybersecurity'           => 'Cybersecurity',
		);
		foreach ( $labels as $slug => $label ) {
			if ( in_array( $slug, $categories, true ) ) {
				return $label;
			}
		}
		return 'Cybersecurity';
	}

	/**
	 * Return the highest briefing severity.
	 */
	private static function brief_severity( array $items ): string {
		$severity = '';
		foreach ( $items as $item ) {
			$severity = self::higher_severity( $severity, (string) ( $item['severity'] ?? '' ) );
		}
		return $severity;
	}

	/**
	 * Return the highest available CVSS score.
	 */
	private static function brief_score( array $items ): ?float {
		$scores = array_values( array_filter( array_map( static fn( array $item ) => isset( $item['score'] ) && is_numeric( $item['score'] ) ? (float) $item['score'] : null, $items ), static fn( $score ): bool => null !== $score ) );
		return empty( $scores ) ? null : max( $scores );
	}

	/**
	 * Fetch CISA KEV data.
	 *
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	private static function collect_cisa_kev() {
		$data = self::fetch_json( 'https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$rows = is_array( $data['vulnerabilities'] ?? null ) ? $data['vulnerabilities'] : array();
		usort(
			$rows,
			static fn( array $left, array $right ): int => strcmp( (string) ( $right['dateAdded'] ?? '' ), (string) ( $left['dateAdded'] ?? '' ) )
		);

		$cutoff = strtotime( '-' . self::LOOKBACK_DAYS . ' days' );
		$items  = array();
		foreach ( $rows as $row ) {
			$published = strtotime( (string) ( $row['dateAdded'] ?? '' ) );
			if ( false === $published || $published < $cutoff ) {
				continue;
			}

			$cve = sanitize_text_field( (string) ( $row['cveID'] ?? '' ) );
			if ( '' === $cve ) {
				continue;
			}

			$items[] = self::item(
				array(
					'id'          => 'cisa-kev-' . strtolower( $cve ),
					'source_key'  => 'cisa_kev',
					'source'      => 'CISA Known Exploited Vulnerabilities',
					'type'        => 'kev',
					'title'       => trim( $cve . ': ' . (string) ( $row['vulnerabilityName'] ?? '' ) ),
					'description' => (string) ( $row['shortDescription'] ?? '' ),
					'url'         => 'https://www.cisa.gov/known-exploited-vulnerabilities-catalog?field_cve=' . rawurlencode( $cve ),
					'published'   => gmdate( 'c', $published ),
					'severity'    => 'Known Exploited',
					'score'       => null,
					'cve'         => $cve,
					'vendor'      => (string) ( $row['vendorProject'] ?? '' ),
					'product'     => (string) ( $row['product'] ?? '' ),
					'due_date'    => (string) ( $row['dueDate'] ?? '' ),
					'action'      => (string) ( $row['requiredAction'] ?? '' ),
					'kev_added'   => (string) ( $row['dateAdded'] ?? '' ),
					'kev_url'     => 'https://www.cisa.gov/known-exploited-vulnerabilities-catalog?field_cve=' . rawurlencode( $cve ),
					'references'  => self::references_from_text( (string) ( $row['notes'] ?? '' ), 'CISA-linked vendor guidance' ),
					'priority'    => 120,
					'active_exploitation' => true,
				)
			);
		}

		return array_slice( $items, 0, 30 );
	}

	/**
	 * Fetch recent high and critical NVD records.
	 *
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	private static function collect_nvd() {
		$items  = array();

		foreach ( array( 'CRITICAL', 'HIGH' ) as $severity ) {
			$start = gmdate( 'Y-m-d\TH:i:s.000', time() - ( self::LOOKBACK_DAYS * DAY_IN_SECONDS ) );
			$end   = gmdate( 'Y-m-d\TH:i:s.000' );
			$url   = add_query_arg(
				array(
					'pubStartDate'   => $start,
					'pubEndDate'     => $end,
					'cvssV3Severity' => $severity,
					'resultsPerPage' => 100,
				),
				'https://services.nvd.nist.gov/rest/json/cves/2.0/'
			);
			$data = self::fetch_json(
				$url,
				array(
					'User-Agent' => 'InfoSecNexus/' . INFOSECNEXUS_VERSION . ' (' . home_url( '/' ) . ')',
				)
			);
			if ( is_wp_error( $data ) ) {
				// A missing severity partition is an incomplete check, not a fresh source.
				return new \WP_Error( 'infosecnexus_nvd_unavailable', $data->get_error_message(), $data->get_error_data() );
			}

			if ( ! isset( $data['vulnerabilities'] ) || ! is_array( $data['vulnerabilities'] ) ) {
				return new \WP_Error( 'infosecnexus_nvd_payload', 'NVD returned no valid vulnerabilities collection.' );
			}
			$records = $data['vulnerabilities'];
			foreach ( $records as $record ) {
				$cve = is_array( $record['cve'] ?? null ) ? $record['cve'] : array();
				$id  = sanitize_text_field( (string) ( $cve['id'] ?? '' ) );
				if ( '' === $id ) {
					continue;
				}

				$description = '';
				foreach ( (array) ( $cve['descriptions'] ?? array() ) as $candidate ) {
					if ( 'en' === (string) ( $candidate['lang'] ?? '' ) ) {
						$description = (string) ( $candidate['value'] ?? '' );
						break;
					}
				}

				$metric = self::nvd_metric( $cve );
				$items[] = self::item(
					array(
						'id'          => 'nvd-' . strtolower( $id ),
						'source_key'  => 'nvd',
						'source'      => 'NIST National Vulnerability Database',
						'type'        => 'vulnerability',
						'title'       => $id . ': ' . self::description_subject( $description ),
						'description' => $description,
						'url'         => 'https://nvd.nist.gov/vuln/detail/' . rawurlencode( $id ),
						'published'   => (string) ( $cve['published'] ?? '' ),
						'severity'    => (string) ( $metric['severity'] ?? $severity ),
						'score'       => $metric['score'] ?? null,
						'cve'         => $id,
						'vendor'      => '',
						'product'     => '',
						'due_date'    => '',
						'action'      => '',
						'modified'    => (string) ( $cve['lastModified'] ?? '' ),
						'metrics'     => (array) ( $metric['metrics'] ?? array() ),
						'references'  => self::nvd_references( $cve ),
						'affected_versions' => self::nvd_affected_versions( (array) ( $cve['configurations'] ?? array() ), 'https://nvd.nist.gov/vuln/detail/' . rawurlencode( $id ) ),
						'weaknesses'  => self::nvd_weaknesses( $cve ),
						'priority'    => 'CRITICAL' === $severity ? 100 : 90,
					)
				);
			}
		}

		return $items;
	}

	/**
	 * Fetch recent GitHub Security Advisories.
	 *
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	private static function collect_github_advisories() {
		$data = self::fetch_json(
			'https://api.github.com/advisories?per_page=50&sort=published&direction=desc',
			array(
				'Accept'               => 'application/vnd.github+json',
				'X-GitHub-Api-Version' => '2022-11-28',
				'User-Agent'           => 'InfoSecNexus/' . INFOSECNEXUS_VERSION,
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$cutoff = time() - ( self::LOOKBACK_DAYS * DAY_IN_SECONDS );
		$items  = array();
		foreach ( $data as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$published = strtotime( (string) ( $row['published_at'] ?? '' ) );
			if ( false === $published || $published < $cutoff ) {
				continue;
			}

			$severity = strtoupper( sanitize_text_field( (string) ( $row['severity'] ?? '' ) ) );
			if ( ! in_array( $severity, array( 'CRITICAL', 'HIGH', 'MEDIUM' ), true ) ) {
				continue;
			}

			$ghsa = sanitize_text_field( (string) ( $row['ghsa_id'] ?? '' ) );
			$cve  = sanitize_text_field( (string) ( $row['cve_id'] ?? '' ) );
			if ( '' === $ghsa ) {
				continue;
			}

			$packages = array();
			$affected_versions = array();
			foreach ( (array) ( $row['vulnerabilities'] ?? array() ) as $vulnerability ) {
				$package = is_array( $vulnerability['package'] ?? null ) ? $vulnerability['package'] : array();
				$name    = sanitize_text_field( (string) ( $package['name'] ?? '' ) );
				if ( '' !== $name ) {
					$packages[] = $name;
					$fixed = $vulnerability['first_patched_version'] ?? '';
					$fixed = is_array( $fixed ) ? (string) ( $fixed['identifier'] ?? '' ) : (string) $fixed;
					$affected_versions[] = array( 'product' => $name . ' (' . (string) ( $package['ecosystem'] ?? '' ) . ')', 'affected' => (string) ( $vulnerability['vulnerable_version_range'] ?? '' ), 'status' => 'affected', 'fixed' => '' !== $fixed ? $fixed : 'No patched version supplied', 'source' => 'GitHub Advisory Database', 'url' => (string) ( $row['html_url'] ?? '' ) );
				}
			}

			$score = isset( $row['cvss']['score'] ) && is_numeric( $row['cvss']['score'] ) ? (float) $row['cvss']['score'] : null;
			$items[] = self::item(
				array(
					'id'          => 'github-' . strtolower( $ghsa ),
					'source_key'  => 'github_advisory',
					'source'      => 'GitHub Advisory Database',
					'type'        => 'advisory',
					'title'       => trim( ( '' !== $cve ? $cve . ': ' : '' ) . (string) ( $row['summary'] ?? $ghsa ) ),
					'description' => (string) ( $row['description'] ?? '' ),
					'url'         => (string) ( $row['html_url'] ?? 'https://github.com/advisories/' . $ghsa ),
					'published'   => gmdate( 'c', $published ),
					'severity'    => $severity,
					'score'       => $score,
					'cve'         => $cve,
					'vendor'      => 'GitHub Advisory Database',
					'product'     => implode( ', ', array_slice( array_unique( $packages ), 0, 3 ) ),
					'due_date'    => '',
					'action'      => '',
					'modified'    => (string) ( $row['updated_at'] ?? '' ),
					'affected_versions' => $affected_versions,
					'metrics'     => null !== $score ? array( array( 'score' => $score, 'version' => '', 'vector' => (string) ( $row['cvss']['vector_string'] ?? '' ), 'severity' => $severity, 'source' => 'GitHub Advisory Database', 'url' => (string) ( $row['html_url'] ?? '' ) ) ) : array(),
					'references'  => array_map( static fn( $reference ): array => array( 'source' => 'GitHub advisory reference', 'title' => 'Linked advisory evidence', 'url' => is_array( $reference ) ? (string) ( $reference['url'] ?? '' ) : (string) $reference ), (array) ( $row['references'] ?? array() ) ),
					'priority'    => 'CRITICAL' === $severity ? 95 : ( 'HIGH' === $severity ? 85 : 65 ),
				)
			);
		}

		return $items;
	}

	/**
	 * Fetch a trusted RSS/Atom source using WordPress' feed parser.
	 *
	 * @param string $source_key Internal source key.
	 * @param string $source Source label.
	 * @param string $url Feed URL.
	 * @param int    $limit Maximum accepted items.
	 * @param string $filter Optional title/summary filter regex.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	private static function collect_feed( string $source_key, string $source, string $url, int $limit, string $filter = '' ) {
		require_once ABSPATH . WPINC . '/feed.php';

		$cache_filter = static fn(): int => self::CACHE_TTL;
		$timeout_filter = static function ( $feed ): void {
			if ( is_object( $feed ) && method_exists( $feed, 'set_timeout' ) ) {
				$feed->set_timeout( 20 );
			}
		};
		add_filter( 'wp_feed_cache_transient_lifetime', $cache_filter );
		add_action( 'wp_feed_options', $timeout_filter );
		$feed = fetch_feed( $url );
		remove_action( 'wp_feed_options', $timeout_filter );
		remove_filter( 'wp_feed_cache_transient_lifetime', $cache_filter );
		if ( is_wp_error( $feed ) && 'cisa_advisory' === $source_key ) {
			$feed = self::fetch_cisa_feed_fallback( $url );
		}

		if ( is_wp_error( $feed ) ) {
			return $feed;
		}

		$cutoff = time() - ( self::LOOKBACK_DAYS * DAY_IN_SECONDS );
		$items  = array();
		// MSRC can publish a large batch of Chromium records before Windows advisories.
		$scan_limit = 'msrc' === $source_key ? 200 : min( 40, $limit * 4 );
		foreach ( $feed->get_items( 0, $scan_limit ) as $entry ) {
			$title       = self::clean_text( (string) $entry->get_title(), 30 );
			if ( 'msrc' === $source_key && preg_match( '/^Chromium\b/i', $title ) && ! preg_match( '/\bWindows\b/i', $title ) ) {
				continue;
			}
			$description = self::clean_text( (string) $entry->get_description(), 90 );
			$technical_content = method_exists( $entry, 'get_content' ) ? self::clean_text( (string) $entry->get_content(), 1200 ) : '';
			if ( '' === $technical_content ) {
				$technical_content = self::clean_text( (string) $entry->get_description(), 1200 );
			}
			$search_text = $title . ' ' . $description;
			if ( '' !== $filter && 1 !== preg_match( $filter, $search_text ) ) {
				continue;
			}

			$published = (int) $entry->get_date( 'U' );
			if ( $published > 0 && $published < $cutoff ) {
				continue;
			}

			$link = esc_url_raw( (string) $entry->get_link() );
			if ( 'chrome_security' === $source_key ) {
				$link = (string) preg_replace( '~^http://chromereleases\.googleblog\.com/~i', 'https://chromereleases.googleblog.com/', $link );
			}
			if ( '' === $title || '' === $link ) {
				continue;
			}

			$cve = '';
			if ( preg_match( '/CVE-\d{4}-\d{4,}/i', $search_text, $matches ) ) {
				$cve = strtoupper( $matches[0] );
			}

			$score = null;
			if ( preg_match( '/\bCVSS(?:\s*v?\d(?:\.\d)?)?(?:\s*(?:base\s*)?score)?\s*[:=-]?\s*(10(?:\.0)?|[0-9](?:\.\d))\b/i', $search_text, $score_match ) ) {
				$score = (float) $score_match[1];
			}
			$severity = self::vendor_feed_severity( $source_key, $title, $technical_content, $search_text, $score );
			$active   = '' !== $cve && self::has_confirmed_exploitation_language( $search_text );
			$direct_vendor = in_array( $source_key, array( 'sonicwall_psirt', 'paloalto_psirt', 'cisco_psirt', 'wordpress_security', 'ubuntu', 'aws_security', 'chrome_security', 'msrc' ), true );

			$items[] = self::item(
				array(
					'id'          => $source_key . '-' . md5( $link ),
					'source_key'  => $source_key,
					'source'      => $source,
					'type'        => $direct_vendor ? 'vendor_advisory' : 'official_news',
					'title'       => $title,
					'description' => $description,
					'technical_description' => $technical_content,
					'technical_source' => $source,
					'technical_url' => $link,
					'url'         => $link,
					'published'   => $published > 0 ? gmdate( 'c', $published ) : '',
					'severity'    => $active ? 'Known Exploited' : $severity,
					'score'       => $score,
					'cve'         => $cve,
					'vendor'      => $source,
					'product'     => '',
					'due_date'    => '',
					'action'      => '',
					'priority'    => $active ? 118 : ( $direct_vendor ? 82 : 55 ),
					'active_exploitation' => $active,
				)
			);

			if ( count( $items ) >= $limit ) {
				break;
			}
		}

		return $items;
	}

	/**
	 * Parse CISA's official RSS response when its edge rejects WordPress' HTTP transport.
	 *
	 * @return \SimplePie\SimplePie|\WP_Error
	 */
	private static function fetch_cisa_feed_fallback( string $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || 'www.cisa.gov' !== strtolower( (string) ( $parts['host'] ?? '' ) ) || '/cybersecurity-advisories/all.xml' !== ( $parts['path'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || ( isset( $parts['port'] ) && 443 !== $parts['port'] ) ) {
			return new \WP_Error( 'invalid_cisa_feed', 'The CISA feed fallback only accepts the official HTTPS advisory feed.' );
		}

		$context = stream_context_create(
			array(
				'http' => array(
					'timeout'    => 20,
					'follow_location' => 0,
					'max_redirects' => 0,
					'ignore_errors' => true,
					'user_agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url( '/' ),
					'header'     => "Accept: application/rss+xml, application/xml;q=0.9, */*;q=0.8\r\n",
				),
				'ssl' => array(
					'verify_peer'      => true,
					'verify_peer_name' => true,
				),
			)
		);

		// The fixed, allowlisted CISA URL is parsed locally and never written to disk.
		$http_response_header = array();
		$body = @file_get_contents( $url, false, $context, 0, self::CISA_MAXIMUM_BYTES + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $body ) {
			return new \WP_Error( 'cisa_feed_unavailable', 'CISA returned no readable RSS content.' );
		}
		$validated = self::validate_cisa_feed_response( $body, $http_response_header );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		require_once ABSPATH . WPINC . '/class-simplepie.php';
		$feed = new \SimplePie\SimplePie();
		$feed->set_raw_data( $body );
		$feed->enable_cache( false );
		if ( ! $feed->init() ) {
			return new \WP_Error( 'cisa_feed_parse_error', (string) ( $feed->error() ?: 'CISA RSS parsing failed.' ) );
		}

		return $feed;
	}

	/**
	 * Validate the bounded response before handing it to the XML parser.
	 *
	 * @param array<int,string> $headers PHP HTTP response headers.
	 * @return true|\WP_Error
	 */
	private static function validate_cisa_feed_response( string $body, array $headers ) {
		$status = 0;
		$content_type = '';
		foreach ( $headers as $header ) {
			if ( 1 === preg_match( '~^HTTP/\S+\s+(\d{3})\b~i', $header, $matches ) ) {
				$status = (int) $matches[1];
			}
			if ( 0 === stripos( $header, 'Content-Type:' ) ) {
				$content_type = strtolower( trim( explode( ';', substr( $header, 13 ) )[0] ) );
			}
		}
		if ( 200 !== $status ) {
			return new \WP_Error( 'cisa_feed_http', sprintf( 'CISA returned HTTP %d instead of a successful RSS response.', $status ) );
		}
		if ( '' !== $content_type && ! in_array( $content_type, array( 'application/rss+xml', 'application/atom+xml', 'application/xml', 'text/xml' ), true ) ) {
			return new \WP_Error( 'cisa_feed_content_type', 'CISA returned a non-XML response instead of its advisory feed.' );
		}
		if ( '' === $body ) {
			return new \WP_Error( 'cisa_feed_unavailable', 'CISA returned no readable RSS content.' );
		}
		if ( strlen( $body ) > self::CISA_MAXIMUM_BYTES ) {
			return new \WP_Error( 'cisa_feed_too_large', 'CISA returned an RSS response exceeding the 12 MiB safety limit.' );
		}
		return true;
	}

	/**
	 * Detect explicit exploitation language while respecting common negations.
	 */
	private static function has_confirmed_exploitation_language( string $text ): bool {
		$negative = '/\b(?:not|isn\'t|is\s+not|are\s+not|was\s+not|were\s+not|has\s+not|have\s+not|no\s+(?:known\s+)?(?:evidence|indication|reports?)\s+of|not\s+aware\s+of)\b.{0,80}\b(?:active(?:ly)?\s+exploit(?:ed|ation)?|exploited\s+in\s+the\s+wild|known\s+exploited|weaponized)\b/i';
		if ( 1 === preg_match( $negative, $text ) ) {
			return false;
		}

		if ( preg_match( '/\b(no|never|may|could|possible|potential|suspected|unconfirmed|risk of)\b.{0,48}\b(exploitation|exploited|attack)\b/i', $text ) ) {
			return false;
		}
		return 1 === preg_match( '/\b(?:actively\s+exploited|active\s+exploitation|exploitation\s+(?:has\s+been\s+)?observed|exploited\s+in\s+the\s+wild|under\s+active\s+attack)\b/i', $text );
	}

	/**
	 * Fetch and decode JSON with safe defaults.
	 *
	 * @param string              $url Source URL.
	 * @param array<string,string> $headers Request headers.
	 * @return array<mixed>|\WP_Error
	 */
	private static function fetch_json( string $url, array $headers = array() ) {
		$nvd = str_starts_with( $url, 'https://services.nvd.nist.gov/rest/json/cves/2.0/' );
		if ( $nvd ) {
			$retry_after = max( 0, (int) get_transient( self::NVD_RETRY_KEY ) - time() );
			if ( $retry_after > 0 ) {
				return new \WP_Error( 'infosecnexus_nvd_retry_after', 'NVD requested a pause before the next API request.', array( 'retry_after' => $retry_after ) );
			}
			// Pace anonymous NVD calls instead of querying severity partitions in a burst.
			$wait = min( 6.0, 6.0 - ( microtime( true ) - self::$nvd_last_request ) );
			if ( $wait > 0 ) {
				usleep( (int) ceil( $wait * 1000000 ) );
			}
			self::$nvd_last_request = microtime( true );
		}
		$args = array(
			'timeout'     => $nvd ? 30 : 14,
			'redirection' => 3,
			'headers'     => $headers,
			'user-agent'  => 'InfoSecNexus/' . INFOSECNEXUS_VERSION . '; ' . home_url( '/' ),
		);
		if ( $nvd ) {
			$args['limit_response_size'] = 12 * MB_IN_BYTES;
		}
		$response = wp_remote_get( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			$retry_after = 0;
			if ( $nvd && in_array( $status, array( 429, 503 ), true ) ) {
				$header = wp_remote_retrieve_header( $response, 'retry-after' );
				$retry_after = self::source_retry_after( is_string( $header ) ? $header : '' );
				if ( $retry_after > 0 ) {
					set_transient( self::NVD_RETRY_KEY, time() + $retry_after, $retry_after );
				}
			}
			return new \WP_Error(
				'infosecnexus_live_source_http',
				sprintf( 'Source returned HTTP %d.', $status ),
				array( 'retry_after' => $retry_after, 'http_status' => $status )
			);
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'infosecnexus_live_source_json', 'Source returned invalid JSON.' );
		}

		return $data;
	}

	/**
	 * Accept Retry-After seconds or HTTP dates, bounded to one day of holdoff.
	 */
	private static function source_retry_after( string $header ): int {
		$header = trim( $header );
		if ( '' === $header ) {
			return 0;
		}
		if ( 1 === preg_match( '/^\d+$/', $header ) ) {
			return min( DAY_IN_SECONDS, max( 0, (int) $header ) );
		}
		if ( 1 !== preg_match( '/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/D', $header ) ) {
			return 0;
		}
		$date = strtotime( $header );
		return false === $date ? 0 : min( DAY_IN_SECONDS, max( 0, $date - time() ) );
	}

	/**
	 * Normalize, categorize, deduplicate, and sort source items.
	 *
	 * @param array<int,array<string,mixed>> $items Raw items.
	 * @return array<int,array<string,mixed>>
	 */
	private static function normalize_items( array $items ): array {
		$unique = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['title'] ) || empty( $item['url'] ) ) {
				continue;
			}

			if ( self::is_catalog_roundup( $item ) ) {
				continue;
			}
			if ( 'msrc' === ( $item['source_key'] ?? '' ) ) {
				$item['title'] = (string) preg_replace( '/\bon on Windows\b/i', 'on Windows', $item['title'] );
			}
			if ( self::is_grouped( $item ) ) {
				// No attribution of a roundup's exploitation, score or product to its first CVE.
				$item['cve'] = '';
				$item['score'] = null;
				$item['severity'] = '';
				$item['active_exploitation'] = false;
			} elseif ( empty( $item['cve'] ) ) {
				$item['cve'] = self::extract_primary_cve( $item );
			}
			$key = self::item_identity_key( $item );

			$item['references'] = self::item_references( $item );
			if ( isset( $unique[ $key ] ) ) {
				$item = self::merge_items( $unique[ $key ], $item );
			}
			$item['categories'] = self::item_categories( $item );
			$unique[ $key ]     = $item;
		}

		$items = array_values( $unique );
		usort(
			$items,
			static function ( array $left, array $right ): int {
				$priority = self::effective_priority( $right ) <=> self::effective_priority( $left );
				if ( 0 !== $priority ) {
					return $priority;
				}
				return strtotime( (string) ( $right['published'] ?? '' ) ) <=> strtotime( (string) ( $left['published'] ?? '' ) );
			}
		);

		return $items;
	}

	/**
	 * Return a stable identity for an advisory across feeds and refreshes.
	 */
	private static function item_identity_key( array $item ): string {
		$cve = self::extract_primary_cve( $item );
		if ( '' !== $cve ) {
			return strtolower( $cve );
		}

		$url = self::canonical_source_url( (string) ( $item['url'] ?? '' ) );
		if ( '' !== $url ) {
			return $url;
		}

		$fallback = trim( (string) ( $item['id'] ?? $item['title'] ?? '' ) );
		return '' !== $fallback ? strtolower( $fallback ) : '';
	}

	/**
	 * Extract the first CVE identifier even when a feed omitted its CVE field.
	 */
	private static function extract_primary_cve( array $item ): string {
		if ( self::is_grouped( $item ) ) {
			return '';
		}
		$cve = strtoupper( trim( (string) ( $item['cve'] ?? '' ) ) );
		if ( 1 === preg_match( '/^CVE-\d{4}-\d{4,}$/', $cve ) ) {
			return $cve;
		}

		$text = implode( ' ', array( (string) ( $item['title'] ?? '' ), (string) ( $item['description'] ?? '' ) ) );
		return 1 === preg_match( '/\bCVE-\d{4}-\d{4,}\b/i', $text, $matches ) ? strtoupper( $matches[0] ) : '';
	}

	/**
	 * Group near-identical records that differ only by CVE identifier.
	 */
	private static function item_topic_key( array $item ): string {
		$title = html_entity_decode( wp_strip_all_tags( (string) ( $item['title'] ?? '' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$title = (string) preg_replace( '/\b(?:CVE-\d{4}-\d{4,}|GHSA-[a-z0-9-]+)\b[\s:;,-]*/i', '', $title );
		$title = strtolower( (string) preg_replace( '/[^a-z0-9]+/i', ' ', $title ) );
		$title = trim( (string) preg_replace( '/\s+/', ' ', $title ) );
		if ( 24 > strlen( $title ) ) {
			return '';
		}

		$source = sanitize_key( (string) ( $item['source_key'] ?? $item['vendor'] ?? '' ) );
		return $source . '|' . $title;
	}

	/**
	 * Return a normalized source item.
	 *
	 * @param array<string,mixed> $item Raw item.
	 * @return array<string,mixed>
	 */
	private static function item( array $item ): array {
		$item['title']       = self::clean_text( (string) ( $item['title'] ?? '' ), 36 );
		$item['description'] = self::clean_text( (string) ( $item['description'] ?? '' ), 100 );
		$item['source']      = sanitize_text_field( (string) ( $item['source'] ?? '' ) );
		$item['vendor']      = sanitize_text_field( (string) ( $item['vendor'] ?? '' ) );
		$item['product']     = sanitize_text_field( (string) ( $item['product'] ?? '' ) );
		$item['url']         = esc_url_raw( (string) ( $item['url'] ?? '' ) );
		$item['active_exploitation'] = ! empty( $item['active_exploitation'] ) || 'kev' === (string) ( $item['type'] ?? '' );
		$item['references']  = self::item_references( $item );
		return $item;
	}

	/**
	 * Merge matching CVE/advisory records instead of dropping corroboration.
	 *
	 * @param array<string,mixed> $left Existing item.
	 * @param array<string,mixed> $right Additional source item.
	 * @return array<string,mixed>
	 */
	private static function merge_items( array $left, array $right ): array {
		$primary   = self::item_quality( $right ) > self::item_quality( $left ) ? $right : $left;
		$secondary = $primary === $right ? $left : $right;
		$independent_vendor_ratings = 'vendor_advisory' === (string) ( $left['type'] ?? '' )
			&& 'vendor_advisory' === (string) ( $right['type'] ?? '' )
			&& ! empty( $left['source_key'] ) && ! empty( $right['source_key'] )
			&& $left['source_key'] !== $right['source_key'];
		$primary['references'] = array_values(
			array_reduce(
				array_merge( self::item_references( $left ), self::item_references( $right ) ),
				static function ( array $carry, array $reference ): array {
					$url = (string) ( $reference['url'] ?? '' );
					if ( '' !== $url ) {
						$carry[ $url ] = $reference;
					}
					return $carry;
				},
				array()
			)
		);

		if ( ! $independent_vendor_ratings ) {
			$left_description_quality  = self::description_quality( $left );
			$right_description_quality = self::description_quality( $right );
			if ( $right_description_quality > $left_description_quality
				|| ( $right_description_quality === $left_description_quality && strlen( (string) ( $right['description'] ?? '' ) ) > strlen( (string) ( $left['description'] ?? '' ) ) ) ) {
				$primary['description'] = $right['description'] ?? '';
			} else {
				$primary['description'] = $left['description'] ?? '';
			}
		}
		foreach ( array( 'cve', 'vendor', 'product', 'due_date', 'action' ) as $field ) {
			if ( ( ! $independent_vendor_ratings || 'cve' === $field ) && empty( $primary[ $field ] ) && ! empty( $secondary[ $field ] ) ) {
				$primary[ $field ] = $secondary[ $field ];
			}
		}
		foreach ( array( 'metrics', 'affected_versions', 'weaknesses' ) as $field ) {
			$primary[ $field ] = 'weaknesses' === $field ? array_values( array_unique( array_merge( (array) ( $left[ $field ] ?? array() ), (array) ( $right[ $field ] ?? array() ) ) ) ) : self::unique_evidence( array_merge( (array) ( $left[ $field ] ?? array() ), (array) ( $right[ $field ] ?? array() ) ) );
		}
		foreach ( array( 'technical_description', 'technical_source', 'technical_url', 'solutions', 'workarounds', 'kev_added', 'kev_url', 'cve_published', 'modified' ) as $field ) {
			if ( ! $independent_vendor_ratings && empty( $primary[ $field ] ) && ! empty( $secondary[ $field ] ) ) {
				$primary[ $field ] = $secondary[ $field ];
			}
		}
		if (
			! $independent_vendor_ratings && self::is_generic_source_name( (string) ( $primary['vendor'] ?? '' ) )
			&& ! self::is_generic_source_name( (string) ( $secondary['vendor'] ?? '' ) )
			&& '' !== trim( (string) ( $secondary['vendor'] ?? '' ) )
		) {
			$primary['vendor'] = $secondary['vendor'];
		}
		$cve = (string) ( $primary['cve'] ?? $secondary['cve'] ?? '' );
		if (
			'' !== $cve
			&& false === stripos( (string) ( $primary['title'] ?? '' ), $cve )
			&& false !== stripos( (string) ( $secondary['title'] ?? '' ), $cve )
		) {
			$primary['title'] = self::clean_text( $cve . ': ' . (string) $primary['title'], 36 );
		}

		// Distinct appliance vendors can assign different ratings to the same upstream CVE.
		// Keep the selected vendor's scalar rating; attributed metric rows above retain evidence.
		if ( ! $independent_vendor_ratings ) {
			$left_score  = isset( $left['score'] ) && is_numeric( $left['score'] ) ? (float) $left['score'] : null;
			$right_score = isset( $right['score'] ) && is_numeric( $right['score'] ) ? (float) $right['score'] : null;
			if ( null !== $left_score || null !== $right_score ) {
				$primary['score'] = max( (float) ( $left_score ?? 0 ), (float) ( $right_score ?? 0 ) );
			}
			$primary['severity'] = self::higher_severity( (string) ( $left['severity'] ?? '' ), (string) ( $right['severity'] ?? '' ) );
		}
		$primary['active_exploitation'] = ! empty( $left['active_exploitation'] ) || ! empty( $right['active_exploitation'] ) || 'kev' === (string) ( $left['type'] ?? '' ) || 'kev' === (string) ( $right['type'] ?? '' );
		$primary['type'] = $primary['active_exploitation'] ? 'kev' : (string) ( $primary['type'] ?? 'advisory' );
		$primary['priority'] = max( (int) ( $left['priority'] ?? 0 ), (int) ( $right['priority'] ?? 0 ) ) + min( 8, count( $primary['references'] ) * 2 );

		// A database update cannot change when the selected publisher issued its advisory.
		return $primary;
	}

	/**
	 * Build the normalized reference list stored on each item.
	 *
	 * @param array<string,mixed> $item Source item.
	 * @return array<int,array{source:string,title:string,url:string}>
	 */
	private static function item_references( array $item ): array {
		$references = is_array( $item['references'] ?? null ) ? $item['references'] : array();
		$url        = esc_url_raw( (string) ( $item['url'] ?? '' ) );
		if ( '' !== $url ) {
			$references[] = array(
				'source' => sanitize_text_field( (string) ( $item['source'] ?? '' ) ),
				'title'  => self::clean_text( (string) ( $item['title'] ?? '' ), 30 ),
				'url'    => $url,
			);
		}
		$unique = array();
		foreach ( $references as $reference ) {
			if ( ! is_array( $reference ) ) {
				continue;
			}
			$reference_url = esc_url_raw( (string) ( $reference['url'] ?? '' ) );
			if ( '' !== $reference_url ) {
				$reference['url'] = $reference_url;
				$unique[ $reference_url ] = $reference;
			}
		}
		return array_values( $unique );
	}

	/**
	 * Prefer primary-vendor and exploitation records when merging fields.
	 */
	private static function item_quality( array $item ): int {
		$quality = (int) ( $item['priority'] ?? 0 );
		$quality += ! empty( $item['active_exploitation'] ) ? 40 : 0;
		$quality += 'vendor_advisory' === (string) ( $item['type'] ?? '' ) ? 20 : 0;
		$quality += min( 20, (int) floor( strlen( (string) ( $item['description'] ?? '' ) ) / 80 ) );
		return $quality;
	}

	/**
	 * Prefer a focused record over a bundled advisory summary during a merge.
	 *
	 * @param array<string,mixed> $item Source item.
	 */
	private static function description_quality( array $item ): int {
		$description = trim( (string) ( $item['description'] ?? '' ) );
		if ( '' === $description ) {
			return 0;
		}

		$quality     = min( 30, (int) floor( strlen( $description ) / 60 ) );
		$cve_count   = preg_match_all( '/\bCVE-\d{4}-\d{4,}\b/i', $description, $cve_matches );
		if ( false !== $cve_count && $cve_count > 1 ) {
			$quality -= min( 60, ( $cve_count - 1 ) * 24 );
		} else {
			$quality += 20;
		}

		$cve = self::extract_primary_cve( $item );
		if ( '' !== $cve && false !== stripos( (string) ( $item['title'] ?? '' ), $cve ) ) {
			$quality += 18;
		}
		if ( 'cisa_kev' === (string) ( $item['source_key'] ?? '' ) ) {
			$quality += 28;
		}
		if ( '' !== trim( (string) ( $item['product'] ?? '' ) ) ) {
			$quality += 8;
		}

		return $quality;
	}

	/**
	 * Detect feed labels that should not be presented as affected vendors.
	 *
	 * @param string $name Candidate vendor name.
	 */
	private static function is_generic_source_name( string $name ): bool {
		return '' === trim( $name ) || 1 === preg_match( '/\b(cisa|cybersecurity advisories|nvd|national vulnerability database|github advisory database|security advisory feed)\b/i', $name );
	}

	/**
	 * Return only fields that identify the advisory subject itself.
	 *
	 * @param array<string,mixed> $item Source item.
	 */
	private static function item_subject_text( array $item ): string {
		return strtolower(
			implode(
				' ',
				array(
					(string) ( $item['title'] ?? '' ),
					(string) ( $item['vendor'] ?? '' ),
					(string) ( $item['product'] ?? '' ),
				)
			)
		);
	}

	/**
	 * Build a reader-facing affected product without leaking a feed name.
	 *
	 * @param array<string,mixed> $item     Source item.
	 * @param string              $fallback Fallback subject.
	 */
	private static function affected_subject( array $item, string $fallback ): string {
		$vendor  = trim( (string) ( $item['vendor'] ?? '' ) );
		$product = trim( (string) ( $item['product'] ?? '' ) );
		if ( '' !== $product ) {
			if ( ! self::is_generic_source_name( $vendor ) && false === stripos( $product, $vendor ) ) {
				return trim( $vendor . ' ' . $product );
			}
			return $product;
		}
		if ( ! self::is_generic_source_name( $vendor ) ) {
			return $vendor;
		}

		$title = (string) preg_replace( '/^\s*CVE-\d{4}-\d{4,}\s*[:\-]?\s*/i', '', (string) ( $item['title'] ?? '' ) );
		$title = wp_trim_words( $title, 18, '' );
		if ( '' !== trim( $title ) ) {
			return trim( $title );
		}

		$cve = trim( (string) ( $item['cve'] ?? '' ) );
		return '' !== $cve ? $cve : $fallback;
	}

	/**
	 * Add freshness and corroboration to the base source priority.
	 */
	private static function effective_priority( array $item ): int {
		$priority = (int) ( $item['priority'] ?? 0 );
		$published = strtotime( (string) ( $item['published'] ?? '' ) );
		if ( false !== $published ) {
			$age_hours = max( 0, ( time() - $published ) / HOUR_IN_SECONDS );
			$priority += max( 0, 36 - (int) floor( $age_hours / 3 ) );
		}
		$priority += min( 12, count( self::item_references( $item ) ) * 3 );
		return $priority;
	}

	/**
	 * Normalize a source URL for duplicate detection.
	 */
	private static function canonical_source_url( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return strtolower( untrailingslashit( $url ) );
		}
		$path = (string) ( $parts['path'] ?? '/' );
		return strtolower( (string) $parts['host'] . untrailingslashit( $path ) );
	}

	/**
	 * Return the more urgent of two severity labels.
	 */
	private static function higher_severity( string $left, string $right ): string {
		$ranks = array( '' => 0, 'LOW' => 1, 'MEDIUM' => 2, 'MODERATE' => 2, 'HIGH' => 3, 'CRITICAL' => 4, 'KNOWN EXPLOITED' => 5 );
		$left_key  = strtoupper( trim( $left ) );
		$right_key = strtoupper( trim( $right ) );
		return ( $ranks[ $right_key ] ?? 0 ) > ( $ranks[ $left_key ] ?? 0 ) ? $right : $left;
	}

	/**
	 * Use explicit ratings from the two known vendor feed formats.
	 * Structured CVSS evidence and scoring authorities remain separate fields.
	 */
	private static function vendor_feed_severity( string $source_key, string $title, string $technical_content, string $summary, ?float $score ): string {
		if ( 'cisco_psirt' === $source_key ) {
			preg_match_all( '/\bSecurity Impact Rating\s*(?:\(\s*SIR\s*\))?\s*(?::|of|is)?\s*(CRITICAL|HIGH|MEDIUM|LOW|INFORMATIONAL)\b/i', $technical_content, $matches, PREG_OFFSET_CAPTURE );
			$ratings = array();
			foreach ( (array) ( $matches[0] ?? array() ) as $index => $match ) {
				$before = substr( $technical_content, max( 0, $match[1] - 40 ), min( 40, $match[1] ) );
				$after = substr( $technical_content, $match[1] + strlen( $match[0] ), 45 );
				if ( 1 === preg_match( '/\b(?:no|not|without)\s*$/i', $before ) || 1 === preg_match( '/^\s+(?:(?:is|was|has been)\s+)?(?:not|unconfirmed|unknown)\b/i', $after ) ) {
					continue;
				}
				$ratings[] = strtoupper( $matches[1][ $index ][0] );
			}
			$ratings = array_values( array_unique( $ratings ) );
			return 1 === count( $ratings ) ? $ratings[0] : '';
		}
		if ( 'paloalto_psirt' === $source_key ) {
			if ( 1 !== preg_match( '/\(Severity:\s*(CRITICAL|HIGH|MEDIUM|LOW|INFORMATIONAL)\)\s*$/i', $title, $matches, PREG_OFFSET_CAPTURE ) ) {
				return '';
			}
			$before = substr( $title, 0, $matches[0][1] );
			return 1 === preg_match( '/\b(?:no|not|without)\s*$/i', $before ) ? '' : strtoupper( $matches[1][0] );
		}
		return self::severity_from_text( $summary, $score );
	}

	/**
	 * Infer a normalized severity from explicit language or a CVSS score.
	 */
	private static function severity_from_text( string $text, ?float $score ): string {
		if ( 1 === preg_match( '/\bcritical\b/i', $text ) || ( null !== $score && $score >= 9.0 ) ) {
			return 'CRITICAL';
		}
		if ( 1 === preg_match( '/\bhigh(?: severity)?\b/i', $text ) || ( null !== $score && $score >= 7.0 ) ) {
			return 'HIGH';
		}
		if ( 1 === preg_match( '/\bmedium|moderate\b/i', $text ) || ( null !== $score && $score >= 4.0 ) ) {
			return 'MEDIUM';
		}
		return '';
	}

	/**
	 * Derive newsroom categories from structured fields and keywords.
	 *
	 * @param array<string,mixed> $item Source item.
	 * @return string[]
	 */
	private static function item_categories( array $item ): array {
		$text       = self::item_subject_text( $item );
		$categories = array( 'cybersecurity' );
		$key = (string) ( $item['source_key'] ?? '' );
		$desks = array(
			'ubuntu' => 'linux-administration', 'aws_security' => 'cloud-security',
			'github_advisory' => 'devops', 'github_security' => 'devops', 'openai' => 'artificial-intelligence',
			'wordpress_security' => 'web-security', 'chrome_security' => 'web-security',
			'cisco_psirt' => 'network-security', 'sonicwall_psirt' => 'network-security',
		);
		if ( isset( $desks[ $key ] ) ) {
			$categories[] = $desks[ $key ];
		}
		if ( Patch_Guide::for_item( $item ) || ! empty( $item['vendor_review']['actions'] ) ) {
			$categories[] = 'tutorials';
		}
		$patterns   = array(
			'linux-administration'   => '/\b(linux(?: kernel)?|kernel\.org|ubuntu|debian|red hat|rhel|gnu|systemd|snapd|snap-confine|sudo|openssh|telnetd)\b/i',
			'devops'                 => '/\b(devops|github|gitlab|ci\/cd|pipeline|docker|container|kubernetes|helm|jenkins|build system|dependency|npm|pypi|maven|etcd|supply chain)\b/i',
			'artificial-intelligence' => '/\b(ai|artificial intelligence|agentic|llm|langflow|openai|hugging face|language model|copilot|mcp|prompt injection|bedrock)\b/i',
			'cloud-security'         => '/\b(cloud|aws|amazon web services|azure|google cloud|gcp|iam|kubernetes|container|tenant|service account)\b/i',
			'windows-security'       => '/\b(windows|active directory|ad fs|sharepoint|exchange server|microsoft office|bitlocker|vmswitch|winsock|ancillary function driver)\b/i',
			'network-security'       => '/\b(router|firewall|secure firewall|adaptive security appliance|asa|ftd|vpn|cisco|sonicwall|fortinet|fortigate|dd-wrt|dns|network|switch|gateway|edge device|tcp|udp|ble|mesh)\b/i',
			'web-security'           => '/\b(wordpress|web|browser|http|api|sql injection|xss|cross-site|csrf|ssrf|nginx|apache|php|codeigniter|elementor)\b/i',
		);

		foreach ( $patterns as $category => $pattern ) {
			if ( 'web-security' === $category && preg_match( '/\bApple (?:ios|ipados)\b/i', $text ) && ! preg_match( '/\b(?:webkit|safari|browser|web)\b/i', $text ) ) {
				continue;
			}
			if ( 1 === preg_match( $pattern, $text ) ) {
				$categories[] = $category;
			}
		}

		$severity = strtoupper( (string) ( $item['severity'] ?? '' ) );
		if (
			'' !== self::extract_primary_cve( $item )
			&& ( 'CRITICAL' === $severity || 'Critical' === self::brief_item_rating( $item ) )
		) {
			$categories[] = 'critical-cves';
		}

		return array_values( array_unique( $categories ) );
	}

	/** Keep a small read-only index for archives. Never fetch news on a visitor request. */
	private static function save_topic_updates( array $items ): void {
		$topics = self::topic_index( $items );
		if ( $topics && update_option( self::TOPIC_OPTION, $topics, false ) && class_exists( CloudPanel_Cache::class ) ) {
			CloudPanel_Cache::queue();
		}
	}

	/** Prefer recent primary sources, with at most one entry from each per desk. */
	private static function topic_index( array $items ): array {
		usort( $items, static fn( $a, $b ) => strtotime( $b['published'] ) <=> strtotime( $a['published'] ) );
		$topics = array();
		foreach ( $items as $item ) {
			$key = (string) ( $item['source_key'] ?? '' );
			if ( '' === $key || empty( $item['title'] ) || empty( $item['source'] )
				|| ! str_starts_with( (string) ( $item['url'] ?? '' ), 'https://' ) ) {
				continue;
			}
			foreach ( $item['categories'] as $category ) {
				if ( isset( $topics[ $category ][ $key ] ) || count( $topics[ $category ] ?? array() ) >= 3 ) {
					continue;
				}
				$topics[ $category ][ $key ] = array(
					'title' => $item['title'], 'source' => $item['source'], 'url' => $item['url'],
					'time' => strtotime( $item['published'] ),
					'guide' => Patch_Guide::for_item( $item ),
				);
			}
		}
		return $topics;
	}

	/** Exclude expired notices even if cron is offline. */
	public static function topic_updates( string $category ): array {
		$topics = get_option( self::TOPIC_OPTION, array() );
		$now = time();
		return array_filter( $topics[ $category ] ?? array(), static fn( $row ) => $row['time'] <= $now && $row['time'] >= $now - self::LOOKBACK_DAYS * DAY_IN_SECONDS );
	}

	/**
	 * Return the most relevant items for a category.
	 *
	 * @param array<int,array<string,mixed>> $items All source items.
	 * @param string                         $category Category slug.
	 * @param int                            $limit Maximum items.
	 * @return array<int,array<string,mixed>>
	 */
	private static function items_for_category( array $items, string $category, int $limit ): array {
		$relevant = array();
		foreach ( $items as $item ) {
			$categories = is_array( $item['categories'] ?? null ) ? $item['categories'] : array();
			if ( 'tutorials' === $category || in_array( $category, $categories, true ) ) {
				$relevant[] = $item;
			}
		}
		usort(
			$relevant,
			static function ( array $left, array $right ) use ( $category ): int {
				$score = self::category_relevance_score( $right, $category ) <=> self::category_relevance_score( $left, $category );
				if ( 0 !== $score ) {
					return $score;
				}

				$priority = (int) ( $right['priority'] ?? 0 ) <=> (int) ( $left['priority'] ?? 0 );
				if ( 0 !== $priority ) {
					return $priority;
				}

				return strtotime( (string) ( $right['published'] ?? '' ) ) <=> strtotime( (string) ( $left['published'] ?? '' ) );
			}
		);

		$buckets = array(
			'kev'   => array(),
			'risk'  => array(),
			'news'  => array(),
		);
		foreach ( $relevant as $item ) {
			$type = (string) ( $item['type'] ?? '' );
			if ( 'kev' === $type ) {
				$buckets['kev'][] = $item;
				continue;
			}
			if ( in_array( $type, array( 'vulnerability', 'advisory' ), true ) ) {
				$buckets['risk'][] = $item;
				continue;
			}
			$buckets['news'][] = $item;
		}

		if ( 'critical-cves' === $category ) {
			$quotas = array(
				'kev'  => min( 4, $limit ),
				'risk' => max( 1, $limit - min( 4, $limit ) - 1 ),
				'news' => 1,
			);
		} elseif ( 'cybersecurity' === $category ) {
			$news_quota = min( 4, $limit );
			$kev_quota  = min( 1, max( 0, $limit - $news_quota ) );
			$quotas     = array(
				'news' => $news_quota,
				'kev'  => $kev_quota,
				'risk' => max( 0, $limit - $news_quota - $kev_quota ),
			);
		} elseif ( 'tutorials' === $category ) {
			$risk_quota = min( 3, $limit );
			$news_quota = min( 2, max( 0, $limit - $risk_quota ) );
			$quotas     = array(
				'risk' => $risk_quota,
				'news' => $news_quota,
				'kev'  => max( 0, $limit - $risk_quota - $news_quota ),
			);
		} else {
			$news_quota = max( 2, (int) ceil( $limit * 0.35 ) );
			$kev_quota  = min( 2, max( 0, $limit - $news_quota - 2 ) );
			$quotas     = array(
				'kev'  => $kev_quota,
				'risk' => max( 2, $limit - $news_quota - $kev_quota ),
				'news' => $news_quota,
			);
		}

		$selected = array();
		foreach ( $quotas as $bucket => $quota ) {
			$selected = array_merge( $selected, array_slice( $buckets[ $bucket ], 0, $quota ) );
		}

		$selected_ids = array_column( $selected, 'id' );
		foreach ( $relevant as $item ) {
			$id = (string) ( $item['id'] ?? '' );
			if ( in_array( $id, $selected_ids, true ) ) {
				continue;
			}
			$selected[]    = $item;
			$selected_ids[] = $id;
			if ( count( $selected ) >= $limit ) {
				break;
			}
		}

		return array_slice( $selected, 0, $limit );
	}

	/**
	 * Rank records by the desk they genuinely belong to instead of feed order.
	 *
	 * @param array<string,mixed> $item Source item.
	 */
	private static function category_relevance_score( array $item, string $category ): int {
		$text = strtolower(
			implode(
				' ',
				array(
					(string) ( $item['title'] ?? '' ),
					(string) ( $item['description'] ?? '' ),
					(string) ( $item['vendor'] ?? '' ),
					(string) ( $item['product'] ?? '' ),
					(string) ( $item['source'] ?? '' ),
				)
			)
		);
		$patterns = array(
			'linux-administration' => array(
				'/\b(linux kernel|ubuntu|debian|red hat|rhel|gnu|systemd|snap-confine|openssh|sudo)\b/i' => 110,
				'/\b(linux|kernel|package|distribution)\b/i' => 35,
			),
			'devops' => array(
				'/\b(github|gitlab|ci\/cd|pipeline|runner|jenkins|docker|container|kubernetes|helm|npm|pypi|maven)\b/i' => 100,
				'/\b(build|dependency|artifact|repository|supply chain|secret)\b/i' => 35,
			),
			'artificial-intelligence' => array(
				'/\b(langflow|openai|hugging face|llm|ai agent|agentic|prompt injection|model context protocol|mcp)\b/i' => 115,
				'/\b(artificial intelligence|model|agent|copilot|sandbox)\b/i' => 40,
			),
			'cloud-security' => array(
				'/\b(aws|amazon web services|azure|google cloud|gcp|iam|service account|tenant|managed service)\b/i' => 105,
				'/\b(cloud|kubernetes|cluster|container|workload identity)\b/i' => 35,
			),
			'windows-security' => array(
				'/\b(microsoft|windows|sharepoint|exchange|active directory|ad fs|entra|vmswitch|bitlocker)\b/i' => 110,
				'/\b(patch tuesday|office|endpoint|domain controller)\b/i' => 35,
			),
			'network-security' => array(
				'/\b(fortinet|fortios|fortigate|sonicwall|palo alto|cisco|check point|router|firewall|vpn|gateway)\b/i' => 115,
				'/\b(network|switch|dns|tcp|udp|firmware|edge device|management interface)\b/i' => 35,
			),
			'web-security' => array(
				'/\b(wordpress|woocommerce|elementor|apache|nginx|php|codeigniter|web application|rest api)\b/i' => 115,
				'/\b(api|browser|http|sql injection|xss|cross-site|csrf|ssrf|authentication bypass|authorization bypass)\b/i' => 40,
			),
		);

		$score = 0;
		foreach ( $patterns[ $category ] ?? array() as $pattern => $weight ) {
			if ( 1 === preg_match( (string) $pattern, $text ) ) {
				$score += (int) $weight;
			}
		}

		$type = (string) ( $item['type'] ?? '' );
		if ( 'critical-cves' === $category ) {
			$score += 'kev' === $type ? 150 : 0;
			$score += (int) round( (float) ( $item['score'] ?? 0 ) * 10 );
		} elseif ( 'cybersecurity' === $category ) {
			$score += in_array( $type, array( 'reported_news', 'official_context', 'feed' ), true ) ? 120 : 0;
			$score += in_array( (string) ( $item['source_key'] ?? '' ), array( 'cisa_advisory', 'github_security', 'microsoft_security', 'verified_context' ), true ) ? 45 : 0;
		} elseif ( 'tutorials' === $category ) {
			$score += in_array( $type, array( 'vulnerability', 'advisory' ), true ) ? 50 : 0;
			$score += false !== strpos( $text, 'guide' ) || false !== strpos( $text, 'checklist' ) ? 40 : 0;
		}

		if ( 'web-security' === $category && 1 === preg_match( '/\b(fortinet|fortios|fortigate|router|firewall|vpn)\b/i', $text ) ) {
			$score -= 90;
		}
		if ( 'network-security' === $category && 1 === preg_match( '/\b(sharepoint|wordpress|woocommerce|elementor)\b/i', $text ) ) {
			$score -= 65;
		}

		return $score;
	}

	/**
	 * Render a long, source-backed briefing.
	 *
	 * @param string                         $date Human date.
	 * @param array<string,mixed>            $config Category configuration.
	 * @param array<int,array<string,mixed>> $items Selected source items.
	 * @param array<string,mixed>            $data Source collection metadata.
	 * @return string
	 */
	private static function render_article( string $date, array $config, array $items, array $data ): string {
		unset( $data );

		$label       = (string) $config['label'];
		$headings    = self::article_headings( $label );
		$notes       = is_array( $config['review_notes'] ?? null ) ? $config['review_notes'] : array();
		$sources     = self::source_pairs( $items );
		$lead        = $items[0] ?? array();
		$lead_title  = trim( (string) ( $lead['title'] ?? '' ) );
		$lead_product = trim( implode( ' ', array_filter( array( (string) ( $lead['vendor'] ?? '' ), (string) ( $lead['product'] ?? '' ) ) ) ) );

		$content  = '<p class="isnx-live-deck">' . esc_html( (string) $config['intro'] ) . '</p>';
		$content .= '<!--more-->';
		$content .= '<h2>' . esc_html( $headings['overview'] ) . '</h2>';
		$content .= '<p>' . esc_html( (string) $config['context'] ) . '</p>';
		if ( '' !== $lead_title ) {
			$content .= '<p>For ' . esc_html( $date ) . ', the lead development is <strong>' . esc_html( $lead_title ) . '</strong>. ';
			if ( '' !== $lead_product ) {
				$content .= 'Start by confirming where ' . esc_html( $lead_product ) . ' is deployed, who owns it, and whether the affected path is reachable. ';
			}
			$content .= 'The remaining items below add the product-specific context needed to turn the headline into an owned security decision.</p>';
		}

		$content .= '<h2>' . esc_html( $headings['developments'] ) . '</h2>';
		foreach ( $items as $index => $item ) {
			$note = (string) ( $notes[ $index % max( 1, count( $notes ) ) ] ?? $config['context'] );
			$content .= self::render_item( $item, $label, $note, (int) $index );
		}

		$content .= '<h2>' . esc_html( $headings['response'] ) . '</h2>';
		$content .= '<p>' . esc_html( self::response_intro( $label ) ) . '</p><ul>';
		foreach ( (array) $config['actions'] as $action ) {
			$content .= '<li>' . esc_html( (string) $action ) . '</li>';
		}
		$content .= '</ul>';

		$content .= '<h2>' . esc_html( $headings['signals'] ) . '</h2>';
		$content .= '<p>' . esc_html( self::signal_intro( $label ) ) . '</p><ul>';
		foreach ( $notes as $note ) {
			$content .= '<li>' . esc_html( (string) $note ) . '</li>';
		}
		$content .= '</ul>';

		$content .= '<h2>' . esc_html( $headings['closing'] ) . '</h2>';
		$content .= '<p>' . esc_html( self::closing_note( $label ) ) . '</p>';

		if ( ! empty( $sources ) ) {
			$content .= '<details class="isnx-references"><summary>References used in this briefing</summary><ul>';
			foreach ( $sources as $source ) {
				$content .= '<li><a href="' . esc_url( (string) $source[1] ) . '" rel="nofollow noopener" target="_blank">' . esc_html( (string) $source[0] ) . '</a></li>';
			}
			$content .= '</ul></details>';
		}

		return $content;
	}

	/**
	 * Render one source item without reproducing long source passages.
	 *
	 * @param array<string,mixed> $item Source item.
	 * @param string              $category_label Category label.
	 * @param string              $review_note Category-specific review note.
	 * @param int                 $position Item position in the briefing.
	 * @return string
	 */
	private static function render_item( array $item, string $category_label, string $review_note, int $position ): string {
		$published = strtotime( (string) ( $item['published'] ?? '' ) );
		$date      = false !== $published ? wp_date( 'F j, Y', $published ) : 'Date not supplied';
		$severity  = trim( (string) ( $item['severity'] ?? '' ) );
		$score     = isset( $item['score'] ) && is_numeric( $item['score'] ) ? number_format_i18n( (float) $item['score'], 1 ) : '';
		$product   = trim( implode( ' ', array_filter( array( (string) ( $item['vendor'] ?? '' ), (string) ( $item['product'] ?? '' ) ) ) ) );
		$meta      = array_filter(
			array(
				(string) ( $item['source'] ?? '' ),
				$date,
				$severity,
				'' !== $score ? 'CVSS ' . $score : '',
				$product,
			)
		);

		$content  = '<section class="isnx-live-item">';
		$content .= '<h3>' . esc_html( (string) $item['title'] ) . '</h3>';
		$content .= '<p class="isnx-live-item__meta">' . esc_html( implode( ' | ', array_unique( $meta ) ) ) . '</p>';

		$description = wp_trim_words( (string) ( $item['description'] ?? '' ), 58, '&hellip;' );
		if ( '' !== $description ) {
			$content .= '<p>' . esc_html( $description ) . '</p>';
		}

		$insight = self::item_insight( $item, $category_label, $position );
		$content .= '<p><strong>Why it matters:</strong> ' . esc_html( $insight['why'] ) . '</p>';
		$content .= '<p><strong>What to verify:</strong> ' . esc_html( $insight['verify'] ) . '</p>';

		if ( 'kev' === (string) ( $item['type'] ?? '' ) ) {
			if ( ! empty( $item['due_date'] ) ) {
				$content .= '<p><strong>CISA remediation date: ' . esc_html( (string) $item['due_date'] ) . '.</strong> ';
				$content .= ! empty( $item['action'] ) ? esc_html( wp_trim_words( (string) $item['action'], 24, '&hellip;' ) ) : 'Follow the current catalog action.';
				$content .= '</p>';
			}
		}

		$content .= '<p class="isnx-live-item__analysis"><strong>Operational focus:</strong> ' . esc_html( $review_note ) . '</p>';
		$content .= '<p><a href="' . esc_url( (string) $item['url'] ) . '" rel="nofollow noopener" target="_blank">Open the original ' . esc_html( (string) ( $item['source'] ?? 'source' ) ) . ' record</a></p>';
		$content .= '</section>';

		return $content;
	}

	/**
	 * Build product- and weakness-aware editorial analysis for one source record.
	 *
	 * @param array<string,mixed> $item Source item.
	 * @param string              $category_label Category label.
	 * @param int                 $position Item position in the briefing.
	 * @return array{why:string,verify:string}
	 */
	private static function item_insight( array $item, string $category_label, int $position ): array {
		$subject = self::affected_subject( $item, 'This update' );
		$text    = self::item_subject_text( $item );

		$profiles = array(
			array(
				'pattern' => '/\b(wordpress|woocommerce|elementor|plugin|theme)\b/i',
				'why'     => '%s may sit directly on a public website, so a vulnerable core, plugin, or theme can turn a routine content system into an initial-access path.',
				'verify'  => 'Record the exact WordPress core and extension versions, confirm whether the affected feature is enabled, review administrator accounts, and inspect web requests before and after the update.',
			),
			array(
				'pattern' => '/\b(cisco|asa|ftd|secure firewall|adaptive security appliance|fortinet|fortios|fortigate|sonicwall|palo alto|firewall appliance)\b/i',
				'why'     => '%s commonly protects an internet edge or management boundary. Exposure there can affect remote access, traffic inspection, credentials, and the trust placed in downstream systems.',
				'verify'  => 'Check the running firmware and model, restrict management access, compare configuration changes and new accounts, preserve independent logs, and rotate credentials if compromise cannot be excluded.',
			),
			array(
				'pattern' => '/\b(sharepoint|active directory|ad fs|exchange|windows|winsock|ancillary function driver|vmswitch|microsoft 365|entra)\b/i',
				'why'     => '%s is likely connected to identity, collaboration, or privileged Windows workloads, where one exposed role can widen impact beyond a single endpoint.',
				'verify'  => 'Map supported builds and server roles, prioritize public and identity systems, confirm the installed update plus restart state, and review authentication and EDR telemetry for abnormal activity.',
			),
			array(
				'pattern' => '/\b(linux|kernel|ubuntu|debian|red hat|rhel|gnu|snap-confine|systemd|openssh|sudo)\b/i',
				'why'     => '%s may be embedded across servers, containers, appliances, and administration hosts. Package installation alone does not prove that the corrected code is running.',
				'verify'  => 'Compare distribution package versions, identify the loaded kernel or library, plan required service restarts or reboots, and validate workload health after the change.',
			),
			array(
				'pattern' => '/\b(langflow|llm|prompt injection|model|agentic|ai agent|copilot|openai|hugging face|mcp server)\b/i',
				'why'     => '%s can combine untrusted text with connectors, stored credentials, and tool permissions. The meaningful risk is what the surrounding agent is allowed to read, change, or send.',
				'verify'  => 'Test with hostile input in an isolated environment, inspect connector scopes and retained context, require approval for sensitive actions, and confirm that tool calls are logged and attributable.',
			),
			array(
				'pattern' => '/\b(github|gitlab|pipeline|runner|docker|container|kubernetes|jenkins|package registry|dependency|supply chain)\b/i',
				'why'     => '%s participates in the path from source code to production. A weakness can inherit runner permissions, build secrets, trusted artifacts, or deployment access.',
				'verify'  => 'Trace untrusted input through pull requests and jobs, review token scope, isolate runners, pin trusted dependencies, and rebuild affected artifacts after remediation.',
			),
			array(
				'pattern' => '/\b(aws|azure|google cloud|gcp|cloud service|iam|service account|tenant)\b/i',
				'why'     => '%s can involve both provider-managed software and tenant-owned identity or exposure settings. Those responsibilities must be separated before the finding can be closed.',
				'verify'  => 'Check affected accounts and regions, public endpoints, identity paths, workload images, provider status, and centralized audit logs that prove the repaired control is active.',
			),
			array(
				'pattern' => '/\b(router|vpn|dns|network|switch|gateway|edge device|tcp|udp|wireless|firmware)\b/i',
				'why'     => '%s may control a traffic or administration path that other systems implicitly trust, making reachability and management-plane exposure more important than the headline score alone.',
				'verify'  => 'Inventory affected models and firmware, close public administration paths, compare routes and configuration, inspect flow and DNS logs, and validate connectivity after the upgrade.',
			),
			array(
				'pattern' => '/\b(sql injection|command injection|code injection|remote code execution|rce)\b/i',
				'why'     => '%s may let attacker-controlled input cross into an interpreter or executable path, which can turn a reachable application feature into data access or code execution.',
				'verify'  => 'Confirm the vulnerable route and authentication state, deploy the fixed release, review suspicious parameters and child processes, and test authorization boundaries after patching.',
			),
			array(
				'pattern' => '/\b(authentication bypass|improper authentication|authorization bypass|idor|access control)\b/i',
				'why'     => '%s concerns a trust decision rather than a cosmetic defect. If the affected path is reachable, an attacker may cross a role, tenant, or login boundary.',
				'verify'  => 'Reproduce the expected access checks safely, identify exposed roles and tenants, invalidate risky sessions or tokens, patch the decision point, and retest denied cases.',
			),
			array(
				'pattern' => '/\b(privilege escalation|elevation of privilege|escalate to root|local privilege)\b/i',
				'why'     => '%s can convert an existing low-privilege foothold into administrative control, increasing the importance of shared hosts, jump systems, and multi-user endpoints.',
				'verify'  => 'Identify who can reach the vulnerable component locally, patch privileged systems first, review recent elevation and process events, and test that the fixed boundary still blocks unprivileged users.',
			),
			array(
				'pattern' => '/\b(buffer overflow|out-of-bounds|use-after-free|memory corruption|integer overflow)\b/i',
				'why'     => '%s is a memory-safety issue whose practical impact depends on the reachable parser, process privileges, platform protections, and reliability of attacker-controlled input.',
				'verify'  => 'Confirm the exact affected build and component exposure, update from the vendor channel, review crash and restart telemetry, and keep network containment in place until the fixed process is running.',
			),
			array(
				'pattern' => '/\b(information disclosure|exposure of sensitive|data leak|credential exposure|secret exposure)\b/i',
				'why'     => '%s may reveal information that enables follow-on access even when it does not directly execute code. Tokens, configuration, keys, and internal topology deserve separate review.',
				'verify'  => 'Determine what data the affected path could return, inspect access logs, revoke exposed credentials, reduce response detail where possible, and confirm the patch closes the same request path.',
			),
			array(
				'pattern' => '/\b(path traversal|directory traversal|arbitrary file|file read|file write)\b/i',
				'why'     => '%s may let a crafted path escape its intended directory, exposing configuration, credentials, application data, or a writable execution location.',
				'verify'  => 'Identify the service account and filesystem boundary, review unusual path sequences in logs, patch the canonicalization check, rotate secrets from readable files, and retest encoded traversal variants.',
			),
			array(
				'pattern' => '/\b(cross-site scripting|xss|csrf|ssrf|browser|http request)\b/i',
				'why'     => '%s affects a browser or server-side request boundary, where authentication state, user roles, and reachable internal services determine the real impact.',
				'verify'  => 'Confirm the vulnerable parameter and required role, update the affected component, inspect relevant requests, and retest output encoding, origin checks, and outbound request restrictions.',
			),
		);

		foreach ( $profiles as $profile ) {
			if ( 1 === preg_match( (string) $profile['pattern'], $text ) ) {
				return array(
					'why'   => sprintf( (string) $profile['why'], $subject ),
					'verify' => (string) $profile['verify'],
				);
			}
		}

		$fallbacks = array(
			'Critical CVE'      => 'belongs in an exploit-led queue only after the affected product is matched to a reachable asset and accountable owner.',
			'Cybersecurity'     => 'changes a threat, product, or control assumption that should be translated into one explicit decision for the responsible team.',
			'Linux Security'    => 'requires version evidence from the running Linux workload, not only a package-manager success message.',
			'DevOps Security'   => 'should be traced across source, runner, dependency, artifact, secret, and deployment boundaries before release.',
			'AI Security'       => 'should be evaluated as part of the complete model, agent, data, connector, and tool-permission system.',
			'Security Tutorial' => 'is useful here as a worked example for turning an advisory into a documented owner, deadline, and verification record.',
			'Cloud Security'    => 'needs an account, region, identity path, exposure state, and provider-versus-tenant ownership decision.',
			'Windows Security'  => 'should be mapped to supported builds, deployed roles, restart requirements, and endpoint monitoring coverage.',
			'Network Security'  => 'must be evaluated at the edge, management plane, firmware level, and independent logging path.',
			'Web Security'      => 'should be tied to a reachable route, enabled component, authentication state, and permanent application fix.',
		);
		$why = $subject . ' ' . ( $fallbacks[ $category_label ] ?? 'needs an asset owner, exposure decision, remediation deadline, and proof that the control works.' );
		$variants = array(
			'Confirm the affected version and reachable component, preserve useful telemetry, apply the publisher guidance, and record the evidence used to close the item.',
			'Start with asset ownership and exposure, compare the fixed release with the deployed build, and validate both security behavior and service health afterward.',
			'Separate confirmed applicability from broad advisory language, assign the remediation decision, and keep any exception visible with an expiry date.',
		);

		return array(
			'why'   => $why,
			'verify' => $variants[ $position % count( $variants ) ],
		);
	}

	/**
	 * Reader-facing section headings for each desk.
	 *
	 * @return array{overview:string,developments:string,response:string,signals:string,closing:string}
	 */
	private static function article_headings( string $label ): array {
		$sets = array(
			'Critical CVE'      => array( 'Exploit-led priority', 'Vulnerabilities requiring action', 'Triage and remediation plan', 'Evidence to confirm', 'Patch queue decision' ),
			'Cybersecurity'     => array( 'Threat picture', 'Developments shaping the day', 'Defensive priorities', 'Escalation signals', 'Operational takeaway' ),
			'Linux Security'    => array( 'Linux exposure snapshot', 'Kernel, package, and service updates', 'Administrator runbook', 'Post-change checks', 'Linux team takeaway' ),
			'DevOps Security'   => array( 'Delivery-chain risk', 'Pipeline and dependency developments', 'DevSecOps response plan', 'Build and release signals', 'Release decision' ),
			'AI Security'       => array( 'Agent and model risk', 'AI security developments', 'Containment and governance actions', 'Tool-boundary signals', 'AI security takeaway' ),
			'Security Tutorial' => array( 'Goal for this exercise', 'Advisories used in the walkthrough', 'Step-by-step workflow', 'Evidence to capture', 'Finish the review' ),
			'Cloud Security'    => array( 'Cloud control-plane view', 'Service and workload developments', 'Cloud response plan', 'Tenant checks', 'Cloud team takeaway' ),
			'Windows Security'  => array( 'Microsoft estate view', 'Windows and identity developments', 'Deployment plan', 'Endpoint and server checks', 'Windows team takeaway' ),
			'Network Security'  => array( 'Edge exposure view', 'Network and appliance developments', 'Containment and firmware plan', 'Traffic and management signals', 'Network team takeaway' ),
			'Web Security'      => array( 'Application attack surface', 'Web and API developments', 'Application response plan', 'Requests and control signals', 'Web security takeaway' ),
		);
		$values = $sets[ $label ] ?? array( 'Current risk picture', 'Developments to review', 'Response plan', 'Signals to verify', 'Bottom line' );

		return array_combine( array( 'overview', 'developments', 'response', 'signals', 'closing' ), $values );
	}

	/**
	 * Category-specific transition into the action list.
	 */
	private static function response_intro( string $label ): string {
		$notes = array(
			'Critical CVE'      => 'Move from exploit evidence to asset matching, containment, patching, and proof of remediation. A scanner finding is the start of the workflow, not the completion record.',
			'Cybersecurity'     => 'Convert the developments above into a short queue of affected systems, accountable owners, deadlines, and detection work. Keep confirmed exposure separate from broad industry reporting.',
			'Linux Security'    => 'Work from the package or kernel version that is actually running. Plan service restarts or reboots, protect high-value workloads during the change, and verify the fixed code is loaded afterward.',
			'DevOps Security'   => 'Protect the path from source code to production. Review what untrusted input can reach, which identities a runner can use, and whether secrets survive in logs, caches, or artifacts.',
			'AI Security'       => 'Treat the model, agent runtime, connectors, stored credentials, and reachable tools as one system. Reduce permissions before testing and keep high-impact actions behind explicit approval.',
			'Security Tutorial' => 'Use one row per advisory and complete the workflow in order. The result should be a decision with an owner and evidence, not another unread list of links.',
			'Cloud Security'    => 'Separate provider-side remediation from tenant-owned configuration. Check identities, public endpoints, workload images, service accounts, regions, and audit coverage before closing the issue.',
			'Windows Security'  => 'Connect each advisory to supported builds and deployed server roles. Identity and internet-facing systems should move before routine endpoint waves, with restart and EDR health verified afterward.',
			'Network Security'  => 'Start at the internet edge and management plane. Preserve configurations, restrict administration paths, patch supported firmware, and rotate credentials where compromise cannot be ruled out.',
			'Web Security'      => 'Confirm that the affected route or component is actually enabled, then patch the permanent cause. Use temporary filtering only as a bridge and review requests for evidence of attempted abuse.',
		);

		return $notes[ $label ] ?? 'Translate each relevant development into an owner, deadline, remediation step, and verification record.';
	}

	/**
	 * Category-specific transition into verification signals.
	 */
	private static function signal_intro( string $label ): string {
		$notes = array(
			'Critical CVE'      => 'Use these checks to decide whether an advisory is urgent in your environment and whether remediation is complete.',
			'Cybersecurity'     => 'Escalate when exposure, privilege, sensitive data, identity control, or recovery impact increases the likely business consequence.',
			'Linux Security'    => 'Package installation is not enough; confirm the running kernel, loaded libraries, service state, and monitoring coverage.',
			'DevOps Security'   => 'Review trust boundaries at pull requests, runners, package resolution, artifact storage, credentials, and deployment approval.',
			'AI Security'       => 'Observe what the agent can read, write, execute, send, and approve when it processes untrusted context.',
			'Security Tutorial' => 'Capture enough evidence that another reviewer can understand the decision without repeating the entire investigation.',
			'Cloud Security'    => 'Verify the affected account and region, the identity path, public reachability, provider responsibility, and audit evidence.',
			'Windows Security'  => 'Check build numbers, installed updates, restart state, privileged authentication, EDR coverage, and server-role health.',
			'Network Security'  => 'Check firmware, exposed management paths, configuration changes, new accounts, tunnels, routes, and independent logs.',
			'Web Security'      => 'Check route reachability, authentication state, roles, request patterns, component versions, and recovery readiness.',
		);

		return $notes[ $label ] ?? 'Confirm exposure, remediation, and evidence before the item is closed.';
	}

	/**
	 * Finish each desk with a distinct editorial takeaway.
	 */
	private static function closing_note( string $label ): string {
		$notes = array(
			'Critical CVE'      => 'The best patch order is the one that starts with exploited, reachable, and privileged systems, then records why every remaining item was deferred or found not applicable.',
			'Cybersecurity'     => 'A useful daily brief changes decisions. Keep the queue small, tie it to real systems, and publish what changed, who owns the response, and what remains uncertain.',
			'Linux Security'    => 'Linux remediation is complete only when the fixed kernel, package, or service is running and the workload has passed its operational checks.',
			'DevOps Security'   => 'The secure release path minimizes inherited trust: isolated runners, short-lived identities, reviewed dependencies, reproducible artifacts, and explicit production approval.',
			'AI Security'       => 'AI risk becomes manageable when tool access is narrow, untrusted context is expected, sensitive actions require approval, and every invocation leaves an auditable trail.',
			'Security Tutorial' => 'End with a short action register: affected asset, decision, owner, deadline, proof required, and the next review time.',
			'Cloud Security'    => 'Close cloud findings only after both the provider status and tenant configuration are understood, with centralized logs showing the repaired control is working.',
			'Windows Security'  => 'A successful Windows update cycle protects identity and public server roles first, proves the new build is active, and keeps every exception visible.',
			'Network Security'  => 'Edge risk falls when management access is private, firmware is supported, credentials are rotated after doubt, and network changes are visible outside the device.',
			'Web Security'      => 'Permanent web risk reduction comes from fixing the vulnerable component or authorization path, then validating the result with request evidence and recovery checks.',
		);

		return $notes[ $label ] ?? 'Keep the response tied to real exposure, accountable ownership, and evidence that the control now works.';
	}

	/**
	 * Remove internal generator notes from older auto-published briefings.
	 */
	public static function clean_legacy_article( string $content ): string {
		$content = (string) preg_replace(
			'#<p\b[^>]*>\s*<strong\b[^>]*>\s*(?:Live verification|Internal verification|Generator note|Automation note):?\s*</strong>.*?</p>#is',
			'',
			$content
		);
		$content = (string) preg_replace(
			'#<p\b[^>]*>[^<]*(?:This briefing was assembled from public CISA|Existing posts are preserved and repeated source IDs are deduplicated).*?</p>#is',
			'',
			$content
		);
		$content = (string) preg_replace(
			'#<h2\b[^>]*>\s*Executive summary\s*</h2>\s*<p\b[^>]*>\s*The current source set produced.*?</p>#is',
			'<h2>Briefing overview</h2>',
			$content
		);
		$content = (string) preg_replace(
			'#<h2\b[^>]*>\s*(?:Prioritization method|Validation checklist|Accuracy and source notes|Frequently asked questions|Source verification|Editorial verification|Generator notes|Automation notes|How this briefing was assembled)\s*</h2>.*?(?=<h2\b|$)#is',
			'',
			$content
		);
		$content = (string) preg_replace(
			'#<p>(?:CISA lists this issue in the Known Exploited Vulnerabilities catalog|This record is a current vulnerability or package advisory|This is an official publisher update rather than a standalone proof of customer exposure).*?</p>#is',
			'',
			$content
		);
		$content = (string) preg_replace(
			'#<p>(?:CISA exploitation evidence moves|For .*?the useful decision points are|This publisher update matters to the).*?</p>#is',
			'',
			$content
		);
		$content = str_replace( '<strong>Source summary:</strong> ', '', $content );
		$content = (string) preg_replace( '#<strong>[^<]+ review:</strong>#i', '<strong>Operational focus:</strong>', $content );
		$content = (string) preg_replace(
			'#<h2\b[^>]*>\s*Sources\s*</h2>\s*(<ul\b[^>]*>.*?</ul>)#is',
			'<details class="isnx-references"><summary>References used in this briefing</summary>$1</details>',
			$content
		);
		$content = (string) preg_replace( '#<!--\s*/?wp:[^>]+-->\s*(?=<!--\s*/?wp:|$)#i', '', $content );

		return trim( $content );
	}

	/**
	 * Category titles and editorial guidance.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function category_configs(): array {
		return array(
			'critical-cves' => array(
				'label'        => 'Critical CVE',
				'title'        => 'Critical CVE Live Watch for %s: Exploited and High-Risk Vulnerabilities',
				'post_slug'    => 'daily-cve-watch-kev-nvd-patch-priority',
				'item_limit'   => 10,
				'intro'        => 'A live vulnerability watch focused on exploited flaws, critical and high-severity records, remediation deadlines, and practical patch priority.',
				'context'      => 'The fastest way to reduce vulnerability risk is to combine exploitation evidence with your own exposure. This briefing separates CISA KEV entries from newly published high-severity records so patch teams can see which signals carry the strongest urgency.',
				'review_notes' => array(
					'Check internet-facing and administrative instances first, then confirm the fixed version from the vendor.',
					'Map the affected product to asset owners and set a validation deadline before closing remediation.',
					'Look for exploitation indicators while patching, especially where the service was publicly reachable.',
				),
				'actions'      => array(
					'Compare every CISA KEV item with the external asset inventory and emergency patch queue.',
					'Confirm affected versions from vendor guidance instead of relying on scanner titles alone.',
					'Assign same-day owners to public, privileged, or business-critical matches.',
					'Preserve logs and review detection coverage while remediation is in progress.',
					'Document compensating controls and expiry dates for systems that cannot be patched immediately.',
				),
			),
			'cybersecurity' => array(
				'label'        => 'Cybersecurity',
				'title'        => 'Live Cybersecurity News Brief for %s: Exploits, Platform Security, and Response',
				'post_slug'    => 'cyber-security-brief-exploitation-signals-response-focus',
				'item_limit'   => 10,
				'intro'        => 'A source-backed daily cybersecurity briefing covering active exploitation, major advisories, platform security changes, and defensive priorities.',
				'context'      => 'The current threat picture is shaped by both exploit activity and a growing volume of vulnerability disclosures. Useful triage therefore starts with evidence of abuse, affected business systems, and recovery impact rather than a raw CVE count.',
				'review_notes' => array(
					'Translate the update into an asset, owner, decision, and verification step rather than leaving it as awareness-only news.',
					'Separate confirmed exposure from industry-wide reporting so response resources stay focused.',
					'Review whether identity, public access, sensitive data, or recovery paths increase the operational impact.',
				),
				'actions'      => array(
					'Start the daily review with CISA KEV additions and official vendor advisories.',
					'Map relevant items to internet-facing services, identity systems, remote access, and admin tooling.',
					'Create detection or hunting tasks for exposed products while patching is underway.',
					'Escalate decisions that affect customer data, domain control, or production availability.',
					'Publish a short internal update listing facts, owners, deadlines, and remaining uncertainty.',
				),
			),
			'linux-administration' => array(
				'label'        => 'Linux Security',
				'title'        => 'Live Linux Security Brief for %s: Kernel, Packages, and Service Risk',
				'post_slug'    => 'linux-security-brief-kernel-package-service-checks',
				'item_limit'   => 8,
				'intro'        => 'Current Linux security intelligence for kernel updates, distribution notices, exposed services, package risk, and post-patch verification.',
				'context'      => 'Linux teams are handling a high disclosure volume, but the operational question remains specific: which running kernels, packages, services, containers, or appliance components are affected and reachable in this environment?',
				'review_notes' => array(
					'Compare the advisory with distribution package versions and the kernel actually loaded after reboot.',
					'Check whether the affected component is exposed through SSH, web, network, container, or management paths.',
					'Verify service restarts, loaded modules, and live-patch state after the package change.',
				),
				'actions'      => array(
					'Review Ubuntu and vendor notices against installed package and kernel versions.',
					'Prioritize public services, hypervisors, container hosts, and privileged administration systems.',
					'Check reboot-required state and confirm the fixed kernel or library is running.',
					'Use temporary isolation or service controls when maintenance cannot happen immediately.',
					'Keep version output, reboot evidence, and monitoring checks with the change record.',
				),
			),
			'devops' => array(
				'label'        => 'DevOps Security',
				'title'        => 'Live DevOps Security Brief for %s: Pipelines, Dependencies, and Secrets',
				'post_slug'    => 'devops-security-brief-pipelines-secrets-build-dependencies',
				'item_limit'   => 8,
				'intro'        => 'Live DevSecOps coverage for build systems, source control, dependencies, automation agents, containers, and credential exposure.',
				'context'      => 'Pipeline security now includes both conventional package risk and agent-driven workflows that can act on untrusted pull requests, comments, repositories, and build output. Permissions and secret boundaries matter as much as scanner results.',
				'review_notes' => array(
					'Identify whether untrusted repository content can reach privileged runners, tokens, or deployment tools.',
					'Check dependency reachability and fixed versions before blocking or approving a release.',
					'Reduce persistent credentials and keep build jobs isolated from production management paths.',
				),
				'actions'      => array(
					'Review current GitHub advisories against dependencies used by builds and internal services.',
					'Protect pull-request workflows from untrusted code execution and over-scoped tokens.',
					'Rotate secrets exposed in logs, artifacts, caches, or compromised runner workspaces.',
					'Use reviewed branches, isolated runners, pinned actions, and least-privilege deployment identities.',
					'Validate container base images and package lock files after security updates.',
				),
			),
			'artificial-intelligence' => array(
				'label'        => 'AI Security',
				'title'        => 'Live AI Security Brief for %s: Agents, Prompt Injection, and Model Risk',
				'post_slug'    => 'ai-security-brief-prompt-injection-connectors-data-boundaries',
				'item_limit'   => 8,
				'intro'        => 'Verified AI security news and advisories covering agent frameworks, prompt injection, tool access, sandboxing, model evaluation, and sensitive data boundaries.',
				'context'      => 'AI security incidents increasingly cross the boundary between model output and real tools. The key review is not only what a model can say, but what its agent harness, connectors, credentials, network access, and execution environment allow it to do.',
				'review_notes' => array(
					'Inventory tool permissions, connector access, stored credentials, and network reach available to the agent.',
					'Treat repository text, retrieved documents, web pages, and user prompts as untrusted input.',
					'Require approvals and durable logs before an agent changes data or invokes sensitive tools.',
				),
				'actions'      => array(
					'List AI systems that can access code, tickets, cloud services, documents, email, or production tools.',
					'Test indirect prompt injection through retrieved content and collaboration workflows.',
					'Separate evaluation sandboxes from production credentials and unrestricted network access.',
					'Add human approval for high-impact actions and monitor unexpected tool sequences.',
					'Rotate credentials and investigate reachable systems after any agent containment failure.',
				),
			),
			'tutorials' => array(
				'label'        => 'Security Tutorial',
				'title'        => 'Tutorial for %s: Turn Today\'s Security Advisories into an Action Plan',
				'post_slug'    => 'tutorial-run-daily-vulnerability-standup',
				'item_limit'   => 6,
				'intro'        => 'A practical tutorial for converting today\'s verified advisories into a prioritized queue with owners, evidence, and follow-up.',
				'context'      => 'A daily security review should be short enough to run consistently and detailed enough to drive real work. The source items below are used as examples for an exploit-first triage workflow.',
				'review_notes' => array(
					'Write down the affected asset, owner, current exposure, decision, and proof required for closure.',
					'Use patch-now, mitigate-now, investigate, monitor, or not-applicable as explicit outcomes.',
					'End the review with deadlines and unresolved questions rather than a list of links.',
				),
				'actions'      => array(
					'Open the source record and confirm the product, version, severity, and exploitation status.',
					'Search the asset inventory and identify the service owner before assigning priority.',
					'Choose patch, mitigation, isolation, monitoring, or documented non-applicability.',
					'Define the exact evidence needed to verify completion.',
					'Review urgent exceptions again at the next daily standup.',
				),
			),
			'cloud-security' => array(
				'label'        => 'Cloud Security',
				'title'        => 'Live Cloud Security Brief for %s: IAM, Managed Services, and Exposure',
				'post_slug'    => 'cloud-security-brief-bulletins-iam-public-exposure',
				'item_limit'   => 8,
				'intro'        => 'Current cloud security developments for managed services, IAM, public exposure, containers, workload identity, and provider-side advisories.',
				'context'      => 'Cloud risk depends on both provider updates and tenant configuration. Teams need to distinguish platform-side fixes from customer actions involving IAM, network exposure, images, service accounts, and logging.',
				'review_notes' => array(
					'Confirm whether the provider has remediated the platform or whether tenant configuration remains exposed.',
					'Review public endpoints, privileged identities, service accounts, and cross-account trust.',
					'Keep audit logs outside the workload account and verify they cover the affected control plane.',
				),
				'actions'      => array(
					'Map provider and package advisories to accounts, projects, regions, clusters, and managed services in use.',
					'Review public storage, load balancers, admin ports, and broad network rules.',
					'Remove stale keys, broad roles, unused service accounts, and persistent administrative access.',
					'Patch worker nodes, container images, agents, and self-managed control-plane components.',
					'Confirm centralized audit logging and alerting after every remediation.',
				),
			),
			'windows-security' => array(
				'label'        => 'Windows Security',
				'title'        => 'Live Windows Security Brief for %s: Microsoft Updates and Identity Risk',
				'post_slug'    => 'windows-security-brief-update-review-identity-controls',
				'item_limit'   => 8,
				'intro'        => 'Live Windows and Microsoft security coverage for Patch Tuesday, identity systems, SharePoint, Exchange, endpoints, servers, and privilege exposure.',
				'context'      => 'Microsoft remediation should connect the Security Update Guide and active-exploitation signals to the specific products and builds deployed across endpoints, servers, identity platforms, and collaboration infrastructure.',
				'review_notes' => array(
					'Check supported builds, update installation, restart state, and the current running version.',
					'Prioritize domain, federation, collaboration, and internet-facing servers before normal endpoint queues.',
					'Review privileged access and endpoint telemetry for signs of abuse before and after patching.',
				),
				'actions'      => array(
					'Match Microsoft and CISA records to Windows builds and server products in inventory.',
					'Prioritize identity, SharePoint, Exchange, remote access, and domain-privileged systems.',
					'Test monthly updates, install promptly, and validate reboot or service restart completion.',
					'Review EDR health, tamper protection, authentication logs, and privileged group changes.',
					'Give every patch exception a business owner, mitigation, and expiry date.',
				),
			),
			'network-security' => array(
				'label'        => 'Network Security',
				'title'        => 'Live Network Security Brief for %s: Edge Devices, VPNs, and Segmentation',
				'post_slug'    => 'network-security-brief-edge-devices-dns-segmentation',
				'item_limit'   => 8,
				'intro'        => 'Current network security intelligence for edge appliances, routers, firewalls, VPNs, DNS, management planes, and segmentation controls.',
				'context'      => 'Edge systems often combine public reachability with privileged access to internal networks. Inventory accuracy, supported firmware, restricted management paths, and independent logging are therefore central to response.',
				'review_notes' => array(
					'Identify exposed management interfaces and confirm the exact firmware or software version.',
					'Restrict administrative access to trusted networks and rotate credentials after suspected compromise.',
					'Use flow, DNS, authentication, and configuration-change logs to validate containment.',
				),
				'actions'      => array(
					'Compare KEV and vendor advisories with firewalls, routers, VPNs, gateways, and switches in inventory.',
					'Remove public management exposure and require approved administrative paths.',
					'Patch or replace unsupported edge devices and preserve configurations before changes.',
					'Rotate device credentials and review new accounts, routes, policies, and tunnels.',
					'Validate segmentation and centralized logging after remediation.',
				),
			),
			'web-security' => array(
				'label'        => 'Web Security',
				'title'        => 'Live Web Security Brief for %s: APIs, WordPress, and Application Risk',
				'post_slug'    => 'web-security-brief-apis-headers-wordpress-attack-surface',
				'item_limit'   => 8,
				'intro'        => 'Live web application intelligence for WordPress, APIs, authentication, authorization, injection flaws, dependencies, and browser-facing controls.',
				'context'      => 'Web exposure is determined by reachable routes, roles, data paths, plugin and framework versions, and compensating controls. Public exploitability and authentication requirements should guide the first response.',
				'review_notes' => array(
					'Confirm whether the vulnerable route, plugin, framework, or API behavior is enabled and public.',
					'Patch the component, test authentication and authorization boundaries, and review suspicious requests.',
					'Use a WAF as temporary risk reduction where appropriate, but keep the permanent software fix owned.',
				),
				'actions'      => array(
					'Inventory WordPress core, plugins, themes, frameworks, and public API versions.',
					'Prioritize unauthenticated injection, authorization bypass, file access, and remote execution paths.',
					'Patch affected components and remove unused or abandoned extensions.',
					'Review web, application, authentication, and administrative change logs for abuse.',
					'Validate security headers, least-privilege roles, backups, and recovery after remediation.',
				),
			),
		);
	}

	/**
	 * Extract a useful NVD metric.
	 *
	 * @param array<string,mixed> $cve NVD CVE data.
	 * @return array{score:float|null,severity:string,metrics:array<int,array<string,mixed>>}
	 */
	private static function nvd_metric( array $cve ): array {
		$metrics = is_array( $cve['metrics'] ?? null ) ? $cve['metrics'] : array();
		$best    = array(
			'score'    => null,
			'severity' => '',
			'metrics'  => array(),
		);
		$evidence = array();
		foreach ( array( 'cvssMetricV40', 'cvssMetricV31', 'cvssMetricV30' ) as $key ) {
			$rows = is_array( $metrics[ $key ] ?? null ) ? $metrics[ $key ] : array();
			foreach ( $rows as $row ) {
				if ( empty( $row['cvssData'] ) || ! is_array( $row['cvssData'] ) ) {
					continue;
				}
				$data  = $row['cvssData'];
				$score = isset( $data['baseScore'] ) && is_numeric( $data['baseScore'] ) ? (float) $data['baseScore'] : null;
				if ( null !== $score ) {
					$evidence[] = array( 'score' => $score, 'version' => (string) ( $data['version'] ?? '' ), 'vector' => (string) ( $data['vectorString'] ?? '' ), 'severity' => (string) ( $data['baseSeverity'] ?? '' ), 'source' => (string) ( $row['source'] ?? 'NVD scoring contributor' ), 'url' => 'https://nvd.nist.gov/vuln/detail/' . rawurlencode( (string) ( $cve['id'] ?? '' ) ) );
				}
				if ( null === $score || ( null !== $best['score'] && $score <= $best['score'] ) ) {
					continue;
				}
				$best = array(
					'score'    => $score,
					'severity' => strtoupper( sanitize_text_field( (string) ( $data['baseSeverity'] ?? '' ) ) ),
				);
			}
		}
		$best['metrics'] = self::unique_evidence( $evidence );
		return $best;
	}

	/** Preserve useful links listed by a government source without fetching them. */
	private static function references_from_text( string $text, string $source ): array {
		preg_match_all( '~https?://[^\s<>"\x27]+~i', $text, $matches );
		$references = array();
		foreach ( (array) ( $matches[0] ?? array() ) as $url ) {
			$url = esc_url_raw( rtrim( $url, '.,;)' ) );
			if ( '' !== $url ) {
				$references[] = array( 'source' => $source, 'title' => (string) wp_parse_url( $url, PHP_URL_HOST ), 'url' => $url );
			}
		}
		return $references;
	}

	/** Preserve NVD references and identify their published tags. */
	private static function nvd_references( array $cve ): array {
		$references = array();
		foreach ( (array) ( $cve['references'] ?? array() ) as $reference ) {
			$url = esc_url_raw( (string) ( $reference['url'] ?? '' ) );
			if ( '' !== $url ) {
				$tags = implode( ', ', array_map( 'strval', (array) ( $reference['tags'] ?? array() ) ) );
				$references[] = array( 'source' => 'NVD-linked reference', 'title' => (string) wp_parse_url( $url, PHP_URL_HOST ) . ( '' !== $tags ? ' (' . $tags . ')' : '' ), 'url' => $url );
			}
		}
		return $references;
	}

	/** Read CPE match ranges without treating them as vendor fix announcements. */
	private static function nvd_affected_versions( array $nodes, string $url ): array {
		$rows = array();
		foreach ( $nodes as $node ) {
			foreach ( (array) ( $node['cpeMatch'] ?? array() ) as $match ) {
				if ( empty( $match['vulnerable'] ) ) {
					continue;
				}
				$criteria = explode( ':', (string) ( $match['criteria'] ?? '' ) );
				$product = str_replace( '_', ' ', trim( (string) ( $criteria[3] ?? '' ) . ' ' . (string) ( $criteria[4] ?? '' ) ) );
				$range = array();
				foreach ( array( 'versionStartIncluding' => '>= ', 'versionStartExcluding' => '> ', 'versionEndIncluding' => '<= ', 'versionEndExcluding' => '< ' ) as $key => $operator ) {
					if ( isset( $match[ $key ] ) ) {
						$range[] = $operator . (string) $match[ $key ];
					}
				}
				$rows[] = array( 'product' => $product, 'affected' => ! empty( $range ) ? implode( ', ', $range ) : (string) ( $criteria[5] ?? 'See CPE record' ), 'status' => 'NVD candidate match; configuration conditions apply', 'source' => 'NVD applicability data', 'url' => $url );
			}
			foreach ( array( 'nodes', 'children' ) as $children ) {
				if ( ! empty( $node[ $children ] ) ) {
					$rows = array_merge( $rows, self::nvd_affected_versions( (array) $node[ $children ], $url ) );
				}
			}
		}
		return self::unique_evidence( $rows );
	}

	/** Keep the weakness identifiers supplied by NVD's contributors. */
	private static function nvd_weaknesses( array $cve ): array {
		$weaknesses = array();
		foreach ( (array) ( $cve['weaknesses'] ?? array() ) as $row ) {
			$value = self::english_value( (array) ( $row['description'] ?? array() ) );
			if ( '' !== $value && 0 !== stripos( $value, 'NVD-CWE-' ) ) {
				$weaknesses[] = $value;
			}
		}
		return array_values( array_unique( $weaknesses ) );
	}

	/**
	 * Create a short subject from an advisory description.
	 *
	 * @param string $description Description.
	 * @return string
	 */
	private static function description_subject( string $description ): string {
		$description = self::clean_text( $description, 12 );
		if ( '' === $description ) {
			return 'New vulnerability record';
		}
		return ucfirst( rtrim( $description, '. ' ) );
	}

	/**
	 * Strip markup and limit text.
	 *
	 * @param string $text Raw text.
	 * @param int    $words Word limit.
	 * @return string
	 */
	private static function clean_text( string $text, int $words ): string {
		$text = html_entity_decode( wp_strip_all_tags( $text, true ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/\s+/u', ' ', $text );
		$text = is_string( $text ) ? trim( $text ) : '';
		return wp_trim_words( $text, $words, '&hellip;' );
	}

	/**
	 * Count source item types.
	 *
	 * @param array<int,array<string,mixed>> $items Items.
	 * @return array{kev:int,critical:int,high:int,news:int}
	 */
	private static function summary_counts( array $items ): array {
		$counts = array(
			'kev'      => 0,
			'critical' => 0,
			'high'     => 0,
			'news'     => 0,
		);
		foreach ( $items as $item ) {
			$type     = (string) ( $item['type'] ?? '' );
			$severity = strtoupper( self::brief_item_rating( $item ) );
			if ( 'kev' === $type || ! empty( $item['active_exploitation'] ) ) {
				++$counts['kev'];
			}
			if ( 'CRITICAL' === $severity ) {
				++$counts['critical'];
			}
			if ( 'HIGH' === $severity ) {
				++$counts['high'];
			}
			if ( 'official_news' === $type ) {
				++$counts['news'];
			}
		}
		return $counts;
	}

	/**
	 * Return unique source title and URL pairs.
	 *
	 * @param array<int,array<string,mixed>> $items Items.
	 * @return array<int,string[]>
	 */
	private static function source_pairs( array $items ): array {
		$sources = array();
		foreach ( $items as $item ) {
			foreach ( self::item_references( $item ) as $reference ) {
				$url   = (string) ( $reference['url'] ?? '' );
				$title = (string) ( $reference['source'] ?? '' );
				$entry = (string) ( $reference['title'] ?? '' );
				if ( '' === $url || '' === $title ) {
					continue;
				}
				$sources[ $url ] = array( $title . ( '' !== $entry ? ': ' . $entry : '' ), $url );
			}
		}
		return array_values( $sources );
	}

	/**
	 * Save compact source status.
	 *
	 * @param array<string,mixed> $data Collected data.
	 */
	private static function save_status( array $data ): void {
		$source_status = is_array( $data['source_status'] ?? null ) ? $data['source_status'] : array();
		update_option(
			self::STATUS_OPTION,
			array(
				'checked_at'     => (string) ( $data['checked_at'] ?? '' ),
				'item_count'     => count( (array) ( $data['items'] ?? array() ) ),
				'stale'          => ! empty( $data['stale'] ),
				'refresh_failed' => ! empty( $data['refresh_failed'] ),
				'sources'        => $source_status,
			),
			false
		);
	}
}
