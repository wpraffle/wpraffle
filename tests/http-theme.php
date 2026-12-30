<?php
defined( 'ABSPATH' ) || exit; // Runs only through tests/run.sh.
require __DIR__ . '/lib.php';
$base = getenv( 'WPR_TEST_URL' ); $jar = array();
function req( $url, $args = array() ) { global $jar; $args['cookies'] = $jar; $args['timeout'] = 60; $args['redirection'] = 0; $r = wp_remote_request( $url, $args ); if ( is_wp_error( $r ) ) { echo $r->get_error_message(), "\n"; return array( 'code' => 0, 'body' => '' ); } foreach ( wp_remote_retrieve_cookies( $r ) as $c ) { $jar[ $c->name ] = $c; } return array( 'code' => wp_remote_retrieve_response_code( $r ), 'body' => wp_remote_retrieve_body( $r ), 'r' => $r ); }
// admin screens
$jar = array(); req( $base . '/wp-login.php' );
$jar['wordpress_test_cookie'] = new WP_Http_Cookie( array( 'name' => 'wordpress_test_cookie', 'value' => 'WP Cookie check' ) );
$l = req( $base . '/wp-login.php', array( 'method' => 'POST', 'body' => array( 'log' => get_userdata( 1 )->user_login, 'pwd' => 'test-only-pass', 'testcookie' => 1 ) ) );
ok( 302 === $l['code'], 'admin login' );
$id = (int) get_option( 'test_raffle_id' ); $r = wpraffle_get_raffle( $id );
ok( 'wpraffle-theme' === get_template(), 'theme active' );
$urls = array( $base . '/', get_permalink( $r->wc_product_id ), $base . '/?s=a' );
foreach ( $urls as $u ) { $a = req( $u ); ok( in_array( $a['code'], array( 200, 301 ), true ) && ( 301 === $a['code'] || ( false !== strpos( $a['body'], '</html>' ) && false === strpos( $a['body'], 'critical error' ) ) ), "front $u " . $a['code'] ); }
$screens = array( 'themes.php?page=wpraffle-theme-settings' );
foreach ( array( 'content', 'advanced', 'custom-code', 'enhancements', 'login' ) as $t ) { $screens[] = 'themes.php?page=wpraffle-theme-settings&tab=' . $t; }
global $menu; 
foreach ( $screens as $p ) { $a = req( $base . '/wp-admin/' . $p ); ok( 200 === $a['code'] && false === strpos( $a['body'], 'critical error' ) && false !== strpos( $a['body'], '</html>' ), "admin $p " . $a['code'] ); }
done();
