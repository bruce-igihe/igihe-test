<?php
/**
 * Single post template.
 *
 * @package IGIHE_Theme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
?>

<?php if ( have_posts() ) : ?>
	<?php while ( have_posts() ) : the_post(); ?>
		<article class="igihe-card">
			<h1 class="igihe-title"><?php the_title(); ?></h1>
			<p class="igihe-meta">
				<?php echo esc_html( get_post_type() ); ?>
				|
				<?php echo esc_html( get_the_date() ); ?>
				<?php if ( get_the_author() ) : ?>
					|
					<?php echo esc_html( get_the_author() ); ?>
				<?php endif; ?>
			</p>
			<?php
			$frontend_base_url = function_exists( 'igihe_theme_get_frontend_base_url' ) ? igihe_theme_get_frontend_base_url() : '';
			if ( '' !== $frontend_base_url ) :
				$target_url = trailingslashit( $frontend_base_url ) . ltrim( get_post_field( 'post_name', get_the_ID() ), '/' );
				?>
				<div class="igihe-headless-note">
					<?php esc_html_e( 'Public rendering happens on the Next.js frontend.', 'igihe-theme' ); ?>
					<a href="<?php echo esc_url( $target_url ); ?>"><?php esc_html_e( 'Open frontend view', 'igihe-theme' ); ?></a>
				</div>
			<?php endif; ?>
			<?php the_content(); ?>
		</article>
	<?php endwhile; ?>
<?php endif; ?>

<?php
get_footer();
