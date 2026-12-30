<?php
defined( 'ABSPATH' ) || exit; // Runs only through tests/run.sh.
require __DIR__ . '/lib.php'; global $wpdb;
add_filter( 'pre_wp_mail', '__return_true' );
// 1. sold-out auto draw
$id = mk_raffle(); mk_order( $id, 5 );
ok( raffle( $id )->status === 'finished', 'sellout sets finished' );
$wpdb->update( $wpdb->prefix . 'raffles', array( 'draw_date' => '2020-01-01 00:00:00' ), array( 'id' => $id ) );
raffle_system_handle_auto_draws();
ok( (bool) raffle( $id )->winner_ticket_id, 'sold-out auto raffle is drawn' );
// 2. relist must not wipe undrawn paid entries
$id = mk_raffle( array( 'draw_type' => 'manual' ) ); mk_order( $id, 5 );
$res = Raffle_Lifecycle::relist_raffle( $id );
ok( is_wp_error( $res ), 'relist refused: sold out, undrawn' );
ok( cnt( 'raffle_tickets', $id ) === 5 && cnt( 'raffle_purchases', $id ) === 1, 'entries survive' );
// relist of a drawn raffle archives
Raffle_Draw::do_draw( $id );
$res = Raffle_Lifecycle::relist_raffle( $id );
ok( true === $res, 'relist allowed once drawn' );
ok( cnt( 'raffle_tickets', $id ) === 0 && raffle( $id )->status === 'active', 'raffle reset' );
$t = $wpdb->prefix . 'raffle_relist_archive';
ok( $wpdb->get_var( "SHOW TABLES LIKE '$t'" ) && cnt( 'raffle_relist_archive', $id, "AND kind='purchase'" ) === 1 && cnt( 'raffle_relist_archive', $id, "AND kind='ticket'" ) === 5, 'old entries archived' );
// 3. auto refund asks the gateway to send money
class T_Gateway extends WC_Payment_Gateway { public static $calls = array(); public static $fail = false; public function __construct() { $this->id = 'tgw'; $this->supports = array( 'products', 'refunds' ); }
    public function process_refund( $order_id, $amount = null, $reason = '' ) { self::$calls[] = $amount; return self::$fail ? new WP_Error( 'x', 'gateway down' ) : true; } }
add_filter( 'woocommerce_payment_gateways', function ( $g ) { $g[] = 'T_Gateway'; return $g; } ); WC()->payment_gateways()->init();
$id = mk_raffle( array( 'min_tickets' => 4, 'auto_refund_on_fail' => 1 ) ); $o = mk_order( $id, 2, 'c@example.test', 'tgw' );
Raffle_Draw::do_draw( $id );
ok( T_Gateway::$calls === array( '4.00' ) || ( count( T_Gateway::$calls ) === 1 && (float) T_Gateway::$calls[0] === 4.0 ), 'gateway refund called for 4.00' );
ok( (float) wc_get_order( $o->get_id() )->get_total_refunded() === 4.0, 'order shows refunded' );
ok( cnt( 'raffle_purchases', $id ) === 0 && cnt( 'raffle_tickets', $id ) === 0, 'full refund releases the allocation' );
ok( true === Raffle_Lifecycle::relist_raffle( $id ), 'relist allowed once refunded' );
Raffle_Lifecycle::maybe_auto_refund( $id, 'again' ); 
ok( count( T_Gateway::$calls ) === 1, 'never refunds twice' );
// failing gateway: no phantom refund record
T_Gateway::$fail = true; T_Gateway::$calls = array();
$id = mk_raffle( array( 'min_tickets' => 4, 'auto_refund_on_fail' => 1 ) ); $o = mk_order( $id, 2, 'd@example.test', 'tgw' );
Raffle_Draw::do_draw( $id );
ok( (float) wc_get_order( $o->get_id() )->get_total_refunded() === 0.0 && cnt( 'raffle_purchases', $id, "AND payment_status='completed'" ) === 1, 'gateway failure leaves no refund record' );
ok( is_wp_error( Raffle_Lifecycle::relist_raffle( $id ) ), 'relist refused: failed but unrefunded' );
// mixed basket: only the raffle line is refunded
T_Gateway::$fail = false; T_Gateway::$calls = array();
$id = mk_raffle( array( 'min_tickets' => 4, 'auto_refund_on_fail' => 1 ) ); $o = mk_order( $id, 2, 'e@example.test', 'tgw', false );
$other = new WC_Product_Simple(); $other->set_regular_price( '10' ); $other->set_name( 'Mug' ); $other->save(); $o->add_product( $other, 1 ); $o->calculate_totals(); $o->save(); $o->update_status( 'processing' );
Raffle_Draw::do_draw( $id );
ok( count( T_Gateway::$calls ) === 1 && (float) T_Gateway::$calls[0] === 4.0, 'mixed basket refunds only the raffle line' );
ok( cnt( 'raffle_purchases', $id, "AND payment_status='refunded'" ) === 1, 'partial refund marks the purchase refunded' );
Raffle_Lifecycle::maybe_auto_refund( $id, 'again' );
ok( count( T_Gateway::$calls ) === 1, 'mixed basket never refunded twice' );
ok( true === Raffle_Lifecycle::relist_raffle( $id ), 'relist allowed after line refund' );
$o = wc_get_order( $o->get_id() ); $o->update_status( 'completed' );
ok( cnt( 'raffle_tickets', $id ) === 0, 'old order line not re-issued after relist' );
// auto relist leaves a sold-out undrawn raffle alone
$id = mk_raffle( array( 'draw_date' => '2030-01-01 00:00:00', 'relist_config' => wp_json_encode( array( 'auto_relist' => 1, 'relist_count' => 3 ) ) ) ); mk_order( $id, 5, 'f@example.test' );
$wpdb->update( $wpdb->prefix . 'raffles', array( 'draw_date' => '2020-01-01 00:00:00' ), array( 'id' => $id ) );
Raffle_Lifecycle::maybe_auto_relist();
ok( cnt( 'raffle_tickets', $id ) === 5 && raffle( $id )->status === 'finished', 'auto relist skips undrawn sellout' );
// GDPR erase reaches the archive
$id = mk_raffle( array( 'draw_type' => 'manual' ) ); mk_order( $id, 5, 'g@example.test' ); Raffle_Draw::do_draw( $id ); Raffle_Lifecycle::relist_raffle( $id );
Raffle_Privacy::erase_data( 'g@example.test' );
$t = Raffle_Lifecycle::archive_table();
ok( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE data LIKE '%g@example.test%' OR buyer_email='g@example.test'" ), 'erasure anonymises the archive' );
done();
