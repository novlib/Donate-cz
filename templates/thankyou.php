<?php
/**
 * Thank-you page ([donate_thankyou], block "Thank-you message").
 *
 * Override: copy this file to {your theme}/donate-cz/thankyou.php. The
 * markup must stay the same for everybody (page cache): the script fills
 * in the donation from ?dcz_donation. Keep data-dcz-thankyou, data-dcz-api
 * and data-dcz-config; the content of the element is shown until then.
 *
 * $args:
 * - classes  string  root classes (keep "dcz-root")
 * - api      string  REST base URL
 * - config   string  JSON for the script
 * - message  string  default text
 *
 * @package DonateCZ
 * @var array{classes: string, api: string, config: string, message: string} $args
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="<?php echo esc_attr( $args['classes'] ); ?>" data-dcz-thankyou data-dcz-api="<?php echo esc_url( $args['api'] ); ?>" data-dcz-config="<?php echo esc_attr( $args['config'] ); ?>" tabindex="-1">
<p class="dcz-thankyou__default"><?php echo esc_html( $args['message'] ); ?></p>
</div>
