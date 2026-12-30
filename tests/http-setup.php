<?php
defined( 'ABSPATH' ) || exit; // Runs only through tests/run.sh.
require __DIR__ . '/lib.php'; global $wpdb;
$id = mk_raffle( array( 'total_tickets' => 50, 'max_tickets_per_user' => 10, 'title' => 'Smoke' ) );
update_option( 'test_raffle_id', $id );
wp_set_password( 'test-only-pass', 1 );
WC_Install::create_pages(); update_option( 'woocommerce_bacs_settings', array( 'enabled' => 'yes', 'title' => 'Bank' ) );
