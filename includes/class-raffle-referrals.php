<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Raffle_Referrals {

    /**
     * Get or create a referral code for a user + raffle.
     */
    public static function get_referral_code( $raffle_id, $user_email ) {
        global $wpdb;
        $table = $wpdb->prefix . 'raffle_referrals';

        $existing = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE raffle_id = %d AND user_email = %s",
            $raffle_id, $user_email
        ) );

        if ( $existing ) {
            return $existing->referral_code;
        }

        // Generate unique code
        do {
            $code = 'REF-' . strtoupper( bin2hex( random_bytes( 4 ) ) );
            $check = $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$table} WHERE referral_code = %s",
                $code
            ) );
        } while ( $check );

        $wpdb->insert( $table, array(
            'raffle_id'    => absint( $raffle_id ),
            'user_email'   => sanitize_email( $user_email ),
            'referral_code' => $code,
            'created_at'   => current_time( 'mysql' ),
        ), array( '%d', '%s', '%s', '%s' ) );

        Raffle_Audit::log( $raffle_id, 'referral_code_created', array(
            'email' => $user_email,
            'code'  => $code,
        ), $user_email );

        return $code;
    }

    private static function claim_key( $raffle_id, $email ) {
        return 'wpraffle_refclaim_' . absint( $raffle_id ) . '_' . md5( strtolower( $email ) );
    }

    /** Forget who has been referred, for a fresh round after a relist. */
    public static function reset_claims( $raffle_id ) {
        global $wpdb;
        $names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'wpraffle_refclaim_' . absint( $raffle_id ) . '_' ) . '%' ) );
        array_map( 'delete_option', $names );
    }

    /**
     * Track a referral click and award bonus entries.
     */
    public static function track_referral( $raffle_id, $referral_code, $referred_email ) {
        global $wpdb;
        $table = $wpdb->prefix . 'raffle_referrals';

        $referral = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE raffle_id = %d AND referral_code = %s",
            $raffle_id, $referral_code
        ) );

        if ( ! $referral ) {
            return new WP_Error( 'invalid_referral', 'Invalid referral code.' );
        }

        // Don't allow self-referral
        if ( 0 === strcasecmp( $referral->user_email, $referred_email ) ) {
            return new WP_Error( 'self_referral', 'Cannot refer yourself.' );
        }

        // SEC-M2: Only award a bonus if the referred user has a genuine
        // PAID purchase for this raffle. Free entries (entry_type='free') and
        // referral bonuses (entry_type='referral') no longer satisfy the gate,
        // which closes the farming chain where throwaway free-entries were
        // used to mint unlimited referral bonuses.
        $referred_has_purchase = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}raffle_purchases
             WHERE raffle_id = %d AND buyer_email = %s AND payment_status = 'completed'
               AND (entry_type = 'paid' OR entry_type = '' OR entry_type IS NULL)",
            $raffle_id, $referred_email
        ) );
        if ( $referred_has_purchase < 1 ) {
            return new WP_Error(
                'referred_not_verified',
                'Referral bonus is only awarded after the referred entrant has completed a paid purchase.'
            );
        }

        // Get raffle settings
        $raffle = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}raffles WHERE id = %d",
            $raffle_id
        ) );

        if ( ! $raffle || ! $raffle->allow_referrals ) {
            return new WP_Error( 'referrals_disabled', 'Referrals not enabled for this raffle.' );
        }

        // Check raffle is still live
        if ( class_exists( 'Raffle_Public' ) && Raffle_Public::get_raffle_state( $raffle ) !== 'live' ) {
            return new WP_Error( 'raffle_not_live', 'This raffle is no longer accepting entries.' );
        }

        // One bonus per referred entrant per competition, whichever code they
        // used. add_option() fails if the row exists, so it doubles as a lock.
        $claim_key = self::claim_key( $raffle_id, $referred_email );
        if ( ! add_option( $claim_key, time(), '', 'no' ) ) {
            return new WP_Error( 'already_tracked', 'This referral has already been tracked.' );
        }

        $bonus_qty = (int) $raffle->referral_bonus_entries;

        // SEC-12 FIX: Actually generate bonus tickets for the referrer
        // SEC-A4 FIX: Enforce cumulative per-user ticket limit on referral bonuses
        if ( $bonus_qty > 0 ) {
            // Check cumulative ticket count for the referrer
            $max_per_user = (int) ( $raffle->max_tickets_per_user ?? 100 );
            $existing_total = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COALESCE(SUM(quantity), 0) FROM {$wpdb->prefix}raffle_purchases WHERE raffle_id = %d AND buyer_email = %s AND payment_status IN ('completed','pending')",
                $raffle_id, $referral->user_email
            ) );

            // Check ticket availability and enforce per-user cap
            $available = (int) $raffle->total_tickets - (int) $raffle->sold_tickets;
            $remaining_allowance = max( 0, $max_per_user - $existing_total );
            $bonus_qty = min( $bonus_qty, $available, $remaining_allowance );

            if ( $bonus_qty > 0 ) {
                $wpdb->query( 'START TRANSACTION' );

                // Lock the referral row so the bonus_entries increment below
                // is atomic across concurrent track_referral calls.
                $wpdb->get_row( $wpdb->prepare(
                    "SELECT id FROM {$table} WHERE id = %d FOR UPDATE",
                    $referral->id
                ) );

                // Create a purchase record for the bonus entries
                $wpdb->insert(
                    $wpdb->prefix . 'raffle_purchases',
                    array(
                        'raffle_id'      => $raffle_id,
                        'buyer_name'     => 'Referral Bonus',
                        'buyer_email'    => $referral->user_email,
                        'quantity'       => $bonus_qty,
                        'total_amount'   => 0,
                        'payment_status' => 'completed',
                        'purchase_date'  => current_time( 'mysql' ),
                        'referral_code'  => $referral_code,
                        'entry_type'     => 'referral',
                    ),
                    array( '%d', '%s', '%s', '%d', '%f', '%s', '%s', '%s', '%s' )
                );
                $purchase_id = $wpdb->insert_id;

                $committed = false;
                if ( $purchase_id ) {
                    $tickets = Raffle_Tickets::generate_tickets( $raffle_id, $purchase_id, $bonus_qty, $referral->user_email, false );
                    if ( is_wp_error( $tickets ) ) {
                        $wpdb->query( 'ROLLBACK' );
                    } else {
                        // Atomic increment of bonus_entries (no read-modify-write).
                        $wpdb->query( $wpdb->prepare(
                            "UPDATE {$table} SET bonus_entries = bonus_entries + %d, referred_email = %s WHERE id = %d",
                            $bonus_qty, sanitize_email( $referred_email ), $referral->id
                        ) );
                        $wpdb->query( 'COMMIT' );
                        $committed = true;
                    }
                } else {
                    $wpdb->query( 'ROLLBACK' );
                }

                if ( ! $committed ) {
                    delete_option( $claim_key );
                    return new WP_Error( 'bonus_failed', 'Could not award referral bonus. Please try again.' );
                }
            }
        } else {
            // No bonus entries configured — just record the stat atomically.
            $wpdb->query( $wpdb->prepare(
                "UPDATE {$table} SET referred_email = %s WHERE id = %d",
                sanitize_email( $referred_email ), $referral->id
            ) );
        }

        Raffle_Audit::log( $raffle_id, 'referral_tracked', array(
            'referral_code' => $referral_code,
            'referred'      => $referred_email,
            'bonus'         => $bonus_qty,
        ), $referred_email );

        return array(
            'bonus_entries' => $bonus_qty,
            'referrer'      => $referral->user_email,
        );
    }

}
