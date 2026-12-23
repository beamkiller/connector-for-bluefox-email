<?php
/**
 * Checkout (checkout checkbox) settings tab.
 *
 * @package CFBE
 */

namespace CFBE\Admin;

use CFBE\Modules;
use CFBE\Product_Lists;
use CFBE\Settings;
use CFBE\Signup_Validator;
use CFBE\Sync\Sync_Tab;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the tab and sanitizes the `checkout` area.
 */
final class Checkout_Tab {

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_filter( 'cfbe_settings_tabs', array( $this, 'add_tab' ) );
		add_filter( 'cfbe_sanitize_settings_checkout', array( $this, 'sanitize' ), 10, 3 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * WooCommerce's product search for the Product lists pickers (Checkout tab only).
	 *
	 * @param string $hook Admin page hook.
	 */
	public function enqueue( $hook ): void {
		// Read-only navigation parameter.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'toplevel_page_' . Admin_Page::SLUG !== $hook || 'checkout' !== $tab || ! Modules::woocommerce_active() ) {
			return;
		}
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_style( 'woocommerce_admin_styles' );
	}

	/**
	 * Adds the Checkout tab (position 35).
	 *
	 * @param array $tabs Tabs.
	 */
	public function add_tab( array $tabs ): array {
		$tabs['checkout'] = array(
			'label'    => __( 'Checkout', 'connector-for-bluefox-email' ),
			'render'   => array( $this, 'render' ),
			'position' => 35,
		);
		return $tabs;
	}

	/**
	 * Sanitizes the `checkout` area.
	 *
	 * @param array $clean    Generic-sanitized values.
	 * @param array $input    Raw input.
	 * @param array $previous Stored values.
	 */
	public function sanitize( array $clean, array $input, array $previous = array() ): array {
		$defaults = Settings::defaults( 'checkout' );
		// On/off is the module switch on the General tab; the key stays for compatibility.
		$label                  = sanitize_text_field( (string) ( $input['label'] ?? '' ) );
		$clean['label']         = '' !== $label ? $label : $defaults['label'];
		$clean['description']   = sanitize_text_field( (string) ( $input['description'] ?? '' ) );
		$clean['list_id']       = List_Options::sanitize( (string) ( $input['list_id'] ?? '' ), (string) ( $previous['list_id'] ?? '' ) );
		$clean['tags']          = implode( ', ', Signup_Validator::clean_tags( explode( ',', (string) ( $input['tags'] ?? '' ) ) ) );
		$clean['account_optin'] = ! empty( $input['account_optin'] );
		$clean['product_lists'] = array();
		foreach ( Product_Lists::clean_mapping( $input['product_lists'] ?? array() ) as $list_id => $ids ) {
			if ( '' !== List_Options::sanitize( (string) $list_id, '' ) ) {
				$clean['product_lists'][ $list_id ] = $ids;
			}
		}
		return $clean;
	}

	/**
	 * Renders the tab.
	 */
	public function render(): void {
		$cfbe_values = Settings::get( 'checkout' );
		$cfbe_lists  = List_Options::lists( (string) $cfbe_values['list_id'] );
		$cfbe_map    = Product_Lists::mapping( $cfbe_values );
		foreach ( array_keys( $cfbe_map ) as $cfbe_list_id ) {
			$cfbe_lists += List_Options::lists( (string) $cfbe_list_id );
		}
		$cfbe_woo      = Modules::woocommerce_active();
		$cfbe_products = array();
		foreach ( $cfbe_map as $cfbe_list_id => $cfbe_ids ) {
			$cfbe_products[ $cfbe_list_id ] = $cfbe_woo ? Sync_Tab::product_names( $cfbe_ids ) : array();
		}
		include __DIR__ . '/views/tab-checkout.php';
	}
}
