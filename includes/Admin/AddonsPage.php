<?php
/**
 * Add-on manager screen.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Addons\AddonCatalog;
use DonateCZ\Addons\AddonManager;
use DonateCZ\Addons\LicenseGate;
use DonateCZ\Core\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Payments → Add-ons: the official gateway add-ons with their
 * state and install, update, activate and deactivate buttons; a notice
 * when the site has keys of a gateway whose add-on is not active.
 *
 * Every action checks its nonce, dcz_manage_settings and the WordPress
 * capability of the plugin action (install_plugins, activate_plugins).
 */
final class AddonsPage {

	public const SLUG   = 'donate-cz-addons';
	public const ACTION = 'dcz_addon';

	/**
	 * Last error of a user's action (transient prefix).
	 */
	private const ERROR_TRANSIENT = 'dcz_addon_error_';

	/**
	 * Actions and the WordPress capability each needs.
	 */
	private const DOES = array(
		'install'    => 'install_plugins',
		'update'     => 'update_plugins',
		'activate'   => 'activate_plugins',
		'deactivate' => 'activate_plugins',
		'enable'     => 'install_plugins',
		'check'      => 'update_plugins',
	);

	/**
	 * Constructor.
	 *
	 * @param \Closure(): AddonManager $manager Add-on manager (built when needed).
	 */
	public function __construct( private \Closure $manager ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_notices', array( $this, 'missing_notice' ) );
	}

	/**
	 * Page title.
	 */
	public static function title(): string {
		return __( 'Add-ons', 'donate-cz' );
	}

	/**
	 * Address of the page.
	 *
	 * @param array<string, string> $args Query arguments.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Nonce action of one button.
	 *
	 * @param string $what Action.
	 * @param string $slug Add-on slug.
	 */
	public static function nonce( string $what, string $slug ): string {
		return self::ACTION . '_' . $what . '_' . $slug;
	}

