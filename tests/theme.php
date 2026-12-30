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

// 1.5.0 full designs: opt-in, and existing presets are untouched.
ok( 'jackpot' === WPRaffle_Theme_Settings::sanitize_imported_settings( array( 'preset' => 'jackpot' ) )['preset'], 'design preset survives import' );
ok( 'off' === WPRaffle_Theme_Designs::settings( array( 'preset' => 'motor', 'dark_mode' => 'auto' ) )['dark_mode'], 'design turns the day/night switch off' );
ok( 'auto' === WPRaffle_Theme_Designs::settings( array( 'preset' => 'golf', 'dark_mode' => 'auto' ) )['dark_mode'], 'older presets keep day/night' );
update_option( 'wpraffle_theme_settings', array( 'preset' => 'golf' ) );
ok( '' === WPRaffle_Theme_Designs::current() && ! in_array( 'wprt-design', WPRaffle_Theme_Designs::body_class( array() ), true ), 'no design styles on an older preset' );
update_option( 'wpraffle_theme_settings', array( 'preset' => 'jackpot' ) );
ok( false !== strpos( WPRaffle_Theme_Designs::font_css( 'jackpot' ), 'anton-latin-400-normal.woff2' ) && is_file( WPRAFFLE_THEME_DIR . '/assets/fonts/anton-latin-400-normal.woff2' ), 'design fonts ship with the theme' );
foreach ( array_keys( WPRaffle_Theme_Designs::DESIGNS ) as $design ) {
	$files = array( WPRAFFLE_THEME_DIR . '/assets/css/designs/' . $design . '.css' );
	foreach ( WPRaffle_Theme_Designs::DESIGNS[ $design ] as $family ) {
		list( $slug, $weights ) = WPRaffle_Theme_Designs::FONTS[ $family ];
		foreach ( $weights as $weight ) { $files[] = WPRAFFLE_THEME_DIR . "/assets/fonts/$slug-latin-$weight-normal.woff2"; }
	}
	ok( ! array_filter( $files, fn( $f ) => ! is_file( $f ) ) && isset( WPRaffle_Theme_Settings::get_presets()[ $design ], WPRaffle_Theme_Control_Center::starter_sites()[ $design ] ), "$design: stylesheet, fonts, preset and starter are all present" );
}

// Theme details on a competition: cleaned on the way in, saved on the product.
$d = WPRaffle_Theme_Design_Content::clean( array( 'tagline' => 'Full set <script>x</script>', 'specs' => "BHP | 480\nno separator\n | empty\nYear|2024", 'photos' => "https://example.test/a.jpg\njavascript:alert(1)", 'floorplan' => array( 'x' ) ) );
ok( 'Full set' === $d['tagline'] && array( array( 'BHP', '480' ), array( 'Year', '2024' ) ) === $d['specs'], 'theme details: text is sanitised and bad spec lines dropped' );
ok( array( 'https://example.test/a.jpg' ) === $d['photos'] && '' === $d['floorplan'], 'theme details: only web addresses are kept' );
$rid = mk_raffle();
$_POST['wprt_details'] = array( 'present' => '1', 'tagline' => 'Saved' );
do_action( 'wpraffle_admin_raffle_saved', $rid );
ok( 'Saved' !== WPRaffle_Theme_Design_Content::details( wpraffle_get_raffle( $rid ) )['tagline'], 'theme details: ignored without permission' );
wp_set_current_user( $admin );
do_action( 'wpraffle_admin_raffle_saved', $rid );
ok( 'Saved' === WPRaffle_Theme_Design_Content::details( wpraffle_get_raffle( $rid ) )['tagline'], 'theme details: an administrator can save them' );
$c = WPRaffle_Theme_Design_Content::clean( array( 'bonus' => str_repeat( "<b>Cash</b> | Early\n", 12 ), 'story' => "Heading | <script>x</script>Text" ) );
ok( 8 === count( $c['bonus'] ) && false === strpos( wp_json_encode( $c ), '<' ), 'theme details: bonus prizes are capped and stripped of markup' );
ok( 1 === count( $c['story'] ), 'theme details: story sections are kept' );
unset( $_POST['wprt_details'] );

