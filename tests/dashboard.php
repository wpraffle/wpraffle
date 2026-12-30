<?php
defined( 'ABSPATH' ) || exit; // Runs only through tests/run.sh.
require __DIR__ . '/lib.php'; global $wpdb;
add_filter( 'pre_wp_mail', '__return_true' );
Raffle_Setup::run_migrations();
function texts() { return implode( ' | ', array_column( Raffle_Overview::attention(), 'text' ) ); }
function local( $offset ) { return wp_date( 'Y-m-d H:i:s', time() + $offset ); }

ok( array( 'revenue' => 0.0, 'tickets' => 0, 'buyers' => 0 ) === Raffle_Overview::today(), 'quiet day' );
ok( array() === Raffle_Overview::attention(), 'nothing waiting on a fresh site' );
$rid = mk_raffle( array( 'draw_date' => local( 30 * DAY_IN_SECONDS ) ) );
mk_order( $rid, 3 );
ok( array( 'revenue' => 6.0, 'tickets' => 3, 'buyers' => 1 ) === Raffle_Overview::today(), 'today totals' );
mk_raffle( array( 'draw_date' => local( -3600 ) ) );
mk_raffle( array( 'draw_date' => local( 3600 ) ) );
Raffle_Complaints::submit( array( 'name' => 'A', 'email' => 'a@example.test', 'message' => 'x' ) );
Raffle_Audit::log( $rid, 'auto_refund_error', 'x' );
update_option( Raffle_Age::OPTION, '0' );
$t = texts();
ok( false !== strpos( $t, '1 competition is past' ), 'overdue draw' );
ok( false !== strpos( $t, '1 draw is due' ), 'draw due soon' );
ok( false !== strpos( $t, '1 complaint is unresolved' ), 'open complaint' );
ok( false !== strpos( $t, '1 automatic refund failed' ), 'failed refund' );
ok( false !== strpos( $t, 'age check' ), 'age check off' );
ok( 'urgent' === Raffle_Overview::attention()[0]['level'], 'urgent items first' );
wp_set_current_user( 1 ); ob_start(); include RAFFLE_SYSTEM_PATH . 'admin/views/dashboard.php'; $html = ob_get_clean();
foreach ( array( 'kpi-revenue', 'kpi-month-trend', 'chart-sales-trend', 'chart-net-profit', 'table-top-buyers', 'table-recent-txns', 'rs-refresh-dashboard' ) as $id ) {
    if ( false === strpos( $html, 'id="' . $id . '"' ) ) { ok( false, "dashboard keeps $id" ); }
}
ok( false !== strpos( $html, 'Needs your attention' ) && false === strpos( $html, 'style=' ), 'dashboard renders without inline styles' );
done();
