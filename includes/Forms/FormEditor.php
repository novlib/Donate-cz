<?php
/**
 * Block editor of the donation form (M12 F7b).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Forms;

use DonateCZ\Domain\Campaign;
use DonateCZ\Core\AssetUrl;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the dcz-form/* blocks and loads their editor only in the
 * campaign editor.
 *
 * The blocks are dynamic and save nothing but their attributes (the
 * wrapper saves its inner blocks). The donation form is never rendered from
 * these blocks directly: FormSync stores a sanitized copy on save, and the
 * shortcode renders that. Texts of the editor come from PHP, so their
 * translations live in the plugin's .po file.
 */
final class FormEditor {

	/**
	 * Script handle.
	 */
	public const HANDLE = 'dcz-form-builder';

	/**
	 * Block categories (slug => title is set in categories()).
	 */
	public const CATEGORIES = array( 'dcz-form', 'dcz-form-custom', 'dcz-form-content' );

	/**
	 * Constructor.
	 *
	 * @param \Closure|null $methods Returns the payment methods a form can offer now (ID => label).
	 */
	public function __construct( private ?\Closure $methods = null ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_blocks' ), 20 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
		add_filter( 'block_categories_all', array( self::class, 'categories' ), 10, 2 );
		add_filter( 'allowed_block_types_all', array( self::class, 'allowed_blocks' ), 10, 2 );
	}

	/**
	 * Full block name.
	 *
	 * @param string $type Type.
	 */
	public static function name( string $type ): string {
		return FormFields::NAMESPACE_PREFIX . $type;
	}

