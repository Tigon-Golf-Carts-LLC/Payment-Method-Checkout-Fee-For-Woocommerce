<?php
/**
 * Plugin Name: Payment and Shipping Method Checkout Fee for WooCommerce
 * Plugin URI:  https://vipestudio.com/en/
 * Description: Add a configurable percentage or fixed fee to any WooCommerce payment method or shipping method at checkout.
 * Version:     2.1.0
 * Author:      Ivan Popov
 * Author URI:  https://vipestudio.com/en/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: payment-method-checkout-fee-for-woocommerce
 * Domain Path: /languages
 * Requires at least: 6.2
 * Tested up to: 6.9
 * Requires PHP: 8.0
 * WC requires at least: 7.0
 * WC tested up to: 10.7
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'PMCF_VERSION', '2.1.0' );
define( 'PMCF_PLUGIN_FILE', __FILE__ );
define( 'PMCF_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'PMCF_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'PMCF_DB_VERSION_OPTION', 'pmcf_db_version' );

/**
 * Declare compatibility with WooCommerce features (HPOS, Cart/Checkout blocks).
 * The cart_calculate_fees hook fires for both classic and block-based checkout,
 * so fees apply correctly in both contexts.
 */
add_action( 'before_woocommerce_init', static function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PMCF_PLUGIN_FILE, true );
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PMCF_PLUGIN_FILE, true );
    }
} );

add_action( 'plugins_loaded', static function () {
    if ( ! class_exists( 'WooCommerce' ) ) {
        return;
    }
    PMCF_Plugin::instance();
} );

// Run one-time data migrations only after WooCommerce has fully initialized
// (countries, shipping zones, etc. are not available during plugins_loaded).
add_action( 'woocommerce_init', static function () {
    if ( class_exists( 'PMCF_Plugin' ) ) {
        PMCF_Plugin::run_migrations();
    }
}, 20 );

register_activation_hook( __FILE__, [ 'PMCF_Plugin', 'on_activation' ] );

final class PMCF_Plugin {

    private static ?self $instance = null;

    public static function instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        ( new PMCF_Settings_Tab() )->register();
        ( new PMCF_Fees() )->register();
        ( new PMCF_Frontend_Assets() )->register();
    }

    public static function on_activation(): void {
        // Force migration to run on activation so freshly activated installs
        // with legacy option keys are upgraded immediately.
        update_option( PMCF_DB_VERSION_OPTION, '0', false );
    }

    /**
     * Runs on woocommerce_init so WC()->countries and shipping zones are
     * fully available. Running earlier (e.g. plugins_loaded) caused a fatal
     * because WC_Shipping_Zone::get_formatted_location() dereferences
     * WC()->countries which is null until WooCommerce::init() finishes.
     */
    public static function run_migrations(): void {
        $stored = (string) get_option( PMCF_DB_VERSION_OPTION, '0' );
        if ( version_compare( $stored, PMCF_VERSION, '>=' ) ) {
            return;
        }

        if ( version_compare( $stored, '2.1.0', '<' ) ) {
            PMCF_Migration::migrate_legacy_keys();
        }

        update_option( PMCF_DB_VERSION_OPTION, PMCF_VERSION, false );
    }
}

/**
 * One-time data migrations.
 */
final class PMCF_Migration {

    /**
     * Migrate pre-2.1.0 option keys:
     *   {id}_name_label    -> pmcf_{id}_label
     *   {id}_name_percent  -> pmcf_{id}_amount
     *   {id}_fee_type      -> pmcf_{id}_type
     * Legacy {id}_name_enabled is dropped (superseded by type='no_fee').
     */
    public static function migrate_legacy_keys(): void {
        foreach ( self::collect_method_ids() as $method_id ) {
            $map = [
                $method_id . '_name_label'   => 'pmcf_' . $method_id . '_label',
                $method_id . '_name_percent' => 'pmcf_' . $method_id . '_amount',
                $method_id . '_fee_type'     => 'pmcf_' . $method_id . '_type',
            ];

            foreach ( $map as $old => $new ) {
                $value = get_option( $old, null );
                if ( $value !== null && $value !== false && get_option( $new, null ) === null ) {
                    update_option( $new, $value, false );
                }
                delete_option( $old );
            }

            delete_option( $method_id . '_name_enabled' );
        }
    }

    /**
     * Collect all known payment-gateway and shipping-method ids the user may
     * have configured. We can't enumerate every historical id, so we walk what
     * WC currently knows about.
     */
    private static function collect_method_ids(): array {
        $ids = [];

        if ( function_exists( 'WC' ) && WC()->payment_gateways ) {
            foreach ( WC()->payment_gateways->payment_gateways() as $gateway ) {
                $ids[] = $gateway->id;
            }
        }

        // WC_Shipping_Zones::get_zones() walks each zone and calls
        // get_formatted_location(), which dereferences WC()->countries. If
        // WooCommerce hasn't finished booting, countries is null and we'd
        // fatal — bail out of the shipping branch in that case.
        if ( class_exists( 'WC_Shipping_Zones' ) && function_exists( 'WC' ) && WC()->countries ) {
            foreach ( WC_Shipping_Zones::get_zones() as $zone ) {
                foreach ( $zone['shipping_methods'] as $method ) {
                    $ids[] = $method->id;
                }
            }
            $default_zone = WC_Shipping_Zones::get_zone( 0 );
            if ( $default_zone ) {
                foreach ( $default_zone->get_shipping_methods() as $method ) {
                    $ids[] = $method->id;
                }
            }
        }

        return array_values( array_unique( $ids ) );
    }
}

