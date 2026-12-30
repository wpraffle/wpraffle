<?php
defined( 'ABSPATH' ) || exit; // Runs only through tests/run.sh.
require __DIR__ . '/lib.php'; global $wpdb;
$mail = array();
add_filter( 'pre_wp_mail', function ( $x, $a ) use ( &$mail ) { $mail[] = $a; return true; }, 10, 2 );
Raffle_Setup::run_migrations();
$t = $wpdb->prefix . 'raffle_complaints';
ok( $wpdb->get_var( "SHOW TABLES LIKE '$t'" ) === $t, 'table created' );
ok( is_wp_error( Raffle_Complaints::submit( array( 'name' => 'A', 'email' => 'bad', 'message' => 'x' ) ) ), 'bad email refused' );
$ref = Raffle_Complaints::submit( array( 'name' => 'Al', 'email' => 'al@example.test', 'message' => '<script>x</script>No ticket BUY-SPAM', 'competition' => 'Car' ) );
ok( is_string( $ref ) && preg_match( '/^C-\d{5}$/', $ref ), 'complaint recorded with a reference' );
ok( 2 === count( $mail ) && 'al@example.test' === $mail[0]['to'] && false === strpos( $mail[0]['message'], 'SPAM' ), 'acknowledgement repeats nothing the visitor typed' );
$id = (int) $wpdb->get_var( "SELECT id FROM $t" );
$mail = array();
Raffle_Complaints::update( $id, 'progress', '' );
ok( ! $mail, 'status change alone sends nothing' );
Raffle_Complaints::update( $id, 'resolved', 'Sorted, sorry.' );
ok( 1 === count( $mail ) && false !== strpos( $mail[0]['message'], 'Sorted' ), 'reply emailed' );
Raffle_Complaints::update( $id, 'resolved', 'Sorted, sorry.' );
ok( 1 === count( $mail ), 'same reply not sent twice' );
ok( ! Raffle_Complaints::update( $id, 'deleted', '' ), 'unknown status refused' );
wp_set_current_user( 1 ); ob_start(); Raffle_Complaints::render(); $html = ob_get_clean();
ok( false !== strpos( $html, $ref ) && false === strpos( $html, '<script>x' ), 'admin log shows it, without markup' );
$_GET = array(); ok( false !== strpos( do_shortcode( '[wpraffle_complaint]' ), 'name="message"' ), 'form renders' );
$_GET = array( 'wpr_complaint' => $ref ); ok( false !== strpos( do_shortcode( '[wpraffle_complaint]' ), $ref ), 'confirmation shows reference' );
ok( 1 === count( Raffle_Complaints::export( 'al@example.test' )['data'] ), 'exported' );
$r = Raffle_Complaints::erase( 'al@example.test' );
ok( $r['items_removed'] && ! $r['items_retained'], 'resolved complaint anonymised' );
done();
