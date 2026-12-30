<?php
/**
 * WPRaffle Icon Helper
 * Renders inline SVG icons using the wpraffle-icons.svg sprite.
 *
 * Usage: wpr_icon( 'trophy' )
 *        wpr_icon( 'gift', 'wpr-icon--lg wpr-icon--primary' )
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Output an SVG icon from the WPRaffle sprite.
 *
 * @param string $name    Icon ID (without the 'wpr-' prefix), e.g. 'trophy', 'ticket', 'gift'
 * @param string $classes Additional CSS classes, e.g. 'wpr-icon--lg wpr-icon--primary'
 * @param string $title   Optional accessible title
 */
function wpr_icon( $name, $classes = '', $title = '' ) {
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wpr_get_icon() returns SVG markup with all dynamic parts escaped via esc_attr()/esc_html().
    echo wpr_get_icon( $name, $classes, $title );
}

/**
 * Return an SVG icon string from the WPRaffle sprite.
 *
 * @param string $name    Icon ID (without the 'wpr-' prefix)
 * @param string $classes Additional CSS classes
 * @param string $title   Optional accessible title
 * @return string
 */
function wpr_get_icon( $name, $classes = '', $title = '' ) {
    $name    = sanitize_key( $name );
    $classes = 'wpr-icon ' . esc_attr( $classes );
    $title_tag = $title ? '<title>' . esc_html( $title ) . '</title>' : '';
    $aria    = $title ? 'aria-label="' . esc_attr( $title ) . '"' : 'aria-hidden="true"';

    // Defensive inline sizing: mirrors icons.css so icons never render at the
    // SVG's intrinsic (large) size when the stylesheet isn't loaded — e.g. on
    // a content page that only contains the [raffle_charities] shortcode,
    // where the conditional enqueue wouldn't otherwise ship icons.css. The
    // stylesheet still wins via class selectors where both apply (equal
    // specificity, source order), and any theme override still takes effect.
    $size_px = 18; // .wpr-icon base
    if ( strpos( $classes, 'wpr-icon--3xl' ) !== false ) {
        $size_px = 48;
    } elseif ( strpos( $classes, 'wpr-icon--2xl' ) !== false ) {
        $size_px = 36;
    } elseif ( strpos( $classes, 'wpr-icon--xl' ) !== false ) {
        $size_px = 28;
    } elseif ( strpos( $classes, 'wpr-icon--lg' ) !== false ) {
        $size_px = 22;
    } elseif ( strpos( $classes, 'wpr-icon--md' ) !== false ) {
        $size_px = 18;
    } elseif ( strpos( $classes, 'wpr-icon--sm' ) !== false ) {
        $size_px = 14;
    } elseif ( strpos( $classes, 'wpr-icon--xs' ) !== false ) {
        $size_px = 12;
    }
    $style = sprintf( ' style="width:%dpx;height:%dpx;"', $size_px, $size_px );

    return sprintf(
        '<svg class="%s"%s %s role="img" xmlns="http://www.w3.org/2000/svg">%s<use href="#wpr-%s"></use></svg>',
        esc_attr( $classes ),
        $style,
        $aria,
        $title_tag,
        esc_attr( $name )
    );
}

/**
 * Get the WooCommerce currency symbol (falls back to $ if WC not active).
 *
 * @return string
 */
function wpr_currency_symbol() {
    if ( function_exists( 'get_woocommerce_currency_symbol' ) ) {
        return get_woocommerce_currency_symbol();
    }
    return '$';
}

/**
 * Format a monetary amount with the WooCommerce currency symbol.
 *
 * @param float $amount   The numeric amount.
 * @param int   $decimals Number of decimal places (default 2).
 * @return string E.g. "£1,234.56"
 */
function wpr_price( $amount, $decimals = 2 ) {
    return wpr_currency_symbol() . number_format( (float) $amount, $decimals, '.', ',' );
}

/**
 * Whether an IP matches any entry in a list of addresses or CIDR ranges.
 */
