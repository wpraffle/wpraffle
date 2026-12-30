<?php
defined( 'ABSPATH' ) || exit; // Runs only through tests/run.sh.
require __DIR__ . '/lib.php'; global $wpdb;
add_filter( 'pre_wp_mail', '__return_true' );
$t = $wpdb->prefix . 'raffle_rg_settings';
$rg = 'Raffle_Responsible_Gambling';
function allowed( $uid, $amount, $email ) { return true === Raffle_Responsible_Gambling::check_purchase_allowed( $uid, $amount, $email ); }
function row( $uid ) { return Raffle_Responsible_Gambling::get_settings( $uid ); }
function member( $email ) { $id = wp_create_user( md5( $email ), 'x-test-only', $email ); wp_set_current_user( $id ); Raffle_Setup::run_migrations(); row( $id ); return $id; }

// upgrade: old zeroes become "no limit"
Raffle_Setup::run_migrations();
delete_option( 'raffle_system_db_migrated_v18' );
$wpdb->query( "ALTER TABLE $t MODIFY spend_limit_amount decimal(10,2) NOT NULL DEFAULT 0" );
$wpdb->insert( $t, array( 'user_id' => 999, 'buyer_email' => 'old@example.test', 'spend_limit_amount' => 0 ) );
ok( allowed( 999, 5, 'old@example.test' ), 'upgrade: an old zero is not read as a zero limit' );
ok( null === $wpdb->get_var( "SELECT spend_limit_amount FROM $t WHERE user_id = 999" ), 'upgrade: old zero stored as NULL' );

$u = member( 'm@example.test' );
ok( allowed( $u, 500, 'm@example.test' ), 'no limit by default' );
$rg::set_spend_limit( $u, 'month', 0 );
ok( ! allowed( $u, 1, 'm@example.test' ), 'zero limit blocks paid entries' );
ok( allowed( $u, 0, 'm@example.test' ), 'zero limit still allows free entry' );
$rg::set_spend_limit( $u, 'month', 50 );
ok( '0.00' === row( $u )->spend_limit_amount && row( $u )->cool_off_change_until, 'raising a limit waits' );
$wpdb->update( $t, array( 'cool_off_change_until' => '2020-01-01 00:00:00' ), array( 'user_id' => $u ) );
ok( allowed( $u, 50, 'm@example.test' ) && '50.00' === row( $u )->spend_limit_amount, 'raise applies after 24 hours' );
$rg::set_spend_limit( $u, 'day', 50 );
ok( 'month' === row( $u )->spend_limit_period, 'a shorter window is looser, so it waits' );
$rg::set_spend_limit( $u, 'month', null );
ok( '50.00' === row( $u )->spend_limit_amount && ! allowed( $u, 60, 'm@example.test' ), 'removing a limit waits' );
$wpdb->update( $t, array( 'cool_off_change_until' => '2020-01-01 00:00:00' ), array( 'user_id' => $u ) );
ok( allowed( $u, 500, 'm@example.test' ) && null === row( $u )->spend_limit_amount, 'removal applies after 24 hours' );
$rg::set_spend_limit( $u, 'day', 20 ); $rg::set_spend_limit( $u, 'month', 20 );
ok( 'month' === row( $u )->spend_limit_period, 'a longer window applies at once' );
ok( is_wp_error( $rg::set_spend_limit( $u, 'month', -1 ) ), 'negative limit refused' );

// matching the person, not just the form they filled in
ok( ! allowed( $u, 30, 'other@example.test' ), 'logged in with another email: limit still applies' );
ok( ! allowed( 0, 30, 'm@example.test' ), 'logged out with member email: limit still applies' );
$id = mk_raffle( array( 'total_tickets' => 50, 'max_tickets_per_user' => 20 ) ); mk_order( $id, 8, 'm@example.test' );
ok( ! allowed( $u, 5, 'm@example.test' ) && allowed( $u, 4, 'm@example.test' ), 'past spend counts towards the limit' );
$rg::self_exclude( $u, gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS ) );
wp_set_current_user( 0 );
ok( ! allowed( 0, 0, 'M@Example.test' ), 'excluded member cannot enter as a guest' );
ok( ! allowed( $u, 0, 'other@example.test' ), 'excluded member cannot enter under another email' );
ok( allowed( 0, 5, 'stranger@example.test' ), 'other people are unaffected' );
$rg::self_exclude_guest( 'g@example.test', gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS * 2 ) );
ok( ! allowed( 0, 1, 'g@example.test' ), 'guest exclusion enforced' );

// the basket total counts, not each raffle on its own
$v = member( 'b@example.test' ); $rg::set_spend_limit( $v, 'month', 10 );
wc_load_cart(); WC()->cart->empty_cart();
foreach ( array( mk_raffle( array( 'total_tickets' => 20 ) ), mk_raffle( array( 'total_tickets' => 20 ) ) ) as $rid ) {
    WC()->cart->add_to_cart( raffle( $rid )->wc_product_id, 1, 0, array(), array( 'raffle_id' => $rid, 'raffle_quantity' => 3, 'raffle_unit_price' => 2, 'buyer_email' => 'b@example.test' ) );
}
$e = new WP_Error(); do_action( 'woocommerce_store_api_cart_errors', $e, WC()->cart );
ok( (bool) preg_grep( '/spending limit/', $e->get_error_messages() ), 'two raffles over the limit together are blocked' );

// registration and the offer after a first entry
$_POST['wpraffle_spend_limit'] = '25';
$n = wc_create_new_customer( 'n@example.test', 'newbie', 'x-test-only-pass' );
ok( ! is_wp_error( $n ) && '25.00' === row( $n )->spend_limit_amount, 'limit set at registration' );
unset( $_POST['wpraffle_spend_limit'] );
$f = member( 'f@example.test' ); $o = mk_order( $id, 1, 'f@example.test' );
$offer = function () use ( $o ) { ob_start(); ( new Raffle_Account() )->offer_limit( $o->get_id() ); return ob_get_clean(); };
ok( false !== strpos( $offer(), 'Set a limit' ), 'limit offered after first entry' );
$rg::set_spend_limit( $f, 'month', null );
ok( '' === $offer(), 'not offered again once chosen' );
done();
