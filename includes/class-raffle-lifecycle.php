<?php
/**
 * WPRaffle — Raffle Lifecycle (relist / extend / min-tickets fail)
 *
 * Phase 2 (1.3.0). Adds the lifecycle states and automation that rivals
 * ship but we lacked:
 *   - Min-tickets / min-unique-users threshold → a raffle can FAIL (and
 *     auto-refund participants) instead of silently drawing.
 *   - Extend — push the draw date out (reopens an ended raffle).
 *   - Relist — reset a finished/failed raffle in place, snapshot history,
 *     clear entries, re-instantiate instant wins. Reuses the same raffle id
 *     + WC product (preserves permalink/SEO), unlike clone().
 *
 * All transitions fire their own action so Phase 3 emails can listen in.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Raffle_Lifecycle {

    public function __construct() {
        // Auto-refund participants of a failed raffle (gated by per-raffle flag).
        add_action( 'wpraffle_raffle_failed', array( __CLASS__, 'maybe_auto_refund' ), 10, 2 );
        // Schedule the auto-relist check (hourly).
        add_action( 'wpraffle_relist_check', array( __CLASS__, 'maybe_auto_relist' ) );
    }

    /* ===================================================================
       Min-thresholds / fail
       =================================================================== */

    /**
     * Why a raffle misses its minimum thresholds, or '' if it meets them.
     * Call while holding the raffle row lock.
     *
     * @param object $raffle Raffle row.
     * @return string
     */
    public static function threshold_reason( $raffle ) {
        if ( ! empty( $raffle->min_tickets ) && (int) $raffle->sold_tickets < (int) $raffle->min_tickets ) { return 'min_tickets'; }
        if ( ! empty( $raffle->min_unique_users ) ) {
            global $wpdb;
            $unique = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT buyer_email) FROM {$wpdb->prefix}raffle_purchases WHERE raffle_id = %d AND payment_status = 'completed'", $raffle->id ) );
            if ( $unique < (int) $raffle->min_unique_users ) { return 'min_users'; }
        }
        return '';
    }


    /* ===================================================================
       Auto-refund on fail
       =================================================================== */

    /**
     * Listener for wpraffle_raffle_failed. If the raffle has auto_refund_on_fail
     * enabled, send each paid entry's money back through the order's payment
     * gateway. Safe to run again: lines already refunded are skipped, and a
     * failed gateway call leaves no refund record behind.
     */
    public static function maybe_auto_refund( $raffle_id, $fail_reason ) {
        global $wpdb;
        $raffle = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}raffles WHERE id = %d", $raffle_id ) );
        if ( ! $raffle || empty( $raffle->auto_refund_on_fail ) || ! function_exists( 'wc_create_refund' ) ) {
            return;
        }

        $lock = 'wpraffle_autorefund_' . absint( $raffle_id );
        if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
            return;
        }

        $problems = array();
        try {
            foreach ( self::outstanding_paid_purchases( $raffle_id ) as $purchase ) {
                $error = self::refund_purchase( $raffle_id, $purchase );
                if ( '' !== $error ) {
                    $problems[ (int) $purchase->wc_order_id ] = $error;
                }
            }
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }

        if ( $problems ) {
            $lines = array();
            foreach ( $problems as $order_id => $error ) {
                $lines[] = sprintf( '#%d: %s', $order_id, $error );
            }
            wp_mail(
                get_option( 'admin_email' ),
                /* translators: %d: raffle ID. */
                sprintf( __( 'Action needed: refunds failed for raffle #%d', 'wpraffle' ), $raffle_id ),
                __( 'These orders could not be refunded automatically. Please refund them by hand in WooCommerce:', 'wpraffle' ) . "\n\n" . implode( "\n", $lines )
            );
        }
    }

    /**
     * Refund one purchase. Returns '' on success, otherwise the reason.
     */
    private static function refund_purchase( $raffle_id, $purchase ) {
        global $wpdb;
        $order = $purchase->wc_order_id ? wc_get_order( $purchase->wc_order_id ) : null;
        if ( ! $order ) {
            return __( 'Order not found.', 'wpraffle' );
        }

        $amount     = (float) $purchase->total_amount;
        $line_items = array();
        $item       = self::order_item_for_purchase( $order, $purchase );
        if ( $item ) {
            $taxes      = $item->get_taxes();
            $refund_tax = array_map( 'wc_format_decimal', $taxes['total'] ?? array() );
            $amount     = (float) $item->get_total() + array_sum( $refund_tax );
            $line_items[ $item->get_id() ] = array(
                'qty'          => $item->get_quantity(),
                'refund_total' => (float) $item->get_total(),
                'refund_tax'   => $refund_tax,
            );
        }
        $amount = min( $amount, (float) $order->get_remaining_refund_amount() );

        if ( $amount > 0 ) {
            try {
                $refund = wc_create_refund( array(
                    'order_id'       => $order->get_id(),
                    'amount'         => wc_format_decimal( $amount, wc_get_price_decimals() ),
                    /* translators: %d: raffle ID. */
                    'reason'         => sprintf( __( 'Raffle #%d did not meet its minimum threshold.', 'wpraffle' ), $raffle_id ),
                    'line_items'     => $line_items,
                    'refund_payment' => true,
                ) );
            } catch ( Exception $e ) {
                $refund = new WP_Error( 'refund_failed', $e->getMessage() );
            }
            if ( is_wp_error( $refund ) ) {
                $order->add_order_note( sprintf( __( 'Automatic raffle refund failed: %s Refund this order manually.', 'wpraffle' ), $refund->get_error_message() ) ); // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment
                if ( class_exists( 'Raffle_Audit' ) ) {
                    Raffle_Audit::log( $raffle_id, 'auto_refund_error', array( 'order' => $order->get_id(), 'error' => $refund->get_error_message() ), 'system' );
                }
                return $refund->get_error_message();
            }
            if ( class_exists( 'Raffle_Audit' ) ) {
                Raffle_Audit::log( $raffle_id, 'auto_refund', array( 'order' => $order->get_id(), 'amount' => $amount ), 'system' );
            }
        }

        // A full order refund already removed the allocation. After a partial
        // one the row remains, so mark it to keep it out of sales totals.
        $wpdb->update( $wpdb->prefix . 'raffle_purchases', array( 'payment_status' => 'refunded' ), array( 'id' => $purchase->id ), array( '%s' ), array( '%d' ) );
        return '';
    }

    private static function order_item_for_purchase( $order, $purchase ) {
        foreach ( $order->get_items() as $item_id => $item ) {
            if ( (int) $item_id === (int) $purchase->wc_order_item_id || (int) $item->get_meta( '_raffle_purchase_id' ) === (int) $purchase->id ) {
                return $item;
            }
        }
        return null;
    }

    /**
     * Paid entries for a raffle whose money has not been returned.
     */
    public static function outstanding_paid_purchases( $raffle_id ) {
        global $wpdb;
        Raffle_Feature_Schema::ensure();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}raffle_purchases WHERE raffle_id = %d AND payment_status = 'completed' AND total_amount > 0",
            $raffle_id
        ) );

        return array_values( array_filter( $rows, static function( $purchase ) {
            $order = $purchase->wc_order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $purchase->wc_order_id ) : null;
            if ( ! $order ) {
                return true;
            }
            if ( $order->has_status( 'refunded' ) ) {
                return false;
            }
            $item = self::order_item_for_purchase( $order, $purchase );
            return ! $item || (float) $item->get_total() <= 0 || (float) $order->get_total_refunded_for_item( $item->get_id() ) + 0.005 < (float) $item->get_total();
        } ) );
    }

    /* ===================================================================
       Extend
       =================================================================== */

    /**
     * Push a raffle's draw date out and reopen it. Records the previous draw
     * date in extended_from for audit. Fires wpraffle_raffle_extended.
     *
     * @param int      $raffle_id
     * @param string   $new_draw_date MySQL datetime.
     * @return true|WP_Error
     */
    public static function extend_raffle( $raffle_id, $new_draw_date ) {
        global $wpdb;
        $table_raffles = $wpdb->prefix . 'raffles';

        $raffle = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table_raffles} WHERE id = %d", $raffle_id ) );
        if ( ! $raffle ) {
            return new WP_Error( 'not_found', __( 'Raffle not found.', 'wpraffle' ) );
        }
        $ts = strtotime( $new_draw_date );
        if ( ! $ts ) {
            return new WP_Error( 'bad_date', __( 'Invalid draw date.', 'wpraffle' ) );
        }
        $mysql_date = gmdate( 'Y-m-d H:i:s', $ts );

        $wpdb->update(
            $table_raffles,
            array(
                'draw_date'     => $mysql_date,
                'status'        => 'active',
                'fail_reason'   => '',
                'extended_from' => $raffle->draw_date,
                'reminder_sent' => 0,
            ),
            array( 'id' => $raffle_id ),
            array( '%s', '%s', '%s', '%s', '%d' ),
            array( '%d' )
        );

        if ( function_exists( 'wpraffle_flush_raffle_cache' ) ) {
            wpraffle_flush_raffle_cache( $raffle_id );
        }
        if ( class_exists( 'Raffle_Audit' ) ) {
            Raffle_Audit::log( $raffle_id, 'raffle_extended', array(
                'from' => $raffle->draw_date,
                'to'   => $mysql_date,
            ), 'admin' );
        }

        /**
         * Fires after a raffle is extended. Listeners: extended email (Phase 3),
         * cache flush (Phase 4), WC product stock sync.
         */
        do_action( 'wpraffle_raffle_extended', $raffle_id, $mysql_date, $raffle->draw_date );

        return true;
    }

    /* ===================================================================
       Relist
       =================================================================== */

    /**
     * Reset a finished/failed raffle in place: archive the old entries, clear
     * them and the winners, reopen the WC product. Reuses the same raffle id
     * (preserves permalink/SEO), unlike clone().
     *
     * Refused while anyone's entry is still undrawn or unrefunded.
     *
     * @param int    $raffle_id
     * @param string $new_draw_date Optional new draw date (defaults to +7 days).
     * @return true|WP_Error
     */
    public static function relist_raffle( $raffle_id, $new_draw_date = '' ) {
        if ( class_exists( 'Raffle_Draw_Receipts' ) && Raffle_Draw_Receipts::commitment( $raffle_id ) ) { return new WP_Error( 'committed_history', 'Create a new competition instead of relisting a committed draw.' ); }
        global $wpdb;
        $table_raffles = $wpdb->prefix . 'raffles';

        // CREATE TABLE commits implicitly, so it has to happen before the transaction.
        if ( ! self::ensure_archive_table() ) {
            return new WP_Error( 'archive_unavailable', __( 'Could not create the relist archive table.', 'wpraffle' ) );
        }

        $ts            = $new_draw_date ? strtotime( $new_draw_date ) : false;
        $new_draw_date = gmdate( 'Y-m-d H:i:s', $ts ?: time() + ( 7 * DAY_IN_SECONDS ) );

        $raffle = Raffle_Transactions::run( array( 'wpraffle_relist_' . absint( $raffle_id ) ), static function() use ( $wpdb, $table_raffles, $raffle_id, $new_draw_date ) {
            $raffle = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table_raffles} WHERE id = %d FOR UPDATE", $raffle_id ) );
            if ( ! $raffle ) {
                return new WP_Error( 'not_found', __( 'Raffle not found.', 'wpraffle' ) );
            }

            if ( ! $raffle->winner_ticket_id ) {
                if ( 'failed' === $raffle->status ) {
                    if ( self::outstanding_paid_purchases( $raffle_id ) ) {
                        return new WP_Error( 'unrefunded_entries', __( 'Refund the paid entries before relisting this competition.', 'wpraffle' ) );
                    }
                } elseif ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}raffle_purchases WHERE raffle_id = %d AND payment_status = 'completed' LIMIT 1", $raffle_id ) ) ) {
                    return new WP_Error( 'undrawn_entries', __( 'This competition has entries that have not been drawn. Draw it before relisting.', 'wpraffle' ) );
                }
            }

            if ( false === $wpdb->insert(
                $wpdb->prefix . 'raffle_relists',
                array(
                    'raffle_id'    => $raffle_id,
                    'snapshot'     => wp_json_encode( $raffle ),
                    'ticket_count' => (int) $raffle->sold_tickets,
                    'status'       => $raffle->status,
                    'relisted_at'  => current_time( 'mysql' ),
                ),
                array( '%d', '%s', '%d', '%s', '%s' )
            ) ) {
                return new WP_Error( 'relist_failed', __( 'Could not record the relist.', 'wpraffle' ) );
            }

            if ( ! self::archive_entries( $raffle_id, (int) $wpdb->insert_id ) ) {
                return new WP_Error( 'relist_failed', __( 'Could not archive the old entries.', 'wpraffle' ) );
            }

            $cleared = false !== $wpdb->delete( $wpdb->prefix . 'raffle_tickets', array( 'raffle_id' => $raffle_id ), array( '%d' ) )
                && false !== $wpdb->delete( $wpdb->prefix . 'raffle_purchases', array( 'raffle_id' => $raffle_id ), array( '%d' ) )
                && false !== $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}raffle_prizes SET winner_ticket_id = NULL WHERE raffle_id = %d", $raffle_id ) )
                && false !== $wpdb->update(
                    $table_raffles,
                    array(
                        'sold_tickets'     => 0,
                        'winner_ticket_id' => null,
                        'status'           => 'active',
                        'fail_reason'      => '',
                        'extended_from'    => null,
                        'reminder_sent'    => 0,
                        'draw_date'        => $new_draw_date,
                    ),
                    array( 'id' => $raffle_id ),
                    array( '%d', null, '%s', '%s', null, '%d', '%s' ),
                    array( '%d' )
                );

            return $cleared ? $raffle : new WP_Error( 'relist_failed', __( 'Could not reset the competition.', 'wpraffle' ) );
        } );

        if ( is_wp_error( $raffle ) ) {
            return $raffle;
        }

        if ( class_exists( 'Raffle_Referrals' ) ) {
            Raffle_Referrals::reset_claims( $raffle_id );
        }

        // Free the instant-win slots. Prizes won in a completed draw stay with
        // their winners; they are only reversed when the competition failed.
        if ( class_exists( 'Raffle_Instant_Wins' ) ) {
            Raffle_Instant_Wins::reset_for_raffle( $raffle_id, ! $raffle->winner_ticket_id );
        }

        // Reset the linked WC product stock.
        if ( ! empty( $raffle->wc_product_id ) && function_exists( 'wc_get_product' ) ) {
            $product = wc_get_product( $raffle->wc_product_id );
            if ( $product ) {
                if ( $raffle->total_tickets ) {
                    wc_update_product_stock( $product, (int) $raffle->total_tickets, 'set' );
                }
                // Re-publish if it had been set to a non-purchasable state.
                if ( in_array( $raffle->status, array( 'failed' ), true ) ) {
                    $product->set_status( 'publish' );
                    $product->save();
                }
            }
        }

        if ( function_exists( 'wpraffle_flush_raffle_cache' ) ) {
            wpraffle_flush_raffle_cache( $raffle_id );
        }
        if ( class_exists( 'Raffle_Audit' ) ) {
            Raffle_Audit::log( $raffle_id, 'raffle_relisted', array(
                'previous_status' => $raffle->status,
                'new_draw_date'   => $new_draw_date,
            ), 'admin' );
        }

        /**
         * Fires after a raffle is relisted. Listeners: relisted email (Phase 3),
         * cache flush (Phase 4).
         */
        do_action( 'wpraffle_raffle_relisted', $raffle_id, $raffle );

        return true;
    }

    public static function archive_table() {
        global $wpdb;
        return $wpdb->prefix . 'raffle_relist_archive';
    }

    public static function ensure_archive_table() {
        global $wpdb;
        $table = self::archive_table();
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
            return true;
        }
        $charset = $wpdb->get_charset_collate();
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            raffle_id bigint(20) unsigned NOT NULL,
            relist_id bigint(20) unsigned NOT NULL,
            kind varchar(20) NOT NULL,
            buyer_email varchar(100) NOT NULL DEFAULT '',
            order_item_id bigint(20) unsigned DEFAULT NULL,
            data longtext NOT NULL,
            PRIMARY KEY  (id),
            KEY raffle_id (raffle_id),
            KEY buyer_email (buyer_email),
            KEY order_item_id (order_item_id)
        ) {$charset}" );
        return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
    }

    /** Copy the rows a relist is about to remove or reset. */
    private static function archive_entries( $raffle_id, $relist_id ) {
        global $wpdb;
        $sources = array(
            'purchase'    => array( 'raffle_purchases', 'buyer_email' ),
            'ticket'      => array( 'raffle_tickets', 'buyer_email' ),
            'prize'       => array( 'raffle_prizes', '' ),
            'instant_win' => array( 'raffle_instant_wins', 'winner_email' ),
        );
        foreach ( $sources as $kind => $source ) {
            list( $table, $email_column ) = $source;
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}{$table} WHERE raffle_id = %d", $raffle_id ), ARRAY_A );
            foreach ( (array) $rows as $row ) {
                $saved = $wpdb->insert( self::archive_table(), array(
                    'raffle_id'     => $raffle_id,
                    'relist_id'     => $relist_id,
                    'kind'          => $kind,
                    'buyer_email'   => $email_column ? (string) ( $row[ $email_column ] ?? '' ) : '',
                    'order_item_id' => 'purchase' === $kind && ! empty( $row['wc_order_item_id'] ) ? (int) $row['wc_order_item_id'] : null,
                    'data'          => wp_json_encode( $row ),
                ) );
                if ( ! $saved ) {
                    return false;
                }
            }
        }
        return true;
    }

    /** Whether an order line's entries were archived by a relist. */
    public static function order_item_archived( $item_id ) {
        global $wpdb;
        $table = self::archive_table();
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
            return false;
        }
        return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE order_item_id = %d LIMIT 1", $item_id ) );
    }

    /* ===================================================================
       Auto-relist (cron)
       =================================================================== */

    /**
     * Hourly cron callback. For finished/failed raffles that have an
     * auto-relist config enabled (stored as a JSON feature flag), trigger a
     * relist. The config shape: {auto_relist: 1, relist_days: 7, relist_count:
     * N} — the count is decremented each relist and the feature turns off at 0.
     */
    public static function maybe_auto_relist() {
        global $wpdb;
        $table_raffles = $wpdb->prefix . 'raffles';

        $raffles = $wpdb->get_results(
            "SELECT * FROM {$table_raffles} WHERE status IN ( 'finished', 'failed' )"
        );
        if ( empty( $raffles ) ) {
            return;
        }

        foreach ( $raffles as $raffle ) {
            $config = isset( $raffle->relist_config ) ? json_decode( $raffle->relist_config, true ) : array();
            if ( empty( $config['auto_relist'] ) ) {
                continue;
            }
            // Count-based limit: stop once relist_count exhausted.
            if ( isset( $config['relist_count'] ) && (int) $config['relist_count'] <= 0 ) {
                continue;
            }

            $draw_date = $new_draw_date = '';
            if ( ! empty( $raffle->draw_date ) ) {
                $draw_date = strtotime( $raffle->draw_date );
            }
            // Respect a pause window if configured.
            $pause_days = isset( $config['relist_pause_days'] ) ? (int) $config['relist_pause_days'] : 0;
            $eligible_at = $draw_date ? $draw_date + ( $pause_days * DAY_IN_SECONDS ) : 0;

            if ( $eligible_at && time() < $eligible_at ) {
                continue; // Still inside the pause window.
            }

            $result = self::relist_raffle( $raffle->id );
            if ( is_wp_error( $result ) ) {
                continue;
            }

            // Decrement the remaining relist count.
            if ( isset( $config['relist_count'] ) ) {
                $config['relist_count'] = max( 0, (int) $config['relist_count'] - 1 );
                $wpdb->update(
                    $table_raffles,
                    array( 'relist_config' => wp_json_encode( $config ) ),
                    array( 'id' => $raffle->id ),
                    array( '%s' ),
                    array( '%d' )
                );
            }
        }
    }
}