/**
 * Adds a "Checkout Fee" tab under WooCommerce > Settings and renders the
 * per-method configuration. Uses WC's own settings API so it inherits nonce
 * verification, capability checks, and styling.
 */
final class PMCF_Settings_Tab {

    public function register(): void {
        add_filter( 'woocommerce_settings_tabs_array', [ $this, 'add_tab' ], 50 );
        add_action( 'woocommerce_settings_tabs_checkout_fee', [ $this, 'render_tab' ] );
        add_action( 'woocommerce_update_options_checkout_fee', [ $this, 'save' ] );
    }

    public function add_tab( array $tabs ): array {
        $tabs['checkout_fee'] = __( 'Checkout Fee', 'payment-method-checkout-fee-for-woocommerce' );
        return $tabs;
    }

    public function render_tab(): void {
        woocommerce_admin_fields( $this->build_settings() );
    }

    public function save(): void {
        woocommerce_update_options( $this->build_settings() );
    }

    private function build_settings(): array {
        $settings = [];

        foreach ( $this->payment_methods() as $method ) {
            $settings = array_merge( $settings, $this->settings_for( $method, 'payment' ) );
        }

        foreach ( $this->shipping_methods() as $method ) {
            $settings = array_merge( $settings, $this->settings_for( $method, 'shipping' ) );
        }

        if ( empty( $settings ) ) {
            $settings[] = [
                'type'  => 'title',
                'title' => __( 'Checkout Fee', 'payment-method-checkout-fee-for-woocommerce' ),
                'desc'  => __( 'No payment gateways or shipping methods were found. Configure them in WooCommerce first, then return here.', 'payment-method-checkout-fee-for-woocommerce' ),
                'id'    => 'pmcf_empty_state',
            ];
            $settings[] = [ 'type' => 'sectionend', 'id' => 'pmcf_empty_state' ];
        }

        return $settings;
    }

    /**
     * @return array<int, object{id:string,title:string}>
     */
    private function payment_methods(): array {
        // Use all registered gateways (not just runtime-available ones) so the
        // admin can configure fees regardless of cart/customer state.
        $out = [];
        foreach ( WC()->payment_gateways->payment_gateways() as $gateway ) {
            $out[] = (object) [
                'id'    => $gateway->id,
                'title' => $gateway->get_method_title() ?: $gateway->id,
            ];
        }
        return $out;
    }

    /**
     * @return array<int, object{id:string,title:string}>
     */
    private function shipping_methods(): array {
        $seen = [];
        $out  = [];

        $collect = function ( $methods ) use ( &$seen, &$out ): void {
            foreach ( $methods as $method ) {
                if ( isset( $seen[ $method->id ] ) ) {
                    continue;
                }
                $seen[ $method->id ] = true;
                $out[] = (object) [
                    'id'    => $method->id,
                    'title' => $method->get_method_title(),
                ];
            }
        };

        foreach ( WC_Shipping_Zones::get_zones() as $zone ) {
            $collect( $zone['shipping_methods'] );
        }
        $default_zone = WC_Shipping_Zones::get_zone( 0 );
        if ( $default_zone ) {
            $collect( $default_zone->get_shipping_methods() );
        }

        return $out;
    }

    private function settings_for( object $method, string $kind ): array {
        $id_prefix = 'pmcf_' . $method->id;
        $section_id = 'pmcf_section_' . $kind . '_' . $method->id;

        $heading = $kind === 'payment'
            ? sprintf( __( 'Payment method: %s', 'payment-method-checkout-fee-for-woocommerce' ), $method->title )
            : sprintf( __( 'Shipping method: %s', 'payment-method-checkout-fee-for-woocommerce' ), $method->title );

        return [
            [
                'title' => $heading,
                'type'  => 'title',
                'id'    => $section_id,
            ],
            [
                'title'    => __( 'Fee Type', 'payment-method-checkout-fee-for-woocommerce' ),
                'id'       => $id_prefix . '_type',
                'type'     => 'select',
                'options'  => [
                    'no_fee'     => __( 'No fee', 'payment-method-checkout-fee-for-woocommerce' ),
                    'percentage' => __( 'Percentage of cart subtotal', 'payment-method-checkout-fee-for-woocommerce' ),
                    'fixed'      => __( 'Fixed amount', 'payment-method-checkout-fee-for-woocommerce' ),
                ],
                'default'  => 'no_fee',
                'desc_tip' => __( 'Choose whether the fee is a percentage of the cart subtotal or a fixed amount.', 'payment-method-checkout-fee-for-woocommerce' ),
            ],
            [
                'title'             => __( 'Fee Amount', 'payment-method-checkout-fee-for-woocommerce' ),
                'id'                => $id_prefix . '_amount',
                'type'              => 'number',
                'custom_attributes' => [ 'step' => '0.01', 'min' => '0' ],
                'desc_tip'          => __( 'Either a percentage (e.g. 2.5) or a fixed amount in your shop currency, depending on the Fee Type.', 'payment-method-checkout-fee-for-woocommerce' ),
                'default'           => '',
            ],
            [
                'title'    => __( 'Fee Label', 'payment-method-checkout-fee-for-woocommerce' ),
                'id'       => $id_prefix . '_label',
                'type'     => 'text',
                'desc_tip' => __( 'Label shown to customers on the cart/checkout. Leave empty to use a default.', 'payment-method-checkout-fee-for-woocommerce' ),
                'default'  => '',
            ],
            [
                'title'   => __( 'Taxable', 'payment-method-checkout-fee-for-woocommerce' ),
                'id'      => $id_prefix . '_taxable',
                'type'    => 'checkbox',
                'default' => 'no',
                'desc'    => __( 'Apply tax to this fee.', 'payment-method-checkout-fee-for-woocommerce' ),
            ],
            [ 'type' => 'sectionend', 'id' => $section_id ],
        ];
    }
}

