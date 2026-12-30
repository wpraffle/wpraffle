<?php
/**
 * Account tab: Data & Privacy (expanded GDPR).
 *
 * Surfaces the existing Raffle_Privacy export/erasure actions plus the new
 * data tables (credits, payouts, RG settings). Deletion requires double
 * confirmation.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

$user_id     = get_current_user_id();
$gdpr_nonce  = wp_create_nonce( 'raffle_my_data_nonce' );
?>
<h3><?php esc_html_e( 'Data & Privacy', 'wpraffle' ); ?></h3>
<p style="color:var(--wpr-text-muted);font-size:13px;margin:0 0 20px;"><?php esc_html_e( 'You have the right to export or delete your raffle data in accordance with GDPR regulations.', 'wpraffle' ); ?></p>

<!-- What we hold -->
<div class="wpr-acc-card">
    <h4 style="margin:0 0 10px;font-size:14px;color:var(--wpr-text-primary);"><?php esc_html_e( 'What data we hold about you', 'wpraffle' ); ?></h4>
    <ul style="margin:0;padding-left:18px;font-size:13px;color:var(--wpr-text-muted);line-height:1.7;">
        <li><strong><?php esc_html_e( 'Competition entries', 'wpraffle' ); ?></strong> <?php esc_html_e( '— tickets, purchases, entry dates', 'wpraffle' ); ?></li>
        <li><strong><?php esc_html_e( 'Wins', 'wpraffle' ); ?></strong> <?php esc_html_e( '— main prize wins, instant wins, payouts', 'wpraffle' ); ?></li>
        <li><strong><?php esc_html_e( 'Account credit', 'wpraffle' ); ?></strong> <?php esc_html_e( '— ledger of bonuses and adjustments', 'wpraffle' ); ?></li>
        <li><strong><?php esc_html_e( 'Wallet activity', 'wpraffle' ); ?></strong> <?php esc_html_e( '— winnings credited to your cash wallet', 'wpraffle' ); ?></li>
        <li><strong><?php esc_html_e( 'Responsible gambling', 'wpraffle' ); ?></strong> <?php esc_html_e( '— spend limits, self-exclusion', 'wpraffle' ); ?></li>
        <li><strong><?php esc_html_e( 'Referrals', 'wpraffle' ); ?></strong> <?php esc_html_e( '— referral codes and bonus awards', 'wpraffle' ); ?></li>
    </ul>
</div>

<!-- Actions -->
<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:8px;">
    <button type="button" id="raffle-export-my-data-btn" class="woocommerce-Button button" style="background:var(--wpr-accent);color:var(--wpr-text-inverse);">
        <svg class="wpr-icon wpr-icon--sm"><use href="#wpr-arrow-right"></use></svg> <?php esc_html_e( 'Export My Data', 'wpraffle' ); ?>
    </button>
    <button type="button" id="raffle-delete-my-data-btn" class="woocommerce-Button button" style="background:var(--wpr-bg-surface);color:#dc2626;border:1px solid #fca5a5;">
        <svg class="wpr-icon wpr-icon--sm"><use href="#wpr-x-circle"></use></svg> <?php esc_html_e( 'Request Data Deletion', 'wpraffle' ); ?>
    </button>
</div>

<div id="raffle-privacy-status" style="margin-top:12px;font-size:13px;display:none;"></div>

<script>
(function(){
    var privacyNonce = '<?php echo esc_js( $gdpr_nonce ); ?>';

    document.getElementById('raffle-export-my-data-btn').addEventListener('click', function(){
        var btn = this;
        btn.disabled = true; btn.style.opacity = '0.6';
        var statusEl = document.getElementById('raffle-privacy-status');
        statusEl.style.display = 'block'; statusEl.style.color = '#1d4ed8'; statusEl.textContent = 'Exporting your data...';
        jQuery.post(rafflePublic.ajax_url, {
            action: 'raffle_export_my_data',
            nonce: privacyNonce
        }, function(res){
            btn.disabled = false; btn.style.opacity = '1';
            if (res.success) {
                var blob = new Blob([JSON.stringify(res.data, null, 2)], {type:'application/json'});
                var url = URL.createObjectURL(blob);
                var a = document.createElement('a');
                a.href = url; a.download = 'raffle-data-export.json'; a.click();
                URL.revokeObjectURL(url);
                statusEl.style.color = '#166534'; statusEl.textContent = 'Data exported successfully!';
            } else {
                statusEl.style.color = '#dc2626'; statusEl.textContent = res.data.message || 'Export failed.';
            }
        }).fail(function(){
            btn.disabled = false; btn.style.opacity = '1';
            statusEl.style.color = '#dc2626'; statusEl.textContent = 'Export failed. Please try again.';
        });
    });

    document.getElementById('raffle-delete-my-data-btn').addEventListener('click', function(){
        // Double confirmation (closes security review finding L5).
        if (!confirm('Step 1 of 2: This will permanently anonymise your personal data. Continue?')) return;
        if (!confirm('Step 2 of 2: This action CANNOT be undone. Are you absolutely sure?')) return;
        var btn = this;
        btn.disabled = true; btn.style.opacity = '0.6';
        var statusEl = document.getElementById('raffle-privacy-status');
        statusEl.style.display = 'block'; statusEl.style.color = '#dc2626'; statusEl.textContent = 'Processing deletion request...';
        jQuery.post(rafflePublic.ajax_url, {
            action: 'raffle_request_deletion',
            nonce: privacyNonce
        }, function(res){
            btn.disabled = false; btn.style.opacity = '1';
            if (res.success) {
                statusEl.style.color = '#166534'; statusEl.textContent = res.data.message;
            } else {
                statusEl.style.color = '#dc2626'; statusEl.textContent = res.data.message || 'Deletion failed.';
            }
        }).fail(function(){
            btn.disabled = false; btn.style.opacity = '1';
            statusEl.style.color = '#dc2626'; statusEl.textContent = 'Deletion failed. Please try again.';
        });
    });
})();
</script>