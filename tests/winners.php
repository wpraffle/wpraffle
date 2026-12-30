<?php
defined( 'ABSPATH' ) || exit; // Runs only through tests/run.sh.
require __DIR__ . '/lib.php';
global $wpdb;
add_filter( 'pre_wp_mail', '__return_true' );
Raffle_Setup::run_migrations();

$id = mk_raffle( array( 'title' => 'Gallery test', 'total_tickets' => 50, 'max_tickets_per_user' => 50 ) );
mk_order( $id, 3, 'gallery@example.test' );
$tickets = $wpdb->get_results( "SELECT id, purchase_id FROM {$wpdb->prefix}raffle_tickets WHERE raffle_id = {$id}" );
$wpdb->update( $wpdb->prefix . 'raffle_purchases', array( 'buyer_name' => 'Jordan Sample' ), array( 'id' => $tickets[0]->purchase_id ) );
$wpdb->update( $wpdb->prefix . 'raffles', array( 'winner_ticket_id' => $tickets[0]->id, 'status' => 'finished' ), array( 'id' => $id ) );
$wpdb->insert( $wpdb->prefix . 'raffle_prizes', array( 'raffle_id' => $id, 'position' => 2, 'prize_name' => 'Runner up prize', 'winner_ticket_id' => $tickets[1]->id ) );
Raffle_Featured_Winners::save( $id, array( 'winner_name' => '', 'testimonial' => 'Still cannot believe it' ) );

$html = do_shortcode( '[wpraffle_winners]' );
ok( 2 === substr_count( $html, 'class="wpr-winner"' ), 'main and additional prize winners are listed' );
ok( 1 === substr_count( $html, 'Still cannot believe it' ), 'the featured quote appears on the main winner only' );
ok( false !== strpos( $html, 'Jordan Sample' ), 'full name shows when publishing is on' );
ok( false !== strpos( do_shortcode( '[wpraffle_winners per_page="1"]' ), 'Page 1 of 2' ), 'long lists are paged' );

update_option( 'wpraffle_general_settings', array( 'publish_winner_full_name' => 0 ) );
$html = do_shortcode( '[wpraffle_winners]' ) . do_shortcode( '[raffle_entry_list]' );
ok( false === strpos( $html, 'Sample' ), 'gallery and entry list hide full names when publishing is off' );
done();
