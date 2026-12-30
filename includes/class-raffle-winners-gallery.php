<?php
/**
 * WPRaffle — Winners gallery: [wpraffle_winners per_page="12"].
 *
 * Lists main and additional prize winners, newest draw first. Uses the photo
 * and quote saved as the competition's featured winner where there is one.
 * Names always follow the "publish full winner names" setting.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Raffle_Winners_Gallery {

    public static function init() {
        add_shortcode( 'wpraffle_winners', array( __CLASS__, 'shortcode' ) );
    }

    /**
     * One page of winners.
     *
     * @return array{rows: array, total: int}
     */
    public static function query( $per_page, $page ) {
        global $wpdb;
        $p = $wpdb->prefix;

        // Additional-prize rows that repeat the main winning ticket are left out.
        $union = "SELECT r.id AS raffle_id, r.winner_ticket_id AS ticket_id, r.title AS prize, '' AS competition, r.prize_image AS image, 0 AS position
                    FROM {$p}raffles r WHERE r.winner_ticket_id > 0
                  UNION ALL
                  SELECT r.id, x.winner_ticket_id, x.prize_name, r.title, COALESCE(NULLIF(x.prize_image, ''), r.prize_image), x.position
                    FROM {$p}raffle_prizes x JOIN {$p}raffles r ON r.id = x.raffle_id
                   WHERE x.winner_ticket_id > 0 AND (r.winner_ticket_id IS NULL OR x.winner_ticket_id <> r.winner_ticket_id)";

        // phpcs:disable WordPress.DB.PreparedSQL -- table names only; values are prepared.
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM ({$union}) w JOIN {$p}raffle_tickets t ON t.id = w.ticket_id" );
        $rows  = $wpdb->get_results( $wpdb->prepare(
            "SELECT w.*, t.ticket_number, pu.buyer_name, r.total_tickets, r.draw_date, r.draw_video_url, r.wc_product_id,
                    fw.winner_name AS featured_name, fw.winner_photo_id, fw.testimonial
               FROM ({$union}) w
               JOIN {$p}raffle_tickets t ON t.id = w.ticket_id
               JOIN {$p}raffles r ON r.id = w.raffle_id
          LEFT JOIN {$p}raffle_purchases pu ON pu.id = t.purchase_id
          LEFT JOIN {$p}raffle_featured_winners fw ON fw.raffle_id = w.raffle_id AND w.ticket_id = r.winner_ticket_id
              ORDER BY r.draw_date DESC, w.raffle_id DESC, w.position ASC
              LIMIT %d OFFSET %d",
            $per_page,
            ( $page - 1 ) * $per_page
        ) );
        // phpcs:enable

        return array( 'rows' => $rows, 'total' => $total );
    }

    public static function shortcode( $atts ) {
        $atts     = shortcode_atts( array( 'per_page' => 12 ), $atts, 'wpraffle_winners' );
        $per_page = max( 1, min( 48, absint( $atts['per_page'] ) ) );
        $page     = isset( $_GET['winners_page'] ) ? max( 1, absint( $_GET['winners_page'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $result   = self::query( $per_page, $page );
        $pages    = (int) ceil( $result['total'] / $per_page );

        wp_enqueue_style( 'wpraffle-winners', RAFFLE_SYSTEM_URL . 'assets/css/winners.css', array(), RAFFLE_SYSTEM_VERSION );

        ob_start();
        include RAFFLE_SYSTEM_PATH . 'public/views/winners-gallery.php';
        return ob_get_clean();
    }
}
