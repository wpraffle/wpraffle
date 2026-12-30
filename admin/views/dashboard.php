<?php
if ( ! defined( 'ABSPATH' ) ) exit;

$today     = Raffle_Overview::today();
$attention = Raffle_Overview::attention();
?>

<div class="wrap wpr-ui">
    <div class="wpr-ui-header">
        <div>
            <h1><?php esc_html_e( 'Dashboard', 'wpraffle' ); ?></h1>
            <p><?php echo esc_html( wp_date( get_option( 'date_format' ) ) ); ?></p>
        </div>
        <div class="wpr-ui-actions">
            <button type="button" id="rs-refresh-dashboard" class="button"><?php esc_html_e( 'Refresh', 'wpraffle' ); ?></button>
            <a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=raffle-new' ) ); ?>"><?php esc_html_e( 'New competition', 'wpraffle' ); ?></a>
        </div>
    </div>
    <hr class="wp-header-end">

    <div class="wpr-ui-grid wpr-ui-grid--split">
        <div class="wpr-ui-card">
            <h2><?php esc_html_e( 'Today', 'wpraffle' ); ?></h2>
            <div class="wpr-ui-grid wpr-ui-grid--stats">
                <div><span class="wpr-ui-label"><?php esc_html_e( 'Sales', 'wpraffle' ); ?></span><span class="wpr-ui-value"><?php echo esc_html( wp_strip_all_tags( wpr_price( $today['revenue'] ) ) ); ?></span></div>
                <div><span class="wpr-ui-label"><?php esc_html_e( 'Tickets', 'wpraffle' ); ?></span><span class="wpr-ui-value"><?php echo esc_html( number_format_i18n( $today['tickets'] ) ); ?></span></div>
                <div><span class="wpr-ui-label"><?php esc_html_e( 'Buyers', 'wpraffle' ); ?></span><span class="wpr-ui-value"><?php echo esc_html( number_format_i18n( $today['buyers'] ) ); ?></span></div>
            </div>
        </div>
        <div class="wpr-ui-card">
            <h2><?php esc_html_e( 'Needs your attention', 'wpraffle' ); ?></h2>
            <?php if ( ! $attention ) : ?>
                <p class="wpr-ui-muted"><?php esc_html_e( 'Nothing is waiting on you.', 'wpraffle' ); ?></p>
            <?php else : ?>
                <ul class="wpr-ui-list">
                <?php foreach ( $attention as $item ) : ?>
                    <li>
                        <span class="wpr-ui-tag wpr-ui-tag--<?php echo esc_attr( $item['level'] ); ?>"><?php echo 'urgent' === $item['level'] ? esc_html__( 'Urgent', 'wpraffle' ) : esc_html__( 'Check', 'wpraffle' ); ?></span>
                        <span><?php echo esc_html( $item['text'] ); ?></span>
                        <a href="<?php echo esc_url( $item['url'] ); ?>"><?php esc_html_e( 'View', 'wpraffle' ); ?></a>
                    </li>
                <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>

    <div class="wpr-ui-grid wpr-ui-grid--stats" id="rs-kpi-cards">
        <div class="wpr-ui-card">
            <span class="wpr-ui-label"><?php esc_html_e( 'Total revenue', 'wpraffle' ); ?></span>
            <span class="wpr-ui-value" id="kpi-revenue">&mdash;</span>
        </div>
        <div class="wpr-ui-card">
            <span class="wpr-ui-label"><?php esc_html_e( 'Net profit', 'wpraffle' ); ?></span>
            <span class="wpr-ui-value" id="kpi-net-profit">&mdash;</span>
        </div>
        <div class="wpr-ui-card">
            <span class="wpr-ui-label"><?php esc_html_e( 'Tickets sold', 'wpraffle' ); ?></span>
            <span class="wpr-ui-value" id="kpi-tickets">&mdash;</span>
        </div>
        <div class="wpr-ui-card">
            <span class="wpr-ui-label"><?php esc_html_e( 'Unique buyers', 'wpraffle' ); ?></span>
            <span class="wpr-ui-value" id="kpi-buyers">&mdash;</span>
        </div>
        <div class="wpr-ui-card">
            <span class="wpr-ui-label"><?php esc_html_e( 'Sell rate', 'wpraffle' ); ?></span>
            <span class="wpr-ui-value" id="kpi-sell-rate">&mdash;</span>
        </div>
    </div>

    <div class="wpr-ui-pills">
        <span id="kpi-active-raffles"><?php esc_html_e( 'Active', 'wpraffle' ); ?>: <span>&mdash;</span></span>
        <span id="kpi-total-raffles"><?php esc_html_e( 'All competitions', 'wpraffle' ); ?>: <span>&mdash;</span></span>
        <span id="kpi-avg-price"><?php esc_html_e( 'Average ticket price', 'wpraffle' ); ?>: <span>&mdash;</span></span>
        <span id="kpi-month-trend"><?php esc_html_e( 'This month', 'wpraffle' ); ?>: <span>&mdash;</span></span>
    </div>

    <div class="wpr-ui-grid wpr-ui-grid--split">
        <div class="wpr-ui-card">
            <h2>
                <span><?php esc_html_e( 'Sales trend', 'wpraffle' ); ?></span>
                <span class="wpr-ui-actions">
                    <button type="button" class="rs-chip rs-chip-active" data-period="daily"><?php esc_html_e( 'Daily', 'wpraffle' ); ?></button>
                    <button type="button" class="rs-chip" data-period="monthly"><?php esc_html_e( 'Monthly', 'wpraffle' ); ?></button>
                    <button type="button" class="rs-chip" data-period="annual"><?php esc_html_e( 'Annual', 'wpraffle' ); ?></button>
                </span>
            </h2>
            <div class="rs-chart-container"><canvas id="chart-sales-trend"></canvas></div>
        </div>
        <div class="wpr-ui-card">
            <h2><?php esc_html_e( 'Revenue by competition', 'wpraffle' ); ?></h2>
            <div class="rs-chart-container"><canvas id="chart-revenue-raffle"></canvas></div>
        </div>
        <div class="wpr-ui-card">
            <h2><?php esc_html_e( 'Tickets by competition', 'wpraffle' ); ?></h2>
            <div class="rs-chart-container"><canvas id="chart-tickets-raffle"></canvas></div>
        </div>
        <div class="wpr-ui-card">
            <h2><?php esc_html_e( 'Net profit by competition', 'wpraffle' ); ?></h2>
            <div class="rs-chart-container"><canvas id="chart-net-profit"></canvas></div>
        </div>
    </div>

    <div class="wpr-ui-grid wpr-ui-grid--split">
        <div class="wpr-ui-card wpr-ui-card--flush">
            <h2><?php esc_html_e( 'Top 10 buyers', 'wpraffle' ); ?></h2>
            <table class="wp-list-table widefat striped" id="table-top-buyers">
                <thead><tr><th><?php esc_html_e( '#', 'wpraffle' ); ?></th><th><?php esc_html_e( 'Name', 'wpraffle' ); ?></th><th><?php esc_html_e( 'Purchases', 'wpraffle' ); ?></th><th><?php esc_html_e( 'Tickets', 'wpraffle' ); ?></th><th><?php esc_html_e( 'Spent', 'wpraffle' ); ?></th></tr></thead>
                <tbody><tr><td colspan="5"><?php esc_html_e( 'Loading...', 'wpraffle' ); ?></td></tr></tbody>
            </table>
        </div>
        <div class="wpr-ui-card wpr-ui-card--flush">
            <h2><?php esc_html_e( 'Latest transactions', 'wpraffle' ); ?></h2>
            <table class="wp-list-table widefat striped" id="table-recent-txns">
                <thead><tr><th><?php esc_html_e( 'Competition', 'wpraffle' ); ?></th><th><?php esc_html_e( 'Buyer', 'wpraffle' ); ?></th><th><?php esc_html_e( 'Tickets', 'wpraffle' ); ?></th><th><?php esc_html_e( 'Total', 'wpraffle' ); ?></th><th><?php esc_html_e( 'Status', 'wpraffle' ); ?></th></tr></thead>
                <tbody><tr><td colspan="5"><?php esc_html_e( 'Loading...', 'wpraffle' ); ?></td></tr></tbody>
            </table>
        </div>
    </div>
</div>
