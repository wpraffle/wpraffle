<?php
/**
 * Account tab: Responsible Gambling.
 *
 * Player-controlled spend limits, self-exclusion, and reality-check prefs.
 * All limits are enforced server-side in the purchase flow; this UI only
 * captures preferences. Limit increases have a 24h cool-off.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

$user_id    = get_current_user_id();
$settings   = Raffle_Responsible_Gambling::get_settings( $user_id );
$spend_used = Raffle_Responsible_Gambling::get_spend_in_window( $user_id, $settings->spend_limit_period );
$rg_nonce   = wp_create_nonce( 'raffle_rg_nonce' );
$now        = current_time( 'mysql' );

$is_excluded = $settings->self_excluded_until && $settings->self_excluded_until > $now;
$is_locked   = ! empty( $settings->operator_locked ) || ( $settings->locked_until && $settings->locked_until > $now );
$cool_off    = $settings->cool_off_change_until && $settings->cool_off_change_until > $now;
?>

<h3 style="margin:0 0 6px;font-size:18px;color:var(--wpr-text-primary);"><?php esc_html_e( 'Responsible Gambling', 'wpraffle' ); ?></h3>
<p style="color:var(--wpr-text-muted);font-size:13px;margin:0 0 20px;"><?php esc_html_e( 'Tools to help you stay in control of your competition entries. These limits are enforced automatically.', 'wpraffle' ); ?></p>

<?php $is_closed = Raffle_Responsible_Gambling::CLOSED_UNTIL === $settings->self_excluded_until; ?>
<?php if ( $is_closed ) : ?>
    <div class="woocommerce-info"><strong><?php esc_html_e( 'Your account is closed to competition entries.', 'wpraffle' ); ?></strong> <?php esc_html_e( 'You will not be sent competition marketing. Your order history is kept.', 'wpraffle' ); ?></div>
<?php elseif ( $is_excluded ) : ?>
    <div style="background:#fee2e2;border:1px solid #fecaca;color:#991b1b;border-radius:10px;padding:16px;margin-bottom:20px;">
        <strong><svg class="wpr-icon wpr-icon--sm"><use href="#wpr-x-circle"></use></svg> <?php esc_html_e( 'You are currently self-excluded', 'wpraffle' ); ?></strong> until <?php echo esc_html( date_i18n( 'jS F Y g:i a', strtotime( $settings->self_excluded_until ) ) ); ?>.
        You cannot enter competitions during this period, and the exclusion cannot be lifted early.
    </div>
<?php elseif ( $is_locked ) : ?>
    <div style="background:var(--wpr-accent-bg);border:1px solid var(--wpr-accent-border);color:var(--wpr-accent-text);border-radius:10px;padding:16px;margin-bottom:20px;">
        <strong><svg class="wpr-icon wpr-icon--sm"><use href="#wpr-lock"></use></svg> <?php esc_html_e( 'Your account is locked', 'wpraffle' ); ?></strong>. Reason: <?php echo esc_html( $settings->operator_lock_reason ? $settings->operator_lock_reason : 'operator lock' ); ?>.
        Please contact support.
    </div>
<?php endif; ?>

<!-- Spend Limit -->
<div class="wpr-acc-card">
    <h4><svg class="wpr-icon wpr-icon--sm"><use href="#wpr-chart"></use></svg> <?php esc_html_e( 'Spending Limit', 'wpraffle' ); ?></h4>
    <p style="font-size:12px;color:var(--wpr-text-muted);margin:0 0 14px;"><?php esc_html_e( 'Caps how much you can spend on competition entries per period.', 'wpraffle' ); ?></p>

    <?php if ( null !== $settings->spend_limit_amount ) : ?>
        <div style="background:var(--wpr-success-bg);border:1px solid var(--wpr-success-bg);border-radius:8px;padding:12px;margin-bottom:14px;">
            <div style="display:flex;justify-content:space-between;font-size:13px;color:var(--wpr-success-text);">
                <span>Used this <?php echo esc_html( $settings->spend_limit_period ); ?>:</span>
                <strong><?php echo esc_html( wpr_price( $spend_used ) ); ?> / <?php echo esc_html( wpr_price( $settings->spend_limit_amount ) ); ?></strong>
            </div>
            <?php $pct = (float) $settings->spend_limit_amount > 0 ? min( 100, round( ( $spend_used / (float) $settings->spend_limit_amount ) * 100 ) ) : 100; ?>
            <div style="background:var(--wpr-bg-muted);border-radius:10px;height:8px;margin-top:8px;overflow:hidden;">
                <div style="background:<?php echo $pct >= 90 ? '#dc2626' : 'var(--wpr-success)'; ?>;width:<?php echo esc_attr( $pct ); ?>%;height:100%;"></div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ( $cool_off ) : ?>
        <div style="background:var(--wpr-accent-bg);border:1px solid var(--wpr-accent-border);border-radius:8px;padding:10px;font-size:12px;color:var(--wpr-accent-text);margin-bottom:12px;">
            A change to your limit is pending and will take effect after <?php echo esc_html( date_i18n( 'jS F Y g:i a', strtotime( $settings->cool_off_change_until ) ) ); ?> (24-hour cool-off).
        </div>
    <?php endif; ?>

    <form id="wpraffle-rg-limit-form" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;">
        <div>
            <label style="display:block;font-size:11px;color:var(--wpr-text-muted);margin-bottom:3px;"><?php esc_html_e( 'Period', 'wpraffle' ); ?></label>
            <select name="period" style="padding:6px 8px;border:1px solid var(--wpr-border-color);border-radius:6px;background:var(--wpr-bg-surface);color:var(--wpr-text-primary);">
                <option value="day" <?php selected( $settings->spend_limit_period, 'day' ); ?>><?php esc_html_e( 'Daily', 'wpraffle' ); ?></option>
                <option value="week" <?php selected( $settings->spend_limit_period, 'week' ); ?>><?php esc_html_e( 'Weekly', 'wpraffle' ); ?></option>
                <option value="month" <?php selected( $settings->spend_limit_period, 'month' ); ?>><?php esc_html_e( 'Monthly', 'wpraffle' ); ?></option>
            </select>
        </div>
        <div>
            <label style="display:block;font-size:11px;color:var(--wpr-text-muted);margin-bottom:3px;">Limit (<?php echo esc_html( wpr_currency_symbol() ); ?>)</label>
            <input type="number" name="amount" min="0" step="0.01" placeholder="<?php esc_attr_e( 'No limit', 'wpraffle' ); ?>" value="<?php echo esc_attr( (string) $settings->spend_limit_amount ); ?>" style="padding:6px 8px;border:1px solid var(--wpr-border-color);border-radius:6px;width:120px;background:var(--wpr-bg-surface);color:var(--wpr-text-primary);">
        </div>
        <button type="submit" class="woocommerce-Button button" style="background:var(--wpr-accent);color:var(--wpr-text-inverse);"><?php esc_html_e( 'Save Limit', 'wpraffle' ); ?></button>
    </form>
    <p style="font-size:11px;color:var(--wpr-text-muted);margin-top:8px;"><?php esc_html_e( 'Leave empty for no limit; 0 blocks paid entries. Stricter limits apply immediately. Looser ones take effect after 24 hours.', 'wpraffle' ); ?></p>
</div>

<!-- Self-Exclusion -->
<div class="wpr-acc-card">
    <h4><svg class="wpr-icon wpr-icon--sm"><use href="#wpr-x-circle"></use></svg> <?php esc_html_e( 'Self-Exclusion', 'wpraffle' ); ?></h4>
    <p style="font-size:12px;color:var(--wpr-text-muted);margin:0 0 14px;">Block yourself from all competitions for a chosen period. <strong><?php esc_html_e( 'Cannot be reversed early.', 'wpraffle' ); ?></strong></p>
    <form id="wpraffle-rg-exclude-form" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;" <?php echo $is_excluded ? 'onsubmit="return false;"' : ''; ?>>
        <div>
            <label style="display:block;font-size:11px;color:var(--wpr-text-muted);margin-bottom:3px;"><?php esc_html_e( 'Duration', 'wpraffle' ); ?></label>
            <select name="days" style="padding:6px 8px;border:1px solid var(--wpr-border-color);border-radius:6px;background:var(--wpr-bg-surface);color:var(--wpr-text-primary);" <?php echo $is_excluded ? 'disabled' : ''; ?>>
                <option value="7"><?php esc_html_e( '7 day break', 'wpraffle' ); ?></option>
                <option value="30"><?php esc_html_e( '30 day break', 'wpraffle' ); ?></option>
                <option value="90"><?php esc_html_e( '3 month break', 'wpraffle' ); ?></option>
                <option value="180"><?php esc_html_e( '6 month suspension', 'wpraffle' ); ?></option>
                <option value="365"><?php esc_html_e( '1 year suspension', 'wpraffle' ); ?></option>
                <option value="1825"><?php esc_html_e( '5 year suspension', 'wpraffle' ); ?></option>
            </select>
        </div>
        <button type="submit" class="woocommerce-Button button" style="background:#dc2626;color:#fff;" <?php echo $is_excluded ? 'disabled' : ''; ?>><?php esc_html_e( 'Exclude Me', 'wpraffle' ); ?></button>
    </form>
</div>

<?php if ( ! $is_closed ) : ?>
<div class="wpr-acc-card">
    <h4><?php esc_html_e( 'Close to competitions permanently', 'wpraffle' ); ?></h4>
    <p style="font-size:12px;color:var(--wpr-text-muted);margin:0 0 14px;">Stops all entries and competition marketing for good. <strong><?php esc_html_e( 'This cannot be undone.', 'wpraffle' ); ?></strong></p>
    <form id="wpraffle-rg-close-form">
        <label style="display:block;font-size:12px;margin-bottom:8px;"><input type="checkbox" required> <?php esc_html_e( 'I understand this is permanent.', 'wpraffle' ); ?></label>
        <button type="submit" class="woocommerce-Button button"><?php esc_html_e( 'Close permanently', 'wpraffle' ); ?></button>
    </form>
</div>
<?php endif; ?>

<?php echo Raffle_Harm::support_html(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in the method. ?>

<script>
jQuery(function($){
    var nonce = '<?php echo esc_js( $rg_nonce ); ?>';

    // Show the outcome next to the form it came from, and announce it to screen readers.
    function say($form, text, ok) {
        var $note = $form.next('.wpr-rg-note');
        if (!$note.length) {
            $note = $('<p class="wpr-rg-note" role="status" style="margin:10px 0 0;font-size:13px;font-weight:600;"></p>').insertAfter($form);
        }
        $note.css('color', ok ? 'var(--wpr-success-text,#047857)' : '#dc2626').text(text);
    }

    function send($form, data) {
        var $btn = $form.find('button[type="submit"]'), label = $btn.text();
        $btn.prop('disabled', true).text('Saving...');
        $.post(rafflePublic.ajax_url, $.extend({ nonce: nonce }, data))
            .done(function(res){
                var ok = !!(res && res.success);
                say($form, (res && res.data && res.data.message) || 'Something went wrong. Please try again.', ok);
                if (ok) { setTimeout(function(){ location.reload(); }, 2500); return; }
                $btn.prop('disabled', false).text(label);
            })
            .fail(function(){
                say($form, 'Connection error. Please try again.', false);
                $btn.prop('disabled', false).text(label);
            });
    }

    $('#wpraffle-rg-limit-form').on('submit', function(e){
        e.preventDefault();
        var $f = $(this);
        send($f, { action: 'raffle_rg_save_limit', period: $f.find('[name="period"]').val(), amount: $f.find('[name="amount"]').val() });
    });

    $('#wpraffle-rg-close-form').on('submit', function(e){
        e.preventDefault();
        if (!confirm('Close permanently? This cannot be undone.')) return;
        send($(this), { action: 'raffle_rg_close' });
    });

    $('#wpraffle-rg-exclude-form').on('submit', function(e){
        e.preventDefault();
        if (!confirm('Are you sure? Self-exclusion CANNOT be reversed early.')) return;
        var $f = $(this);
        send($f, { action: 'raffle_rg_self_exclude', days: $f.find('[name="days"]').val() });
    });
});
</script>