// Control Center: unknown values are dropped, publishing keeps everything else.
update_option( 'wpraffle_theme_settings', array( 'preset' => 'golf', 'accent' => '#2e7d32', 'custom_css' => 'a{}' ) );
$c = WPRaffle_Theme_Preview::clean( array( 'preset' => 'motor', 'accent' => 'red;}', 'heading_font' => 'x";}', 'custom_js' => 'evil()' ) );
ok( 'motor' === $c['preset'] && WPRaffle_Theme_Settings::get_presets()['motor']['colours']['accent'] === $c['accent'] && ! isset( $c['heading_font'] ) && ! isset( $c['custom_js'] ), 'control center: a new theme brings its colours; bad input is dropped' );
WPRaffle_Theme_Customise::publish( array( 'preset' => 'arcade', 'accent' => '#123456' ) );
$o = get_option( 'wpraffle_theme_settings' );
ok( 'arcade' === $o['preset'] && '#123456' === $o['accent'] && '#ff3ea5' === $o['accent_2'] && 'a{}' === $o['custom_css'], 'control center: publish applies choices and keeps other settings' );
delete_option( 'wpraffle_theme_looks' );
WPRaffle_Theme_Customise::save_look( 'Summer <b>sale</b>', array( 'preset' => 'fairway' ) );
$looks = WPRaffle_Theme_Customise::looks(); $look = reset( $looks );
ok( 'Summer sale' === $look['name'] && 'fairway' === $look['state']['preset'] && 'arcade' === get_option( 'wpraffle_theme_settings' )['preset'], 'control center: saving a look does not publish it' );
WPRaffle_Theme_Customise::delete_look( key( $looks ) );
ok( array() === WPRaffle_Theme_Customise::looks(), 'control center: a saved look can be deleted' );

// Quick setup: fills the gaps and leaves what the owner already has.
$own = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'My front', 'post_name' => 'my-front' ) );
update_option( 'show_on_front', 'page' ); update_option( 'page_on_front', $own );
set_theme_mod( 'nav_menu_locations', array() );
WPRaffle_Theme_Control_Center::run_quick_setup( array( 'site_name' => 'Apex <b>Draws</b>', 'preset' => 'motor', 'pages' => '1', 'menu' => '1' ) );
ok( 'Apex Draws' === get_option( 'blogname' ), 'quick setup: the site name is saved as plain text' );
ok( 'motor' === get_option( 'wpraffle_theme_settings' )['preset'], 'quick setup: the chosen look is applied' );
ok( (int) get_option( 'page_on_front' ) === $own, 'quick setup: an existing homepage is kept' );
$p = get_page_by_path( 'complaints' );
ok( $p && false !== strpos( $p->post_content, '[wpraffle_complaint]' ), 'quick setup: the complaints page carries the form' );
$menu = get_nav_menu_locations();
ok( ! empty( $menu['primary'] ), 'quick setup: a menu is assigned when there is none' );
$pages = wp_count_posts( 'page' )->publish;
set_theme_mod( 'nav_menu_locations', array( 'primary' => 999 ) );
WPRaffle_Theme_Control_Center::run_quick_setup( array( 'site_name' => '', 'preset' => 'nonsense', 'pages' => '1', 'menu' => '1' ) );
ok( 'Apex Draws' === get_option( 'blogname' ) && 'motor' === get_option( 'wpraffle_theme_settings' )['preset'], 'quick setup: blank or unknown values change nothing' );
ok( 999 === get_nav_menu_locations()['primary'] && wp_count_posts( 'page' )->publish === $pages, 'quick setup: running it again adds nothing' );
done();
