<?php
/**
 * Age check: entrants give a date of birth and must be 18 or over.
 *
 * A date of birth is self-declared. Operators who need documentary checks can
 * connect an ID provider through the `wpraffle_age_verification` filter.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Raffle_Age {

    const MIN_AGE = 18;
    const META    = 'wpraffle_dob';
    const OPTION  = 'wpraffle_require_dob';
    const FIELD   = 'wpraffle/dob'; // Block checkout field id.

    public static function init() {
        add_action( 'woocommerce_after_order_notes', array( __CLASS__, 'classic_field' ) );
        add_action( 'woocommerce_checkout_process', array( __CLASS__, 'validate_classic' ) );
        add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_classic' ) );
        add_action( 'woocommerce_init', array( __CLASS__, 'register_block_field' ) );
        add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_cart_data' ) );
    }

    public static function enabled() {
        return '0' !== (string) get_option( self::OPTION, '1' );
    }

    /** @return string Y-m-d, or '' if the input is not a real past date. */
    public static function normalise( $input ) {
        $input = trim( (string) $input );
        if ( preg_match( '#^(\d{4})-(\d{2})-(\d{2})$#', $input, $m ) ) {
            list( , $y, $mo, $d ) = $m;
        } elseif ( preg_match( '#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $input, $m ) ) {
            list( , $d, $mo, $y ) = $m;
        } else {
            return '';
        }
        if ( ! checkdate( (int) $mo, (int) $d, (int) $y ) || (int) $y < 1900 ) {
            return '';
        }
        $date = sprintf( '%04d-%02d-%02d', $y, $mo, $d );
        return $date <= current_time( 'Y-m-d' ) ? $date : '';
    }

    public static function is_adult( $dob ) {
        $born = new DateTimeImmutable( $dob );
        return $born->diff( new DateTimeImmutable( current_time( 'Y-m-d' ) ) )->y >= self::MIN_AGE;
    }

    /** True when this member has already given an adult date of birth. */
    public static function on_file( $user_id ) {
        $dob = $user_id ? (string) get_user_meta( $user_id, self::META, true ) : '';
        return '' !== $dob && self::is_adult( $dob );
    }

    /**
     * @param int    $user_id
     * @param string $email
     * @param string $input   Date of birth as entered. May be empty for members on file.
     * @return true|WP_Error
     */
    public static function check( $user_id, $email, $input ) {
        if ( ! self::enabled() ) {
            return true;
        }
        $stored = $user_id ? (string) get_user_meta( $user_id, self::META, true ) : '';
        // A date already given cannot be swapped for another at checkout.
        $dob = '' !== $stored ? $stored : self::normalise( $input );
        if ( '' === $dob ) {
            return new WP_Error( 'age_required', __( 'Enter your date of birth as DD/MM/YYYY.', 'wpraffle' ) );
        }
        if ( $user_id && '' === $stored ) {
            update_user_meta( $user_id, self::META, $dob );
        }
        if ( ! self::is_adult( $dob ) ) {
            return new WP_Error( 'age_under', __( 'You must be 18 or over to enter.', 'wpraffle' ) );
        }
        /** Return a WP_Error to refuse, for example after an ID provider check. */
        return apply_filters( 'wpraffle_age_verification', true, $user_id, $email, $dob );
    }

    private static function cart_needs_age() {
        if ( ! self::enabled() || ! function_exists( 'WC' ) || ! WC()->cart || self::on_file( get_current_user_id() ) ) {
            return false;
        }
        foreach ( WC()->cart->get_cart() as $line ) {
            if ( isset( $line['raffle_id'] ) ) {
                return true;
            }
        }
        return false;
    }

    /* ---- Classic checkout ---- */

    public static function classic_field() {
        if ( ! self::cart_needs_age() ) {
            return;
        }
        woocommerce_form_field( 'wpraffle_dob', array( 'type' => 'date', 'required' => true, 'label' => __( 'Date of birth', 'wpraffle' ) ) );
    }

    private static function posted() {
        // WooCommerce verifies the checkout nonce before these hooks run.
        return isset( $_POST['wpraffle_dob'] ) ? sanitize_text_field( wp_unslash( $_POST['wpraffle_dob'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
    }

    public static function validate_classic() {
        if ( ! self::cart_needs_age() ) {
            return;
        }
        $email  = isset( $_POST['billing_email'] ) ? sanitize_email( wp_unslash( $_POST['billing_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $result = self::check( get_current_user_id(), $email, self::posted() );
        if ( is_wp_error( $result ) ) {
            wc_add_notice( $result->get_error_message(), 'error' );
        }
    }

    public static function save_classic( $order ) {
        $dob = self::normalise( self::posted() );
        if ( '' !== $dob ) {
            $order->update_meta_data( '_wpraffle_dob', $dob );
        }
    }

    /* ---- Block checkout ---- */

    public static function register_cart_data() {
        if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
            return;
        }
        woocommerce_store_api_register_endpoint_data( array(
            'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
            'namespace'       => 'wpraffle',
            'data_callback'   => static function () { return array( 'needs_age' => self::cart_needs_age() ); },
            'schema_callback' => static function () { return array( 'needs_age' => array( 'type' => 'boolean', 'readonly' => true ) ); },
        ) );
    }

    public static function register_block_field() {
        if ( ! self::enabled() || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
            return;
        }
        $field = array(
            'id'       => self::FIELD,
            'label'    => __( 'Date of birth (DD/MM/YYYY)', 'wpraffle' ),
            'location' => 'order',
            'type'     => 'text',
        );
        // Show only for baskets with entries. Older WooCommerce shows it as optional.
        if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '9.9', '>=' ) ) {
            $when = static function ( $needed ) {
                return array( 'cart' => array( 'properties' => array( 'extensions' => array( 'properties' => array( 'wpraffle' => array( 'properties' => array( 'needs_age' => array( 'const' => $needed ) ) ) ) ) ) ) );
            };
            $field['required'] = $when( true );
            $field['hidden']   = $when( false );
        }
        woocommerce_register_additional_checkout_field( $field );
    }

    /** Called from the block checkout's final validation. */
    public static function order_error( $order ) {
        $result = self::check( (int) $order->get_user_id(), $order->get_billing_email(), $order->get_meta( '_wc_other/' . self::FIELD ) );
        return is_wp_error( $result ) ? $result->get_error_message() : '';
    }
}

Raffle_Age::init();

add_filter( 'wp_privacy_personal_data_exporters', static function ( $items ) {
    $items['wpraffle-age'] = array( 'exporter_friendly_name' => 'WPRaffle date of birth', 'callback' => static function ( $email ) {
        $user = get_user_by( 'email', $email );
        $dob  = $user ? get_user_meta( $user->ID, Raffle_Age::META, true ) : '';
        $data = $dob ? array( array( 'group_id' => 'wpraffle-age', 'group_label' => 'WPRaffle age check', 'item_id' => 'wpraffle-age-' . $user->ID, 'data' => array( array( 'name' => 'Date of birth', 'value' => $dob ) ) ) ) : array();
        return array( 'data' => $data, 'done' => true );
    } );
    return $items;
} );
add_filter( 'wp_privacy_personal_data_erasers', static function ( $items ) {
    $items['wpraffle-age'] = array( 'eraser_friendly_name' => 'WPRaffle date of birth', 'callback' => static function ( $email ) {
        $user    = get_user_by( 'email', $email );
        $removed = $user ? delete_user_meta( $user->ID, Raffle_Age::META ) : false;
        foreach ( function_exists( 'wc_get_orders' ) ? wc_get_orders( array( 'billing_email' => $email, 'limit' => -1 ) ) : array() as $order ) {
            if ( $order->get_meta( '_wpraffle_dob' ) || $order->get_meta( '_wc_other/' . Raffle_Age::FIELD ) ) {
                $order->delete_meta_data( '_wpraffle_dob' );
                $order->delete_meta_data( '_wc_other/' . Raffle_Age::FIELD );
                $order->save();
                $removed = true;
            }
        }
        return array( 'items_removed' => (bool) $removed, 'items_retained' => false, 'messages' => array(), 'done' => true );
    } );
    return $items;
} );
