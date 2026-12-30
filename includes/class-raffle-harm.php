<?php
/**
 * Looking after players: who may need a check-in, where to get support, and a
 * warning when instant wins make up most of what is on sale.
 *
 * The flags are prompts for a person to look. Nothing is blocked automatically.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Raffle_Harm {

    const OPTION_THRESHOLDS = 'wpraffle_harm_thresholds';
    const OPTION_CHECKED    = 'wpraffle_harm_checked';
    const QUIET_DAYS        = 30;

    public static function init() {
        add_shortcode( 'wpraffle_support', array( __CLASS__, 'support_html' ) );
        add_action( 'admin_post_wpraffle_harm_checked', array( __CLASS__, 'handle_checked' ) );
        add_action( 'admin_post_wpraffle_harm_settings', array( __CLASS__, 'save_settings' ) );
        add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
    }

    public static function thresholds() {
        $saved = (array) get_option( self::OPTION_THRESHOLDS, array() );
        return array(
            'day_entries' => max( 1, (int) ( $saved['day_entries'] ?? 10 ) ),
            'month_spend' => max( 1.0, (float) ( $saved['month_spend'] ?? 500 ) ),
        );
    }

    /** Note that someone tried to go over their limit, at most once an hour. */
    public static function record_limit_hit( $email ) {
        $email = strtolower( sanitize_email( $email ) );
        $key   = 'wpr_hit_' . md5( $email );
        if ( $email && ! get_transient( $key ) && class_exists( 'Raffle_Audit' ) ) {
            set_transient( $key, 1, HOUR_IN_SECONDS );
            Raffle_Audit::log( 0, 'rg_limit_hit', $email );
        }
    }

    /** @return array email => list of reasons, excluding those checked recently. */
    public static function flags() {
        global $wpdb;
        $limits    = self::thresholds();
        $purchases = $wpdb->prefix . 'raffle_purchases';
        $ago       = static function ( $days ) { return wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ); };
        $flags     = array();
        $add       = static function ( $email, $reason ) use ( &$flags ) {
            $flags[ strtolower( $email ) ][] = $reason;
        };

        // phpcs:disable WordPress.DB.PreparedSQL
        $spend = $wpdb->get_results( $wpdb->prepare(
            "SELECT LOWER(buyer_email) AS email,
                SUM(total_amount) AS month_spend,
                SUM(CASE WHEN purchase_date >= %s THEN total_amount ELSE 0 END) AS week_spend,
                SUM(CASE WHEN purchase_date >= %s THEN 1 ELSE 0 END) AS day_entries
             FROM {$purchases} WHERE payment_status = 'completed' AND purchase_date >= %s AND buyer_email <> ''
             GROUP BY LOWER(buyer_email)",
            $ago( 7 ), $ago( 1 ), $ago( 28 )
        ) );
        foreach ( $spend as $row ) {
            if ( $row->day_entries >= $limits['day_entries'] ) {
                /* translators: %d: number of purchases */
                $add( $row->email, sprintf( __( '%d purchases in the last 24 hours', 'wpraffle' ), $row->day_entries ) );
            }
            if ( $row->month_spend >= $limits['month_spend'] ) {
                /* translators: %s: amount */
                $add( $row->email, sprintf( __( '%s spent in 28 days', 'wpraffle' ), wp_strip_all_tags( wpr_price( $row->month_spend ) ) ) );
            }
            // This week against the average of the three before it.
            $usual = ( $row->month_spend - $row->week_spend ) / 3;
            if ( $usual > 0 && $row->week_spend >= 100 && $row->week_spend >= 3 * $usual ) {
                $add( $row->email, __( 'Spending this week is at least three times their usual', 'wpraffle' ) );
            }
        }

        $hits = $wpdb->get_results( $wpdb->prepare(
            "SELECT details AS email, COUNT(*) AS n FROM {$wpdb->prefix}raffle_audit_log WHERE action_type = 'rg_limit_hit' AND created_at >= %s GROUP BY details HAVING COUNT(*) >= 3",
            $ago( 28 )
        ) );
        foreach ( $hits as $row ) {
            /* translators: %d: number of times */
            $add( $row->email, sprintf( __( 'Reached their spending limit %d times in 28 days', 'wpraffle' ), $row->n ) );
        }

        $back = $wpdb->get_col( $wpdb->prepare(
            "SELECT buyer_email FROM {$wpdb->prefix}raffle_rg_settings WHERE self_excluded_until BETWEEN %s AND %s AND buyer_email <> ''",
            gmdate( 'Y-m-d H:i:s', time() - 28 * DAY_IN_SECONDS ), gmdate( 'Y-m-d H:i:s' )
        ) );
        foreach ( $back as $email ) {
            $add( $email, __( 'Recently back from a break', 'wpraffle' ) );
        }
        // phpcs:enable

        $methods = array();
        foreach ( wc_get_orders( array( 'limit' => 2000, 'type' => 'shop_order', 'status' => array( 'processing', 'completed', 'failed' ), 'date_created' => '>' . ( time() - 28 * DAY_IN_SECONDS ) ) ) as $order ) {
            if ( 'yes' === $order->get_meta( '_has_raffle_items' ) && $order->get_payment_method() ) {
                $methods[ strtolower( $order->get_billing_email() ) ][ $order->get_payment_method() ] = true;
            }
        }
        foreach ( $methods as $email => $used ) {
            if ( $email && count( $used ) >= 3 ) {
                $add( $email, __( 'Used three or more payment methods in 28 days', 'wpraffle' ) );
            }
        }

        $checked = (array) get_option( self::OPTION_CHECKED, array() );
        foreach ( array_keys( $flags ) as $email ) {
            if ( ( $checked[ md5( $email ) ] ?? 0 ) > time() - self::QUIET_DAYS * DAY_IN_SECONDS ) {
                unset( $flags[ $email ] );
            }
        }
        return $flags;
    }

    public static function mark_checked( $email ) {
        $cutoff  = time() - self::QUIET_DAYS * DAY_IN_SECONDS;
        $checked = array_filter( (array) get_option( self::OPTION_CHECKED, array() ), static function ( $at ) use ( $cutoff ) { return $at > $cutoff; } );
        $checked[ md5( strtolower( $email ) ) ] = time();
        update_option( self::OPTION_CHECKED, $checked, false );
    }

    public static function handle_checked() {
        self::guard( 'wpraffle_harm_checked' );
        self::mark_checked( sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ) );
        self::back();
    }

    public static function save_settings() {
        self::guard( 'wpraffle_harm_settings' );
        update_option( self::OPTION_THRESHOLDS, array(
            'day_entries' => absint( $_POST['day_entries'] ?? 10 ),
            'month_spend' => (float) sanitize_text_field( wp_unslash( $_POST['month_spend'] ?? 500 ) ),
        ) );
        self::back();
    }

    private static function guard( $action ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Unauthorised.', 'wpraffle' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( $action );
    }

    private static function back() {
        wp_safe_redirect( admin_url( 'admin.php?page=wpraffle-players&notice=saved' ) );
        exit;
    }

    /** Where a player can get help. Sites outside the UK can change the list. */
    public static function support_html() {
        $links = apply_filters( 'wpraffle_support_links', array(
            'Citizens Advice' => 'https://www.citizensadvice.org.uk/',
            'Samaritans'      => 'https://www.samaritans.org/',
            'Mind'            => 'https://www.mind.org.uk/',
        ) );
        if ( ! $links ) {
            return '';
        }
        $items = '';
        foreach ( $links as $name => $url ) {
            $items .= '<li><a href="' . esc_url( $url ) . '" rel="noopener" target="_blank">' . esc_html( $name ) . '</a></li>';
        }
        return '<div class="wpr-support"><p>' . esc_html__( 'If entering competitions, money or anything else is worrying you, free and confidential help is available:', 'wpraffle' ) . '</p><ul>' . $items . '</ul></div>';
    }

    /** @return array|null [instant-win count, live count] when instant wins are the majority. */
    public static function instant_win_majority() {
        global $wpdb;
        $live    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}raffles WHERE status = 'active'" );
        $instant = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT r.id) FROM {$wpdb->prefix}raffles r INNER JOIN {$wpdb->prefix}raffle_instant_wins i ON i.raffle_id = r.id WHERE r.status = 'active'" );
        return $instant * 2 > $live ? array( $instant, $live ) : null;
    }

    public static function instant_win_message() {
        $majority = self::instant_win_majority();
        /* translators: 1: instant-win competitions, 2: live competitions */
        return $majority ? sprintf( __( '%1$d of your %2$d live competitions have instant wins. The UK voluntary code says instant wins should not be the majority.', 'wpraffle' ), $majority[0], $majority[1] ) : '';
    }

    public static function admin_notice() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! current_user_can( 'manage_options' ) || ! $screen || false === strpos( $screen->id, 'raffle' ) || false !== strpos( $screen->id, 'wpraffle-players' ) || 'toplevel_page_raffle-system' === $screen->id ) {
            return;
        }
        $message = self::instant_win_message();
        if ( '' !== $message ) {
            echo '<div class="notice notice-warning"><p>' . esc_html( $message ) . '</p></div>';
        }
    }

    /** The section shown on Raffles → Player Protection. */
    public static function render_section() {
        $action  = admin_url( 'admin-post.php' );
        $limits  = self::thresholds();
        $flags   = self::flags();
        $warning = self::instant_win_message();
        ?>
        <?php if ( '' !== $warning ) : ?>
            <div class="notice notice-warning inline"><p><?php echo esc_html( $warning ); ?></p></div>
        <?php endif; ?>

        <h2><?php esc_html_e( 'Players to check on', 'wpraffle' ); ?></h2>
        <table class="widefat striped">
            <thead><tr><th><?php esc_html_e( 'Player', 'wpraffle' ); ?></th><th><?php esc_html_e( 'Why', 'wpraffle' ); ?></th><th></th></tr></thead>
            <tbody>
            <?php if ( ! $flags ) : ?>
                <tr><td colspan="3"><?php esc_html_e( 'Nobody at the moment.', 'wpraffle' ); ?></td></tr>
            <?php endif; ?>
            <?php foreach ( $flags as $email => $reasons ) : ?>
                <tr>
                    <td><?php echo esc_html( $email ); ?></td>
                    <td><?php echo esc_html( implode( '; ', $reasons ) ); ?></td>
                    <td>
                        <form method="post" action="<?php echo esc_url( $action ); ?>">
                            <input type="hidden" name="action" value="wpraffle_harm_checked">
                            <input type="hidden" name="email" value="<?php echo esc_attr( $email ); ?>">
                            <?php wp_nonce_field( 'wpraffle_harm_checked' ); ?>
                            <button class="button"><?php esc_html_e( 'Checked: hide for 30 days', 'wpraffle' ); ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <form method="post" action="<?php echo esc_url( $action ); ?>">
            <input type="hidden" name="action" value="wpraffle_harm_settings">
            <?php wp_nonce_field( 'wpraffle_harm_settings' ); ?>
            <p>
                <label><?php esc_html_e( 'Flag at this many purchases in 24 hours', 'wpraffle' ); ?> <input type="number" name="day_entries" min="1" class="small-text" value="<?php echo (int) $limits['day_entries']; ?>"></label>
                <label><?php esc_html_e( 'or this much spent in 28 days', 'wpraffle' ); ?> <input type="number" name="month_spend" min="1" step="0.01" class="small-text" value="<?php echo esc_attr( $limits['month_spend'] ); ?>"></label>
                <button class="button"><?php esc_html_e( 'Save', 'wpraffle' ); ?></button>
            </p>
        </form>
        <?php
    }
}

Raffle_Harm::init();
