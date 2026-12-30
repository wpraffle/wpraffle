<?php
/**
 * Credit card rules for entries: a monthly cap on entries paid on credit, and
 * no credit at all for competitions with instant wins.
 *
 * WooCommerce has no common way to tell a debit card from a credit card, so the
 * operator says what each payment method accepts. An integration that can tell
 * may use the `wpraffle_order_uses_credit` filter.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Raffle_Credit {

    const OPTION_METHODS = 'wpraffle_credit_methods';
    const OPTION_CAP     = 'wpraffle_credit_cap';
    const DEFAULT_CAP    = 250.0;

    /** Methods that cannot take a card. */
    const NEVER_CREDIT = array( 'bacs', 'cheque', 'cod' );

    public static function init() {
        add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'filter_gateways' ), 100 );
        add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic' ), 20, 2 );
        add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'validate_pay_page' ) );
    }

    /** @return string 'debit' (no credit accepted), 'credit' (apply the rules) or '' (not answered). */
    public static function method( $gateway_id ) {
        if ( in_array( $gateway_id, self::NEVER_CREDIT, true ) ) {
            return 'debit';
        }
        $saved = (array) get_option( self::OPTION_METHODS, array() );
        return isset( $saved[ $gateway_id ] ) && in_array( $saved[ $gateway_id ], array( 'debit', 'credit' ), true ) ? $saved[ $gateway_id ] : '';
    }

    public static function save_methods( array $choices ) {
        $clean = array();
        foreach ( $choices as $id => $value ) {
            if ( in_array( $value, array( 'debit', 'credit' ), true ) ) {
                $clean[ sanitize_key( $id ) ] = $value;
            }
        }
        update_option( self::OPTION_METHODS, $clean );
    }

    public static function cap() {
        return max( 0.0, (float) get_option( self::OPTION_CAP, self::DEFAULT_CAP ) );
    }

    /**
     * Why these entries cannot be paid for with this method, or '' if they can.
     *
     * @param string $gateway_id
     * @param array  $lines   raffle ID => amount.
     * @param int    $user_id
     * @param string $email
     */
    public static function error( $gateway_id, array $lines, $user_id, $email ) {
        if ( ! $lines || 'credit' !== self::method( $gateway_id ) ) {
            return '';
        }
        foreach ( array_keys( $lines ) as $raffle_id ) {
            if ( self::has_instant_wins( $raffle_id ) ) {
                return __( 'Competitions with instant wins cannot be paid for by credit. Please choose another payment method.', 'wpraffle' );
            }
        }
        $spent = self::spent_on_credit( $user_id, $email );
        if ( round( $spent + array_sum( $lines ), 2 ) > self::cap() ) {
            /* translators: 1: monthly cap, 2: amount already spent */
            return sprintf( __( 'Entries paid by credit are limited to %1$s in any 30 days and you have used %2$s. Please choose another payment method.', 'wpraffle' ), wp_strip_all_tags( wpr_price( self::cap() ) ), wp_strip_all_tags( wpr_price( $spent ) ) );
        }
        return '';
    }

    public static function has_instant_wins( $raffle_id ) {
        global $wpdb;
        return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}raffle_instant_wins WHERE raffle_id = %d LIMIT 1", $raffle_id ) );
    }

    /** Entry spend paid on credit in the last 30 days, by account or email. */
    public static function spent_on_credit( $user_id, $email ) {
        $identity = Raffle_Responsible_Gambling::identity( $user_id, $email );
        $who      = array_values( array_merge( $identity['ids'], $identity['emails'] ) );
        if ( ! $who ) {
            return 0.0;
        }
        $orders = wc_get_orders( array(
            'limit'        => -1,
            'type'         => 'shop_order',
            'status'       => array( 'processing', 'completed', 'on-hold' ),
            'customer'     => $who,
            'date_created' => '>' . ( time() - 30 * DAY_IN_SECONDS ),
        ) );
        $total = 0.0;
        foreach ( $orders as $order ) {
            if ( 'credit' !== self::method( $order->get_payment_method() ) || ! apply_filters( 'wpraffle_order_uses_credit', true, $order ) ) {
                continue;
            }
            $total += array_sum( self::order_lines( $order ) );
        }
        return $total;
    }

    /** raffle ID => amount for the entries on an order. */
    private static function order_lines( $order ) {
        $lines = array();
        foreach ( $order->get_items() as $item ) {
            $id = (int) $item->get_meta( '_raffle_id' );
            if ( $id ) {
                $lines[ $id ] = ( $lines[ $id ] ?? 0 ) + (float) $item->get_total() + (float) $item->get_total_tax();
            }
        }
        return $lines;
    }

    private static function cart_lines() {
        $lines = array();
        if ( function_exists( 'WC' ) && WC()->cart ) {
            foreach ( WC()->cart->get_cart() as $line ) {
                if ( isset( $line['raffle_id'] ) ) {
                    $id           = (int) $line['raffle_id'];
                    $amount       = isset( $line['line_total'] ) ? (float) $line['line_total'] + (float) ( $line['line_tax'] ?? 0 ) : 0.0;
                    $lines[ $id ] = ( $lines[ $id ] ?? 0 ) + $amount;
                }
            }
        }
        return $lines;
    }

    private static function cart_email() {
        return function_exists( 'WC' ) && WC()->customer ? (string) WC()->customer->get_billing_email() : '';
    }

    /** Do not offer a method that would be refused. */
    public static function filter_gateways( $gateways ) {
        if ( is_admin() && ! wp_doing_ajax() ) {
            return $gateways;
        }
        if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
            $order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
            $lines = $order ? self::order_lines( $order ) : array();
            $email = $order ? $order->get_billing_email() : '';
        } else {
            $lines = self::cart_lines();
            $email = self::cart_email();
        }
        if ( ! $lines ) {
            return $gateways;
        }
        foreach ( array_keys( $gateways ) as $id ) {
            if ( '' !== self::error( $id, $lines, get_current_user_id(), $email ) ) {
                unset( $gateways[ $id ] );
            }
        }
        return $gateways;
    }

    public static function validate_classic( $data, $errors ) {
        $message = self::error( (string) ( $data['payment_method'] ?? '' ), self::cart_lines(), get_current_user_id(), (string) ( $data['billing_email'] ?? '' ) );
        if ( '' !== $message ) {
            $errors->add( 'wpraffle_credit', $message );
        }
    }

    /** Final check for block checkout. */
    public static function order_error( $order ) {
        return self::error( $order->get_payment_method(), self::order_lines( $order ), $order->get_customer_id(), $order->get_billing_email() );
    }

    /** Paying for an existing order. */
    public static function validate_pay_page( $order ) {
        $gateway = isset( $_POST['payment_method'] ) ? sanitize_key( wp_unslash( $_POST['payment_method'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $message = self::error( $gateway, self::order_lines( $order ), $order->get_customer_id(), $order->get_billing_email() );
        if ( '' !== $message ) {
            wc_add_notice( $message, 'error' );
        }
    }
}

Raffle_Credit::init();
