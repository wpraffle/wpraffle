<?php
/**
 * WPRaffle — Responsible Gambling Module
 *
 * Player-protection controls: spend limits, self-exclusion, reality checks,
 * and operator-initiated locks. Enforced server-side at every purchase gate.
 *
 * SECURITY:
 *  - All limits are enforced server-side in the purchase flow; client UI
 *    is advisory only.
 *  - Limit increases have a 24h cool-off (UKGC norm); decreases are instant.
 *  - Self-exclusion cannot be reversed early (server-enforced).
 *  - Every setting change is audited.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Raffle_Responsible_Gambling {

    /**
     * Get (or lazily create) the RG settings row for a user.
     *
     * @param int $user_id
     * @return object
     */
    public static function get_settings( $user_id ) {
        global $wpdb;
        $user_id = absint( $user_id );

        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}raffle_rg_settings WHERE user_id = %d",
            $user_id
        ) );

        if ( ! $row ) {
            // Lazily insert a default row.
            $email = '';
            $user  = get_userdata( $user_id );
            if ( $user && $user->user_email ) {
                $email = $user->user_email;
            }
            $wpdb->insert(
                $wpdb->prefix . 'raffle_rg_settings',
                array( 'user_id' => $user_id, 'buyer_email' => $email ),
                array( '%d', '%s' )
            );
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}raffle_rg_settings WHERE user_id = %d",
                $user_id
            ) );
        }

        return $row;
    }

    /**
     * Get the RG settings row for a guest (unregistered) buyer keyed on email.
     * Returns null if no guest exclusion/limit exists for this email.
     *
     * Guest rows reuse the user_id PK column with a stable negative synthetic
     * ID derived from the email hash (crc32, negated). This avoids colliding
     * with real WP user IDs (always positive) while keeping one row per email
     * without a schema change to the PRIMARY KEY.
     *
     * @param string $email
     * @return object|null
     */
    public static function get_guest_settings( $email ) {
        global $wpdb;
        $email = sanitize_email( $email );
        if ( ! is_email( $email ) ) {
            return null;
        }
        $synthetic_id = self::guest_user_id( $email );
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}raffle_rg_settings WHERE user_id = %d LIMIT 1",
            $synthetic_id
        ) );
    }

    /**
     * Compute a stable negative synthetic user_id for a guest email. Real WP
     * user IDs are always positive, so negative values are reserved for guests.
     *
     * @param string $email
     * @return int Negative integer.
     */
    private static function guest_user_id( $email ) {
        // crc32 returns an unsigned 32-bit int on 32-bit PHP and a signed int
        // on 64-bit PHP. Cast through intval to normalise, then negate. The
        // result fits in a BIGINT column and is stable per email.
        return -1 * absint( abs( crc32( strtolower( $email ) ) ) );
    }

    /* ===================================================================
       Enforcement (called from purchase gates)
       =================================================================== */

    const PERIOD_DAYS = array( 'day' => 1, 'week' => 7, 'month' => 30 );

    /** A closed account is an exclusion that never ends. */
    const CLOSED_UNTIL = '9999-12-31 00:00:00';

    /** Short breaks, then suspensions of six months or more. */
    const EXCLUSION_DAYS = array( 7, 30, 90, 180, 365, 1825 );

    /**
     * Check whether this person may enter, and spend the given amount.
     *
     * A person is matched by account AND by email, so logging out, or typing a
     * different email while logged in, does not escape a limit or exclusion.
     *
     * @param int    $user_id
     * @param float  $pending_amount Amount about to be spent. 0 for free entries.
     * @param string $buyer_email    Email given for this entry.
     * @return true|WP_Error
     */
    public static function check_purchase_allowed( $user_id, $pending_amount = 0.0, $buyer_email = '' ) {
        Raffle_Setup::migration_v18_spend_limits();

        $identity = self::identity( $user_id, $buyer_email );
        $rows     = self::rows_for( $identity );
        $now      = gmdate( 'Y-m-d H:i:s' );

        foreach ( $rows as $settings ) {
            if ( ! empty( $settings->operator_locked ) || ( $settings->locked_until && $settings->locked_until > $now ) ) {
                return new WP_Error( 'rg_locked', 'Your account is currently locked from making purchases. Please contact support.' );
            }
            if ( $settings->self_excluded_until && $settings->self_excluded_until > $now ) {
                return new WP_Error( 'rg_self_excluded', self::CLOSED_UNTIL === $settings->self_excluded_until
                    ? 'This account has been closed to competition entries.'
                    : 'You are currently self-excluded. Self-exclusion cannot be lifted early.' );
            }
        }

        // Limits cap spending, so free entries are never refused by them.
        if ( (float) $pending_amount <= 0 ) {
            return true;
        }

        foreach ( $rows as $settings ) {
            $settings = self::apply_due_change( $settings );
            if ( null === $settings->spend_limit_amount ) {
                continue;
            }
            $limit  = (float) $settings->spend_limit_amount;
            $period = $settings->spend_limit_period;
            $spent  = self::spend_for_emails( $identity['emails'], $period );
            if ( round( $spent + (float) $pending_amount, 2 ) > $limit ) {
                if ( class_exists( 'Raffle_Harm' ) && $identity['emails'] ) {
                    Raffle_Harm::record_limit_hit( reset( $identity['emails'] ) );
                }
                return new WP_Error(
                    'rg_spend_limit',
                    sprintf(
                        'This purchase would exceed your %1$s spending limit of %2$s. You have spent %3$s this %1$s.',
                        esc_html( $period ),
                        esc_html( wpr_price( $limit ) ),
                        esc_html( wpr_price( $spent ) )
                    )
                );
            }
        }

        return true;
    }

    /** The account IDs and email addresses that belong to this buyer. */
    public static function identity( $user_id, $email ) {
        $ids    = array_filter( array( absint( $user_id ) ) );
        $emails = array();
        $email  = sanitize_email( (string) $email );
        if ( is_email( $email ) ) {
            $emails[] = strtolower( $email );
            $owner    = get_user_by( 'email', $email );
            if ( $owner ) {
                $ids[] = (int) $owner->ID;
            }
        }
        foreach ( $ids as $id ) {
            $user = get_userdata( $id );
            if ( $user && $user->user_email ) {
                $emails[] = strtolower( $user->user_email );
            }
        }
        return array( 'ids' => array_unique( $ids ), 'emails' => array_unique( $emails ) );
    }

    /** Every settings row for an identity, whether made as a member or a guest. */
    private static function rows_for( array $identity ) {
        global $wpdb;
        $where = array();
        $args  = array();
        if ( $identity['ids'] ) {
            $where[] = 'user_id IN (' . implode( ',', array_fill( 0, count( $identity['ids'] ), '%d' ) ) . ')';
            $args    = array_merge( $args, $identity['ids'] );
        }
        if ( $identity['emails'] ) {
            $where[] = 'buyer_email IN (' . implode( ',', array_fill( 0, count( $identity['emails'] ), '%s' ) ) . ')';
            $args    = array_merge( $args, $identity['emails'] );
        }
        if ( ! $where ) {
            return array();
        }
        return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}raffle_rg_settings WHERE " . implode( ' OR ', $where ), $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL
    }

    /** Put a cooled-off change into effect once its 24 hours have passed. */
    private static function apply_due_change( $settings ) {
        if ( empty( $settings->cool_off_change_until ) || $settings->cool_off_change_until > gmdate( 'Y-m-d H:i:s' ) ) {
            return $settings;
        }
        $settings->spend_limit_amount         = $settings->pending_spend_limit_amount; // NULL removes the limit.
        $settings->spend_limit_period         = $settings->pending_spend_limit_period ? $settings->pending_spend_limit_period : $settings->spend_limit_period;
        $settings->pending_spend_limit_amount = null;
        $settings->pending_spend_limit_period = null;
        $settings->cool_off_change_until      = null;

        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'raffle_rg_settings',
            array(
                'spend_limit_amount'         => $settings->spend_limit_amount,
                'spend_limit_period'         => $settings->spend_limit_period,
                'pending_spend_limit_amount' => null,
                'pending_spend_limit_period' => null,
                'cool_off_change_until'      => null,
            ),
            array( 'user_id' => $settings->user_id )
        );
        return $settings;
    }

    /**
     * Total spent on completed entries within a limit window.
     *
     * @param string[] $emails
     * @param string   $period 'day' | 'week' | 'month'
     * @return float
     */
    private static function spend_for_emails( array $emails, $period ) {
        global $wpdb;
        if ( ! $emails ) {
            return 0.0;
        }
        $days = self::PERIOD_DAYS[ $period ] ?? 30;
        // purchase_date is stored in site time.
        $since = wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
        $in    = implode( ',', array_fill( 0, count( $emails ), '%s' ) );

        return (float) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(total_amount), 0) FROM {$wpdb->prefix}raffle_purchases WHERE buyer_email IN ($in) AND payment_status = 'completed' AND purchase_date >= %s", // phpcs:ignore WordPress.DB.PreparedSQL
            array_merge( array_values( $emails ), array( $since ) )
        ) );
    }

    /**
     * Total a logged-in user has spent in a window.
     *
     * @param int    $user_id
     * @param string $period
     * @return float
     */
    public static function get_spend_in_window( $user_id, $period = 'month' ) {
        return self::spend_for_emails( self::identity( $user_id, '' )['emails'], $period );
    }

    /* ===================================================================
       User-facing setting mutations (from My-Account)
       =================================================================== */

    /**
     * Update the user's spend limit.
     *
     * A stricter limit applies at once. Anything looser (more money, a shorter
     * window, or removing the limit) waits 24 hours.
     *
     * @param int        $user_id
     * @param string     $period 'day' | 'week' | 'month'
     * @param float|null $amount New limit. 0 means spend nothing; null means no limit.
     * @return true|WP_Error
     */
    public static function set_spend_limit( $user_id, $period, $amount ) {
        $user_id = absint( $user_id );
        if ( ! $user_id || get_current_user_id() !== $user_id ) {
            return new WP_Error( 'unauthorized', 'You can only change your own settings.' );
        }
        if ( ! isset( self::PERIOD_DAYS[ $period ] ) ) {
            return new WP_Error( 'invalid_period', 'Invalid period.' );
        }
        if ( null !== $amount && ( ! is_numeric( $amount ) || (float) $amount < 0 ) ) {
            return new WP_Error( 'invalid_amount', 'Enter a limit of 0 or more, or leave it empty for no limit.' );
        }
        $amount = null === $amount ? null : round( (float) $amount, 2 );

        Raffle_Setup::migration_v18_spend_limits();
        global $wpdb;
        $current = self::apply_due_change( self::get_settings( $user_id ) );
        $limit   = null === $current->spend_limit_amount ? null : (float) $current->spend_limit_amount;

        $immediate = null === $limit
            || 0.0 === $amount
            || ( null !== $amount && $amount <= $limit && self::PERIOD_DAYS[ $period ] >= self::PERIOD_DAYS[ $current->spend_limit_period ] );

        $data = array(
            'limit_reviewed'             => 1,
            'pending_spend_limit_amount' => null,
            'pending_spend_limit_period' => null,
            'cool_off_change_until'      => null,
        );
        if ( $immediate ) {
            $data['spend_limit_amount'] = $amount;
            $data['spend_limit_period'] = $period;
        } else {
            $data['pending_spend_limit_amount'] = $amount;
            $data['pending_spend_limit_period'] = $period;
            $data['cool_off_change_until']      = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
        }

        if ( false === $wpdb->update( $wpdb->prefix . 'raffle_rg_settings', $data, array( 'user_id' => $user_id ) ) ) {
            return new WP_Error( 'save_failed', 'Your limit could not be saved. Please try again.' );
        }

        if ( class_exists( 'Raffle_Audit' ) ) {
            Raffle_Audit::log( 0, 'rg_spend_limit_changed', sprintf(
                'User #%d set spend limit to %s (%s)%s.',
                $user_id,
                null === $amount ? 'none' : wpr_price( $amount ),
                $period,
                $immediate ? '' : ', effective in 24 hours'
            ), 'system' );
        }

        return true;
    }

    /**
     * User-initiated self-exclusion. Cannot be lifted early.
     *
     * @param int    $user_id
     * @param string $until  MySQL datetime.
     * @return true|WP_Error
     */
    public static function self_exclude( $user_id, $until ) {
        $user_id = absint( $user_id );
        if ( ! $user_id || get_current_user_id() !== $user_id ) {
            return new WP_Error( 'unauthorized', 'You can only change your own settings.' );
        }

        $until_ts = strtotime( $until . ' UTC' );
        if ( ! $until_ts || $until_ts < time() ) {
            return new WP_Error( 'invalid_date', 'Exclusion end date must be in the future.' );
        }
        $until = gmdate( 'Y-m-d H:i:s', min( $until_ts, strtotime( '+5 years' ) ) );

        return self::exclude_until( $user_id, $until, 'rg_self_excluded' );
    }

    /**
     * Permanently close the current user's account to entries and marketing.
     * Order history is kept; nothing here can be undone by the player.
     *
     * @param int $user_id
     * @return true|WP_Error
     */
    public static function close_account( $user_id ) {
        $user_id = absint( $user_id );
        if ( ! $user_id || get_current_user_id() !== $user_id ) {
            return new WP_Error( 'unauthorized', 'You can only change your own settings.' );
        }
        return self::exclude_until( $user_id, self::CLOSED_UNTIL, 'rg_account_closed' );
    }

    private static function exclude_until( $user_id, $until, $event ) {
        global $wpdb;
        $current = self::get_settings( $user_id );
        if ( $current->self_excluded_until && $current->self_excluded_until >= $until ) {
            return true; // An exclusion is never shortened.
        }
        if ( false === $wpdb->update( $wpdb->prefix . 'raffle_rg_settings', array( 'self_excluded_until' => $until ), array( 'user_id' => $user_id ) ) ) {
            return new WP_Error( 'save_failed', 'Your request could not be saved. Please try again or contact support.' );
        }

        if ( class_exists( 'Raffle_Audit' ) ) {
            Raffle_Audit::log( 0, $event, sprintf( 'User #%d excluded until %s.', $user_id, $until ), 'system' );
        }

        // For mailing list and CRM integrations to unsubscribe this person.
        do_action( 'wpraffle_player_suspended', self::identity( $user_id, '' )['emails'], $until );

        return true;
    }

    /** True while this person must not be sent competition marketing. */
    public static function marketing_blocked( $email ) {
        $now = gmdate( 'Y-m-d H:i:s' );
        foreach ( self::rows_for( self::identity( 0, $email ) ) as $row ) {
            if ( ! empty( $row->operator_locked ) || ( $row->self_excluded_until && $row->self_excluded_until > $now ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Guest (unregistered) self-exclusion keyed on email. Creates or updates
     * a guest RG row (user_id = 0) so check_purchase_allowed() enforces it
     * even when the buyer has no account.
     *
     * @param string $email
     * @param string $until  MySQL datetime.
     * @return true|WP_Error
     */
    public static function self_exclude_guest( $email, $until ) {
        $email = sanitize_email( $email );
        if ( ! is_email( $email ) ) {
            return new WP_Error( 'invalid_email', 'A valid email is required.' );
        }
        $until_ts = strtotime( $until );
        if ( ! $until_ts || $until_ts < time() ) {
            return new WP_Error( 'invalid_date', 'Exclusion end date must be in the future.' );
        }
        $max_ts = strtotime( '+5 years' );
        if ( $until_ts > $max_ts ) {
            $until_ts = $max_ts;
        }

        global $wpdb;
        $synthetic_id = self::guest_user_id( $email );
        $existing = self::get_guest_settings( $email );
        if ( $existing ) {
            // Never allow shortening an existing exclusion.
            if ( $existing->self_excluded_until && strtotime( $existing->self_excluded_until ) > $until_ts ) {
                return true;
            }
            $wpdb->update(
                $wpdb->prefix . 'raffle_rg_settings',
                array( 'self_excluded_until' => gmdate( 'Y-m-d H:i:s', $until_ts ) ),
                array( 'user_id' => $synthetic_id ),
                array( '%s' ),
                array( '%d' )
            );
        } else {
            $wpdb->insert(
                $wpdb->prefix . 'raffle_rg_settings',
                array(
                    'user_id'             => $synthetic_id,
                    'buyer_email'         => $email,
                    'self_excluded_until' => gmdate( 'Y-m-d H:i:s', $until_ts ),
                ),
                array( '%d', '%s', '%s' )
            );
        }

        if ( class_exists( 'Raffle_Audit' ) ) {
            Raffle_Audit::log( 0, 'rg_guest_self_excluded', sprintf(
                'Guest %s self-excluded until %s.',
                $email, $until
            ), 'system' );
        }

        return true;
    }

    /* ===================================================================
       Operator actions (admin only)
       =================================================================== */

    /**
     * Operator-applied account lock.
     *
     * @param int    $user_id
     * @param string $until
     * @param string $reason
     * @return true|WP_Error
     */
    public static function operator_lock( $user_id, $until, $reason ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return new WP_Error( 'unauthorized', 'Unauthorized.' );
        }
        if ( empty( $reason ) ) {
            return new WP_Error( 'reason_required', 'A reason is required for an operator lock.' );
        }

        self::get_settings( $user_id ); // Make sure there is a row to lock.

        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'raffle_rg_settings',
            array(
                'operator_locked'      => 1,
                'operator_lock_reason' => sanitize_text_field( $reason ),
                'locked_until'         => $until ? sanitize_text_field( $until ) : null,
            ),
            array( 'user_id' => absint( $user_id ) )
        );

        if ( class_exists( 'Raffle_Audit' ) ) {
            Raffle_Audit::log( 0, 'rg_operator_lock', sprintf(
                'Operator locked user #%d until %s. Reason: %s',
                $user_id, $until ? $until : 'unlocked by an administrator', $reason
            ), 'admin' );
        }

        return true;
    }

    /**
     * Operator-lifted account lock.
     *
     * @param int $user_id
     * @return true|WP_Error
     */
    public static function operator_unlock( $user_id ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return new WP_Error( 'unauthorized', 'Unauthorized.' );
        }

        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'raffle_rg_settings',
            array(
                'operator_locked'      => 0,
                'operator_lock_reason' => '',
                'locked_until'         => null,
            ),
            array( 'user_id' => absint( $user_id ) ),
            array( '%d', '%s', 'NULL' ),
            array( '%d' )
        );

        if ( class_exists( 'Raffle_Audit' ) ) {
            Raffle_Audit::log( 0, 'rg_operator_unlock', sprintf(
                'Operator unlocked user #%d.',
                $user_id
            ), 'admin' );
        }

        return true;
    }
}
