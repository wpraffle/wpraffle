<?php
defined( 'ABSPATH' ) || exit; // Runs only through tests/run.sh.
require __DIR__ . '/lib.php';
$base = getenv( 'WPR_TEST_URL' ); $jar = array();
function req( $url, $args = array() ) { global $jar; $args['cookies'] = $jar; $args['timeout'] = 60; $args['redirection'] = 0; $r = wp_remote_request( $url, $args ); if ( is_wp_error( $r ) ) { echo $r->get_error_message(), "\n"; return array( 'code' => 0, 'body' => '' ); } foreach ( wp_remote_retrieve_cookies( $r ) as $c ) { $jar[ $c->name ] = $c; } return array( 'code' => wp_remote_retrieve_response_code( $r ), 'body' => wp_remote_retrieve_body( $r ), 'r' => $r ); }
$id = (int) get_option( 'test_raffle_id' ); $r = wpraffle_get_raffle( $id ); $url = get_permalink( $r->wc_product_id );
wp_update_post( array( 'ID' => $r->wc_product_id, 'post_status' => 'publish' ) ); update_post_meta( $r->wc_product_id, '_raffle_id', $id ); wp_set_object_terms( $r->wc_product_id, 'raffle', 'product_type' ); $url = get_permalink( $r->wc_product_id );
$page = req( $url ); ok( 200 === $page['code'] && false !== strpos( $page['body'], 'rafflePublic' ), 'product page renders' );
preg_match( '/var rafflePublic = (\{.*?\});/', $page['body'], $m ); $nonce = json_decode( $m[1] ?? '{}' )->nonce ?? '';
$ajax = $base . '/wp-admin/admin-ajax.php';
$x = req( $ajax, array( 'method' => 'POST', 'body' => array( 'action' => 'raffle_add_to_cart', 'nonce' => $nonce, 'raffle_id' => $id, 'quantity' => 2 ) ) );
ok( ! empty( json_decode( $x['body'] )->success ), 'ajax add to cart: ' . substr( $x['body'], 0, 120 ) );
$x = req( $ajax, array( 'method' => 'POST', 'body' => array( 'action' => 'raffle_add_to_cart', 'nonce' => $nonce, 'raffle_id' => $id, 'quantity' => 99 ) ) );
ok( false !== strpos( $x['body'], 'between 1 and 10' ), 'ajax quantity limit' );
$x = req( $ajax, array( 'method' => 'POST', 'body' => array( 'action' => 'raffle_create_order', 'nonce' => $nonce, 'raffle_id' => $id, 'quantity' => 1, 'buyer_name' => 'A B', 'buyer_email' => 'a@example.test' ) ) );
ok( ! empty( json_decode( $x['body'] )->success ), 'ajax modal order: ' . substr( $x['body'], 0, 120 ) );
$cart = req( $base . '/?rest_route=/wc/store/v1/cart' ); $c = json_decode( $cart['body'] );
ok( 200 === $cart['code'] && ! empty( $c->items ) && empty( $c->errors ), 'store api cart readable' );
$place = function ( $dob ) use ( $base, $cart ) { return req( $base . '/?rest_route=/wc/store/v1/checkout', array( 'method' => 'POST', 'headers' => array( 'Nonce' => wp_remote_retrieve_header( $cart['r'], 'nonce' ), 'Content-Type' => 'application/json' ), 'body' => wp_json_encode( array( 'billing_address' => array( 'first_name' => 'A', 'last_name' => 'B', 'address_1' => '1 St', 'city' => 'Leeds', 'postcode' => 'LS1 1AA', 'country' => 'GB', 'email' => 'a@example.test', 'phone' => '0113' ), 'payment_method' => 'bacs', 'additional_fields' => array( 'wpraffle/dob' => $dob ) ) ) ) ); };
ok( ! empty( json_decode( $cart['body'] )->extensions->wpraffle->needs_age ), 'basket asks for a date of birth' );
$kid = $place( gmdate( 'd/m/Y', time() - 16 * YEAR_IN_SECONDS ) );
ok( 400 === $kid['code'] && false !== strpos( $kid['body'], '18 or over' ), 'block checkout refuses under 18s: ' . $kid['code'] );
$none = $place( '' );
ok( 400 === $none['code'], 'block checkout refuses a missing date of birth: ' . $none['code'] );
$co = req( $base . '/?rest_route=/wc/store/v1/checkout', array( 'method' => 'POST', 'headers' => array( 'Nonce' => wp_remote_retrieve_header( $cart['r'], 'nonce' ), 'Content-Type' => 'application/json' ), 'body' => wp_json_encode( array( 'billing_address' => array( 'first_name' => 'A', 'last_name' => 'B', 'address_1' => '1 St', 'city' => 'Leeds', 'postcode' => 'LS1 1AA', 'country' => 'GB', 'email' => 'a@example.test', 'phone' => '0113' ), 'payment_method' => 'bacs', 'additional_fields' => array( 'wpraffle/dob' => '01/01/1990' ) ) ) ) );
ok( 200 === $co['code'], 'block checkout places the order: ' . $co['code'] . ' ' . substr( $co['body'], 0, 160 ) );
global $wpdb; wp_cache_flush();
ok( Raffle_Reservations::held_quantity( $id ) > 0, 'block checkout left a hold' );
// a basket with no competition entries is never asked for a date of birth
$mug = new WC_Product_Simple(); $mug->set_name( 'Mug' ); $mug->set_regular_price( '5' ); $mug->set_status( 'publish' ); $mug->save();
$jar = array(); $start = req( $base . '/?rest_route=/wc/store/v1/cart' );
$head = array( 'Nonce' => wp_remote_retrieve_header( $start['r'], 'nonce' ), 'Content-Type' => 'application/json' );
req( $base . '/?rest_route=/wc/store/v1/cart/add-item', array( 'method' => 'POST', 'headers' => $head, 'body' => wp_json_encode( array( 'id' => $mug->get_id(), 'quantity' => 1 ) ) ) );
$plain = json_decode( req( $base . '/?rest_route=/wc/store/v1/cart' )['body'] );
ok( 1 === count( $plain->items ) && empty( $plain->extensions->wpraffle->needs_age ), 'ordinary basket does not ask for a date of birth' );
$done = req( $base . '/?rest_route=/wc/store/v1/checkout', array( 'method' => 'POST', 'headers' => $head, 'body' => wp_json_encode( array( 'billing_address' => array( 'first_name' => 'C', 'last_name' => 'D', 'address_1' => '1 St', 'city' => 'Leeds', 'postcode' => 'LS1 1AA', 'country' => 'GB', 'email' => 'c@example.test', 'phone' => '0113' ), 'payment_method' => 'bacs' ) ) ) );
ok( 200 === $done['code'], 'ordinary order places without one: ' . $done['code'] . ' ' . substr( $done['body'], 0, 160 ) );
// admin screens
$jar = array(); req( $base . '/wp-login.php' );
$jar['wordpress_test_cookie'] = new WP_Http_Cookie( array( 'name' => 'wordpress_test_cookie', 'value' => 'WP Cookie check' ) );
$l = req( $base . '/wp-login.php', array( 'method' => 'POST', 'body' => array( 'log' => get_userdata( 1 )->user_login, 'pwd' => 'test-only-pass', 'testcookie' => 1 ) ) );
ok( 302 === $l['code'], 'admin login' );
foreach ( array( 'raffle-list', 'wpraffle-players', 'raffle-list&action=view&id=' . $id, 'raffle-list&action=edit&id=' . $id, 'wpraffle-settings&tab=advanced', 'wpraffle-settings&tab=general', 'wpraffle-settings&tab=updates' ) as $p ) {
    $a = req( $base . '/wp-admin/admin.php?page=' . $p );
    ok( 200 === $a['code'] && false === strpos( $a['body'], 'critical error' ) && false !== strpos( $a['body'], '</html>' ), "admin $p (" . $a['code'] . ')' );
}
$d = req( $base . '/wp-admin/admin.php?page=raffle-list&action=delete&id=' . $id . '&_wpnonce=bad' ); ok( false !== strpos( $d['body'], 'Security error' ) && wpraffle_get_raffle( $id ), 'delete needs the id-scoped nonce' );
// GDPR emailed link
$t = 'tok123'; set_transient( 'wpraffle_del_1', array( 'token' => wp_hash( $t ), 'email' => 'a@example.test', 'created' => time() ), 3600 );
$g = req( $base . "/?raffle_confirm_delete=1&uid=1&token=$t" ); ok( false !== strpos( $g['body'], '<form method="post">' ), 'deletion link shows confirmation' );
preg_match( '/name="_wpnonce" value="([^"]+)"/', $g['body'], $n );
$g = req( $base . "/?raffle_confirm_delete=1&uid=1&token=$t", array( 'method' => 'POST', 'body' => array( 'token' => $t, '_wpnonce' => $n[1] ?? '' ) ) ); ok( false !== strpos( $g['body'], 'anonymised' ), 'confirming erases' );
// complaints form, as a logged-out visitor
wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'complain', 'post_title' => 'Complain', 'post_content' => '[wpraffle_complaint]' ) );
$page = wp_remote_get( $base . '/?pagename=complain' );
preg_match( '/name="_wpnonce" value="([a-f0-9]+)"/', wp_remote_retrieve_body( $page ), $m );
$post = wp_remote_post( $base . '/wp-admin/admin-post.php', array( 'redirection' => 0, 'headers' => array( 'Referer' => $base . '/?pagename=complain' ), 'body' => array( 'action' => 'wpraffle_complaint', '_wpnonce' => $m[1] ?? '', 'name' => "O'Brien", 'email' => 'ob@example.test', 'message' => 'Hello' ) ) );
ok( false !== strpos( (string) wp_remote_retrieve_header( $post, 'location' ), 'wpr_complaint=C-' ), 'visitor can send a complaint' );
ok( "O'Brien" === $wpdb->get_var( "SELECT name FROM {$wpdb->prefix}raffle_complaints ORDER BY id DESC LIMIT 1" ), 'saved without added slashes' );
done();
