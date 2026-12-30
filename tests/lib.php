<?php
defined( 'ABSPATH' ) || exit; // Runs only through tests/run.sh.
global $wpdb, $T_FAIL; $T_FAIL = 0;
function ok( $cond, $name ) { global $T_FAIL; echo ( $cond ? "PASS " : "FAIL " ) . $name . "\n"; if ( ! $cond ) { $T_FAIL++; } }
function mk_raffle( $over = array() ) {
    global $wpdb;
    $p = new WC_Product_Simple(); $p->set_name( 'R' ); $p->set_regular_price( '2' ); $p->set_status( 'publish' ); $p->save();
    $wpdb->insert( $wpdb->prefix . 'raffles', array_merge( array( 'title' => 'T', 'total_tickets' => 5, 'ticket_price' => 2, 'status' => 'active', 'draw_type' => 'auto', 'draw_date' => gmdate( 'Y-m-d H:i:s', time() + 86400 ), 'max_tickets_per_user' => 5, 'wc_product_id' => $p->get_id() ), $over ) );
    return (int) $wpdb->insert_id;
}
function mk_order( $rid, $qty, $email = 'b@example.test', $method = 'bacs', $pay = true ) {
    $r = wpraffle_get_raffle( $rid );
    $o = wc_create_order(); $item = new WC_Order_Item_Product();
    $item->set_product( wc_get_product( $r->wc_product_id ) ); $item->set_quantity( 1 ); $item->set_total( $qty * 2 ); $item->set_subtotal( $qty * 2 );
    foreach ( array( '_raffle_id' => $rid, '_raffle_quantity' => $qty, '_raffle_buyer_name' => 'Bo Buyer', '_raffle_buyer_email' => $email, '_is_raffle_order' => 'yes' ) as $k => $v ) { $item->add_meta_data( $k, $v ); }
    $o->add_item( $item ); $o->set_billing_email( $email ); $o->set_payment_method( $method ); $o->update_meta_data( '_has_raffle_items', 'yes' ); $o->calculate_totals(); $o->save();
    if ( $pay ) { $o->update_status( 'processing' ); }
    return wc_get_order( $o->get_id() );
}
function cnt( $table, $rid, $extra = '' ) { global $wpdb; return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}{$table} WHERE raffle_id = " . (int) $rid . " $extra" ); }
function raffle( $rid ) { global $wpdb; return $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}raffles WHERE id = " . (int) $rid ); }
function done() { global $T_FAIL; echo $T_FAIL ? "== $T_FAIL FAILED\n" : "== ALL PASSED\n"; }
