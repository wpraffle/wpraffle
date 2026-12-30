<?php
defined( 'ABSPATH' ) || exit; // Runs only through tests/run.sh.
require __DIR__ . '/lib.php'; global $wpdb;
add_filter( 'pre_wp_mail', '__return_true' );
Raffle_Setup::run_migrations();
function err( $gw, $lines, $email = 'c@example.test' ) { return Raffle_Credit::error( $gw, $lines, 0, $email ); }
$plain   = mk_raffle( array( 'total_tickets' => 500, 'max_tickets_per_user' => 500 ) );
$instant = mk_raffle();
$wpdb->insert( $wpdb->prefix . 'raffle_instant_wins', array( 'raffle_id' => $instant, 'ticket_number' => 1, 'prize_name' => 'P' ) );

ok( Raffle_Credit::has_instant_wins( $instant ) && ! Raffle_Credit::has_instant_wins( $plain ), 'instant win competitions detected' );
ok( '' === err( 'stripe', array( $instant => 900 ) ), 'nothing enforced until the operator answers' );
Raffle_Credit::save_methods( array( 'stripe' => 'credit', 'openbank' => 'debit', 'bad' => 'x' ) );
ok( 'credit' === Raffle_Credit::method( 'stripe' ) && '' === Raffle_Credit::method( 'bad' ) && 'debit' === Raffle_Credit::method( 'bacs' ), 'method answers saved' );
ok( '' !== err( 'stripe', array( $instant => 2 ) ), 'no credit for instant wins' );
ok( '' === err( 'openbank', array( $instant => 900 ) ), 'non-credit method unrestricted' );
ok( '' === err( 'stripe', array( $plain => 250 ) ) && '' !== err( 'stripe', array( $plain => 250.01 ) ), 'cap is 250 inclusive' );
ok( '' === err( 'stripe', array() ), 'ordinary products unaffected' );

$o = mk_order( $plain, 100, 'c@example.test', 'stripe' );
ok( 200.0 === Raffle_Credit::spent_on_credit( 0, 'c@example.test' ), 'past credit spend counted' );
ok( '' !== err( 'stripe', array( $plain => 60 ) ) && '' === err( 'stripe', array( $plain => 50 ) ), 'cap includes past spend' );
ok( 0.0 === Raffle_Credit::spent_on_credit( 0, 'other@example.test' ), 'others not counted' );
mk_order( $plain, 100, 'c@example.test', 'bacs' );
ok( 200.0 === Raffle_Credit::spent_on_credit( 0, 'c@example.test' ), 'bank payments not counted' );
add_filter( 'wpraffle_order_uses_credit', '__return_false' );
ok( 0.0 === Raffle_Credit::spent_on_credit( 0, 'c@example.test' ), 'an integration can mark an order as debit' );
remove_all_filters( 'wpraffle_order_uses_credit' );

$pending = mk_order( $instant, 1, 'd@example.test', 'stripe', false );
ok( '' !== Raffle_Credit::order_error( $pending ), 'block checkout order refused' );

wc_load_cart(); WC()->cart->empty_cart();
WC()->cart->add_to_cart( raffle( $instant )->wc_product_id, 1, 0, array(), array( 'raffle_id' => $instant, 'raffle_quantity' => 1, 'raffle_unit_price' => 2 ) );
WC()->cart->calculate_totals();
$g = Raffle_Credit::filter_gateways( array( 'stripe' => 1, 'openbank' => 1, 'bacs' => 1 ) );
ok( array( 'openbank', 'bacs' ) === array_keys( $g ), 'credit method hidden for instant win basket' );
$e = new WP_Error(); Raffle_Credit::validate_classic( array( 'payment_method' => 'stripe', 'billing_email' => 'd@example.test' ), $e );
ok( $e->has_errors(), 'classic checkout refuses it' );

$_GET = array(); wp_set_current_user( 1 ); ob_start(); Raffle_Player_Admin::render(); $html = ob_get_clean();
ok( false !== strpos( $html, 'name="cap"' ), 'admin screen shows credit settings' );
done();
