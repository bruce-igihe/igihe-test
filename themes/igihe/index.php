<?php
/**
 * Main index template.
 *
 * @package IGIHE_Theme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
?>

<section class="igihe-card">
	<h1 class="igihe-title"><?php esc_html_e( 'IGIHE Content Backend', 'igihe-theme' ); ?></h1>
	<p class="igihe-meta"><?php esc_html_e( 'This WordPress theme is intentionally lightweight for headless operation.', 'igihe-theme' ); ?></p>
</section>

<?php if ( have_posts() ) : ?>
	<?php while ( have_posts() ) : the_post(); ?>
		<article class="igihe-card">
			<h2 class="igihe-title"><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h2>
			<p class="igihe-meta">
				<?php echo esc_html( get_post_type() ); ?>
				|
				<?php echo esc_html( get_the_date() ); ?>
			</p>
			<?php the_excerpt(); ?>
		</article>
	<?php endwhile; ?>
<?php else : ?>
	<section class="igihe-card">
		<p><?php esc_html_e( 'No content found.', 'igihe-theme' ); ?></p>
	</section>
<?php endif; ?>

<?php
get_footer();

