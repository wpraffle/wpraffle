<?php
/**
 * Account tab: Wins — compact accordion view with inherited theme styles.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

$current_user = wp_get_current_user();
$email        = $current_user->user_email;

global $wpdb;

$main_wins = $wpdb->get_results( $wpdb->prepare(
    "SELECT r.id, r.title, r.prize_image, r.total_tickets, r.winner_ticket_id, r.enable_cash_alternative, r.cash_alternative_amount, r.draw_date, r.wc_product_id,
            t.ticket_number, t.id as ticket_id
     FROM {$wpdb->prefix}raffles r
     JOIN {$wpdb->prefix}raffle_tickets t ON t.id = r.winner_ticket_id
     WHERE t.buyer_email = %s
     ORDER BY r.draw_date DESC",
    $email
) );

$instant_wins = $wpdb->get_results( $wpdb->prepare(
    "SELECT iw.*, r.title as raffle_title, r.total_tickets
     FROM {$wpdb->prefix}raffle_instant_wins iw
     JOIN {$wpdb->prefix}raffles r ON r.id = iw.raffle_id
     WHERE iw.winner_email = %s AND iw.status = 'won'
     ORDER BY iw.created_at DESC",
    $email
) );
?>

<h3><?php esc_html_e( 'My wins', 'wpraffle' ); ?></h3>

<?php if ( empty( $main_wins ) && empty( $instant_wins ) ) : ?>
    <div class="wpr-acc-empty"><p><?php esc_html_e( 'No wins yet. Your prizes will appear here.', 'wpraffle' ); ?></p></div>
<?php endif; ?>

<?php if ( $main_wins ) : ?>
    <h4 class="wpr-acc-section"><?php esc_html_e( 'Main prizes', 'wpraffle' ); ?> <span><?php echo esc_html( count( $main_wins ) ); ?></span></h4>
    <?php foreach ( $main_wins as $w ) : ?>
        <article class="wpr-acc-card wpr-acc-row">
            <?php if ( $w->prize_image ) : ?><img src="<?php echo esc_url( $w->prize_image ); ?>" alt=""><?php endif; ?>
            <div class="wpr-acc-main">
                <strong><?php echo esc_html( $w->title ); ?></strong>
                <span class="wpr-acc-muted">
                    <?php /* translators: %s: ticket number. */ echo esc_html( sprintf( __( 'Winning ticket %s', 'wpraffle' ), Raffle_Tickets::format_ticket_number( $w->ticket_number, $w->total_tickets ) ) ); ?>
                    <?php if ( $w->draw_date ) : ?> · <?php echo esc_html( mysql2date( get_option( 'date_format' ), $w->draw_date ) ); ?><?php endif; ?>
                </span>
                <?php if ( $w->enable_cash_alternative ) : ?>
                    <span class="wpr-acc-muted"><?php /* translators: %s: amount. */ echo esc_html( sprintf( __( 'Cash alternative: %s', 'wpraffle' ), wpr_price( $w->cash_alternative_amount ) ) ); ?></span>
                <?php endif; ?>
                <?php if ( $w->wc_product_id && get_post_status( $w->wc_product_id ) ) : ?>
                    <a href="<?php echo esc_url( get_permalink( (int) $w->wc_product_id ) ); ?>"><?php esc_html_e( 'View competition', 'wpraffle' ); ?></a>
                <?php endif; ?>
            </div>
            <span class="wpr-acc-badge is-good"><?php esc_html_e( 'Won', 'wpraffle' ); ?></span>
        </article>
    <?php endforeach; ?>
<?php endif; ?>

<?php if ( $instant_wins ) : ?>
    <h4 class="wpr-acc-section"><?php esc_html_e( 'Instant wins', 'wpraffle' ); ?> <span><?php echo esc_html( count( $instant_wins ) ); ?></span></h4>
    <?php foreach ( $instant_wins as $iw ) : ?>
        <article class="wpr-acc-card wpr-acc-row">
            <div class="wpr-acc-main">
                <strong><?php echo esc_html( $iw->prize_name ); ?></strong>
                <span class="wpr-acc-muted">
                    <?php echo esc_html( $iw->raffle_title ); ?> ·
                    <?php /* translators: %s: ticket number. */ echo esc_html( sprintf( __( 'Ticket %s', 'wpraffle' ), Raffle_Tickets::format_ticket_number( $iw->ticket_number, $iw->total_tickets ) ) ); ?>
                </span>
            </div>
            <span class="wpr-acc-badge is-good"><?php esc_html_e( 'Won', 'wpraffle' ); ?></span>
        </article>
    <?php endforeach; ?>
<?php endif; ?>