	/**
	 * Registers the blocks on the server (attributes, parent, supports).
	 */
	public function register_blocks(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script( self::HANDLE, AssetUrl::url( 'assets/js/form-builder.js' ), array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-data' ), DCZ_VERSION, true );
		wp_register_style( self::HANDLE, AssetUrl::url( 'assets/css/form-builder.css' ), array(), DCZ_VERSION );
		foreach ( self::definitions() as $type => $definition ) {
			$args = array(
				'api_version'     => '3',
				'title'           => $definition['title'],
				'description'     => $definition['description'],
				'category'        => $definition['category'],
				'icon'            => $definition['icon'],
				'attributes'      => $definition['attributes'],
				'parent'          => $definition['parent'],
				'supports'        => $definition['supports'],
				// Never rendered from the content: the shortcode renders the stored form.
				'render_callback' => static fn(): string => '',
			);
			if ( FormFields::WRAPPER === $type ) {
				// Styles of the editor canvas (loaded into its iframe).
				$args['editor_style'] = self::HANDLE;
			}
			register_block_type( self::name( $type ), $args );
		}
	}

	/**
	 * Block definitions for PHP and the editor script.
	 *
	 * @return array<string, array{title: string, description: string, icon: string, category: string, attributes: array<string, array{type: string}>, parent: list<string>|null, supports: array<string, bool>, controls: list<array<string, mixed>>, preview: array<string, mixed>}>
	 */
	public static function definitions(): array {
		$out = array();
		foreach ( FormFields::types() as $type ) {
			$meta       = self::meta( $type );
			$names      = FormFields::attribute_names( $type );
			$attributes = array();
			foreach ( $names as $name ) {
				if ( 'className' !== $name ) {
					$attributes[ $name ] = array( 'type' => FormFields::attribute_type( $name ) );
				}
			}
			$wrapper      = FormFields::WRAPPER === $type;
			$out[ $type ] = array(
				'title'       => $meta['title'],
				'description' => $meta['description'],
				'icon'        => $meta['icon'],
				'category'    => $meta['category'],
				'attributes'  => $attributes,
				'parent'      => $wrapper ? null : array( self::name( FormFields::WRAPPER ) ),
				'supports'    => array(
					'html'      => false,
					'reusable'  => false,
					'inserter'  => ! $wrapper,
					'multiple'  => ! $wrapper && ! in_array( $type, FormFields::CORE, true ),
					'className' => in_array( 'className', $names, true ),
				),
				'controls'    => self::controls( $type, $names ),
				'preview'     => $meta['preview'],
			);
		}
		return $out;
	}

	/**
	 * Title, description, icon, category and editor preview of a type.
	 *
	 * @param string $type Type.
	 * @return array{title: string, description: string, icon: string, category: string, preview: array<string, mixed>}
	 */
	private static function meta( string $type ): array {
		$field   = static fn( string $title, string $description, string $icon, string $kind, string $label = '' ): array => array(
			'title'       => $title,
			'description' => $description,
			'icon'        => $icon,
			'category'    => 'dcz-form',
			'preview'     => array(
				'kind'  => $kind,
				'label' => '' !== $label ? $label : $title,
			),
		);
		$custom  = static fn( string $title, string $icon, string $kind ): array => array(
			'title'       => $title,
			'description' => __( 'Own field of the form. Its value is stored with the donation.', 'donate-cz' ),
			'icon'        => $icon,
			'category'    => 'dcz-form-custom',
			'preview'     => array(
				'kind'  => $kind,
				'label' => $title,
			),
		);
		$content = static fn( string $title, string $description, string $icon, string $kind ): array => array(
			'title'       => $title,
			'description' => $description,
			'icon'        => $icon,
			'category'    => 'dcz-form-content',
			'preview'     => array(
				'kind'  => $kind,
				'label' => $title,
			),
		);
		switch ( $type ) {
			case 'form':
				$meta             = $field( __( 'Donation form', 'donate-cz' ), __( 'The donation form of the campaign. Add, remove and move the blocks inside it.', 'donate-cz' ), 'feedback', 'form' );
				$meta['preview'] += array(
					'notice' => __( 'This is the donation form of the campaign. The form is shown wherever you place the campaign shortcode or the Donation form block. Changes take effect when you save the campaign.', 'donate-cz' ),
					'steps'  => __( 'With the multi-step layout, each Page break starts a new step.', 'donate-cz' ),
				);
				return $meta;
			case 'amount':
				$meta             = $field( __( 'Amount', 'donate-cz' ), __( 'Choice of the amount and the frequency. Required.', 'donate-cz' ), 'money-alt', 'amount' );
				$meta['preview'] += array( 'note' => __( 'Amounts and the frequency are set in the block settings. Options left empty follow the campaign settings below the editor.', 'donate-cz' ) );
				return $meta;
			case 'donor-name':
				return $field( __( 'First and last name', 'donate-cz' ), __( 'Name of the donor. Required.', 'donate-cz' ), 'admin-users', 'name', __( 'First name', 'donate-cz' ) );
			case 'email':
				return $field( __( 'E-mail', 'donate-cz' ), __( 'E-mail of the donor. Required.', 'donate-cz' ), 'email', 'input' );
			case 'phone':
				return $field( __( 'Phone', 'donate-cz' ), __( 'Phone number of the donor.', 'donate-cz' ), 'phone', 'input' );
			case 'address':
				return $field( __( 'Address', 'donate-cz' ), __( 'Street, city and postal code. Shown also with the tax receipt when the form has no address block.', 'donate-cz' ), 'location', 'address' );
			case 'tax-receipt':
				return $field( __( 'Tax receipt', 'donate-cz' ), __( 'The donor can ask for a receipt for a tax deduction (with the address).', 'donate-cz' ), 'media-text', 'checkbox', __( 'I want a receipt for a tax deduction', 'donate-cz' ) );
			case 'anonymous':
				return $field( __( 'Anonymous donation', 'donate-cz' ), __( 'The donor can hide their name.', 'donate-cz' ), 'hidden', 'checkbox', __( 'Do not show my name publicly', 'donate-cz' ) );
			case 'comment':
				return $field( __( 'Message', 'donate-cz' ), __( 'A message from the donor.', 'donate-cz' ), 'format-chat', 'textarea' );
			case 'dedication':
				return $field( __( 'Dedication', 'donate-cz' ), __( 'In honor or in memory of someone.', 'donate-cz' ), 'heart', 'select', __( 'Dedicate this gift (optional)', 'donate-cz' ) );
			case 'payment-methods':
				$meta             = $field( __( 'Payment methods', 'donate-cz' ), __( 'Choice of the payment method. Required.', 'donate-cz' ), 'bank', 'note', __( 'Payment method', 'donate-cz' ) );
				$meta['preview'] += array( 'note' => __( 'The payment methods of the campaign are offered here.', 'donate-cz' ) );
				return $meta;
			case 'cover-fees':
				return $field( __( 'Cover the fee', 'donate-cz' ), __( 'The donor can add the payment fee. Shown only when a method has a fee.', 'donate-cz' ), 'plus-alt', 'checkbox', __( 'I will cover the payment fee so that the full amount goes to the cause', 'donate-cz' ) );
			case 'consent':
				return $field( __( 'Consent', 'donate-cz' ), __( 'Consent to the processing of personal data. Required.', 'donate-cz' ), 'yes-alt', 'checkbox', __( 'I agree to the processing of my personal data for the purpose of this donation.', 'donate-cz' ) );
			case 'marketing':
				return $field( __( 'Newsletter consent', 'donate-cz' ), __( 'Consent to news by e-mail. Shown when it is enabled in the settings.', 'donate-cz' ), 'megaphone', 'checkbox', __( 'Send me news about the organization’s work by e-mail', 'donate-cz' ) );
			case 'donate-button':
				return $field( __( 'Donate button', 'donate-cz' ), __( 'Sends the form. Required, always the last block.', 'donate-cz' ), 'button', 'button', __( 'Donate', 'donate-cz' ) );
			case 'page-break':
				$meta             = $content( __( 'Page break', 'donate-cz' ), __( 'Starts a new step of the multi-step form.', 'donate-cz' ), 'editor-insertmore', 'break' );
				$meta['category'] = 'dcz-form';
				return $meta;
			case 'heading':
				return $content( __( 'Heading', 'donate-cz' ), __( 'A heading inside the form.', 'donate-cz' ), 'heading', 'heading' );
			case 'paragraph':
				return $content( __( 'Text', 'donate-cz' ), __( 'A paragraph of text inside the form.', 'donate-cz' ), 'editor-paragraph', 'paragraph' );
			case 'html':
				return $content( __( 'HTML', 'donate-cz' ), __( 'Own HTML. Scripts and unsafe markup are removed.', 'donate-cz' ), 'html', 'html' );
			case 'image':
				return $content( __( 'Image', 'donate-cz' ), __( 'An image inside the form.', 'donate-cz' ), 'format-image', 'image' );
			case 'text':
				return $custom( __( 'Text field', 'donate-cz' ), 'editor-textcolor', 'input' );
			case 'textarea':
				return $custom( __( 'Long text', 'donate-cz' ), 'text', 'textarea' );
			case 'number':
				return $custom( __( 'Number', 'donate-cz' ), 'calculator', 'input' );
			case 'url':
				return $custom( __( 'Web address', 'donate-cz' ), 'admin-links', 'input' );
			case 'date':
				return $custom( __( 'Date and time', 'donate-cz' ), 'calendar-alt', 'input' );
			case 'checkbox':
				return $custom( __( 'Checkbox', 'donate-cz' ), 'yes', 'checkbox' );
			default:
				return $custom( __( 'Choice', 'donate-cz' ), 'list-view', 'select' );
		}
	}

	/**
	 * Inspector controls of a type, in order.
	 *
	 * @param string       $type  Type.
	 * @param list<string> $names Attributes.
	 * @return list<array<string, mixed>>
	 */
	private static function controls( string $type, array $names ): array {
		$box = in_array( $type, array( 'checkbox', 'anonymous', 'cover-fees', 'tax-receipt' ), true );
		$all = array(
			'fieldKey'       => array(
				'control' => 'text',
				'label'   => __( 'Field key', 'donate-cz' ),
				'help'    => __( 'Name of the value in the data (a–z, 0–9, _). Made from the label when empty.', 'donate-cz' ),
			),
			'label'          => array(
				'control' => 'text',
				'label'   => 'page-break' === $type ? __( 'Step name', 'donate-cz' ) : __( 'Label', 'donate-cz' ),
				'help'    => 'page-break' === $type ? __( 'Short name in the step indicator.', 'donate-cz' ) : __( 'Leave empty for the default text in the language of the page.', 'donate-cz' ),
			),
			'firstLabel'     => array(
				'control' => 'text',
				'label'   => 'form' === $type ? __( 'Name of the first step', 'donate-cz' ) : __( 'First name label', 'donate-cz' ),
			),
			'lastLabel'      => array(
				'control' => 'text',
				'label'   => __( 'Last name label', 'donate-cz' ),
			),
			'firstTitle'     => array(
				'control' => 'text',
				'label'   => __( 'Title of the first step', 'donate-cz' ),
			),
			'title'          => array(
				'control' => 'text',
				'label'   => __( 'Step title', 'donate-cz' ),
				'help'    => __( 'Heading of the step. Leave empty for the default.', 'donate-cz' ),
			),
			'text'           => array(
				'control' => 'paragraph' === $type ? 'textarea' : 'text',
				'label'   => 'donate-button' === $type ? __( 'Button text', 'donate-cz' ) : __( 'Text', 'donate-cz' ),
			),
			'required'       => array(
				'control' => 'toggle',
				'label'   => __( 'Required', 'donate-cz' ),
			),
			'placeholder'    => array(
				'control' => 'text',
				'label'   => __( 'Placeholder', 'donate-cz' ),
			),
			'help'           => array(
				'control' => 'textarea',
				'label'   => __( 'Help text', 'donate-cz' ),
			),
			'defaultValue'   => array(
				'control' => $box ? 'toggleText' : 'text',
				'label'   => $box ? __( 'Checked by default', 'donate-cz' ) : __( 'Default value', 'donate-cz' ),
			),
			'errorMessage'   => array(
				'control' => 'text',
				'label'   => __( 'Error message', 'donate-cz' ),
				'help'    => __( 'Shown when the value is missing or invalid. Leave empty for the default.', 'donate-cz' ),
			),
			'pattern'        => array(
				'control' => 'text',
				'label'   => __( 'Pattern (regular expression)', 'donate-cz' ),
				'help'    => __( 'The whole value must match, for example [0-9]{4} for four digits.', 'donate-cz' ),
			),
			'maxLength'      => array(
				'control' => 'number',
				'label'   => __( 'Maximum length', 'donate-cz' ),
				'help'    => __( '0 means the default.', 'donate-cz' ),
			),
			'layout'         => array(
				'control' => 'select',
				'label'   => __( 'Layout', 'donate-cz' ),
				'options' => array(
					''     => __( 'Grid', 'donate-cz' ),
					'list' => __( 'List', 'donate-cz' ),
				),
			),
			'columns'        => array(
				'control' => 'select',
				'label'   => __( 'Columns', 'donate-cz' ),
				'options' => array(
					''  => __( 'Automatic', 'donate-cz' ),
					'1' => '1',
					'2' => '2',
					'3' => '3',
					'4' => '4',
				),
			),
			'amounts'        => array(
				'control' => 'amounts',
				'label'   => __( 'Offered amounts', 'donate-cz' ),
				'help'    => __( 'At most 8. Leave empty for the suggested amounts of the campaign.', 'donate-cz' ),
			),
			'defaultAmount'  => array(
				'control' => 'number',
				'label'   => __( 'Preselected amount (CZK)', 'donate-cz' ),
			),
			'customAmount'   => array(
				'control' => 'select',
				'label'   => __( 'Own amount', 'donate-cz' ),
				'options' => array(
					''     => __( 'As in the campaign settings', 'donate-cz' ),
					'show' => __( 'Allow', 'donate-cz' ),
					'hide' => __( 'Do not allow', 'donate-cz' ),
				),
			),
			'methods'        => array(
				'control' => 'methods',
				'label'   => __( 'Payment methods of this form', 'donate-cz' ),
				'help'    => __( 'Only active methods are listed. None checked: the methods of the campaign.', 'donate-cz' ),
			),
			'recurring'      => array(
				'control' => 'select',
				'label'   => __( 'Type of payment', 'donate-cz' ),
				'help'    => __( 'Monthly donations are charged every month.', 'donate-cz' ),
				'options' => array(
					''        => __( 'As in the campaign settings', 'donate-cz' ),
					'once'    => __( 'One-time only', 'donate-cz' ),
					'monthly' => __( 'Monthly only', 'donate-cz' ),
					'both'    => __( 'One-time and monthly', 'donate-cz' ),
				),
			),
			'recurringPlace' => array(
				'control' => 'select',
				'label'   => __( 'Place of the monthly choice', 'donate-cz' ),
				'options' => array(
					''        => __( 'In the Amount block', 'donate-cz' ),
					'payment' => __( 'In the Payment methods block', 'donate-cz' ),
				),
			),
			'recurringStyle' => array(
				'control' => 'select',
				'label'   => __( 'Look of the monthly choice', 'donate-cz' ),
				'options' => array(
					''         => __( 'Two tiles (One-time / Monthly)', 'donate-cz' ),
					'checkbox' => __( 'One checkbox', 'donate-cz' ),
				),
			),
			'recurringLabel' => array(
				'control' => 'text',
				'label'   => __( 'Label of the monthly checkbox', 'donate-cz' ),
				'help'    => __( 'Leave empty for the default text in the language of the page.', 'donate-cz' ),
			),
			'planName'       => array(
				'control' => 'text',
				'label'   => __( 'Plan name', 'donate-cz' ),
				'help'    => __( 'Name of the monthly donation shown by Stripe (PayPal uses its own plan). Leave empty for "Donation: campaign name".', 'donate-cz' ),
			),
			'stopAfter'      => array(
				'control' => 'number',
				'label'   => __( 'Stop the monthly donation after', 'donate-cz' ),
				'help'    => __( 'Number of monthly payments, then the donation ends on its own. 0 means it runs until the donor stops it.', 'donate-cz' ),
			),
			'amountType'     => array(
				'control' => 'select',
				'label'   => __( 'Type of amount', 'donate-cz' ),
				'options' => array(
					''      => __( 'Chosen by the donor', 'donate-cz' ),
					'fixed' => __( 'Fixed', 'donate-cz' ),
					'field' => __( 'From another field', 'donate-cz' ),
				),
			),
			'fixedAmount'    => array(
				'control' => 'number',
				'label'   => __( 'Fixed amount (CZK)', 'donate-cz' ),
			),
			'amountField'    => array(
				'control' => 'text',
				'label'   => __( 'Field with the amount', 'donate-cz' ),
				'help'    => __( 'Field key of a Number or Choice field. Its value in whole crowns is the amount.', 'donate-cz' ),
			),
			'min'            => array(
				'control' => 'number' === $type ? 'text' : 'number',
				'label'   => match ( $type ) {
					'amount'          => __( 'Smallest own amount (CZK)', 'donate-cz' ),
					'payment-methods' => __( 'Smallest amount from the field (CZK)', 'donate-cz' ),
					default           => __( 'Minimum', 'donate-cz' ),
				},
				'help'    => 'number' === $type ? '' : __( 'Leave empty for the campaign setting.', 'donate-cz' ),
			),
			'max'            => array(
				'control' => 'number' === $type ? 'text' : 'number',
				'label'   => 'amount' === $type ? __( 'Largest own amount (CZK)', 'donate-cz' ) : __( 'Maximum', 'donate-cz' ),
				'help'    => 'number' === $type ? '' : __( 'Leave empty for the campaign setting.', 'donate-cz' ),
			),
			'optionType'     => array(
				'control' => 'select',
				'label'   => __( 'Look of the amounts', 'donate-cz' ),
				'options' => array(
					''      => __( 'Text only', 'donate-cz' ),
					'icon'  => __( 'With a selection icon', 'donate-cz' ),
					'image' => __( 'With images', 'donate-cz' ),
				),
			),
			'icon'           => array(
				'control' => 'select',
				'label'   => __( 'Selection icon', 'donate-cz' ),
				'options' => array(
					''      => __( 'Check mark', 'donate-cz' ),
					'radio' => __( 'Circle', 'donate-cz' ),
					'heart' => __( 'Heart', 'donate-cz' ),
				),
			),
			'step'           => array(
				'control' => 'text',
				'label'   => __( 'Step', 'donate-cz' ),
				'help'    => __( 'For example 1 for whole numbers. Empty allows any number.', 'donate-cz' ),
			),
			'mode'           => array(
				'control' => 'select',
				'label'   => __( 'Type', 'donate-cz' ),
				'options' => array(
					''               => __( 'Date', 'donate-cz' ),
					'time'           => __( 'Time', 'donate-cz' ),
					'datetime-local' => __( 'Date and time', 'donate-cz' ),
				),
			),
			'options'        => array(
				'control' => 'options',
				'label'   => __( 'Choices', 'donate-cz' ),
				'help'    => __( 'One choice per line. Write value|label for a value that differs from the label.', 'donate-cz' ),
			),
			'width'          => array(
				'control' => 'select',
				'label'   => __( 'Width', 'donate-cz' ),
				'options' => array(
					''   => '100 %',
					'75' => '75 %',
					'50' => '50 %',
					'25' => '25 %',
				),
			),
			'level'          => array(
				'control' => 'select',
				'label'   => __( 'Level', 'donate-cz' ),
				'options' => array(
					'2' => 'H2',
					''  => 'H3',
					'4' => 'H4',
				),
			),
			'content'        => array(
				'control' => 'textarea',
				'label'   => __( 'HTML', 'donate-cz' ),
			),
			'url'            => array(
				'control' => 'image',
				'label'   => __( 'Image', 'donate-cz' ),
			),
			'alt'            => array(
				'control' => 'text',
				'label'   => __( 'Alternative text', 'donate-cz' ),
				'help'    => __( 'Describes the image for people who cannot see it.', 'donate-cz' ),
			),
			'customCss'      => array(
				'control'  => 'textarea',
				'label'    => __( 'Custom CSS', 'donate-cz' ),
				'help'     => __( 'Declarations only, for example color: #333; padding: 8px. They apply to this block.', 'donate-cz' ),
				'advanced' => true,
			),
		);
		$out = array();
		foreach ( $all as $name => $control ) {
			if ( in_array( $name, $names, true ) ) {
				$out[] = array( 'name' => $name ) + $control;
			}
		}
		return $out;
	}

	/**
	 * Loads the editor script in the campaign editor only.
	 */
	public function enqueue(): void {
		if ( ! self::is_campaign_editor() ) {
			return;
		}
		$config = array(
			'namespace' => FormFields::NAMESPACE_PREFIX,
			'wrapper'   => FormFields::WRAPPER,
			'blocks'    => self::definitions(),
			'methods'   => null === $this->methods ? array() : (array) ( $this->methods )(),
			'i18n'      => array(
				'settings'   => __( 'Settings', 'donate-cz' ),
				'chooseImg'  => __( 'Choose an image', 'donate-cz' ),
				'removeImg'  => __( 'Remove the image', 'donate-cz' ),
				'required'   => __( 'Required', 'donate-cz' ),
				'stepBreak'  => __( 'New step', 'donate-cz' ),
				'emptyText'  => __( 'Set the text in the block settings.', 'donate-cz' ),
				'emptyHtml'  => __( 'Write the HTML in the block settings.', 'donate-cz' ),
				'emptyImage' => __( 'Choose the image in the block settings.', 'donate-cz' ),
				'choose'     => __( '— Choose —', 'donate-cz' ),
				'amount'     => __( 'Amount (CZK)', 'donate-cz' ),
				'amountText' => __( 'Description', 'donate-cz' ),
				'addAmount'  => __( 'Add an amount', 'donate-cz' ),
				'remove'     => __( 'Remove', 'donate-cz' ),
				'noMethods'  => __( 'No payment method is active. Set up a gateway in Settings → Payments.', 'donate-cz' ),
				'campaignAm' => __( 'The suggested amounts of the campaign are offered.', 'donate-cz' ),
				'monthly'    => __( 'Monthly', 'donate-cz' ),
				'oneTime'    => __( 'One-time', 'donate-cz' ),
			),
		);
		wp_enqueue_script( self::HANDLE );
		wp_add_inline_script( self::HANDLE, 'window.dczFormBuilder = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ) . ';', 'before' );
	}

	/**
	 * Whether the block editor edits a campaign.
	 */
	private static function is_campaign_editor(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen && Campaign::POST_TYPE === $screen->post_type;
	}

	/**
	 * Block categories of the form builder (campaign editor only).
	 *
	 * @param array<int, array<string, mixed>> $categories Categories.
	 * @param mixed                            $context    Editor context.
	 * @return array<int, array<string, mixed>>
	 */
	public static function categories( array $categories, mixed $context ): array {
		if ( ! self::campaign_context( $context ) ) {
			return $categories;
		}
		$own = array(
			array(
				'slug'  => 'dcz-form',
				'title' => __( 'Donation form', 'donate-cz' ),
				'icon'  => null,
			),
			array(
				'slug'  => 'dcz-form-custom',
				'title' => __( 'Own fields', 'donate-cz' ),
				'icon'  => null,
			),
			array(
				'slug'  => 'dcz-form-content',
				'title' => __( 'Form content', 'donate-cz' ),
				'icon'  => null,
			),
		);
		return array_merge( $own, $categories );
	}

	/**
	 * The campaign content is the form: only its blocks are offered there.
	 *
	 * @param bool|array<int, string> $allowed Allowed blocks.
	 * @param mixed                   $context Editor context.
	 * @return bool|array<int, string>
	 */
	public static function allowed_blocks( bool|array $allowed, mixed $context ): bool|array {
		if ( ! self::campaign_context( $context ) ) {
			return $allowed;
		}
		return array_map( array( self::class, 'name' ), FormFields::types() );
	}

	/**
	 * Whether an editor context belongs to a campaign.
	 *
	 * @param mixed $context WP_Block_Editor_Context.
	 */
	private static function campaign_context( mixed $context ): bool {
		$post = is_object( $context ) && isset( $context->post ) ? $context->post : null;
		return $post instanceof \WP_Post && Campaign::POST_TYPE === $post->post_type;
	}
}
