<?php
defined( 'ABSPATH' ) || exit; // Runs only through tests/run.sh.
require __DIR__ . '/lib.php'; global $wpdb;
add_filter( 'pre_wp_mail', '__return_true' );
function cart( $rid, $qty, $extra = array() ) { $r = raffle( $rid ); return WC()->cart->add_to_cart( $r->wc_product_id, $qty, 0, array(), array_merge( array( 'raffle_id' => $rid, 'raffle_quantity' => $qty, 'raffle_unit_price' => 2, 'u' => uniqid() ), $extra ) ); }
function errs() { $e = new WP_Error(); do_action( 'woocommerce_store_api_cart_errors', $e, WC()->cart ); return $e->get_error_messages(); }
wc_load_cart();
// two lines of the same raffle are added up
$id = mk_raffle( array( 'total_tickets' => 20, 'max_tickets_per_user' => 5 ) ); cart( $id, 3 ); cart( $id, 3 ); WC()->cart->calculate_totals();
ok( array_sum( wp_list_pluck( WC()->cart->get_cart(), 'raffle_quantity' ) ) <= 5, 'cart lines summed against the per-user limit' );
WC()->cart->empty_cart(); wc_clear_notices();
// block checkout: holds stop overselling
$id = mk_raffle(); cart( $id, 3 );
ok( errs() === array(), 'store api: valid cart has no errors' );
$o = wc_create_order(); $o->set_billing_email( 'h@example.test' ); $o->update_meta_data( '_has_raffle_items', 'yes' ); $o->save();
$refused = false; try { do_action( 'woocommerce_store_api_checkout_order_processed', $o ); } catch ( Exception $e ) { $refused = false !== strpos( $e->getMessage(), 'date of birth' ); }
ok( $refused, 'block order without a date of birth refused' );
$o->update_meta_data( '_wc_other/wpraffle/dob', '01/01/1990' );
do_action( 'woocommerce_store_api_checkout_order_processed', $o );
ok( Raffle_Reservations::held_quantity( $id ) === 3, 'checkout holds the tickets' );
ok( errs() === array(), 'own hold does not block the holder' );
ok( Raffle_Reservations::held_quantity( $id, 'someone-else' ) === 3 && Raffle_Reservations::held_quantity( $id ) === 3, 'hold visible to others' );
$wpdb->update( $wpdb->prefix . 'raffle_reservations', array( 'session_id' => 'other' ), array( 'raffle_id' => $id ) );
ok( (bool) preg_grep( '/Only 2 tickets/', errs() ), 'second buyer blocked by the hold' );
ok( raffle( $id )->sold_tickets == 0, 'nothing sold yet' );
WC()->cart->empty_cart();
// cash on delivery
$id = mk_raffle(); $o = mk_order( $id, 2, 'cod@example.test', 'cod' );
ok( cnt( 'raffle_tickets', $id ) === 0, 'cod: no tickets while processing' );
$o->update_status( 'completed' ); ok( cnt( 'raffle_tickets', $id ) === 2, 'cod: tickets once completed' );
// referrals: once per referred email, ever
$id = mk_raffle( array( 'total_tickets' => 50, 'allow_referrals' => 1, 'referral_bonus_entries' => 1 ) );
$code = Raffle_Referrals::get_referral_code( $id, 'ref@example.test' ); mk_order( $id, 1, 'friend@example.test' );
$a = Raffle_Referrals::track_referral( $id, $code, 'friend@example.test' ); delete_transient( 'raffle_ref_' . md5( $id . '_' . $code . '_friend@example.test' ) ); wp_cache_flush();
$b = Raffle_Referrals::track_referral( $id, $code, 'Friend@example.test' );
ok( ! is_wp_error( $a ) && is_wp_error( $b ), 'referral bonus awarded once' );
ok( ! has_action( 'wp_ajax_nopriv_raffle_track_referral' ), 'public referral endpoint gone' );
// free entry instant win plumbing
ok( function_exists( 'wpraffle_skill_answer_error' ), 'skill limit helper loaded' );
$r = (object) array( 'id' => 77, 'qa_max_attempts' => 2 );
wpraffle_skill_answer_error( $r, false, 'x' ); wpraffle_skill_answer_error( $r, false, 'x' );
ok( '' !== wpraffle_skill_answer_error( $r, true, 'x' ), 'attempt limit enforced on paid paths' );
// client ip + csv
ok( wpraffle_ip_in_list( '10.1.2.3', array( '10.0.0.0/8' ) ) && ! wpraffle_ip_in_list( '11.0.0.1', array( '10.0.0.0/8' ) ) && wpraffle_ip_in_list( '2001:db8::1', array( '2001:db8::/32' ) ) && ! wpraffle_ip_in_list( '1.2.3.4', array( '10.0.0.0/x' ) ), 'cidr matching' );
add_filter( 'wpraffle_trusted_proxies', function () { return '10.0.0.0/8'; } );
$_SERVER['REMOTE_ADDR'] = '10.0.0.5'; $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.1.1.1, 8.8.8.8, 10.0.0.9';
ok( wpraffle_get_client_ip() === '8.8.8.8', 'spoofed first XFF hop ignored' );
ok( wpraffle_csv_safe( array( '=cmd()', '-5', 'ok' ) ) === array( "'=cmd()", '-5', 'ok' ), 'csv formulas neutralised' );
// geo: billing country cannot widen access
add_filter( 'pre_http_request', function () { return array( 'body' => 'FR', 'response' => array( 'code' => 200 ) ); } );
$g = (object) array( 'geo_restricted' => 1, 'geo_allowed_countries' => '["GB"]' );
$_POST['billing_country'] = 'GB'; ok( ! Raffle_Geo::check_eligibility( $g ), 'billing country cannot bypass geo block' ); unset( $_POST['billing_country'] );
// GDPR
$id = mk_raffle(); $o = mk_order( $id, 2, 'gone@example.test' );
Raffle_Privacy::erase_data( 'gone@example.test' );
$items = wc_get_order( $o->get_id() )->get_items(); $it = reset( $items );
ok( false === strpos( $it->get_meta( '_raffle_buyer_email' ), 'gone@' ), 'order line meta anonymised' );
ok( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}raffle_audit_log WHERE details LIKE '%gone@example.test%'" ), 'audit log anonymised' );
ok( true === Raffle_Privacy::export_data( 'nobody@example.test' )['done'], 'export completes' );
done();
