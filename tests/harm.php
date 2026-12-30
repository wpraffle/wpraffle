<?php
defined( 'ABSPATH' ) || exit; // Runs only through tests/run.sh.
require __DIR__ . '/lib.php'; global $wpdb;
add_filter( 'pre_wp_mail', '__return_true' );
Raffle_Setup::run_migrations();
$p = $wpdb->prefix . 'raffle_purchases';
$rid = mk_raffle( array( 'total_tickets' => 1000, 'max_tickets_per_user' => 1000 ) );
function has( $email, $text ) { $f = Raffle_Harm::flags(); return isset( $f[ $email ] ) && false !== strpos( implode( ';', $f[ $email ] ), $text ); }

ok( array() === Raffle_Harm::flags(), 'quiet by default' );
mk_order( $rid, 5, 'calm@example.test' );
ok( ! isset( Raffle_Harm::flags()['calm@example.test'] ), 'ordinary play not flagged' );
mk_order( $rid, 300, 'big@example.test' );
ok( has( 'big@example.test', '28 days' ), 'high spend flagged' );
update_option( Raffle_Harm::OPTION_THRESHOLDS, array( 'day_entries' => 3, 'month_spend' => 500 ) );
foreach ( array( 'bacs', 'cheque', 'cod', 'bacs' ) as $method ) { mk_order( $rid, 1, 'often@example.test', $method ); } // Cash on delivery has no entry until completed.
$wpdb->query( "UPDATE $p SET payment_status = 'completed' WHERE buyer_email = 'often@example.test'" );
ok( has( 'often@example.test', '24 hours' ), 'many purchases in a day flagged' );
ok( has( 'often@example.test', 'payment methods' ), 'changing payment method flagged' );

mk_order( $rid, 10, 'up@example.test' ); $wpdb->query( $wpdb->prepare( "UPDATE $p SET purchase_date = %s WHERE buyer_email = 'up@example.test'", wp_date( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS ) ) );
mk_order( $rid, 60, 'up@example.test' );
ok( has( 'up@example.test', 'three times' ), 'sharp rise flagged' );

$u = wp_create_user( 'hit', 'x-test-only', 'hit@example.test' );
wp_set_current_user( $u ); Raffle_Responsible_Gambling::set_spend_limit( $u, 'month', 5 );
for ( $i = 0; $i < 3; $i++ ) {
    delete_transient( 'wpr_hit_' . md5( 'hit@example.test' ) );
    Raffle_Responsible_Gambling::check_purchase_allowed( $u, 10, 'hit@example.test' );
    Raffle_Responsible_Gambling::check_purchase_allowed( $u, 10, 'hit@example.test' );
}
ok( 3 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}raffle_audit_log WHERE action_type = 'rg_limit_hit'" ), 'limit hits recorded once an hour' );
ok( has( 'hit@example.test', 'limit 3 times' ), 'repeated limit hits flagged' );

$b = wp_create_user( 'back', 'x-test-only', 'back@example.test' );
Raffle_Responsible_Gambling::get_settings( $b );
$wpdb->update( $wpdb->prefix . 'raffle_rg_settings', array( 'self_excluded_until' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ), array( 'user_id' => $b ) );
ok( has( 'back@example.test', 'break' ), 'return from a break flagged' );

Raffle_Harm::mark_checked( 'Big@example.test' );
ok( ! isset( Raffle_Harm::flags()['big@example.test'] ), 'checked players are hidden' );

ok( false !== strpos( do_shortcode( '[wpraffle_support]' ), 'samaritans.org' ), 'support links' );
$wpdb->query( "DELETE FROM {$wpdb->prefix}raffles" );
$one = mk_raffle(); $two = mk_raffle();
ok( null === Raffle_Harm::instant_win_majority(), 'no warning without instant wins' );
$iw = $wpdb->prefix . 'raffle_instant_wins';
$wpdb->insert( $iw, array( 'raffle_id' => $one, 'ticket_number' => 1, 'prize_name' => 'P' ) );
ok( null === Raffle_Harm::instant_win_majority(), 'half is not a majority' );
$wpdb->insert( $iw, array( 'raffle_id' => $two, 'ticket_number' => 1, 'prize_name' => 'P' ) );
ok( array( 2, 2 ) === Raffle_Harm::instant_win_majority(), 'majority warned' );
wp_set_current_user( 1 ); $_GET = array(); ob_start(); Raffle_Player_Admin::render(); $html = ob_get_clean();
ok( false !== strpos( $html, 'Players to check on' ) && false !== strpos( $html, 'up@example.test' ), 'admin screen lists flags' );
done();