function wpraffle_ip_in_list( $ip, $list ) {
    $packed = @inet_pton( (string) $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
    if ( false === $packed ) {
        return false;
    }
    foreach ( $list as $entry ) {
        list( $net, $bits ) = array_pad( explode( '/', $entry, 2 ), 2, null );
        $net = @inet_pton( trim( $net ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        if ( false === $net || strlen( $net ) !== strlen( $packed ) ) {
            continue;
        }
        $max  = 8 * strlen( $net );
        $bits = null === $bits ? $max : (int) $bits;
        if ( $bits < 0 || $bits > $max || ( 0 === $bits && '0' !== trim( explode( '/', $entry )[1] ) ) ) {
            continue;
        }
        $bytes = intdiv( $bits, 8 );
        $rest  = $bits % 8;
        if ( substr( $packed, 0, $bytes ) !== substr( $net, 0, $bytes ) ) {
            continue;
        }
        $mask = $rest ? ( 0xFF << ( 8 - $rest ) ) & 0xFF : 0;
        if ( ! $rest || ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $net[ $bytes ] ) & $mask ) ) {
            return true;
        }
    }
    return false;
}

/**
 * Apply the raffle's wrong-answer limit. Returns an error message, or ''.
 */
function wpraffle_skill_answer_error( $raffle, $correct, $identity ) {
    $max      = isset( $raffle->qa_max_attempts ) ? (int) $raffle->qa_max_attempts : 0;
    $key      = 'wpraffle_qa_attempts_' . (int) $raffle->id . '_' . md5( strtolower( $identity ) );
    $attempts = (int) get_transient( $key );
    if ( $max > 0 && $attempts >= $max ) {
        return 'You have reached the maximum number of attempts for this question.';
    }
    if ( $correct ) {
        return '';
    }
    set_transient( $key, $attempts + 1, DAY_IN_SECONDS );
    return $max > 0 ? sprintf( 'Incorrect answer. %d attempt(s) remaining.', max( 0, $max - $attempts - 1 ) ) : 'Incorrect answer. Please try again.';
}

/**
 * CSV cells starting with these characters are run as formulas by spreadsheets.
 */
function wpraffle_csv_safe( $row ) {
    return array_map( static function( $value ) {
        return is_string( $value ) && '' !== $value && ! is_numeric( $value ) && false !== strpos( "=+-@\t\r", $value[0] ) ? "'" . $value : $value;
    }, $row );
}

/**
 * Get the client IP address, honouring proxy headers only when REMOTE_ADDR is
 * a trusted proxy.
 *
 * SECURITY: Any client can spoof X-Forwarded-For / CF-Connecting-IP headers,
 * so we only honour them when REMOTE_ADDR is in the trusted-proxy allowlist
 * (configurable via the `wpraffle_trusted_proxies` option or filter — e.g.
 * your CloudFlare/nginx IPs). On a default install with no proxy configured,
 * this returns REMOTE_ADDR unchanged. Shared across purchase, rate-limiter,
 * and geo-lookup logic so IP-derived decisions are consistent.
 *
 * @return string Valid IP address, or '0.0.0.0' if unavailable.
 */
function wpraffle_get_client_ip() {
    $remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';

    // Trusted-proxy allowlist (comma-separated IPs/CIDRs).
    $trusted = get_option( 'wpraffle_trusted_proxies', '' );
    $trusted = apply_filters( 'wpraffle_trusted_proxies', $trusted );
    $trusted = array_filter( array_map( 'trim', explode( ',', (string) $trusted ) ) );
    $trusted = array_map( 'strtolower', $trusted );

    // Only consult forwarding headers if the direct connection is from a
    // trusted proxy. Otherwise the headers are attacker-controlled.
    $is_trusted_proxy = wpraffle_ip_in_list( $remote_addr, $trusted );

    $headers = $is_trusted_proxy
        ? array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP' )
        : array();

    foreach ( $headers as $header ) {
        if ( ! empty( $_SERVER[ $header ] ) ) {
            $ip = sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) );
            // X-Forwarded-For is appended to by each hop, so only the right-hand
            // end is reliable: skip our own proxies and take the next address.
            if ( strpos( $ip, ',' ) !== false ) {
                $hops = array_map( 'trim', explode( ',', $ip ) );
                do { $ip = array_pop( $hops ); } while ( $hops && wpraffle_ip_in_list( $ip, $trusted ) );
            }
            if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
                return $ip;
            }
        }
    }

    // Fall back to the direct connection IP.
    return filter_var( $remote_addr, FILTER_VALIDATE_IP ) ? $remote_addr : '0.0.0.0';
}

