<?php
/**
 * Latest donors ([donate_donors], block "Latest donors").
 *
 * Override: copy this file to {your theme}/donate-cz/donors.php. Keep the
 * version tag below: it tells the plugin which version your copy is based on. Show
 * only "name" for a donor: it is already reduced to the first name and
 * initial, the company name or "Anonymous donor" (OPEN-QUESTIONS 110).
 *
 * $args:
 * - classes  string  root classes (keep "dcz-root")
 * - empty    string  text when there is nobody yet
 * - donors   list of array{name: string, amount: string, date: string, datetime: string}
 *            amount and date are '' when hidden
 *
 * @package DonateCZ
 * @version 0.1.3
 * @var array{classes: string, empty: string, donors: list<array{name: string, amount: string, date: string, datetime: string}>} $args
 */

defined( 'ABSPATH' ) || exit;

if ( array() === $args['donors'] ) : ?>
<p class="<?php echo esc_attr( $args['classes'] . ' dcz-empty' ); ?>"><?php echo esc_html( $args['empty'] ); ?></p>
<?php else : ?>
<ul class="<?php echo esc_attr( $args['classes'] ); ?>">
	<?php foreach ( $args['donors'] as $dcz_donor ) : ?>
<li class="dcz-donors__item"><span class="dcz-donors__name"><?php echo esc_html( $dcz_donor['name'] ); ?></span>
		<?php if ( '' !== $dcz_donor['amount'] ) : ?>
<span class="dcz-donors__amount"><?php echo esc_html( $dcz_donor['amount'] ); ?></span>
		<?php endif; ?>
		<?php if ( '' !== $dcz_donor['date'] ) : ?>
<time class="dcz-donors__date" datetime="<?php echo esc_attr( $dcz_donor['datetime'] ); ?>"><?php echo esc_html( $dcz_donor['date'] ); ?></time>
		<?php endif; ?>
</li>
	<?php endforeach; ?>
</ul>
	<?php
endif;
