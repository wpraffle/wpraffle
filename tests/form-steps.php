<?php
defined( 'ABSPATH' ) || exit; // Runs only through tests/run.sh.
require __DIR__ . '/lib.php';
// The step layer finds fields by name: catch a rename in the form.
$view = file_get_contents( RAFFLE_SYSTEM_PATH . 'admin/views/raffle-form.php' );
$js   = file_get_contents( RAFFLE_SYSTEM_PATH . 'assets/js/form-steps.js' );
preg_match( '/var rows = \{(.*?)\};/s', $js, $block );
preg_match_all( '/"([a-z_]+)"/', $block[1] ?? '', $m );
$missing = array_filter( $m[1], static function ( $name ) use ( $view ) { return false === strpos( $view, 'name="' . $name . '"' ); } );
ok( count( $m[1] ) > 10 && ! $missing, 'every field the steps move exists in the form ' . implode( ',', $missing ) );
done();