/**
 * Output the hidden SVG sprite inline (once per page, in wp_footer or wp_body_open).
 * This avoids CORS issues with external SVG <use> references.
 */
function wpr_output_icon_sprite() {
    static $done = false;
    if ( $done ) return;
    $done = true;
    $sprite_file = RAFFLE_SYSTEM_PATH . 'assets/icons/wpraffle-icons.svg';
    if ( file_exists( $sprite_file ) ) {
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<div style="display:none;" id="wpr-icon-sprite">';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile, WordPress.Security.EscapeOutput.OutputNotEscaped -- streaming a bundled local SVG sprite (trusted, plugin-authored).
        readfile( $sprite_file );
        echo '</div>';
    }
}

/**
 * Get a raffle row by ID, cached for the request.
 *
 * The raffles row is read 2–3× per single-page render (shortcode, layout,
 * single-raffle view, display template) and once per card in list views.
 * wp_cache_get/set keeps it to one DB hit per raffle per request. The cache
 * is invalidated by wpraffle_flush_raffle_cache() whenever sold_tickets or
 * status changes (called from Raffle_Tickets::generate_tickets()).
 *
 * @param int $raffle_id Raffle ID.
 * @return object|null Raffle row, or null if not found.
 */
function wpraffle_get_raffle( $raffle_id ) {
    $raffle_id = (int) $raffle_id;
    if ( $raffle_id <= 0 ) {
        return null;
    }

    $cache_key = 'raffle:' . $raffle_id;
    $raffle    = wp_cache_get( $cache_key, 'wpraffle' );
    if ( false !== $raffle ) {
        return $raffle ?: null; // A stored falsey means "not found".
    }

    global $wpdb;
    $raffle = $wpdb->get_row( $wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}raffles WHERE id = %d",
        $raffle_id
    ) );

    // Store falsey (0) for not-found so the miss is also cached.
    wp_cache_set( $cache_key, $raffle ?: 0, 'wpraffle' );
    return $raffle;
}

/**
 * Invalidate the cached raffle row after sold_tickets/status change.
 *
 * @param int $raffle_id Raffle ID whose cache entry should be purged.
 */
function wpraffle_flush_raffle_cache( $raffle_id ) {
    wp_cache_delete( 'raffle:' . (int) $raffle_id, 'wpraffle' );
}

/**
 * Batch-count instant-win prizes for a set of raffles in a single query.
 *
 * Replaces the per-card `SELECT COUNT(*) ... WHERE raffle_id = %d` that ran
 * once for every card in a list view (N+1). Raffles with no instant wins are
 * present in the result with a count of 0.
 *
 * @param array $raffle_ids Array of raffle IDs.
 * @return array Map of raffle_id (int) => instant-win count (int).
 */
function wpraffle_batch_instant_win_counts( $raffle_ids ) {
    $raffle_ids = array_filter( array_map( 'absint', (array) $raffle_ids ) );
    if ( empty( $raffle_ids ) ) {
        return array();
    }

    global $wpdb;
    $ids_csv    = implode( ',', $raffle_ids );
    $rows       = $wpdb->get_results(
        "SELECT raffle_id, COUNT(*) AS cnt FROM {$wpdb->prefix}raffle_instant_wins WHERE raffle_id IN ({$ids_csv}) GROUP BY raffle_id"
    );

    $counts = array_fill_keys( $raffle_ids, 0 );
    foreach ( (array) $rows as $row ) {
        $counts[ (int) $row->raffle_id ] = (int) $row->cnt;
    }
    return $counts;
}
