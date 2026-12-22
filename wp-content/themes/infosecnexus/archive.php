<?php
/**
 * Archive template.
 *
 * @package InfoSecNexus
 */

declare(strict_types=1);

get_header();

if ( \InfoSecNexus\Theme\Elementor\render_location( 'archive' ) ) {
	get_footer();
	return;
}

$queried     = get_queried_object();
$archive_key = $queried instanceof WP_Term ? \InfoSecNexus\Theme\Anime_Design\term_asset_key( $queried->slug ) : 'hero';
$description = get_the_archive_description();
$rolling     = \InfoSecNexus\Theme\Template_Tags\rolling_brief_post();
$pin_rolling = is_category()
	&& $rolling instanceof WP_Post
	&& 1 === max( 1, (int) get_query_var( 'paged' ) )
	&& has_category( (int) get_queried_object_id(), $rolling->ID );
?>
<main id="primary" class="site-main">
	<header class="archive-masthead layout-wide-shell">
		<div class="archive-masthead__copy">
			<?php \InfoSecNexus\Theme\Breadcrumbs\render(); ?>
			<p class="editorial-eyebrow"><?php esc_html_e( 'Security intelligence', 'infosecnexus' ); ?></p>
			<h1><?php echo esc_html( \InfoSecNexus\Theme\Breadcrumbs\archive_label() ); ?></h1>
			<?php if ( $description ) : ?>
				<div class="archive-description"><?php echo wp_kses_post( $description ); ?></div>
			<?php else : ?>
				<p><?php esc_html_e( 'Current analysis, verified advisories, and practical defensive guidance from the InfoSecNexus newsroom.', 'infosecnexus' ); ?></p>
			<?php endif; ?>
		</div>
		<div class="archive-masthead__media" aria-hidden="true">
			<?php
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The image helper returns escaped theme-owned markup.
			echo \InfoSecNexus\Theme\Anime_Design\asset_image(
				$archive_key,
				array(
					'alt'           => '',
					'loading'       => 'eager',
					'fetchpriority' => 'high',
					'sizes'         => '(max-width: 860px) calc(100vw - 32px), 480px',
				)
			);
			?>
		</div>
	</header>
	<div class="layout-shell">
		<section class="content-area">
			<?php if ( is_category() && ! is_paged() && $queried instanceof WP_Term && class_exists( \InfoSecNexus\Theme\Toolkit\Live_Intelligence::class ) ) : ?>
				<?php $updates = \InfoSecNexus\Theme\Toolkit\Live_Intelligence::topic_updates( $queried->slug ); ?>
				<?php if ( $updates ) : ?>
					<section class="topic-updates" aria-labelledby="updates-heading">
						<h2 id="updates-heading"><?php esc_html_e( 'Latest from official sources', 'infosecnexus' ); ?></h2>
						<?php foreach ( $updates as $update ) : ?>
							<div class="topic-updates__item">
								<small><?php echo esc_html( $update['source'] ); ?> · <time datetime="<?php echo esc_attr( wp_date( 'c', $update['time'] ) ); ?>"><?php echo esc_html( wp_date( 'M j, Y', $update['time'] ) ); ?></time></small>
								<a href="<?php echo esc_url( $update['url'] ); ?>" rel="noopener"><?php echo esc_html( $update['title'] ); ?> <span aria-hidden="true">↗</span></a>
								<?php if ( $update['guide'] ) : ?>
									<details>
										<summary><?php echo esc_html( 'How to update · ' . $update['guide']['label'] ); ?></summary>
										<ol>
											<?php foreach ( $update['guide']['steps'] as $step ) : ?>
												<li><?php echo wp_kses( \InfoSecNexus\Theme\Toolkit\Patch_Guide::step_html( $step ), array( 'code' => array() ) ); ?></li>
											<?php endforeach; ?>
										</ol>
										<a href="<?php echo esc_url( $update['guide']['url'] ); ?>" rel="noopener"><?php esc_html_e( 'Official update instructions', 'infosecnexus' ); ?></a>
									</details>
								<?php endif; ?>
							</div>
						<?php endforeach; ?>
					</section>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( have_posts() || $pin_rolling ) : ?>
				<header class="listing-header"><h2><?php esc_html_e( 'Latest briefings', 'infosecnexus' ); ?></h2></header>
				<div class="post-grid post-grid--archive">
					<?php
					if ( $pin_rolling ) {
						\InfoSecNexus\Theme\Template_Tags\post_card( 'grid', 'h2', $rolling->ID );
					}

					while ( have_posts() ) :
						the_post();
						\InfoSecNexus\Theme\Template_Tags\post_card();
					endwhile;
					?>
				</div>
				<?php \InfoSecNexus\Theme\Template_Tags\pagination(); ?>
			<?php else : ?>
				<?php get_template_part( 'template-parts/content', 'none' ); ?>
			<?php endif; ?>
		</section>
		<?php get_sidebar(); ?>
	</div>
</main>
<?php
get_footer();
