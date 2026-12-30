<?php
/**
 * Raffles → Player Protection: who is limited, suspended, closed or locked.
 *
 * Operators can lock and unlock accounts. They cannot lift a player's own
 * suspension or closure.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Raffle_Player_Admin {

    public static function init() {
        add_action( 'admin_post_wpraffle_player_lock', array( __CLASS__, 'handle' ) );
        add_action( 'admin_post_wpraffle_player_settings', array( __CLASS__, 'save_settings' ) );
    }

    public static function handle() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Unauthorised.', 'wpraffle' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'wpraffle_player_lock' );
        $result = self::apply(
            isset( $_POST['player'] ) ? sanitize_text_field( wp_unslash( $_POST['player'] ) ) : '',
            isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '',
            isset( $_POST['unlock'] )
        );
        $notice = is_wp_error( $result ) ? $result->get_error_code() : 'saved';
        wp_safe_redirect( add_query_arg( array( 'page' => 'wpraffle-players', 'notice' => $notice ), admin_url( 'admin.php' ) ) );
        exit;
    }

    public static function save_settings() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Unauthorised.', 'wpraffle' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'wpraffle_player_settings' );
        update_option( Raffle_Age::OPTION, isset( $_POST['require_dob'] ) ? '1' : '0' );
        wp_safe_redirect( add_query_arg( array( 'page' => 'wpraffle-players', 'notice' => 'saved' ), admin_url( 'admin.php' ) ) );
        exit;
    }

    /**
     * @param string $player User email or ID.
     * @return true|WP_Error
     */
    public static function apply( $player, $reason, $unlock ) {
        $user = is_numeric( $player ) ? get_userdata( (int) $player ) : get_user_by( 'email', $player );
        if ( ! $user ) {
            return new WP_Error( 'no_user', 'No account has that email address.' );
        }
        return $unlock
            ? Raffle_Responsible_Gambling::operator_unlock( $user->ID )
            : Raffle_Responsible_Gambling::operator_lock( $user->ID, '', $reason );
    }

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        Raffle_Setup::migration_v18_spend_limits();
        global $wpdb;
        $rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}raffle_rg_settings WHERE spend_limit_amount IS NOT NULL OR self_excluded_until IS NOT NULL OR operator_locked = 1 ORDER BY updated_at DESC LIMIT 200" );
        $now    = gmdate( 'Y-m-d H:i:s' );
        $action = admin_url( 'admin-post.php' );
        $notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $notices = array(
            'saved'           => __( 'Saved.', 'wpraffle' ),
            'no_user'         => __( 'No account has that email address.', 'wpraffle' ),
            'reason_required' => __( 'Enter a reason for the lock.', 'wpraffle' ),
        );
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Player Protection', 'wpraffle' ); ?></h1>
            <?php if ( isset( $notices[ $notice ] ) ) : ?>
                <div class="notice notice-<?php echo 'saved' === $notice ? 'success' : 'error'; ?>"><p><?php echo esc_html( $notices[ $notice ] ); ?></p></div>
            <?php endif; ?>

            <h2><?php esc_html_e( 'Age check', 'wpraffle' ); ?></h2>
            <form method="post" action="<?php echo esc_url( $action ); ?>">
                <input type="hidden" name="action" value="wpraffle_player_settings">
                <?php wp_nonce_field( 'wpraffle_player_settings' ); ?>
                <label><input type="checkbox" name="require_dob" value="1" <?php checked( Raffle_Age::enabled() ); ?>> <?php esc_html_e( 'Require a date of birth, and refuse under 18s', 'wpraffle' ); ?></label>
                <button class="button"><?php esc_html_e( 'Save', 'wpraffle' ); ?></button>
            </form>

            <h2><?php esc_html_e( 'Lock an account', 'wpraffle' ); ?></h2>
            <form method="post" action="<?php echo esc_url( $action ); ?>">
                <input type="hidden" name="action" value="wpraffle_player_lock">
                <?php wp_nonce_field( 'wpraffle_player_lock' ); ?>
                <input type="email" name="player" required placeholder="<?php esc_attr_e( 'Account email', 'wpraffle' ); ?>">
                <input type="text" name="reason" required class="regular-text" placeholder="<?php esc_attr_e( 'Reason (the player sees this)', 'wpraffle' ); ?>">
                <button class="button button-primary"><?php esc_html_e( 'Lock', 'wpraffle' ); ?></button>
            </form>

            <h2><?php esc_html_e( 'Players with limits, suspensions or locks', 'wpraffle' ); ?></h2>
            <table class="widefat striped">
                <thead><tr>
                    <th><?php esc_html_e( 'Player', 'wpraffle' ); ?></th>
                    <th><?php esc_html_e( 'Spending limit', 'wpraffle' ); ?></th>
                    <th><?php esc_html_e( 'Status', 'wpraffle' ); ?></th>
                    <th></th>
                </tr></thead>
                <tbody>
                <?php if ( ! $rows ) : ?>
                    <tr><td colspan="4"><?php esc_html_e( 'Nobody yet.', 'wpraffle' ); ?></td></tr>
                <?php endif; ?>
                <?php foreach ( $rows as $row ) :
                    if ( Raffle_Responsible_Gambling::CLOSED_UNTIL === $row->self_excluded_until ) {
                        $status = __( 'Closed', 'wpraffle' );
                    } elseif ( $row->self_excluded_until > $now ) {
                        /* translators: %s: date */
                        $status = sprintf( __( 'Suspended until %s', 'wpraffle' ), get_date_from_gmt( $row->self_excluded_until, get_option( 'date_format' ) ) );
                    } elseif ( $row->operator_locked ) {
                        /* translators: %s: reason */
                        $status = sprintf( __( 'Locked: %s', 'wpraffle' ), $row->operator_lock_reason );
                    } else {
                        $status = __( 'Active', 'wpraffle' );
                    }
                    ?>
                    <tr>
                        <td><?php echo esc_html( $row->buyer_email ); ?></td>
                        <td><?php echo null === $row->spend_limit_amount ? '&mdash;' : esc_html( wpr_price( $row->spend_limit_amount ) . ' / ' . $row->spend_limit_period ); ?></td>
                        <td><?php echo esc_html( $status ); ?></td>
                        <td>
                            <?php if ( $row->operator_locked ) : ?>
                                <form method="post" action="<?php echo esc_url( $action ); ?>">
                                    <input type="hidden" name="action" value="wpraffle_player_lock">
                                    <input type="hidden" name="player" value="<?php echo esc_attr( $row->user_id ); ?>">
                                    <input type="hidden" name="unlock" value="1">
                                    <?php wp_nonce_field( 'wpraffle_player_lock' ); ?>
                                    <button class="button"><?php esc_html_e( 'Unlock', 'wpraffle' ); ?></button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }
}

Raffle_Player_Admin::init();
