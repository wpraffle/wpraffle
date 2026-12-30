<?php
/**
 * What the operator needs to see first on the dashboard: today's sales and
 * anything waiting on them.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Raffle_Overview {

    /** @return array{revenue: float, tickets: int, buyers: int} Completed entries since midnight, site time. */
    public static function today() {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT COALESCE(SUM(total_amount),0) AS revenue, COALESCE(SUM(quantity),0) AS tickets, COUNT(DISTINCT buyer_email) AS buyers
             FROM {$wpdb->prefix}raffle_purchases WHERE payment_status = 'completed' AND purchase_date >= %s",
            current_time( 'Y-m-d' ) . ' 00:00:00'
        ) );
        return array( 'revenue' => (float) $row->revenue, 'tickets' => (int) $row->tickets, 'buyers' => (int) $row->buyers );
    }

    /** @return array[] Each: level ('urgent'|'warning'), text, url. Urgent first. */
    public static function attention() {
        global $wpdb;
        Raffle_Setup::migration_v19_complaints();
        $items = array();
        $add   = static function ( $level, $text, $page ) use ( &$items ) {
            $items[] = array( 'level' => $level, 'text' => $text, 'url' => admin_url( 'admin.php?page=' . $page ) );
        };
        $now = current_time( 'mysql' );

        $overdue = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}raffles WHERE status = 'active' AND draw_date <= %s", $now ) );
        if ( $overdue ) {
            /* translators: %d: number of competitions */
            $add( 'urgent', sprintf( _n( '%d competition is past its draw date', '%d competitions are past their draw date', $overdue, 'wpraffle' ), $overdue ), 'raffle-list' );
        }

        $refunds = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}raffle_audit_log WHERE action_type = 'auto_refund_error' AND created_at >= %s",
            wp_date( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS )
        ) );
        if ( $refunds ) {
            /* translators: %d: number of refunds */
            $add( 'urgent', sprintf( _n( '%d automatic refund failed in the last 14 days', '%d automatic refunds failed in the last 14 days', $refunds, 'wpraffle' ), $refunds ), 'raffle-audit' );
        }

        $complaints = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}raffle_complaints WHERE status <> 'resolved'" );
        if ( $complaints ) {
            /* translators: %d: number of complaints */
            $add( 'urgent', sprintf( _n( '%d complaint is unresolved', '%d complaints are unresolved', $complaints, 'wpraffle' ), $complaints ), 'wpraffle-complaints' );
        }

        $soon = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}raffles WHERE status = 'active' AND draw_date > %s AND draw_date <= %s",
            $now, wp_date( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS )
        ) );
        if ( $soon ) {
            /* translators: %d: number of competitions */
            $add( 'warning', sprintf( _n( '%d draw is due in the next 48 hours', '%d draws are due in the next 48 hours', $soon, 'wpraffle' ), $soon ), 'raffle-list' );
        }

        $flags = count( Raffle_Harm::flags() );
        if ( $flags ) {
            /* translators: %d: number of players */
            $add( 'warning', sprintf( _n( '%d player may need checking on', '%d players may need checking on', $flags, 'wpraffle' ), $flags ), 'wpraffle-players' );
        }

        $majority = Raffle_Harm::instant_win_message();
        if ( '' !== $majority ) {
            $add( 'warning', $majority, 'raffle-list' );
        }

        if ( function_exists( 'WC' ) && WC()->payment_gateways() ) {
            foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
                if ( 'yes' === $gateway->enabled && '' === Raffle_Credit::method( $gateway->id ) ) {
                    $add( 'warning', __( 'Say whether each payment method accepts credit cards', 'wpraffle' ), 'wpraffle-players' );
                    break;
                }
            }
        }

        if ( ! Raffle_Age::enabled() ) {
            $add( 'warning', __( 'The age check is switched off', 'wpraffle' ), 'wpraffle-players' );
        }

        return $items;
    }
}