/**
 * Adds the configured fees to the cart during fee calculation.
 */
final class PMCF_Fees {

    public function register(): void {
        add_action( 'woocommerce_cart_calculate_fees', [ $this, 'apply_fees' ], 20, 1 );
    }

    public function apply_fees( WC_Cart $cart ): void {
        if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
            return;
        }

        $applied = [];

        $payment_id = WC()->session ? (string) WC()->session->get( 'chosen_payment_method' ) : '';
        if ( $payment_id !== '' ) {
            $gateways = WC()->payment_gateways->payment_gateways();
            if ( isset( $gateways[ $payment_id ] ) && $gateways[ $payment_id ]->enabled === 'yes' ) {
                $title = $gateways[ $payment_id ]->get_title() ?: $gateways[ $payment_id ]->id;
                $this->maybe_add_fee( $cart, $payment_id, $title, $applied );
            }
        }

        $chosen_shipping = WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods', [] ) : [];
        // De-dupe by base method id so multi-package carts don't get charged
        // the same shipping fee multiple times.
        $shipping_ids = [];
        foreach ( $chosen_shipping as $entry ) {
            if ( ! is_string( $entry ) || $entry === '' ) {
                continue;
            }
            $shipping_ids[ current( explode( ':', $entry ) ) ] = true;
        }

        foreach ( array_keys( $shipping_ids ) as $method_id ) {
            $title = $this->shipping_method_title( $method_id ) ?: $method_id;
            $this->maybe_add_fee( $cart, $method_id, $title, $applied );
        }
    }

    /**
     * @param array<string,true> $applied Tracks ids already added this calculation.
     */
    private function maybe_add_fee( WC_Cart $cart, string $method_id, string $method_title, array &$applied ): void {
        if ( isset( $applied[ $method_id ] ) ) {
            return;
        }

        $type    = (string) get_option( 'pmcf_' . $method_id . '_type', 'no_fee' );
        $amount  = (float) get_option( 'pmcf_' . $method_id . '_amount', 0 );
        $label   = (string) get_option( 'pmcf_' . $method_id . '_label', '' );
        $taxable = get_option( 'pmcf_' . $method_id . '_taxable', 'no' ) === 'yes';

        if ( $type === 'no_fee' || $amount <= 0 ) {
            return;
        }

        $fee_value = $type === 'percentage'
            ? ( (float) $cart->get_subtotal() ) * ( $amount / 100 )
            : $amount;

        if ( $fee_value <= 0 ) {
            return;
        }

        if ( $label === '' ) {
            /* translators: %s: payment or shipping method title */
            $label = sprintf( __( '%s fee', 'payment-method-checkout-fee-for-woocommerce' ), $method_title );
        }

        $cart->add_fee( $label, $fee_value, $taxable );
        $applied[ $method_id ] = true;
    }

    private function shipping_method_title( string $method_id ): ?string {
        foreach ( WC_Shipping_Zones::get_zones() as $zone ) {
            foreach ( $zone['shipping_methods'] as $method ) {
                if ( $method->id === $method_id ) {
                    return $method->get_method_title();
                }
            }
        }
        $default_zone = WC_Shipping_Zones::get_zone( 0 );
        if ( $default_zone ) {
            foreach ( $default_zone->get_shipping_methods() as $method ) {
                if ( $method->id === $method_id ) {
                    return $method->get_method_title();
                }
            }
        }
        return null;
    }
}

/**
 * Frontend JS that triggers a cart recalculation when the customer switches
 * payment method on the classic checkout. The Cart/Checkout Blocks already
 * recalculate via the Store API, so no JS is needed there.
 */
final class PMCF_Frontend_Assets {

    public function register(): void {
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
    }

    public function enqueue(): void {
        if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
            return;
        }
        wp_enqueue_script(
            'pmcf-checkout',
            PMCF_PLUGIN_URL . 'assets/js/checkout.js',
            [ 'jquery' ],
            PMCF_VERSION,
            true
        );
    }
}