	/**
	 * A button that posts one action.
	 *
	 * @param string $what    Action.
	 * @param string $slug    Add-on slug ('all' for the check).
	 * @param string $label   Button text.
	 * @param string $classes Button classes.
	 */
	public static function button( string $what, string $slug, string $label, string $classes = 'button' ): string {
		if ( ! current_user_can( self::DOES[ $what ] ) ) {
			return '';
		}
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dcz-inline-form">'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">'
			. '<input type="hidden" name="do" value="' . esc_attr( $what ) . '">'
			. '<input type="hidden" name="addon" value="' . esc_attr( $slug ) . '">'
			. wp_nonce_field( self::nonce( $what, $slug ), '_wpnonce', false, false )
			. '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap dcz-addons"><h1>' . esc_html__( 'Payments', 'donate-cz' ) . '</h1>';
		GatewaysPage::render_views( self::SLUG );
		$this->result_notice();
		echo '<p>' . esc_html__( 'Stripe, PayPal and bank transfer are part of Donate CZ. Other Czech payment gateways are separate add-ons: install only the ones you use. Each add-on is a plugin of its own, verified by its signature before it is installed.', 'donate-cz' ) . '</p>';
		if ( ! current_user_can( 'install_plugins' ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Installing plugins is not allowed for your account or on this site (e.g. DISALLOW_FILE_MODS). Download the add-on from GitHub and let the site administrator install it.', 'donate-cz' ) . '</p></div>';
		}

		echo '<table class="widefat striped dcz-addons__table"><thead><tr><th scope="col">' . esc_html__( 'Add-on', 'donate-cz' ) . '</th><th scope="col">' . esc_html__( 'Status', 'donate-cz' ) . '</th><th scope="col">' . esc_html__( 'Version', 'donate-cz' ) . '</th><th scope="col">' . esc_html__( 'Licence', 'donate-cz' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'donate-cz' ) . '</th></tr></thead><tbody>';
		foreach ( ( $this->manager )()->states() as $addon ) {
			$update = $addon['installed'] && '' !== $addon['available'] && version_compare( $addon['available'], $addon['version'], '>' );
			echo '<tr><td><strong>' . esc_html( $addon['name'] ) . '</strong><br><span class="description">' . esc_html( $addon['description'] ) . '</span>';
			if ( $addon['in_use'] && ! $addon['active'] ) {
				echo '<br><span class="dcz-addons__warning">' . esc_html__( 'Your site has keys of this gateway: activate the add-on, otherwise its payments fail.', 'donate-cz' ) . '</span>';
			}
			echo '</td><td>' . StatusBadge::html( self::state( $addon ), self::state_label( $addon ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- StatusBadge escapes.
			echo '<td>' . esc_html( '' !== $addon['version'] ? $addon['version'] : '—' );
			if ( $update ) {
				/* translators: %s: version number. */
				echo '<br><span class="description">' . esc_html( sprintf( __( 'Version %s is available.', 'donate-cz' ), $addon['available'] ) ) . '</span>';
			}
			echo '</td><td>' . esc_html( self::license_label( LicenseGate::status( $addon['slug'] ) ) ) . '</td><td class="dcz-addons__actions">';
			if ( ! $addon['installed'] ) {
				echo self::button( 'enable', $addon['slug'], __( 'Install and activate', 'donate-cz' ), 'button button-primary' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
			} else {
				if ( $update ) {
					echo self::button( 'update', $addon['slug'], __( 'Update', 'donate-cz' ), 'button button-primary' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
				}
				$toggle = $addon['active']
					? self::button( 'deactivate', $addon['slug'], __( 'Deactivate', 'donate-cz' ) )
					: self::button( 'activate', $addon['slug'], __( 'Activate', 'donate-cz' ), 'button button-primary' );
				echo $toggle; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
			}
			echo ' <a href="' . esc_url( 'https://github.com/' . $addon['repository'] . '/releases' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Releases on GitHub', 'donate-cz' ) . '</a></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p>' . self::button( 'check', 'all', __( 'Check for new versions', 'donate-cz' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		echo '<p class="description">' . esc_html__( 'Deactivating an add-on keeps its keys and settings. Installed add-ons are also updated in Dashboard → Updates like other plugins.', 'donate-cz' ) . '</p></div>';
	}

	/**
	 * Badge state of an add-on (StatusBadge tones).
	 *
	 * @param array{installed: bool, active: bool} $addon Add-on state.
	 */
	public static function state( array $addon ): string {
		if ( $addon['active'] ) {
			return 'active';
		}
		return $addon['installed'] ? 'paused' : 'cancelled';
	}

	/**
	 * Text of the state.
	 *
	 * @param array{installed: bool, active: bool} $addon Add-on state.
	 */
	public static function state_label( array $addon ): string {
		if ( $addon['active'] ) {
			return __( 'Active', 'donate-cz' );
		}
		return $addon['installed'] ? __( 'Inactive', 'donate-cz' ) : __( 'Not installed', 'donate-cz' );
	}

	/**
	 * Text of a licence state.
	 *
	 * @param string $status LicenseGate state.
	 */
	public static function license_label( string $status ): string {
		return match ( $status ) {
			LicenseGate::FREE    => __( 'Free', 'donate-cz' ),
			LicenseGate::VALID   => __( 'Valid', 'donate-cz' ),
			LicenseGate::EXPIRED => __( 'Expired (no updates)', 'donate-cz' ),
			default              => __( 'Missing', 'donate-cz' ),
		};
	}

	/**
	 * Result of the last action (from the redirect).
	 */
	private function result_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display flags only.
		$done  = isset( $_GET['dcz_done'] ) ? sanitize_key( wp_unslash( $_GET['dcz_done'] ) ) : '';
		$error = '';
		if ( isset( $_GET['dcz_error'] ) ) {
			$error = (string) get_transient( self::ERROR_TRANSIENT . get_current_user_id() );
			delete_transient( self::ERROR_TRANSIENT . get_current_user_id() );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' !== $error ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
		} elseif ( '' !== $done ) {
			$text = match ( $done ) {
				'install', 'enable' => __( 'The add-on has been installed and activated.', 'donate-cz' ),
				'update'            => __( 'The add-on has been updated.', 'donate-cz' ),
				'activate'          => __( 'The add-on has been activated.', 'donate-cz' ),
				'deactivate'        => __( 'The add-on has been deactivated.', 'donate-cz' ),
				default             => __( 'The versions have been checked.', 'donate-cz' ),
			};
			echo '<div class="notice notice-success"><p>' . esc_html( $text ) . '</p></div>';
		}
	}

	/**
	 * Handles a button (admin-post).
	 */
	public function handle(): void {
		$what = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified right below.
		$slug = isset( $_POST['addon'] ) ? sanitize_key( wp_unslash( $_POST['addon'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified right below.
		check_admin_referer( self::nonce( $what, $slug ) );
		if ( ! isset( self::DOES[ $what ] ) || ! current_user_can( Capabilities::MANAGE_SETTINGS ) || ! current_user_can( self::DOES[ $what ] ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		if ( 'check' !== $what && null === AddonCatalog::get( $slug ) ) {
			wp_die( esc_html__( 'Unknown add-on.', 'donate-cz' ), '', array( 'response' => 404 ) );
		}
		$manager = ( $this->manager )();
		$error   = match ( $what ) {
			'install', 'update' => $manager->install( $slug ),
			'activate'          => $manager->activate( $slug ),
			'deactivate'        => $manager->deactivate( $slug ),
			'enable'            => $manager->enable( $slug ),
			default             => $manager->check(),
		};
		if ( '' !== $error ) {
			// The message stays on the server: a link cannot put its own text on this screen.
			set_transient( self::ERROR_TRANSIENT . get_current_user_id(), mb_substr( $error, 0, 300 ), 5 * MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( self::url( '' === $error ? array( 'dcz_done' => $what ) : array( 'dcz_error' => '1' ) ) );
		exit;
	}

	/**
	 * Notice when the site has keys of a gateway whose add-on is not
	 * active: its payments and notifications fail until it is.
	 */
	public function missing_notice(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) || self::SLUG === AdminShell::current_page() ) {
			return;
		}
		$missing = ( $this->manager )()->missing();
		if ( array() === $missing ) {
			return;
		}
		$names = implode( ', ', array_column( $missing, 'name' ) );
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Donate CZ: a payment gateway add-on is missing.', 'donate-cz' ) . '</strong> ';
		/* translators: %s: gateway names. */
		echo esc_html( sprintf( __( 'Your site uses %s, which is now a separate add-on. Until it is installed and active, donations through it cannot be paid and its payment notifications are not processed.', 'donate-cz' ), $names ) ) . '</p><p>';
		foreach ( $missing as $addon ) {
			/* translators: %s: add-on name. */
			echo self::button( 'enable', $addon['slug'], sprintf( __( 'Install and activate %s', 'donate-cz' ), $addon['name'] ), 'button button-primary' ) . ' '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		}
		echo '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Manage add-ons', 'donate-cz' ) . '</a></p></div>';
	}
}
