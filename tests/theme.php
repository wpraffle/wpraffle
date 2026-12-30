<?php
defined( 'ABSPATH' ) || exit; // Runs only through tests/run.sh.
require __DIR__ . '/lib.php';
$admin = 1; wp_set_current_user( $admin );
$cls = WPRaffle_Theme_Settings::instance();

// Migration: legacy keys copied, current keys untouched.
delete_option( 'wpraffle_theme_migrated_diamond_mods_v2' );
set_theme_mod( 'wpr_hero_eyebrow', 'Keep me' );
set_theme_mod( 'diamond_hero_eyebrow', 'Old eyebrow' );
set_theme_mod( 'diamond_hero_lead', 'Recovered lead' );
wpraffle_theme_migrate_settings();
ok( get_theme_mod( 'wpr_hero_eyebrow' ) === 'Keep me', 'migration keeps wpr_ values' );
ok( get_theme_mod( 'wpr_hero_lead' ) === 'Recovered lead', 'migration recovers diamond_ values' );

// Content tab saves.
$save = new ReflectionMethod( $cls, 'save_content_tab' ); $save->setAccessible( true );
$_POST['wpr_settings'] = array( 'wpr_hero_title' => 'Win <span class="accent">big</span><script>x</script>', 'wpr_hero_lead' => 'New lead', 'wpr_page_winners' => '7' );
$save->invoke( $cls );
ok( get_theme_mod( 'wpr_hero_lead' ) === 'New lead', 'content tab saves text' );
ok( get_theme_mod( 'wpr_hero_title' ) === 'Win <span class="accent">big</span>x', 'hero title keeps accent span, drops script' );
ok( (int) get_theme_mod( 'wpr_page_winners' ) === 7, 'page assignment saves' );

// Code fields.
$code = new ReflectionMethod( $cls, 'save_custom_code_tab' ); $code->setAccessible( true );
$js = "if (a<b) {\n  go('</script>');\n}";
$_POST['wpr_settings'] = array( 'custom_js' => $js, 'custom_css' => "a{}\nb{}" );
$r = $code->invoke( $cls, array() );
ok( $r['custom_js'] === $js, 'custom JS survives save' );
$in = WPRaffle_Theme_Settings::sanitize_imported_settings( array( 'custom_js' => $js, 'custom_css' => "a{}\nb{}" ) );
ok( $in['custom_js'] === $js && $in['custom_css'] === "a{}\nb{}", 'import keeps code line breaks' );
wp_set_current_user( 0 );
$in = WPRaffle_Theme_Settings::sanitize_imported_settings( array( 'custom_js' => 'evil()' ) );
ok( $in['custom_js'] !== 'evil()', 'no unfiltered_html, no JS import' );

// Integrity attributes.
do_action( 'wp_enqueue_scripts' );
ob_start(); wp_print_styles(); wp_print_scripts(); wp_print_footer_scripts(); $h = ob_get_clean();
preg_match_all( '#<(?:script|link)\b[^>]*cdn\.jsdelivr\.net[^>]*>#', $h, $m );
$without = array_filter( $m[0], fn( $t ) => false === strpos( $t, 'integrity=' ) && false === strpos( $t, 'dns-prefetch' ) && false === strpos( $t, 'preconnect' ) );
ok( count( $m[0] ) >= 2 && ! $without, 'CDN tags carry integrity: ' . count( $m[0] ) . ' ' . implode( ' ', $without ) );
done();
