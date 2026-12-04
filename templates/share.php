<?php
/**
 * Share links ([donate_share], block "Share campaign").
 *
 * Override: copy this file to {your theme}/donate-cz/share.php. Keep the
 * version tag below: it tells the plugin which version your copy is based on. Keep the
 * data-dcz-* attributes for the copy and share buttons; do not add
 * third-party scripts (spec 12.1: no trackers).
 *
 * $args:
 * - classes  string  root classes (keep "dcz-root")
 * - url      string  shared address
 * - title    string  shared text
 * - links    list of array{network: string, href: string, label: string, external: bool}
 *
 * @package DonateCZ
 * @version 0.1.3
 * @var array{classes: string, url: string, title: string, links: list<array{network: string, href: string, label: string, external: bool}>} $args
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="<?php echo esc_attr( $args['classes'] ); ?>" data-dcz-share data-dcz-url="<?php echo esc_url( $args['url'] ); ?>" data-dcz-title="<?php echo esc_attr( $args['title'] ); ?>">
<span class="dcz-share__label"><?php esc_html_e( 'Share:', 'donate-cz' ); ?></span>
<button type="button" class="dcz-share__button" data-dcz-share-native hidden><?php esc_html_e( 'Share…', 'donate-cz' ); ?></button>
<?php foreach ( $args['links'] as $dcz_link ) : ?>
<a class="dcz-share__button dcz-share__button--<?php echo esc_attr( $dcz_link['network'] ); ?>" href="<?php echo esc_url( $dcz_link['href'], array( 'http', 'https', 'mailto' ) ); ?>"<?php echo $dcz_link['external'] ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>><?php echo esc_html( $dcz_link['label'] ); ?></a>
<?php endforeach; ?>
<button type="button" class="dcz-share__button" data-dcz-copy data-dcz-copied="<?php esc_attr_e( 'Link copied.', 'donate-cz' ); ?>"><?php esc_html_e( 'Copy link', 'donate-cz' ); ?></button>
<span class="dcz-share__status" role="status" aria-live="polite"></span>
</div>
