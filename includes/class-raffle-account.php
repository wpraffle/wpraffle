<?php
/**
 * WPRaffle — My-Account helper.
 *
 * NOTE: We no longer register separate WC endpoints (tickets, wins, etc.)
 * because those require rewrite flushes that are unreliable across hosting setups.
 * Instead, the existing 'my-raffles' endpoint now shows ALL raffle content
 * via internal query-param tabs (?sub=wins, ?sub=responsible-gambling, etc.)
 * — see class-raffle-woocommerce.php::my_raffles_endpoint_content().
 *
 * Credit/Cash are handled by WooWallet's own wallet page.
 *
 * This class now only provides AJAX handlers for Responsible Gambling.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Raffle_Account {

    public function __construct() {
        // AJAX for RG settings only — no endpoint registration.
        add_action( 'wp_ajax_raffle_rg_save_limit', array( $this, 'ajax_save_limit' ) );
        add_action( 'wp_ajax_raffle_rg_self_exclude', array( $this, 'ajax_self_exclude' ) );
        add_action( 'wp_ajax_raffle_rg_close', array( $this, 'ajax_close_account' ) );
        // A limit can be set when registering, and is offered after a first entry.
        add_action( 'woocommerce_register_form', array( $this, 'register_limit_field' ) );
        add_action( 'woocommerce_created_customer', array( $this, 'save_register_limit' ) );
        add_action( 'woocommerce_thankyou', array( $this, 'offer_limit' ), 20 );
    }

    public function register_limit_field() {
        ?>
        <p class="woocommerce-form-row form-row form-row-wide">
            <label for="wpraffle_spend_limit"><?php esc_html_e( 'Monthly spending limit (optional)', 'wpraffle' ); ?></label>
            <input type="number" min="0" step="0.01" class="woocommerce-Input input-text" name="wpraffle_spend_limit" id="wpraffle_spend_limit">
            <small><?php esc_html_e( 'Leave empty for no limit. Enter 0 to block paid entries.', 'wpraffle' ); ?></small>
        </p>
        <?php
    }

    public function save_register_limit( $user_id ) {
        // WooCommerce has verified the registration nonce before creating the customer.
        $amount = isset( $_POST['wpraffle_spend_limit'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['wpraffle_spend_limit'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if ( '' === $amount || ! is_numeric( $amount ) || (float) $amount < 0 ) {
            return;
        }
        Raffle_Setup::migration_v18_spend_limits();
        Raffle_Responsible_Gambling::get_settings( $user_id );
        global $wpdb;
        $wpdb->update( $wpdb->prefix . 'raffle_rg_settings', array( 'spend_limit_amount' => round( (float) $amount, 2 ), 'spend_limit_period' => 'month', 'limit_reviewed' => 1 ), array( 'user_id' => $user_id ) );
    }

    /** After an entry, point members who have never chosen a limit to the screen. */
    public function offer_limit( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! is_user_logged_in() || ! $order || 'yes' !== $order->get_meta( '_has_raffle_items' ) ) {
            return;
        }
        Raffle_Setup::migration_v18_spend_limits();
        $settings = Raffle_Responsible_Gambling::get_settings( get_current_user_id() );
        if ( ! $settings || ! empty( $settings->limit_reviewed ) || null !== $settings->spend_limit_amount ) {
            return;
        }
        printf(
            '<div class="woocommerce-info wpraffle-limit-offer">%s <a href="%s">%s</a></div>',
            esc_html__( 'You can set a spending limit before your next entry.', 'wpraffle' ),
            esc_url( add_query_arg( 'sub', 'responsible-gambling', wc_get_account_endpoint_url( 'my-raffles' ) ) ),
            esc_html__( 'Set a limit', 'wpraffle' )
        );
    }

    /* ===================================================================
       AJAX: Responsible Gambling
       =================================================================== */

    public function ajax_save_limit() {
        if ( ! is_user_logged_in() ) {
            wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
        }
        check_ajax_referer( 'raffle_rg_nonce', 'nonce' );

        $period = sanitize_text_field( wp_unslash( $_POST['period'] ?? 'month' ) );
        $amount = trim( sanitize_text_field( wp_unslash( $_POST['amount'] ?? '' ) ) );
        $amount = '' === $amount ? null : $amount;

        $result = Raffle_Responsible_Gambling::set_spend_limit( get_current_user_id(), $period, $amount );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }
        wp_send_json_success( array( 'message' => 'Spending limit updated.' ) );
    }

    public function ajax_self_exclude() {
        if ( ! is_user_logged_in() ) {
            wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
        }
        check_ajax_referer( 'raffle_rg_nonce', 'nonce' );

        $days = absint( $_POST['days'] ?? 0 );
        if ( ! in_array( $days, Raffle_Responsible_Gambling::EXCLUSION_DAYS, true ) ) {
            wp_send_json_error( array( 'message' => 'Invalid exclusion period.' ) );
        }

        $until = gmdate( 'Y-m-d H:i:s', strtotime( "+{$days} days" ) );
        $result = Raffle_Responsible_Gambling::self_exclude( get_current_user_id(), $until );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }
        wp_send_json_success( array( 'message' => 'You are now self-excluded until ' . date_i18n( 'jS F Y', strtotime( $until ) ) . '.' ) );
    }

    public function ajax_close_account() {
        if ( ! is_user_logged_in() ) {
            wp_send_json_error( array( 'message' => 'Unauthorized.' ) );
        }
        check_ajax_referer( 'raffle_rg_nonce', 'nonce' );

        $result = Raffle_Responsible_Gambling::close_account( get_current_user_id() );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }
        wp_send_json_success( array( 'message' => 'Your account is now closed to competition entries.' ) );
    }
}
