<?php
/**
 * Account tab: Tickets — one card per competition, open and past.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

$current_user = wp_get_current_user();
$email        = $current_user->user_email;

global $wpdb;

$purchases = $wpdb->get_results( $wpdb->prepare(
    "SELECT p.*, r.title, r.status, r.draw_date, r.winner_ticket_id, r.prize_image, r.total_tickets, r.sold_tickets, r.start_date
     FROM {$wpdb->prefix}raffle_purchases p
     JOIN {$wpdb->prefix}raffles r ON p.raffle_id = r.id
     WHERE p.buyer_email = %s AND p.payment_status = 'completed'
     ORDER BY p.purchase_date DESC",
    $email
) );

// Pending / processing purchases are surfaced separately so a buyer whose
// payment is still on-hold/pending can see that their entry was received,
// rather than assuming it was lost — a common support-ticket driver.
$pending = $wpdb->get_results( $wpdb->prepare(
    "SELECT p.*, r.title, r.draw_date
     FROM {$wpdb->prefix}raffle_purchases p
     JOIN {$wpdb->prefix}raffles r ON p.raffle_id = r.id
     WHERE p.buyer_email = %s AND p.payment_status IN ('pending','processing','on-hold')
     ORDER BY p.purchase_date DESC",
    $email
) );

// One card per competition, however many orders the entries came from.
$entries = array();
foreach ( $purchases as $p ) {
    if ( ! isset( $entries[ $p->raffle_id ] ) ) {
        $entries[ $p->raffle_id ] = array( 'raffle' => $p, 'tickets' => array() );
    }
    $entries[ $p->raffle_id ]['tickets'] = array_merge(
        $entries[ $p->raffle_id ]['tickets'],
        $wpdb->get_results( $wpdb->prepare( "SELECT id, ticket_number FROM {$wpdb->prefix}raffle_tickets WHERE purchase_id = %d", $p->id ) )
    );
}
$live = array();
$past = array();
foreach ( $entries as $entry ) {
    if ( 'live' === Raffle_Public::get_raffle_state( $entry['raffle'] ) ) {
        $live[] = $entry;
    } else {
        $past[] = $entry;
    }
}
$shop_url = apply_filters( 'woocommerce_return_to_shop_redirect', wc_get_page_permalink( 'shop' ) );
$sections = array(
    array( __( 'Open competitions', 'wpraffle' ), $live, __( 'You have no entries in open competitions.', 'wpraffle' ) ),
    array( __( 'Past competitions', 'wpraffle' ), $past, __( 'No past entries yet.', 'wpraffle' ) ),
);
?>
<h3><?php esc_html_e( 'My tickets', 'wpraffle' ); ?></h3>

<?php if ( $pending ) : ?>
<section class="wpr-acc-card wpr-acc-card--warn">
    <h4><?php esc_html_e( 'Waiting for payment', 'wpraffle' ); ?></h4>
    <p class="wpr-acc-muted"><?php esc_html_e( 'Your ticket numbers will appear here once payment completes.', 'wpraffle' ); ?></p>
    <ul class="wpr-acc-rows">
        <?php foreach ( $pending as $p ) : ?>
            <li><span><?php echo esc_html( $p->title ); ?></span><span class="wpr-acc-muted"><?php echo esc_html( mysql2date( get_option( 'date_format' ), $p->purchase_date ) ); ?></span></li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php foreach ( $sections as $index => $section ) : list( $heading, $list, $empty ) = $section; ?>
    <h4 class="wpr-acc-section"><?php echo esc_html( $heading ); ?> <span><?php echo esc_html( count( $list ) ); ?></span></h4>
    <?php if ( ! $list ) : ?>
        <div class="wpr-acc-empty"><p><?php echo esc_html( $empty ); ?></p><?php if ( 0 === $index ) : ?><a class="button" href="<?php echo esc_url( $shop_url ); ?>"><?php esc_html_e( 'Browse competitions', 'wpraffle' ); ?></a><?php endif; ?></div>
    <?php endif; ?>
    <?php foreach ( $list as $entry ) :
        $r      = $entry['raffle'];
        $count  = count( $entry['tickets'] );
        $total  = max( (int) $r->total_tickets, 1 );
        $won    = $r->winner_ticket_id && in_array( (int) $r->winner_ticket_id, array_map( 'intval', wp_list_pluck( $entry['tickets'], 'id' ) ), true );
        $numbers = array_map( 'intval', wp_list_pluck( $entry['tickets'], 'ticket_number' ) );
        sort( $numbers );
        if ( 0 === $index ) {
            $badge = array( 'good', __( 'Open', 'wpraffle' ) );
        } elseif ( $won ) {
            $badge = array( 'good', __( 'You won', 'wpraffle' ) );
        } elseif ( $r->winner_ticket_id ) {
            $badge = array( '', __( 'Drawn', 'wpraffle' ) );
        } elseif ( in_array( $r->status, array( 'active', 'finished' ), true ) ) {
            $badge = array( 'warn', __( 'Awaiting draw', 'wpraffle' ) );
        } else {
            $badge = array( '', __( 'Closed', 'wpraffle' ) );
        }
        ?>
        <details class="wpr-acc-card">
            <summary>
                <?php if ( $r->prize_image ) : ?><img src="<?php echo esc_url( $r->prize_image ); ?>" alt=""><?php endif; ?>
                <span class="wpr-acc-main">
                    <strong><?php echo esc_html( $r->title ); ?></strong>
                    <span class="wpr-acc-muted">
                        <?php /* translators: %d: number of tickets. */ echo esc_html( sprintf( _n( '%d ticket', '%d tickets', $count, 'wpraffle' ), $count ) ); ?>
                        <?php if ( $r->draw_date ) : ?> · <?php echo esc_html( mysql2date( get_option( 'date_format' ), $r->draw_date ) ); ?><?php endif; ?>
                    </span>
                </span>
                <span class="wpr-acc-badge<?php echo $badge[0] ? ' is-' . esc_attr( $badge[0] ) : ''; ?>"><?php echo esc_html( $badge[1] ); ?></span>
            </summary>
            <?php if ( 0 === $index && $count ) : ?>
                <p class="wpr-acc-muted">
                    <?php /* translators: %s: odds, for example 100. */ echo esc_html( sprintf( __( 'Your odds if every ticket sells: 1 in %s', 'wpraffle' ), number_format_i18n( max( 1, (int) round( $total / $count ) ) ) ) ); ?>
                </p>
            <?php endif; ?>
            <div class="wpr-acc-numbers">
                <?php foreach ( $numbers as $number ) : ?><code><?php echo esc_html( Raffle_Tickets::format_ticket_number( $number, $total ) ); ?></code><?php endforeach; ?>
            </div>
        </details>
    <?php endforeach; ?>
<?php endforeach; ?>
