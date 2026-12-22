<?php
/** Offline feed selection fixtures. All example records stay in this process. */
declare(strict_types=1);

use InfoSecNexus\Theme\Toolkit\Demo_Content;
use InfoSecNexus\Theme\Toolkit\Live_Intelligence;
use InfoSecNexus\Theme\Toolkit\Patch_Guide;

class WP_Post {
	public function __construct( public string $post_name ) {}
}
function get_posts( $args ) {
	return isset( $GLOBALS['existing_story'] ) && ( $args['meta_key'] ?? '' ) === '_infosecnexus_story_key'
		&& ( $args['meta_value'] ?? '' ) === 'cve-2026-12345' ? array( $GLOBALS['existing_story'] ) : array();
}
require __DIR__ . '/newsroom-content.php';
require dirname( __DIR__, 2 ) . '/wp-content/themes/infosecnexus/inc/toolkit/class-demo-content.php';

$before = $checks;
$now = gmdate( 'c', time() - 120 );
$example = array(
	'title' => 'Widget security advisory', 'source' => 'Test', 'source_key' => 'nvd', 'description' => 'Widget.',
	'published' => $now, 'url' => 'https://fixture.invalid/notice',
);
$roundup = array( 'source_key' => 'cisa_advisory', 'title' => 'CISA Adds Four Known Exploited Vulnerabilities to Catalog' ) + $example;
$report = array( 'source_key' => 'microsoft_security', 'title' => 'Analysis of phishing attacks', 'url' => 'https://fixture.invalid/research' ) + $example;
$excluded = array(
	$roundup, array( 'published' => '' ) + $example, array( 'published' => gmdate( 'c', time() - 8 * DAY_IN_SECONDS ) ) + $example,
	array( 'published' => gmdate( 'c', time() + DAY_IN_SECONDS ) ) + $example,
	array( 'title' => 'Join us for a security webinar' ) + $report,
	array( 'url' => 'https://fixture.invalid/customer-stories/promo' ) + $report,
);
check( array( $report ) === call_private( 'current_items', array_merge( $excluded, array( $report ) ), array() ), 'Only dated, current security reporting qualifies.' );
check( ! call_private( 'current_items', array( $report ), array( 'microsoft_security' => array( 'ok' => false, 'stale' => true ) ) ), 'Stale reports must not enter a new issue.' );
check( ! Live_Intelligence::daily_posts( 'Test', array( 'items' => array( $report ), 'refresh_failed' => true ) ), 'Do not redate a failed collection.' );
check( ! call_private( 'has_confirmed_exploitation_language', 'No active exploitation has been observed.' ), 'Negative statements cannot confirm exploitation.' );
check( ! call_private( 'has_confirmed_exploitation_language', 'The flaw could be actively exploited.' ), 'Possibility is not confirmation.' );
check( call_private( 'has_confirmed_exploitation_language', 'The flaw has been actively exploited.' ), 'Keep affirmative reports.' );
$many = array( 'source_key' => 'ubuntu', 'title' => 'USN-1234-1: package fixes', 'description' => 'CVE-2026-11111 and CVE-2026-22222', 'cve' => 'CVE-2026-11111', 'active_exploitation' => true, 'score' => 10 ) + $example;
$group = call_private( 'normalize_items', array( $many ) )[0];
check( '' === $group['cve'] && ! $group['active_exploitation'] && null === $group['score'], 'Never assign a grouped notice to its first identifier.' );
check( ! call_private( 'is_breaking_item', $many ), 'No standalone article for grouped references.' );
check( 'Widget works.' === call_private( 'reader_summary', '### Summary **Widget** works. The post Widget appeared first on Test.' ), 'Strip feed boilerplate.' );
check( ! call_private( 'select_rolling_items', array( array( 'description' => 'Information published.' ) + $example ) ), 'A feed status line is not a story.' );
check( 'Updated to 1.2.3.' === call_private( 'brief_summary', array( 'source_key' => 'chrome_security', 'description' => 'Updated to 1.2.3. A full list of changes is in the LogSecurity Fixes and RewardsNote: boilerplate' ) ), 'Keep the whole build number without collapsed feed footers.' );
check( 'A fix is available.' === call_private( 'brief_summary', array( 'source_key' => 'aws_security', 'description' => 'Bulletin ID: TEST Publication Date: Test Description: A fix is available. More words…' ) ), 'Strip bulletin metadata and truncated sentences.' );
check( ! in_array( 'devops', call_private( 'item_categories', array( 'title' => 'Camera model build 222' ) ), true ), 'An isolated build number is not DevOps.' );
check( ! in_array( 'artificial-intelligence', call_private( 'item_categories', array( 'title' => 'Camera model build 222' ) ), true ), 'A hardware model is not AI.' );
$pool = call_private( 'source_pool', array_merge( array_fill( 0, 230, $example ), array( $many, $report ) ) );
check( 220 === count( $pool ) && in_array( $many, $pool, true ) && in_array( $report, $pool, true ), 'Smaller sources must survive the storage limit.' );
$records = array();
foreach ( range( 1, 15 ) as $i ) {
	$records[] = array( 'title' => "CVE-2026-1000$i: Sample $i", 'url' => "https://fixture.invalid/$i" ) + $example;
}
$selected = call_private( 'select_rolling_items', array_merge( $records, array( $report, $group ) ) );
check( 4 === count( $selected ) && in_array( $group, $selected, true ) && in_array( $report, $selected, true ), 'Two database records at most, alongside reports and guides.' );
check( 4 === count( Patch_Guide::for_item( $group )['steps'] ), 'Ubuntu notices should have a verifiable procedure.' );
check( str_contains( Patch_Guide::render( $group ), '<code>sudo apt install --only-upgrade</code>' ), 'Protect double hyphens from smart punctuation.' );
check( ! str_contains( Patch_Guide::step_html( '<script>winver</script>' ), '<script>' ), 'Only literal command markup should survive.' );
$phone = array( 'title' => 'Apple iOS and iPadOS SQL injection', 'product' => 'iOS and iPadOS', 'vendor' => 'Apple', 'cve' => 'CVE-2026-145459' ) + $seed;
$instance = array( 'title' => 'ServiceNow AI Platform', 'product' => 'ServiceNow AI Platform', 'vendor' => 'ServiceNow', 'cve' => 'CVE-2026-138442' ) + $seed;
check( ! in_array( 'web-security', call_private( 'item_categories', $phone ), true ), 'A local database issue does not imply a web application.' );
check( 2 === count( call_private( 'select_rolling_items', array( $phone, $instance ) ) ), 'Retain independent urgent records even when both have update instructions.' );
$apple_body = Live_Intelligence::article_for_item( $phone, 'Test' )['content'];
$instance_body = Live_Intelligence::article_for_item( $instance, 'Test' )['content'];
check( str_contains( $apple_body, '27.3.1' ) && str_contains( $apple_body, 'Software Update' ), 'Device-specific evidence and steps must match.' );
check( str_contains( $instance_body, 'KB3241765' ) && str_contains( $instance_body, 'Self-hosted' ), 'Cloud instance fixes need vendor applicability.' );
check( ! str_contains( Live_Intelligence::article_for_item( array( 'cve' => $seed['cve'] ) + $phone, 'Test' )['content'], '27.3.1' ), 'Do not leak an issue-specific release into another iOS advisory.' );
check( ! Patch_Guide::for_item( array( 'source_key' => 'chrome_security', 'title' => 'Stable Channel Update for ChromeOS' ) ), 'Desktop steps must not be offered to ChromeOS readers.' );
check( ! Patch_Guide::for_item( array( 'source_key' => 'msrc', 'title' => 'Chromium on Windows' ) ), 'A Windows mention is not a Windows Update.' );
check( str_contains( Patch_Guide::render( array( 'source_key' => 'wordpress_security', 'title' => 'WordPress 1.2 Security Release' ) ), 'Dashboard' ), 'Core notices should have dashboard steps.' );
$row = array( 'source' => 'GitHub Advisory Database', 'product' => 'Widget', 'affected' => '< 4.2' );
check( ! Patch_Guide::for_item( array( 'affected_versions' => array( $row ) ) ), 'Never infer a patch from an affected range.' );
$guide = Patch_Guide::render( array( 'affected_versions' => array( array( 'fixed' => '4.2.1' ) + $row ) ) );
check( str_contains( $guide, '&lt; 4.2' ) && str_contains( $guide, '4.2.1' ), 'Preserve the exact range and explicitly fixed release.' );
$topic = call_private( 'topic_index', array( $group, $group ) );
check( count( $topic['tutorials'] ) === 1 && isset( $topic['linux-administration']['ubuntu'] ), 'Show one tutorial per publisher in the appropriate archives.' );
$story = Live_Intelligence::daily_posts( 'Test', array( 'items' => array( $seed ) ) )[1];
check( 1 === substr_count( $story['slug'], 'cve-2026-12345' ), 'No repeated identifier in new slugs.' );
$existing_story = new WP_Post( 'unchanged-permalink' );
$lookup = new ReflectionMethod( Demo_Content::class, 'existing_story' );
check( $existing_story === $lookup->invoke( null, $story, 'changed-headline' ), 'The original permalink survives a headline correction.' );
echo 'PASS: ' . ( $checks - $before ) . " newsroom selection checks\n";
