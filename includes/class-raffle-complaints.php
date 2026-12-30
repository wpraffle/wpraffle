<?php
/**
 * Complaints and disputes: a public form ([wpraffle_complaint]), a log and a
 * status for each one, under Raffles → Complaints.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Raffle_Complaints {

    const OPTION_INFO   = 'wpraffle_complaint_info';
    const MAX_PER_HOUR  = 5;

    public static function init() {
        add_shortcode( 'wpraffle_complaint', array( __CLASS__, 'shortcode' ) );
        add_action( 'admin_post_wpraffle_complaint', array( __CLASS__, 'handle_submit' ) );
        add_action( 'admin_post_nopriv_wpraffle_complaint', array( __CLASS__, 'handle_submit' ) );
        add_action( 'admin_post_wpraffle_complaint_update', array( __CLASS__, 'handle_update' ) );
        add_action( 'admin_post_wpraffle_complaint_info', array( __CLASS__, 'save_info' ) );
        add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporter' ) );
        add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'eraser' ) );
    }

    public static function statuses() {
        return array(
            'open'     => __( 'Open', 'wpraffle' ),
            'progress' => __( 'Being looked at', 'wpraffle' ),
            'resolved' => __( 'Resolved', 'wpraffle' ),
        );
    }

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . 'raffle_complaints';
    }

    /**
     * Record a complaint and email both sides.
     *
     * @return string|WP_Error Reference number.
     */
    public static function submit( array $data ) {
        global $wpdb;
        $name        = sanitize_text_field( $data['name'] ?? '' );
        $email       = sanitize_email( $data['email'] ?? '' );
        $competition = sanitize_text_field( $data['competition'] ?? '' );
        $message     = sanitize_textarea_field( $data['message'] ?? '' );
        if ( '' === $name || ! is_email( $email ) || '' === $message ) {
            return new WP_Error( 'missing', __( 'Please give your name, email address and what happened.', 'wpraffle' ) );
        }
        Raffle_Setup::migration_v19_complaints();
        $now = current_time( 'mysql' );
        $ok  = $wpdb->insert( self::table(), array(
            'user_id'     => get_current_user_id(),
            'name'        => mb_substr( $name, 0, 190 ),
            'email'       => $email,
            'competition' => mb_substr( $competition, 0, 190 ),
            'message'     => mb_substr( $message, 0, 5000 ),
            'status'      => 'open',
            'response'    => '',
            'created_at'  => $now,
            'updated_at'  => $now,
        ) );
        if ( ! $ok ) {
            return new WP_Error( 'save', __( 'Your complaint could not be saved. Please email us instead.', 'wpraffle' ) );
        }
        $reference = self::reference( $wpdb->insert_id );
        $site      = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
        // Nothing the visitor typed goes in this email, so the form cannot be used to send spam.
        wp_mail( $email, sprintf( '[%s] We have your complaint %s', $site, $reference ), sprintf( "We have received your complaint. Your reference is %s.\n\nWe will reply to this email address.", $reference ) . self::info_text() );
        wp_mail( get_option( 'admin_email' ), sprintf( '[%s] New complaint %s', $site, $reference ), 'Read and reply: ' . admin_url( 'admin.php?page=wpraffle-complaints' ) );
        return $reference;
    }

    private static function reference( $id ) {
        return sprintf( 'C-%05d', $id );
    }

    private static function info_text() {
        $info = trim( (string) get_option( self::OPTION_INFO, '' ) );
        return '' === $info ? '' : "\n\n" . $info;
    }

    public static function handle_submit() {
        $back = wp_get_referer() ? wp_get_referer() : home_url( '/' );
        $back = remove_query_arg( array( 'wpr_complaint', 'wpr_complaint_error' ), $back );
        $fail = static function ( $code ) use ( $back ) {
            wp_safe_redirect( add_query_arg( 'wpr_complaint_error', $code, $back ) );
            exit;
        };
        if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), 'wpraffle_complaint' ) ) {
            $fail( 'expired' );
        }
        if ( ! empty( $_POST['website'] ) ) { // Honeypot: people never see this field.
            wp_safe_redirect( $back );
            exit;
        }
        $key   = 'wpr_complaint_' . md5( wpraffle_get_client_ip() );
        $count = (int) get_transient( $key );
        if ( $count >= self::MAX_PER_HOUR ) {
            $fail( 'busy' );
        }
        $result = self::submit( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( is_wp_error( $result ) ) {
            $fail( $result->get_error_code() );
        }
        set_transient( $key, $count + 1, HOUR_IN_SECONDS );
        wp_safe_redirect( add_query_arg( 'wpr_complaint', rawurlencode( $result ), $back ) );
        exit;
    }

    public static function shortcode() {
        $done   = isset( $_GET['wpr_complaint'] ) ? sanitize_text_field( wp_unslash( $_GET['wpr_complaint'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $error  = isset( $_GET['wpr_complaint_error'] ) ? sanitize_key( wp_unslash( $_GET['wpr_complaint_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $errors = array(
            'missing' => __( 'Please give your name, email address and what happened.', 'wpraffle' ),
            'expired' => __( 'This page had expired. Please reload it and try again.', 'wpraffle' ),
            'busy'    => __( 'You have sent several complaints in the last hour. Please try again later.', 'wpraffle' ),
            'save'    => __( 'Your complaint could not be saved. Please email us instead.', 'wpraffle' ),
        );
        if ( preg_match( '/^C-\d{5,}$/', $done ) ) {
            /* translators: %s: reference number */
            return '<p class="wpr-complaint-done" role="status">' . esc_html( sprintf( __( 'Thank you. Your complaint is recorded with reference %s. We have emailed you a copy of the reference.', 'wpraffle' ), $done ) ) . '</p>';
        }
        $user = wp_get_current_user();
        $info = trim( (string) get_option( self::OPTION_INFO, '' ) );
        ob_start();
        ?>
        <style>
            .wpr-complaint-form{max-width:36rem}
            .wpr-complaint-form label{display:block;font-weight:600}
            .wpr-complaint-form input[type=text],.wpr-complaint-form input[type=email],.wpr-complaint-form textarea{display:block;width:100%;box-sizing:border-box;margin-top:.35rem;font-weight:400}
            .wpr-complaint-error{color:#b91c1c}
            .wpr-complaint-info{font-size:.9em;opacity:.8}
        </style>
        <form class="wpr-complaint-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <?php if ( isset( $errors[ $error ] ) ) : ?>
                <p class="wpr-complaint-error" role="alert"><?php echo esc_html( $errors[ $error ] ); ?></p>
            <?php endif; ?>
            <input type="hidden" name="action" value="wpraffle_complaint">
            <?php wp_nonce_field( 'wpraffle_complaint' ); ?>
            <p><label><?php esc_html_e( 'Your name', 'wpraffle' ); ?><br><input type="text" name="name" required maxlength="190" value="<?php echo esc_attr( $user->exists() ? $user->display_name : '' ); ?>"></label></p>
            <p><label><?php esc_html_e( 'Email address', 'wpraffle' ); ?><br><input type="email" name="email" required value="<?php echo esc_attr( $user->exists() ? $user->user_email : '' ); ?>"></label></p>
            <p><label><?php esc_html_e( 'Competition or order (optional)', 'wpraffle' ); ?><br><input type="text" name="competition" maxlength="190"></label></p>
            <p><label><?php esc_html_e( 'What happened?', 'wpraffle' ); ?><br><textarea name="message" rows="6" required maxlength="5000"></textarea></label></p>
            <p style="position:absolute;left:-9999px" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></p>
            <p><button type="submit" class="button wp-element-button"><?php esc_html_e( 'Send complaint', 'wpraffle' ); ?></button></p>
            <?php if ( '' !== $info ) : ?>
                <p class="wpr-complaint-info"><?php echo nl2br( esc_html( $info ) ); ?></p>
            <?php endif; ?>
        </form>
        <?php
        return ob_get_clean();
    }

    /**
     * Change the status and, if the reply is new, email it.
     */
    public static function update( $id, $status, $response ) {
        global $wpdb;
        Raffle_Setup::migration_v19_complaints();
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
        if ( ! $row || ! isset( self::statuses()[ $status ] ) ) {
            return false;
        }
        $response = sanitize_textarea_field( $response );
        $wpdb->update( self::table(), array( 'status' => $status, 'response' => $response, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $row->id ) );
        if ( '' !== $response && $response !== $row->response && is_email( $row->email ) ) {
            $reference = self::reference( $row->id );
            wp_mail( $row->email, sprintf( '[%s] Your complaint %s', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $reference ), $response . self::info_text() );
        }
        return true;
    }

    public static function handle_update() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Unauthorised.', 'wpraffle' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'wpraffle_complaint_update' );
        self::update(
            absint( $_POST['id'] ?? 0 ),
            sanitize_key( wp_unslash( $_POST['status'] ?? '' ) ),
            wp_unslash( $_POST['response'] ?? '' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        );
        wp_safe_redirect( admin_url( 'admin.php?page=wpraffle-complaints&saved=1' ) );
        exit;
    }

    public static function save_info() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Unauthorised.', 'wpraffle' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'wpraffle_complaint_info' );
        update_option( self::OPTION_INFO, sanitize_textarea_field( wp_unslash( $_POST['info'] ?? '' ) ) );
        wp_safe_redirect( admin_url( 'admin.php?page=wpraffle-complaints&saved=1' ) );
        exit;
    }

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        Raffle_Setup::migration_v19_complaints();
        global $wpdb;
        // Unresolved first, oldest first, so nothing is left behind.
        $rows   = $wpdb->get_results( 'SELECT * FROM ' . self::table() . " ORDER BY status = 'resolved', created_at ASC LIMIT 200" ); // phpcs:ignore WordPress.DB.PreparedSQL
        $action = admin_url( 'admin-post.php' );
        ?>
        <div class="wrap wpr-ui">
            <h1><?php esc_html_e( 'Complaints', 'wpraffle' ); ?></h1>
            <?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
                <div class="notice notice-success"><p><?php esc_html_e( 'Saved.', 'wpraffle' ); ?></p></div>
            <?php endif; ?>
            <p><?php esc_html_e( 'Add [wpraffle_complaint] to a page to show the form.', 'wpraffle' ); ?></p>

            <table class="widefat striped">
                <thead><tr>
                    <th><?php esc_html_e( 'Reference', 'wpraffle' ); ?></th>
                    <th><?php esc_html_e( 'From', 'wpraffle' ); ?></th>
                    <th><?php esc_html_e( 'Complaint', 'wpraffle' ); ?></th>
                    <th><?php esc_html_e( 'Status and reply', 'wpraffle' ); ?></th>
                </tr></thead>
                <tbody>
                <?php if ( ! $rows ) : ?>
                    <tr><td colspan="4"><?php esc_html_e( 'No complaints.', 'wpraffle' ); ?></td></tr>
                <?php endif; ?>
                <?php foreach ( $rows as $row ) : ?>
                    <tr>
                        <td><?php echo esc_html( self::reference( $row->id ) ); ?><br><small><?php echo esc_html( mysql2date( get_option( 'date_format' ), $row->created_at ) ); ?></small></td>
                        <td><?php echo esc_html( $row->name ); ?><br><?php echo esc_html( $row->email ); ?></td>
                        <td><?php if ( '' !== $row->competition ) : ?><strong><?php echo esc_html( $row->competition ); ?></strong><br><?php endif; ?><?php echo nl2br( esc_html( $row->message ) ); ?></td>
                        <td>
                            <form method="post" action="<?php echo esc_url( $action ); ?>">
                                <input type="hidden" name="action" value="wpraffle_complaint_update">
                                <input type="hidden" name="id" value="<?php echo (int) $row->id; ?>">
                                <?php wp_nonce_field( 'wpraffle_complaint_update' ); ?>
                                <select name="status">
                                    <?php foreach ( self::statuses() as $key => $label ) : ?>
                                        <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $row->status, $key ); ?>><?php echo esc_html( $label ); ?></option>
                                    <?php endforeach; ?>
                                </select><br>
                                <textarea name="response" rows="3" cols="40" placeholder="<?php esc_attr_e( 'Reply (emailed when you change it)', 'wpraffle' ); ?>"><?php echo esc_textarea( $row->response ); ?></textarea><br>
                                <button class="button"><?php esc_html_e( 'Save', 'wpraffle' ); ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h2><?php esc_html_e( 'If someone is not satisfied', 'wpraffle' ); ?></h2>
            <form method="post" action="<?php echo esc_url( $action ); ?>">
                <input type="hidden" name="action" value="wpraffle_complaint_info">
                <?php wp_nonce_field( 'wpraffle_complaint_info' ); ?>
                <p><?php esc_html_e( 'Shown under the form and added to complaint emails: how long you take to reply, and where to go next.', 'wpraffle' ); ?></p>
                <textarea name="info" rows="4" class="large-text"><?php echo esc_textarea( get_option( self::OPTION_INFO, '' ) ); ?></textarea>
                <button class="button"><?php esc_html_e( 'Save', 'wpraffle' ); ?></button>
            </form>
        </div>
        <?php
    }

    public static function exporter( $exporters ) {
        $exporters['wpraffle-complaints'] = array( 'exporter_friendly_name' => __( 'Competition complaints', 'wpraffle' ), 'callback' => array( __CLASS__, 'export' ) );
        return $exporters;
    }

    public static function eraser( $erasers ) {
        $erasers['wpraffle-complaints'] = array( 'eraser_friendly_name' => __( 'Competition complaints', 'wpraffle' ), 'callback' => array( __CLASS__, 'erase' ) );
        return $erasers;
    }

    public static function export( $email ) {
        global $wpdb;
        Raffle_Setup::migration_v19_complaints();
        $data = array();
        foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE email = %s', $email ) ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL
            $items = array();
            foreach ( array( 'name', 'email', 'competition', 'message', 'response', 'status', 'created_at' ) as $field ) {
                $items[] = array( 'name' => $field, 'value' => $row->$field );
            }
            $data[] = array( 'group_id' => 'wpraffle-complaints', 'group_label' => __( 'Competition complaints', 'wpraffle' ), 'item_id' => 'complaint-' . $row->id, 'data' => $items );
        }
        return array( 'data' => $data, 'done' => true );
    }

    /** Resolved complaints are anonymised; open ones are kept until resolved. */
    public static function erase( $email ) {
        global $wpdb;
        Raffle_Setup::migration_v19_complaints();
        $removed = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET name = '', email = '', message = '', response = '', competition = '', user_id = 0 WHERE email = %s AND status = 'resolved'", $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL
        $kept    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE email = %s', $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL
        return array(
            'items_removed'  => (bool) $removed,
            'items_retained' => $kept > 0,
            'messages'       => $kept > 0 ? array( __( 'Unresolved complaints are kept until they are resolved.', 'wpraffle' ) ) : array(),
            'done'           => true,
        );
    }
}

Raffle_Complaints::init();
