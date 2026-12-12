<?php
/**
 * Subscribers Management Class
 *
 * Handles subscriber storage, management, and admin display.
 *
 * @package Unstoppable_Newsletters
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Subscribers Class.
 */
class UNSTNE_Subscribers {

    /**
     * Database table name.
     *
     * @var string
     */
    private $table_name;

    /**
     * Constructor.
     */
    public function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'unstne_subscribers';
        
        $this->init_hooks();
    }

    /**
     * Initialize hooks.
     */
    private function init_hooks() {
        // AJAX handlers.
        add_action( 'wp_ajax_unstne_subscribe', array( $this, 'ajax_subscribe' ) );
        add_action( 'wp_ajax_nopriv_unstne_subscribe', array( $this, 'ajax_subscribe' ) );
        add_action( 'wp_ajax_unstne_delete_subscriber', array( $this, 'ajax_delete_subscriber' ) );
        add_action( 'wp_ajax_unstne_export_subscribers', array( $this, 'ajax_export_csv' ) );
        add_action( 'wp_ajax_unstne_resend_confirmation', array( $this, 'ajax_resend_confirmation' ) );

        // Handle confirmation URL.
        add_action( 'template_redirect', array( $this, 'handle_confirmation' ) );
    }

    /**
     * Handle confirmation URL.
     */
    public function handle_confirmation() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public confirmation link, token is the security.
        if ( ! isset( $_GET['unstne_confirm'] ) || ! isset( $_GET['token'] ) ) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public confirmation link, token is the security.
        $token  = sanitize_text_field( wp_unslash( $_GET['token'] ) );
        $result = $this->confirm_subscriber( $token );

        $settings  = get_option( UNSTNE_OPTION_PREFIX . '_settings', array() );
        $site_name = $settings['organization_name'] ?? get_bloginfo( 'name' );

        if ( is_wp_error( $result ) ) {
            wp_die(
                '<div style="max-width: 600px; margin: 50px auto; padding: 20px; font-family: -apple-system, BlinkMacSystemFont, sans-serif; text-align: center;">' .
                '<h1 style="color: #d63638;">&#10006; ' . esc_html__( 'Confirmation Failed', 'unstoppable-newsletters' ) . '</h1>' .
                '<p style="font-size: 16px; color: #666;">' . esc_html( $result->get_error_message() ) . '</p>' .
                '<p><a href="' . esc_url( home_url() ) . '">' . esc_html__( 'Return to website', 'unstoppable-newsletters' ) . '</a></p>' .
                '</div>',
                esc_html__( 'Confirmation Failed', 'unstoppable-newsletters' ),
                array( 'response' => 400 )
            );
        }

        wp_die(
            '<div style="max-width: 600px; margin: 50px auto; padding: 20px; font-family: -apple-system, BlinkMacSystemFont, sans-serif; text-align: center;">' .
            '<h1 style="color: #00a32a;">&#10004; ' . esc_html__( 'Subscription Confirmed!', 'unstoppable-newsletters' ) . '</h1>' .
            '<p style="font-size: 16px; color: #666;">' .
            sprintf(
                /* translators: %s: Site name */
                esc_html__( 'Thank you! Your subscription to the %s newsletter has been confirmed.', 'unstoppable-newsletters' ),
                esc_html( $site_name )
            ) .
            '</p>' .
            '<p><a href="' . esc_url( home_url() ) . '">' . esc_html__( 'Return to website', 'unstoppable-newsletters' ) . '</a></p>' .
            '</div>',
            esc_html__( 'Subscription Confirmed', 'unstoppable-newsletters' ),
            array( 'response' => 200 )
        );
    }

    /**
     * Create database table.
     */
    public static function create_table() {
        global $wpdb;
        $table_name = $wpdb->prefix . 'unstne_subscribers';
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table_name (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            email varchar(255) NOT NULL,
            name varchar(255) DEFAULT '',
            status varchar(20) DEFAULT 'active',
            subscribed_at datetime DEFAULT CURRENT_TIMESTAMP,
            unsubscribed_at datetime DEFAULT NULL,
            confirmed_at datetime DEFAULT NULL,
            confirmation_token varchar(64) DEFAULT NULL,
            ip_address varchar(100) DEFAULT '',
            PRIMARY KEY  (id),
            UNIQUE KEY email (email),
            KEY status (status),
            KEY confirmation_token (confirmation_token)
        ) $charset_collate;";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    /**
     * Check if double opt-in is enabled.
     *
     * @return bool True if double opt-in is required.
     */
    public function is_double_optin_enabled() {
        $settings = get_option( UNSTNE_OPTION_PREFIX . '_settings', array() );
        return isset( $settings['require_confirmation'] ) && 'yes' === $settings['require_confirmation'];
    }

    /**
     * Generate a unique confirmation token.
     *
     * @return string 64-character hex token.
     */
    private function generate_confirmation_token() {
        return bin2hex( random_bytes( 32 ) );
    }

    /**
     * Add a subscriber.
     *
     * @param string $email Subscriber email.
     * @param string $name  Subscriber name.
     * @return int|WP_Error Subscriber ID or error.
     */
    public function add_subscriber( $email, $name = '' ) {
        global $wpdb;

        $email = sanitize_email( $email );
        $name  = sanitize_text_field( $name );

        if ( ! is_email( $email ) ) {
            return new WP_Error( 'invalid_email', __( 'Please enter a valid email address.', 'unstoppable-newsletters' ) );
        }

        $require_confirmation = $this->is_double_optin_enabled();

        // Check if already subscribed.
        $existing = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$this->table_name} WHERE email = %s", $email )
        );

        if ( $existing ) {
            if ( 'active' === $existing->status ) {
                return new WP_Error( 'already_subscribed', __( 'This email is already subscribed.', 'unstoppable-newsletters' ) );
            }

            // If pending and double opt-in enabled, resend confirmation.
            if ( 'pending' === $existing->status && $require_confirmation ) {
                $token = $this->generate_confirmation_token();
                $wpdb->update(
                    $this->table_name,
                    array(
                        'name'               => $name,
                        'confirmation_token' => $token,
                        'subscribed_at'      => current_time( 'mysql' ),
                    ),
                    array( 'id' => $existing->id ),
                    array( '%s', '%s', '%s' ),
                    array( '%d' )
                );
                $this->send_confirmation_email( $email, $name, $token );
                return $existing->id;
            }

            // Reactivate if previously unsubscribed.
            if ( $require_confirmation ) {
                $token = $this->generate_confirmation_token();
                $wpdb->update(
                    $this->table_name,
                    array(
                        'status'             => 'pending',
                        'name'               => $name,
                        'subscribed_at'      => current_time( 'mysql' ),
                        'unsubscribed_at'    => null,
                        'confirmed_at'       => null,
                        'confirmation_token' => $token,
                    ),
                    array( 'id' => $existing->id ),
                    array( '%s', '%s', '%s', '%s', '%s', '%s' ),
                    array( '%d' )
                );
                $this->send_confirmation_email( $email, $name, $token );
            } else {
                $wpdb->update(
                    $this->table_name,
                    array(
                        'status'          => 'active',
                        'name'            => $name,
                        'subscribed_at'   => current_time( 'mysql' ),
                        'unsubscribed_at' => null,
                        'confirmed_at'    => current_time( 'mysql' ),
                    ),
                    array( 'id' => $existing->id ),
                    array( '%s', '%s', '%s', '%s', '%s' ),
                    array( '%d' )
                );
            }
            return $existing->id;
        }

        // Insert new subscriber.
        if ( $require_confirmation ) {
            $token  = $this->generate_confirmation_token();
            $result = $wpdb->insert(
                $this->table_name,
                array(
                    'email'              => $email,
                    'name'               => $name,
                    'status'             => 'pending',
                    'subscribed_at'      => current_time( 'mysql' ),
                    'confirmation_token' => $token,
                    'ip_address'         => $this->get_client_ip(),
                ),
                array( '%s', '%s', '%s', '%s', '%s', '%s' )
            );

            if ( false === $result ) {
                return new WP_Error( 'db_error', __( 'Could not save subscription. Please try again.', 'unstoppable-newsletters' ) );
            }

            $this->send_confirmation_email( $email, $name, $token );
        } else {
            $result = $wpdb->insert(
                $this->table_name,
                array(
                    'email'         => $email,
                    'name'          => $name,
                    'status'        => 'active',
                    'subscribed_at' => current_time( 'mysql' ),
                    'confirmed_at'  => current_time( 'mysql' ),
                    'ip_address'    => $this->get_client_ip(),
                ),
                array( '%s', '%s', '%s', '%s', '%s', '%s' )
            );

            if ( false === $result ) {
                return new WP_Error( 'db_error', __( 'Could not save subscription. Please try again.', 'unstoppable-newsletters' ) );
            }
        }

        return $wpdb->insert_id;
    }

    /**
     * Send confirmation email to subscriber.
     *
     * @param string $email Subscriber email.
     * @param string $name  Subscriber name.
     * @param string $token Confirmation token.
     * @return bool Whether the email was sent.
     */
    private function send_confirmation_email( $email, $name, $token ) {
        $confirm_url = add_query_arg(
            array(
                'unstne_confirm' => '1',
                'token'          => $token,
            ),
            home_url()
        );

        $settings  = get_option( UNSTNE_OPTION_PREFIX . '_settings', array() );
        $site_name = $settings['organization_name'] ?? get_bloginfo( 'name' );

        $subject = sprintf(
            /* translators: %s: Site name */
            __( 'Confirm your subscription to %s', 'unstoppable-newsletters' ),
            $site_name
        );

        /* translators: %s: Subscriber name */
        $greeting = $name ? sprintf( __( 'Hi %s,', 'unstoppable-newsletters' ), $name ) : __( 'Hi there,', 'unstoppable-newsletters' );

        $message = $greeting . "\n\n";
        $message .= sprintf(
            /* translators: %s: Site name */
            __( 'Thank you for subscribing to the %s newsletter!', 'unstoppable-newsletters' ),
            $site_name
        ) . "\n\n";
        $message .= __( 'Please click the link below to confirm your subscription:', 'unstoppable-newsletters' ) . "\n\n";
        $message .= $confirm_url . "\n\n";
        $message .= __( 'If you did not request this subscription, you can safely ignore this email.', 'unstoppable-newsletters' ) . "\n\n";
        $message .= sprintf(
            /* translators: %s: Site name */
            __( 'Thanks,
The %s Team', 'unstoppable-newsletters' ),
            $site_name
        );

        $headers = array( 'Content-Type: text/plain; charset=UTF-8' );

        return wp_mail( $email, $subject, $message, $headers );
    }

    /**
     * Confirm a subscriber by token.
     *
     * @param string $token Confirmation token.
     * @return bool|WP_Error True on success, WP_Error on failure.
     */
    public function confirm_subscriber( $token ) {
        global $wpdb;

        $token = sanitize_text_field( $token );

        if ( empty( $token ) || strlen( $token ) !== 64 ) {
            return new WP_Error( 'invalid_token', __( 'Invalid confirmation link.', 'unstoppable-newsletters' ) );
        }

        $subscriber = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$this->table_name} WHERE confirmation_token = %s", $token )
        );

        if ( ! $subscriber ) {
            return new WP_Error( 'not_found', __( 'This confirmation link is invalid or has already been used.', 'unstoppable-newsletters' ) );
        }

        if ( 'active' === $subscriber->status ) {
            return new WP_Error( 'already_confirmed', __( 'Your subscription is already confirmed.', 'unstoppable-newsletters' ) );
        }

        $result = $wpdb->update(
            $this->table_name,
            array(
                'status'             => 'active',
                'confirmed_at'       => current_time( 'mysql' ),
                'confirmation_token' => null,
            ),
            array( 'id' => $subscriber->id ),
            array( '%s', '%s', '%s' ),
            array( '%d' )
        );

        if ( false === $result ) {
            return new WP_Error( 'db_error', __( 'Could not confirm subscription. Please try again.', 'unstoppable-newsletters' ) );
        }

        return true;
    }

    /**
     * Get client IP address.
     *
     * @return string IP address.
     */
    private function get_client_ip() {
        $ip = '';
        if ( ! empty( $_SERVER['HTTP_CLIENT_IP'] ) ) {
            $ip = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CLIENT_IP'] ) );
        } elseif ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
            $ip = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) );
        } elseif ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
            $ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
        }
        return $ip;
    }

    /**
     * Unsubscribe by email.
     *
     * @param string $email Subscriber email.
     * @return bool Success.
     */
    public function unsubscribe( $email ) {
        global $wpdb;

        $email = sanitize_email( $email );

        return $wpdb->update(
            $this->table_name,
            array(
                'status'          => 'unsubscribed',
                'unsubscribed_at' => current_time( 'mysql' ),
            ),
            array( 'email' => $email ),
            array( '%s', '%s' ),
            array( '%s' )
        );
    }

    /**
     * Delete subscriber.
     *
     * @param int $id Subscriber ID.
     * @return bool Success.
     */
    public function delete_subscriber( $id ) {
        global $wpdb;

        return $wpdb->delete(
            $this->table_name,
            array( 'id' => absint( $id ) ),
            array( '%d' )
        );
    }

    /**
     * Get subscribers.
     *
     * @param array $args Query arguments.
     * @return array Subscribers.
     */
    public function get_subscribers( $args = array() ) {
        global $wpdb;

        $defaults = array(
            'status'   => 'active',
            'per_page' => 20,
            'page'     => 1,
            'orderby'  => 'subscribed_at',
            'order'    => 'DESC',
            'search'   => '',
        );

        $args   = wp_parse_args( $args, $defaults );
        $offset = ( $args['page'] - 1 ) * $args['per_page'];

        $where = array( '1=1' );
        $values = array();

        if ( ! empty( $args['status'] ) && 'all' !== $args['status'] ) {
            $where[]  = 'status = %s';
            $values[] = $args['status'];
        }

        if ( ! empty( $args['search'] ) ) {
            $where[]  = '(email LIKE %s OR name LIKE %s)';
            $search   = '%' . $wpdb->esc_like( $args['search'] ) . '%';
            $values[] = $search;
            $values[] = $search;
        }

        $where_clause = implode( ' AND ', $where );

        $orderby = sanitize_sql_orderby( $args['orderby'] . ' ' . $args['order'] );
        if ( ! $orderby ) {
            $orderby = 'subscribed_at DESC';
        }

        $sql = "SELECT * FROM {$this->table_name} WHERE {$where_clause} ORDER BY {$orderby} LIMIT %d OFFSET %d";
        $values[] = $args['per_page'];
        $values[] = $offset;

        if ( count( $values ) > 2 ) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- All interpolated identifiers are safe: $this->table_name is WP-prefixed, $where_clause is assembled from hardcoded fragments ("status = %s", "(email LIKE %s OR name LIKE %s)") with values bound via prepare(), $orderby goes through sanitize_sql_orderby().
            $results = $wpdb->get_results( $wpdb->prepare( $sql, $values ) );
        } else {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See above; same safe-identifier guarantees.
            $results = $wpdb->get_results( $wpdb->prepare( $sql, $args['per_page'], $offset ) );
        }

        return $results;
    }

    /**
     * Get total subscriber count.
     *
     * @param string $status Status filter.
     * @return int Count.
     */
    public function get_count( $status = 'active' ) {
        global $wpdb;

        if ( 'all' === $status ) {
            return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table_name}" );
        }

        return (int) $wpdb->get_var(
            $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table_name} WHERE status = %s", $status )
        );
    }

    /**
     * AJAX handler for subscribe.
     */
    public function ajax_subscribe() {
        check_ajax_referer( 'unstne_subscribe_nonce', 'nonce' );

        $email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
        $name  = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';

        $result = $this->add_subscriber( $email, $name );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }

        if ( $this->is_double_optin_enabled() ) {
            wp_send_json_success( array( 'message' => __( 'Please check your email to confirm your subscription.', 'unstoppable-newsletters' ) ) );
        }

        wp_send_json_success( array( 'message' => __( 'Thank you for subscribing!', 'unstoppable-newsletters' ) ) );
    }

    /**
     * AJAX handler for resending confirmation email.
     */
    public function ajax_resend_confirmation() {
        check_ajax_referer( 'unstne_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'unstoppable-newsletters' ) ) );
        }

        $id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;

        if ( ! $id ) {
            wp_send_json_error( array( 'message' => __( 'Invalid subscriber ID.', 'unstoppable-newsletters' ) ) );
        }

        global $wpdb;
        $subscriber = $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$this->table_name} WHERE id = %d", $id )
        );

        if ( ! $subscriber ) {
            wp_send_json_error( array( 'message' => __( 'Subscriber not found.', 'unstoppable-newsletters' ) ) );
        }

        if ( 'pending' !== $subscriber->status ) {
            wp_send_json_error( array( 'message' => __( 'This subscriber does not need confirmation.', 'unstoppable-newsletters' ) ) );
        }

        $token = $this->generate_confirmation_token();
        $wpdb->update(
            $this->table_name,
            array( 'confirmation_token' => $token ),
            array( 'id' => $id ),
            array( '%s' ),
            array( '%d' )
        );

        $sent = $this->send_confirmation_email( $subscriber->email, $subscriber->name, $token );

        if ( $sent ) {
            wp_send_json_success( array( 'message' => __( 'Confirmation email sent.', 'unstoppable-newsletters' ) ) );
        } else {
            wp_send_json_error( array( 'message' => __( 'Failed to send email. Please check your email settings.', 'unstoppable-newsletters' ) ) );
        }
    }

    /**
     * AJAX handler for delete subscriber.
     */
    public function ajax_delete_subscriber() {
        check_ajax_referer( 'unstne_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'unstoppable-newsletters' ) ) );
        }

        $id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;

        if ( ! $id ) {
            wp_send_json_error( array( 'message' => __( 'Invalid subscriber ID.', 'unstoppable-newsletters' ) ) );
        }

        $this->delete_subscriber( $id );

        wp_send_json_success( array( 'message' => __( 'Subscriber deleted.', 'unstoppable-newsletters' ) ) );
    }

    /**
     * AJAX handler for CSV export.
     */
    public function ajax_export_csv() {
        check_ajax_referer( 'unstne_admin_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Permission denied.' );
        }

        $subscribers = $this->get_subscribers( array(
            'status'   => 'all',
            'per_page' => 99999,
        ) );

        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename=newsletter-subscribers-' . gmdate( 'Y-m-d' ) . '.csv' );

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming CSV export to php://output; WP_Filesystem is not applicable.
        $output = fopen( 'php://output', 'w' );

        // Header row.
        fputcsv( $output, array( 'Email', 'Name', 'Status', 'Subscribed Date', 'Unsubscribed Date' ) );

        // Data rows.
        foreach ( $subscribers as $sub ) {
            fputcsv( $output, array(
                $sub->email,
                $sub->name,
                $sub->status,
                $sub->subscribed_at,
                $sub->unsubscribed_at,
            ) );
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the streaming php://output handle opened above; WP_Filesystem is not applicable.
        fclose( $output );
        exit;
    }

    /**
     * Render admin subscribers page.
     */
    public function render_admin_page() {
        $current_page = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
        $status       = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( $_GET['status'] ) ) : 'active';
        $search       = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';

        $subscribers = $this->get_subscribers( array(
            'status'   => $status,
            'page'     => $current_page,
            'per_page' => 20,
            'search'   => $search,
        ) );

        $total_active       = $this->get_count( 'active' );
        $total_pending      = $this->get_count( 'pending' );
        $total_unsubscribed = $this->get_count( 'unsubscribed' );
        $total_all          = $this->get_count( 'all' );

        $status_counts = array(
            'active'       => $total_active,
            'pending'      => $total_pending,
            'unsubscribed' => $total_unsubscribed,
            'all'          => $total_all,
        );
        $total_items = $status_counts[ $status ] ?? $total_all;
        $total_pages = ceil( $total_items / 20 );
        ?>
        <div class="wrap">
            <h1 class="wp-heading-inline"><?php esc_html_e( 'Newsletter Subscribers', 'unstoppable-newsletters' ); ?></h1>
            
            <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-ajax.php?action=unstne_export_subscribers' ), 'unstne_admin_nonce', 'nonce' ) ); ?>" class="page-title-action">
                <?php esc_html_e( 'Export CSV', 'unstoppable-newsletters' ); ?>
            </a>

            <hr class="wp-header-end">

            <ul class="subsubsub">
                <li>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=unstne-subscribers&status=all' ) ); ?>" <?php echo 'all' === $status ? 'class="current"' : ''; ?>>
                        <?php esc_html_e( 'All', 'unstoppable-newsletters' ); ?> <span class="count">(<?php echo esc_html( $total_all ); ?>)</span>
                    </a> |
                </li>
                <li>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=unstne-subscribers&status=active' ) ); ?>" <?php echo 'active' === $status ? 'class="current"' : ''; ?>>
                        <?php esc_html_e( 'Active', 'unstoppable-newsletters' ); ?> <span class="count">(<?php echo esc_html( $total_active ); ?>)</span>
                    </a> |
                </li>
                <?php if ( $total_pending > 0 || $this->is_double_optin_enabled() ) : ?>
                <li>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=unstne-subscribers&status=pending' ) ); ?>" <?php echo 'pending' === $status ? 'class="current"' : ''; ?>>
                        <?php esc_html_e( 'Pending', 'unstoppable-newsletters' ); ?> <span class="count">(<?php echo esc_html( $total_pending ); ?>)</span>
                    </a> |
                </li>
                <?php endif; ?>
                <li>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=unstne-subscribers&status=unsubscribed' ) ); ?>" <?php echo 'unsubscribed' === $status ? 'class="current"' : ''; ?>>
                        <?php esc_html_e( 'Unsubscribed', 'unstoppable-newsletters' ); ?> <span class="count">(<?php echo esc_html( $total_unsubscribed ); ?>)</span>
                    </a>
                </li>
            </ul>

            <form method="get">
                <input type="hidden" name="page" value="unstne-subscribers">
                <input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>">
                <p class="search-box">
                    <input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search subscribers...', 'unstoppable-newsletters' ); ?>">
                    <input type="submit" class="button" value="<?php esc_attr_e( 'Search', 'unstoppable-newsletters' ); ?>">
                </p>
            </form>

            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th scope="col" class="column-email"><?php esc_html_e( 'Email', 'unstoppable-newsletters' ); ?></th>
                        <th scope="col" class="column-name"><?php esc_html_e( 'Name', 'unstoppable-newsletters' ); ?></th>
                        <th scope="col" class="column-status"><?php esc_html_e( 'Status', 'unstoppable-newsletters' ); ?></th>
                        <th scope="col" class="column-date"><?php esc_html_e( 'Date', 'unstoppable-newsletters' ); ?></th>
                        <th scope="col" class="column-actions"><?php esc_html_e( 'Actions', 'unstoppable-newsletters' ); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ( empty( $subscribers ) ) : ?>
                        <tr>
                            <td colspan="5"><?php esc_html_e( 'No subscribers found.', 'unstoppable-newsletters' ); ?></td>
                        </tr>
                    <?php else : ?>
                        <?php foreach ( $subscribers as $sub ) : ?>
                            <tr data-id="<?php echo esc_attr( $sub->id ); ?>">
                                <td class="column-email">
                                    <strong><?php echo esc_html( $sub->email ); ?></strong>
                                </td>
                                <td class="column-name"><?php echo esc_html( $sub->name ); ?></td>
                                <td class="column-status">
                                    <span class="unstne-status-<?php echo esc_attr( $sub->status ); ?>">
                                        <?php echo esc_html( ucfirst( $sub->status ) ); ?>
                                    </span>
                                </td>
                                <td class="column-date">
                                    <?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $sub->subscribed_at ) ) ); ?>
                                </td>
                                <td class="column-actions">
                                    <?php if ( 'pending' === $sub->status ) : ?>
                                    <button type="button" class="button button-small unstne-resend-confirmation" data-id="<?php echo esc_attr( $sub->id ); ?>">
                                        <?php esc_html_e( 'Resend', 'unstoppable-newsletters' ); ?>
                                    </button>
                                    <?php endif; ?>
                                    <button type="button" class="button button-small unstne-delete-subscriber" data-id="<?php echo esc_attr( $sub->id ); ?>">
                                        <?php esc_html_e( 'Delete', 'unstoppable-newsletters' ); ?>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <?php if ( $total_pages > 1 ) : ?>
                <div class="tablenav bottom">
                    <div class="tablenav-pages">
                        <?php
                        echo paginate_links( array(
                            'base'      => add_query_arg( 'paged', '%#%' ),
                            'format'    => '',
                            'prev_text' => '&laquo;',
                            'next_text' => '&raquo;',
                            'total'     => $total_pages,
                            'current'   => $current_page,
                        ) );
                        ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <script>
        jQuery(document).ready(function($) {
            $('.unstne-delete-subscriber').on('click', function() {
                if (!confirm('<?php esc_html_e( 'Are you sure you want to delete this subscriber?', 'unstoppable-newsletters' ); ?>')) {
                    return;
                }

                var $button = $(this);
                var id = $button.data('id');

                $.post(ajaxurl, {
                    action: 'unstne_delete_subscriber',
                    id: id,
                    nonce: '<?php echo esc_js( wp_create_nonce( 'unstne_admin_nonce' ) ); ?>'
                }, function(response) {
                    if (response.success) {
                        $button.closest('tr').fadeOut(300, function() {
                            $(this).remove();
                        });
                    } else {
                        alert(response.data.message);
                    }
                });
            });

            $('.unstne-resend-confirmation').on('click', function() {
                var $button = $(this);
                var id = $button.data('id');
                var originalText = $button.text();

                $button.prop('disabled', true).text('<?php esc_html_e( 'Sending...', 'unstoppable-newsletters' ); ?>');

                $.post(ajaxurl, {
                    action: 'unstne_resend_confirmation',
                    id: id,
                    nonce: '<?php echo esc_js( wp_create_nonce( 'unstne_admin_nonce' ) ); ?>'
                }, function(response) {
                    if (response.success) {
                        $button.text('<?php esc_html_e( 'Sent!', 'unstoppable-newsletters' ); ?>');
                        setTimeout(function() {
                            $button.prop('disabled', false).text(originalText);
                        }, 2000);
                    } else {
                        alert(response.data.message);
                        $button.prop('disabled', false).text(originalText);
                    }
                });
            });
        });
        </script>

        <style>
            .unstne-status-active { color: #46b450; font-weight: 600; }
            .unstne-status-pending { color: #dba617; font-weight: 600; }
            .unstne-status-unsubscribed { color: #dc3232; }
            .column-email { width: 25%; }
            .column-name { width: 15%; }
            .column-status { width: 12%; }
            .column-date { width: 18%; }
            .column-actions { width: 20%; }
            .column-actions .button { margin-right: 5px; }
        </style>
        <?php
    }
}
