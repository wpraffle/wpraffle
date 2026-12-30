<?php
defined( 'ABSPATH' ) || exit; // Runs only through tests/run.sh.
require __DIR__ . '/lib.php';
add_filter( 'pre_wp_mail', '__return_true' );
Raffle_Setup::run_migrations();
$user = get_user_by( 'id', 1 );
wp_set_current_user( 1 );

$id = mk_raffle( array( 'title' => 'Account test', 'total_tickets' => 100, 'max_tickets_per_user' => 100 ) );
mk_order( $id, 3, $user->user_email );
mk_order( $id, 2, $user->user_email );

$woo = new ReflectionClass( 'Raffle_WooCommerce' );
$woo = $woo->newInstanceWithoutConstructor();
foreach ( array( '', 'overview', 'notifications', 'wins', 'my-coupons', 'responsible-gambling', 'data-privacy' ) as $tab ) {
    $_GET['sub'] = $tab;
    ob_start();
    $woo->my_raffles_endpoint_content();
    $html = ob_get_clean();
    ok( false !== strpos( $html, 'class="wpr-acc"' ) && ! preg_match( '/(Warning|Notice|Fatal error):/', $html ), 'account tab renders: ' . ( $tab ? $tab : 'tickets' ) );
    if ( '' === $tab ) {
        ok( 1 === substr_count( $html, 'Account test</strong>' ) && false !== strpos( $html, '5 tickets' ), 'two orders for one competition show as one card' );
        ok( false !== strpos( $html, '1 in 20' ), 'odds use all of the buyer\'s tickets' );
    }
}
done();
