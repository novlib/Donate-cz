<?php
/**
 * Campaign card ([donate_campaign], [donate_campaigns], block "Campaign card").
 *
 * Override: copy this file to {your theme}/donate-cz/campaign-card.php. Keep the
 * version tag below: it tells the plugin which version your copy is based on.
 * Escape everything you print. The parts "image", "progress" and "action"
 * are markup already built and escaped by the plugin.
 *
 * $args:
 * - campaign  \DonateCZ\Domain\Campaign
 * - classes   string  root classes (keep "dcz-root")
 * - heading   string  h2, h3 or h4
 * - title     string  plain text
 * - summary   string  plain text ('' = none)
 * - image     string  <img> markup ('' = none)
 * - progress  string  progress bar markup ('' = hidden)
 * - action    string  button, form, link or a note that donations are closed
 *
 * @package DonateCZ
 * @version 0.1.3
 * @var array{campaign: \DonateCZ\Domain\Campaign, classes: string, heading: string, title: string, summary: string, image: string, progress: string, action: string} $args
 */

defined( 'ABSPATH' ) || exit;

$dcz_heading = in_array( $args['heading'], array( 'h2', 'h3', 'h4' ), true ) ? $args['heading'] : 'h3';
?>
<article class="<?php echo esc_attr( $args['classes'] ); ?>">
<?php if ( '' !== $args['image'] ) : ?>
<div class="dcz-card__media"><?php echo $args['image']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by wp_get_attachment_image(). ?></div>
<?php endif; ?>
<div class="dcz-card__body">
<<?php echo esc_html( $dcz_heading ); ?> class="dcz-card__title"><?php echo esc_html( $args['title'] ); ?></<?php echo esc_html( $dcz_heading ); ?>>
<?php if ( '' !== $args['summary'] ) : ?>
<p class="dcz-card__excerpt"><?php echo esc_html( $args['summary'] ); ?></p>
<?php endif; ?>
<?php echo $args['progress']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by ProgressRenderer. ?>
<?php echo $args['action']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the form and button renderers. ?>
</div>
</article>
