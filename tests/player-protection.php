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

// breaks, suspensions and closure
$s = member( 's@example.test' );
$wpdb->delete( $t, array( 'user_id' => $s ) );
$until = function ( $days ) { return gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ); };
ok( true === $rg::self_exclude( $s, $until( 180 ) ) && ! allowed( $s, 0, 's@example.test' ), 'suspension saved even without an earlier settings row' );
$before = row( $s )->self_excluded_until;
$rg::self_exclude( $s, $until( 7 ) );
ok( row( $s )->self_excluded_until === $before, 'a suspension cannot be shortened' );
$told = array(); add_action( 'wpraffle_player_suspended', function ( $emails ) use ( &$told ) { $told = $emails; } );
$rg::close_account( $s );
ok( row( $s )->self_excluded_until === $rg::CLOSED_UNTIL && array( 's@example.test' ) === $told, 'account closed and integrations told' );
$rg::self_exclude( $s, $until( 30 ) );
ok( row( $s )->self_excluded_until === $rg::CLOSED_UNTIL, 'closure cannot be undone' );
$r = $rg::check_purchase_allowed( $s, 0, 's@example.test' );
ok( is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'closed' ), 'closed account told why' );

// no marketing
$sent = array(); remove_all_filters( 'pre_wp_mail' );
add_filter( 'pre_wp_mail', function ( $x, $a ) use ( &$sent ) { $sent[] = is_array( $a['to'] ) ? implode( ',', $a['to'] ) : $a['to']; return true; }, 10, 2 );
$launch = raffle( $id );
Raffle_Email::send_raffle_started( 's@example.test', 'S', $launch ); Raffle_Email::send_draw_reminder( 's@example.test', 'S', $launch );
ok( $rg::marketing_blocked( 's@example.test' ) && ! in_array( 's@example.test', $sent, true ), 'no launch or reminder emails after closure' );
Raffle_Email::send_raffle_started( 'ok@example.test', 'O', $launch );
ok( in_array( 'ok@example.test', $sent, true ), 'other people still get launch emails' );

// operator locks
$l = member( 'l@example.test' );
$wpdb->delete( $t, array( 'user_id' => $l ) );
wp_set_current_user( 1 );
ok( is_wp_error( Raffle_Player_Admin::apply( 'l@example.test', '', false ) ), 'lock needs a reason' );
ok( true === Raffle_Player_Admin::apply( 'l@example.test', 'Checking', false ) && ! allowed( $l, 0, 'l@example.test' ), 'admin lock enforced' );
$_GET = array(); ob_start(); Raffle_Player_Admin::render(); $html = ob_get_clean();
ok( false !== strpos( $html, 'l@example.test' ) && false !== strpos( $html, 'Closed' ), 'admin screen lists players' );
Raffle_Player_Admin::apply( (string) $l, '', true );
ok( allowed( $l, 0, 'l@example.test' ), 'admin unlock' );

// age check
$a = member( 'age@example.test' );
$years = function ( $y, $days = 0 ) { return ( new DateTimeImmutable( current_time( 'Y-m-d' ) ) )->modify( "-$y years" )->modify( "+$days days" )->format( 'd/m/Y' ); };
ok( is_wp_error( Raffle_Age::check( 0, 'x@example.test', '' ) ) && is_wp_error( Raffle_Age::check( 0, 'x@example.test', '31/02/1990' ) ), 'missing and impossible dates refused' );
ok( is_wp_error( Raffle_Age::check( 0, 'x@example.test', $years( 18, 1 ) ) ), 'one day short of 18 refused' );
ok( true === Raffle_Age::check( 0, 'x@example.test', $years( 18 ) ), '18th birthday accepted' );
ok( is_wp_error( Raffle_Age::check( $a, 'age@example.test', $years( 15 ) ) ), 'under age member refused' );
ok( is_wp_error( Raffle_Age::check( $a, 'age@example.test', $years( 40 ) ) ), 'cannot retry with a different date' );
$b = member( 'adult@example.test' ); Raffle_Age::check( $b, 'adult@example.test', $years( 30 ) );
ok( Raffle_Age::on_file( $b ) && true === Raffle_Age::check( $b, 'adult@example.test', '' ), 'asked only once' );
add_filter( 'wpraffle_age_verification', function () { return new WP_Error( 'id', 'ID check failed' ); } );
ok( is_wp_error( Raffle_Age::check( $b, 'adult@example.test', '' ) ), 'an ID provider can refuse' );
remove_all_filters( 'wpraffle_age_verification' );
wc_load_cart(); WC()->cart->empty_cart(); wp_set_current_user( 0 );
WC()->cart->add_to_cart( raffle( $id )->wc_product_id, 1, 0, array(), array( 'raffle_id' => $id, 'raffle_quantity' => 1, 'raffle_unit_price' => 2 ) );
wc_clear_notices(); $_POST = array( 'billing_email' => 'x@example.test' ); Raffle_Age::validate_classic();
ok( wc_notice_count( 'error' ) === 1, 'classic checkout requires a date of birth' );
wc_clear_notices(); $_POST['wpraffle_dob'] = '1990-01-01'; Raffle_Age::validate_classic();
ok( wc_notice_count( 'error' ) === 0, 'classic checkout accepts an adult' );
update_option( Raffle_Age::OPTION, '0' );
ok( true === Raffle_Age::check( 0, 'x@example.test', '' ), 'operator can switch the check off' );
update_option( Raffle_Age::OPTION, '1' ); wp_set_current_user( 0 ); WC()->cart->empty_cart();
WC()->cart->add_to_cart( raffle( mk_raffle() )->wc_product_id );
$e = new WP_Error(); do_action( 'woocommerce_store_api_cart_errors', $e, WC()->cart );
ok( (bool) preg_grep( '/enter from the competition page/', $e->get_error_messages() ), 'competition product without an entry cannot be bought' );
$mug = new WC_Product_Simple(); $mug->set_name( 'Mug' ); $mug->set_regular_price( '5' ); $mug->set_status( 'publish' ); $mug->save();
WC()->cart->empty_cart(); WC()->cart->add_to_cart( $mug->get_id() );
$e = new WP_Error(); do_action( 'woocommerce_store_api_cart_errors', $e, WC()->cart );
ok( ! $e->has_errors(), 'ordinary products unaffected' );
done();
