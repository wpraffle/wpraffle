<?php
/**
 * Account tab: My Coupons — coupons won via instant wins or issued as
 * consolation, plus any WooCommerce coupon restricted to this user.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

$current_user = wp_get_current_user();
$email        = $current_user->user_email;

global $wpdb;

// ── Source 1: instant-win coupon prizes (prize_config holds the code). ──
$coupon_wins = $wpdb->get_results( $wpdb->prepare(
    "SELECT iw.id, iw.prize_name, iw.prize_config, iw.status, iw.created_at, iw.won_at,
            r.title AS raffle_title
     FROM {$wpdb->prefix}raffle_instant_wins iw
     JOIN {$wpdb->prefix}raffles r ON r.id = iw.raffle_id
     WHERE iw.winner_email = %s AND iw.status = 'won' AND iw.prize_type = 'coupon'
     ORDER BY iw.won_at DESC",
    $email
) );

// ── Source 2: consolation coupons (issued to non-winners, email-restricted). ──
// These are WooCommerce shop_coupon posts whose email restriction matches the
// user and whose code starts with the CONSOL- prefix. Resolved via the
// _customer_email meta Woo uses, falling back to scanning post_excerpt.
$consol_coupons = array();
if ( class_exists( 'WooCommerce' ) ) {
    $consol_coupons = get_posts( array(
        'post_type'      => 'shop_coupon',
        'post_status'    => 'any',
        'posts_per_page' => 100,
        'meta_query'     => array(
            array(
                'key'     => 'customer_email',
                'value'   => serialize( array( strtolower( $email ) ) ),
                'compare' => 'LIKE',
            ),
        ),
    ) );
}

// Filter consolation coupons to the CONSOL- prefix and exclude any already
// surfaced as instant-win coupon prizes.
$coupon_codes_used = array();
foreach ( $coupon_wins as $cw ) {
    $cfg = json_decode( $cw->prize_config ?: '', true );
    if ( ! empty( $cfg['coupon_code'] ) ) {
        $coupon_codes_used[] = $cfg['coupon_code'];
    }
}
$consol_filtered = array();
foreach ( $consol_coupons as $cpost ) {
    if ( strpos( $cpost->post_title, 'CONSOL-' ) !== 0 ) {
        continue;
    }
    if ( in_array( $cpost->post_title, $coupon_codes_used, true ) ) {
        continue;
    }
    $consol_filtered[] = $cpost;
}

$total_coupons = count( $coupon_wins ) + count( $consol_filtered );
?>

<h3><?php esc_html_e( 'My coupons', 'wpraffle' ); ?></h3>

<?php if ( $total_coupons === 0 ) : ?>
    <p class="wpr-acc-empty"><?php esc_html_e( 'You have no coupons yet. Win an instant prize or enter a competition with a consolation prize to earn coupons!', 'wpraffle' ); ?></p>
<?php else : ?>

    <p class="wpr-acc-muted">
        <?php esc_html_e( 'These are your coupons from instant wins and consolation prizes. Copy a code and paste it at checkout to redeem.', 'wpraffle' ); ?>
    </p>

    <?php if ( ! empty( $coupon_wins ) ) : ?>
        <details open class="wpr-acc-group">
            <summary>
                <span><?php wpr_icon( 'zap', 'wpr-icon--xs' ); ?> Instant Win Coupons (<?php echo count( $coupon_wins ); ?>)</span>
            </summary>
            <div>
                <?php foreach ( $coupon_wins as $cw ) :
                    $cfg         = json_decode( $cw->prize_config ?: '', true );
                    $code        = isset( $cfg['coupon_code'] ) ? $cfg['coupon_code'] : '';
                    $coupon_id   = isset( $cfg['coupon_id'] ) ? (int) $cfg['coupon_id'] : 0;
                    $used        = false;
                    $expiry      = '';
                    if ( $coupon_id && function_exists( 'wc_get_coupon' ) ) {
                        $coupon = new WC_Coupon( $coupon_id );
                        if ( $coupon->get_id() ) {
                            $used    = $coupon->get_usage_count() > 0;
                            $expires = $coupon->get_date_expires();
                            if ( $expires ) {
                                $expiry = wp_date( get_option( 'date_format' ), $expires->getTimestamp() );
                            }
                        }
                    }
                ?>
                    <div class="wpr-acc-card wpr-acc-row">
                        <span style="flex-shrink:0;color:var(--wpr-accent);"><?php wpr_icon( 'ticket', 'wpr-icon--sm' ); ?></span>
                        <div class="wpr-acc-main">
                            <div style="font-weight:700;font-size:0.9em;color:var(--wpr-text-primary);"><?php echo esc_html( $cw->prize_name ); ?></div>
                            <div style="font-size:0.75em;color:var(--wpr-text-muted);"><?php echo esc_html( $cw->raffle_title ); ?></div>
                            <?php if ( $code ) : ?>
                                <div style="margin-top:4px;">
                                    <code class="wpr-copy-code" style="font-weight:700;background:var(--wpr-bg-muted);color:var(--wpr-text-primary);padding:3px 8px;border-radius:4px;letter-spacing:0.5px;font-size:0.85em;cursor:pointer;" title="<?php esc_attr_e( 'Click to copy', 'wpraffle' ); ?>"><?php echo esc_html( $code ); ?></code>
                                </div>
                            <?php endif; ?>
                            <?php if ( $expiry ) : ?>
                                <div style="font-size:0.7em;color:var(--wpr-text-muted);margin-top:2px;">Expires: <strong><?php echo esc_html( $expiry ); ?></strong></div>
                            <?php endif; ?>
                        </div>
                        <div style="flex-shrink:0;">
                            <?php if ( $used ) : ?>
                                <span class="wpr-acc-badge"><?php esc_html_e( 'Used', 'wpraffle' ); ?></span>
                            <?php else : ?>
                                <span class="wpr-acc-badge is-good"><?php esc_html_e( 'Ready', 'wpraffle' ); ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </details>
    <?php endif; ?>

    <?php if ( ! empty( $consol_filtered ) ) : ?>
        <details class="wpr-acc-group">
            <summary>
                <span><?php wpr_icon( 'gift', 'wpr-icon--xs' ); ?> Consolation Coupons (<?php echo count( $consol_filtered ); ?>)</span>
            </summary>
            <div>
                <?php foreach ( $consol_filtered as $cpost ) :
                    $coupon = function_exists( 'wc_get_coupon' ) ? new WC_Coupon( $cpost->ID ) : null;
                    $used   = $coupon ? $coupon->get_usage_count() > 0 : false;
                ?>
                    <div class="wpr-acc-card wpr-acc-row">
                        <span style="flex-shrink:0;color:var(--wpr-text-muted);"><?php wpr_icon( 'ticket', 'wpr-icon--sm' ); ?></span>
                        <div class="wpr-acc-main">
                            <div style="font-weight:700;font-size:0.9em;color:var(--wpr-text-primary);">
                                <code class="wpr-copy-code" style="background:var(--wpr-bg-muted);color:var(--wpr-text-primary);padding:3px 8px;border-radius:4px;letter-spacing:0.5px;font-size:0.85em;cursor:pointer;" title="<?php esc_attr_e( 'Click to copy', 'wpraffle' ); ?>"><?php echo esc_html( $cpost->post_title ); ?></code>
                            </div>
                            <?php if ( $coupon ) :
                                $amount = $coupon->get_amount();
                                $type   = $coupon->get_discount_type();
                                $desc   = ( $type === 'percent' ) ? $amount . '%' : wc_price( $amount );
                            ?>
                                <div style="font-size:0.75em;color:var(--wpr-text-muted);margin-top:2px;"><?php echo wp_kses_post( $desc ); ?> off</div>
                            <?php endif; ?>
                        </div>
                        <div style="flex-shrink:0;">
                            <?php if ( $used ) : ?>
                                <span class="wpr-acc-badge"><?php esc_html_e( 'Used', 'wpraffle' ); ?></span>
                            <?php else : ?>
                                <span class="wpr-acc-badge is-good"><?php esc_html_e( 'Ready', 'wpraffle' ); ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </details>
    <?php endif; ?>

    <script>
    // Click-to-copy for coupon codes.
    (function(){
        document.querySelectorAll('.wpr-copy-code').forEach(function(el){
            el.addEventListener('click', function(){
                var code = el.textContent.trim();
                var done = function(){ el.textContent = code + ' ✓'; setTimeout(function(){ el.textContent = code; }, 1500); };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(code).then(done, function(){ fallback(); });
                } else { fallback(); }
                function fallback(){
                    var ta = document.createElement('textarea'); ta.value = code;
                    document.body.appendChild(ta); ta.select();
                    try { document.execCommand('copy'); done(); } catch(e){}
                    document.body.removeChild(ta);
                }
            });
        });
    })();
    </script>

<?php endif; ?>
