<?php
/**
 * Winners gallery.
 *
 * @var array $result Rows and total from Raffle_Winners_Gallery::query().
 * @var int   $page   Current page.
 * @var int   $pages  Number of pages.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
?>
<?php if ( ! $result['rows'] ) : ?>
    <p class="wpr-winners-empty"><?php esc_html_e( 'Our first winners will appear here after the next draw.', 'wpraffle' ); ?></p>
<?php else : ?>
    <ul class="wpr-winners">
        <?php foreach ( $result['rows'] as $w ) :
            $name  = Raffle_Public::winner_display_name( $w->featured_name ? $w->featured_name : (string) $w->buyer_name );
            $photo = $w->winner_photo_id ? wp_get_attachment_image_url( (int) $w->winner_photo_id, 'large' ) : '';
            $image = $photo ? $photo : $w->image;
            /* translators: 1: winner name, 2: prize. */
            $alt   = $photo ? sprintf( __( '%1$s with %2$s', 'wpraffle' ), $name, $w->prize ) : $w->prize;
            ?>
            <li class="wpr-winner">
                <div class="wpr-winner__media">
                    <?php if ( $image ) : ?><img src="<?php echo esc_url( $image ); ?>" alt="<?php echo esc_attr( $alt ); ?>" loading="lazy"><?php else : wpr_icon( 'trophy', 'wpr-icon--xl' ); endif; ?>
                </div>
                <div class="wpr-winner__body">
                    <p class="wpr-winner__name"><?php echo esc_html( $name ? $name : __( 'Winner', 'wpraffle' ) ); ?></p>
                    <h3 class="wpr-winner__prize"><?php echo esc_html( $w->prize ); ?></h3>
                    <?php if ( $w->competition ) : ?><p class="wpr-winner__meta"><?php echo esc_html( $w->competition ); ?></p><?php endif; ?>
                    <p class="wpr-winner__meta">
                        <?php /* translators: %s: ticket number. */ echo esc_html( sprintf( __( 'Ticket %s', 'wpraffle' ), Raffle_Tickets::format_ticket_number( $w->ticket_number, $w->total_tickets ) ) ); ?>
                        <?php if ( $w->draw_date ) : ?> · <?php echo esc_html( mysql2date( get_option( 'date_format' ), $w->draw_date ) ); ?><?php endif; ?>
                    </p>
                    <?php if ( $w->testimonial ) : ?><blockquote><?php echo esc_html( $w->testimonial ); ?></blockquote><?php endif; ?>
                    <p class="wpr-winner__links">
                        <?php if ( $w->draw_video_url ) : ?><a href="<?php echo esc_url( $w->draw_video_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Watch the draw', 'wpraffle' ); ?></a><?php endif; ?>
                        <?php if ( $w->wc_product_id && get_post_status( (int) $w->wc_product_id ) ) : ?><a href="<?php echo esc_url( get_permalink( (int) $w->wc_product_id ) ); ?>"><?php esc_html_e( 'View competition', 'wpraffle' ); ?></a><?php endif; ?>
                    </p>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if ( $pages > 1 ) : ?>
    <nav class="wpr-winners-pages" aria-label="<?php esc_attr_e( 'Winners pages', 'wpraffle' ); ?>">
        <?php if ( $page > 1 ) : ?><a href="<?php echo esc_url( add_query_arg( 'winners_page', $page - 1 ) ); ?>"><?php esc_html_e( 'Newer', 'wpraffle' ); ?></a><?php endif; ?>
        <span><?php /* translators: 1: current page, 2: total pages. */ echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'wpraffle' ), $page, $pages ) ); ?></span>
        <?php if ( $page < $pages ) : ?><a href="<?php echo esc_url( add_query_arg( 'winners_page', $page + 1 ) ); ?>"><?php esc_html_e( 'Older', 'wpraffle' ); ?></a><?php endif; ?>
    </nav>
<?php endif; ?>
