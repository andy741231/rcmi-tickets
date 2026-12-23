<?php
/**
 * Admin settings page for RCMI Tickets.
 *
 * Adds a "Tickets" submenu under the Tickets top-level menu showing:
 *   - Setup status (whether the [rcmi_tickets] shortcode page exists)
 *   - A one-click "Create Tickets Page" button
 *   - Current shortcode page link
 *   - Database schema version
 *   - Files left over from deleted tickets, with a way to delete them
 *   - GitHub update status + "Check for updates" button
 *
 * Also adds:
 *   - A "Check for updates" action link on the Plugins page row
 *   - A "Settings" action link on the Plugins page row
 */

if (!defined('ABSPATH')) {
    exit;
}

// ============================================================
// Form handling — must run on admin_init (before any HTML output)
// so wp_safe_redirect() doesn't hit "headers already sent".
// ============================================================

/**
 * Handle "Create Tickets Page" and "Recreate Tickets Page" form
 * submissions. Runs on admin_init so the redirect happens before
 WordPress sends the admin page header.
 */
function rcmi_tickets_handle_page_form() {
    if (!current_user_can('manage_options')) {
        return;
    }

    // Create page
    if (isset($_POST['rcmi_tickets_create_page']) && check_admin_referer('rcmi_tickets_create_page')) {
        $page_id = wp_insert_post([
            'post_title'   => __('Tickets', 'rcmi-tickets'),
            'post_content' => '[rcmi_tickets]',
            'post_status'  => 'publish',
            'post_type'    => 'page',
            'post_name'    => 'tickets',
        ]);

        if (!is_wp_error($page_id)) {
            delete_transient('rcmi_tickets_app_url');
            wp_safe_redirect(add_query_arg('rcmi_tickets_page_created', $page_id, admin_url('admin.php?page=rcmi-tickets')));
            exit;
        }

        // Error — redirect back with error message in query arg
        wp_safe_redirect(add_query_arg('rcmi_tickets_page_error', urlencode($page_id->get_error_message()), admin_url('admin.php?page=rcmi-tickets')));
        exit;
    }

    // Recreate page (delete old + create new)
    if (isset($_POST['rcmi_tickets_recreate_page']) && check_admin_referer('rcmi_tickets_recreate_page')) {
        $old_id = absint($_POST['rcmi_tickets_old_page_id']);
        if ($old_id) {
            wp_delete_post($old_id, true);
            delete_transient('rcmi_tickets_app_url');
        }
        $page_id = wp_insert_post([
            'post_title'   => __('Tickets', 'rcmi-tickets'),
            'post_content' => '[rcmi_tickets]',
            'post_status'  => 'publish',
            'post_type'    => 'page',
            'post_name'    => 'tickets',
        ]);

        if (!is_wp_error($page_id)) {
            delete_transient('rcmi_tickets_app_url');
            wp_safe_redirect(add_query_arg('rcmi_tickets_page_created', $page_id, admin_url('admin.php?page=rcmi-tickets')));
            exit;
        }

        wp_safe_redirect(add_query_arg('rcmi_tickets_page_error', urlencode($page_id->get_error_message()), admin_url('admin.php?page=rcmi-tickets')));
        exit;
    }

    // Email identity (Tickets → Email tab)
    if (isset($_POST['rcmi_tickets_save_mail']) && check_admin_referer('rcmi_tickets_save_mail')) {
        $base    = admin_url('admin.php?page=rcmi-tickets&tab=email');
        $raw_adr = isset($_POST['rcmi_tickets_from_email']) ? trim((string) wp_unslash($_POST['rcmi_tickets_from_email'])) : '';
        $email   = sanitize_email($raw_adr);
        if ('' !== $raw_adr && !is_email($email)) {
            wp_safe_redirect(add_query_arg('rcmi_tickets_mail_err', urlencode('Enter a valid From email address.'), $base));
            exit;
        }
        $name = isset($_POST['rcmi_tickets_from_name'])
            ? substr(trim(preg_replace('/[\r\n]+/', ' ', wp_strip_all_tags((string) wp_unslash($_POST['rcmi_tickets_from_name'])))), 0, 150)
            : '';
        update_option('rcmi_tickets_mail', [
            'from_name'  => $name,
            'from_email' => '' !== $email ? $email : 'uhrcmi@uh.edu',
        ]);
        wp_safe_redirect(add_query_arg('rcmi_tickets_mail_saved', '1', $base));
        exit;
    }

    // Files left over from deleted tickets (Tickets → Info & Updates tab)
    if (isset($_POST['rcmi_tickets_delete_leftovers']) && check_admin_referer('rcmi_tickets_delete_leftovers')) {
        $result = rcmi_tickets_delete_leftover_uploads(array_map('absint', (array) ($_POST['rcmi_tickets_leftovers'] ?? [])));
        wp_safe_redirect(add_query_arg([
            'rcmi_tickets_files_deleted' => count($result['deleted']),
            'rcmi_tickets_files_failed'  => count($result['failed']),
        ], admin_url('admin.php?page=rcmi-tickets&tab=info')));
        exit;
    }
}
add_action('admin_init', 'rcmi_tickets_handle_page_form');

// ============================================================
// Admin menu
// ============================================================

add_action('admin_menu', function () {
    add_menu_page(
        __('RCMI Tickets', 'rcmi-tickets'),
        __('Tickets', 'rcmi-tickets'),
        'manage_options',
        'rcmi-tickets',
        'rcmi_tickets_render_settings_page',
        'dashicons-tickets-alt',
        30
    );
});

// ============================================================
// Settings page render
// ============================================================

function rcmi_tickets_render_settings_page() {
    $tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'setup';
    $shortcode_page_id = rcmi_tickets_find_shortcode_page();
    $created = isset($_GET['rcmi_tickets_page_created']) ? absint($_GET['rcmi_tickets_page_created']) : 0;
    $page_error = isset($_GET['rcmi_tickets_page_error']) ? urldecode(sanitize_text_field($_GET['rcmi_tickets_page_error'])) : '';

    ?>
    <div class="wrap">
        <h1><span class="dashicons dashicons-tickets-alt" style="font-size:28px;width:28px;height:28px;vertical-align:middle;color:#C8102E;"></span> <?php esc_html_e('RCMI Tickets', 'rcmi-tickets'); ?></h1>

        <?php if ($created): ?>
            <div class="notice notice-success is-dismissible">
                <p><?php echo wp_kses_post(sprintf(
                    /* translators: %s: edit page URL */
                    __('Tickets page created successfully! <a href="%s">View it</a> or <a href="%s">edit it</a>.', 'rcmi-tickets'),
                    esc_url(get_permalink($created)),
                    esc_url(admin_url('post.php?post=' . $created . '&action=edit'))
                )); ?></p>
            </div>
        <?php endif; ?>

        <?php if ($page_error): ?>
            <div class="notice notice-error is-dismissible">
                <p><strong><?php esc_html_e('Error creating tickets page:', 'rcmi-tickets'); ?></strong> <?php echo esc_html($page_error); ?></p>
            </div>
        <?php endif; ?>

        <h2 class="nav-tab-wrapper">
            <a href="<?php echo esc_url(admin_url('admin.php?page=rcmi-tickets&tab=setup')); ?>" class="nav-tab <?php echo $tab === 'setup' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e('Setup', 'rcmi-tickets'); ?></a>
            <a href="<?php echo esc_url(admin_url('admin.php?page=rcmi-tickets&tab=email')); ?>" class="nav-tab <?php echo $tab === 'email' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e('Email', 'rcmi-tickets'); ?></a>
            <a href="<?php echo esc_url(admin_url('admin.php?page=rcmi-tickets&tab=info')); ?>" class="nav-tab <?php echo $tab === 'info' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e('Info & Updates', 'rcmi-tickets'); ?></a>
        </h2>

        <?php if ($tab === 'email'): ?>
            <?php rcmi_tickets_render_email_tab(); ?>
        <?php elseif ($tab === 'setup'): ?>
            <?php rcmi_tickets_render_setup_tab($shortcode_page_id); ?>
        <?php else: ?>
            <?php rcmi_tickets_render_info_tab(); ?>
        <?php endif; ?>
    </div>
    <?php
}

// ============================================================
// Setup tab
// ============================================================

function rcmi_tickets_render_setup_tab($shortcode_page_id) {
    ?>
    <div style="max-width:800px;margin-top:20px;">

        <?php if ($shortcode_page_id): ?>
            <!-- Shortcode page exists -->
            <div class="card" style="max-width:none;border-left:4px solid #00B388;">
                <h2 class="title" style="color:#00B388;"><?php esc_html_e('Setup Complete', 'rcmi-tickets'); ?></h2>
                <p><?php esc_html_e('The ticket system is ready. A page with the [rcmi_tickets] shortcode has been found.', 'rcmi-tickets'); ?></p>
                <p>
                    <strong><?php esc_html_e('Page:', 'rcmi-tickets'); ?></strong>
                    <a href="<?php echo esc_url(get_permalink($shortcode_page_id)); ?>" target="_blank"><?php echo esc_html(get_the_title($shortcode_page_id)); ?></a>
                    &nbsp;&nbsp;
                    <a href="<?php echo esc_url(admin_url('post.php?post=' . $shortcode_page_id . '&action=edit')); ?>" class="button button-small"><?php esc_html_e('Edit page', 'rcmi-tickets'); ?></a>
                </p>
                <p style="color:#666;font-size:13px;">
                    <?php esc_html_e('Shortcode used:', 'rcmi-tickets'); ?>
                    <code>[rcmi_tickets]</code>
                </p>
            </div>

            <h3><?php esc_html_e('How it works', 'rcmi-tickets'); ?></h3>
            <ul style="list-style:disc;padding-left:20px;">
                <li><?php echo wp_kses_post(__('Users visit the tickets page and sign in with their WordPress account.', 'rcmi-tickets')); ?></li>
                <li><?php echo wp_kses_post(__('Users with the <strong>Ticket User</strong> role can view and create tickets.', 'rcmi-tickets')); ?></li>
                <li><?php echo wp_kses_post(__('Users with the <strong>Ticket Manager</strong> role can manage all tickets, change statuses, and assign tickets.', 'rcmi-tickets')); ?></li>
                <li><?php echo wp_kses_post(__('Administrators automatically have all ticket management capabilities.', 'rcmi-tickets')); ?></li>
            </ul>

            <h3><?php esc_html_e('Test users', 'rcmi-tickets'); ?></h3>
            <p style="color:#666;font-size:13px;"><?php esc_html_e('Create test users with these roles to try the system:', 'rcmi-tickets'); ?></p>
            <table class="widefat" style="max-width:600px;">
                <thead>
                    <tr><th><?php esc_html_e('Role', 'rcmi-tickets'); ?></th><th><?php esc_html_e('Capabilities', 'rcmi-tickets'); ?></th></tr>
                </thead>
                <tbody>
                    <tr><td><code>rcmi_ticket_user</code></td><td><?php esc_html_e('View & create tickets', 'rcmi-tickets'); ?></td></tr>
                    <tr><td><code>rcmi_ticket_manager</code></td><td><?php esc_html_e('View, create, manage, assign, change status', 'rcmi-tickets'); ?></td></tr>
                </tbody>
            </table>

        <?php else: ?>
            <!-- No shortcode page found -->
            <div class="card" style="max-width:none;border-left:4px solid #C8102E;">
                <h2 class="title" style="color:#C8102E;"><?php esc_html_e('Setup Required', 'rcmi-tickets'); ?></h2>
                <p><?php echo wp_kses_post(__('No page with the <code>[rcmi_tickets]</code> shortcode was found. The ticket system needs a page to display on.', 'rcmi-tickets')); ?></p>

                <form method="post" action="">
                    <?php wp_nonce_field('rcmi_tickets_create_page'); ?>
                    <p>
                        <button type="submit" name="rcmi_tickets_create_page" class="button button-primary button-large">
                            <span class="dashicons dashicons-plus-alt" style="vertical-align:middle;margin-right:4px;"></span>
                            <?php esc_html_e('Create Tickets Page Automatically', 'rcmi-tickets'); ?>
                        </button>
                    </p>
                    <p style="color:#666;font-size:13px;">
                        <?php esc_html_e('This will create a published page titled "Tickets" with the [rcmi_tickets] shortcode.', 'rcmi-tickets'); ?>
                    </p>
                </form>

                <hr style="border:none;border-top:1px solid #ddd;margin:20px 0;">

                <h3><?php esc_html_e('Or create it manually', 'rcmi-tickets'); ?></h3>
                <ol style="list-style:decimal;padding-left:20px;">
                    <li><?php echo wp_kses_post(__('Go to <a href="' . esc_url(admin_url('post-new.php?post_type=page')) . '">Pages &rarr; Add New</a>', 'rcmi-tickets')); ?></li>
                    <li><?php echo wp_kses_post(__('Title the page (e.g. "Tickets")', 'rcmi-tickets')); ?></li>
                    <li><?php echo wp_kses_post(__('Add this shortcode to the page content: <code>[rcmi_tickets]</code>', 'rcmi-tickets')); ?></li>
                    <li><?php echo wp_kses_post(__('Publish the page', 'rcmi-tickets')); ?></li>
                </ol>
            </div>
        <?php endif; ?>

    </div>
    <?php
}

// ============================================================
// Email tab — sender identity for ticket notification mail
// ============================================================

function rcmi_tickets_render_email_tab() {
    $opt = get_option('rcmi_tickets_mail', []);
    if (!is_array($opt)) {
        $opt = [];
    }
    $from_name  = isset($opt['from_name']) && '' !== trim((string) $opt['from_name']) ? $opt['from_name'] : 'RCMI at University of Houston';
    $from_email = isset($opt['from_email']) && '' !== trim((string) $opt['from_email']) ? $opt['from_email'] : 'uhrcmi@uh.edu';
    ?>
    <div style="max-width:800px;margin-top:20px;">
        <h2><?php esc_html_e('Email Identity', 'rcmi-tickets'); ?></h2>

        <?php if (isset($_GET['rcmi_tickets_mail_saved'])): ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Email settings saved.', 'rcmi-tickets'); ?></p></div>
        <?php endif; ?>
        <?php if (isset($_GET['rcmi_tickets_mail_err'])): ?>
            <div class="notice notice-error is-dismissible"><p><?php echo esc_html(urldecode((string) $_GET['rcmi_tickets_mail_err'])); ?></p></div>
        <?php endif; ?>

        <p><?php esc_html_e('Ticket notification emails (new ticket, assignment, mentions, due dates, approvals) are sent from this mailbox so recipient replies reach the program team. Other site email — password resets, admin notices — still uses the site-wide donotreply@uh.edu default.', 'rcmi-tickets'); ?></p>

        <form method="post" action="">
            <?php wp_nonce_field('rcmi_tickets_save_mail'); ?>
            <table class="form-table" role="presentation" style="max-width:600px;">
                <tr>
                    <th scope="row"><label for="rcmi_tickets_from_name"><?php esc_html_e('From name', 'rcmi-tickets'); ?></label></th>
                    <td><input type="text" id="rcmi_tickets_from_name" name="rcmi_tickets_from_name" class="regular-text" maxlength="150" value="<?php echo esc_attr($from_name); ?>" /></td>
                </tr>
                <tr>
                    <th scope="row"><label for="rcmi_tickets_from_email"><?php esc_html_e('From email', 'rcmi-tickets'); ?></label></th>
                    <td>
                        <input type="email" id="rcmi_tickets_from_email" name="rcmi_tickets_from_email" class="regular-text" maxlength="254" value="<?php echo esc_attr($from_email); ?>" />
                        <p class="description"><?php esc_html_e('The campus mail relay must accept this sender — use a real @uh.edu mailbox. Clearing the field falls back to uhrcmi@uh.edu.', 'rcmi-tickets'); ?></p>
                    </td>
                </tr>
            </table>
            <p><button type="submit" name="rcmi_tickets_save_mail" class="button button-primary"><?php esc_html_e('Save email settings', 'rcmi-tickets'); ?></button></p>
        </form>
        <p style="color:#666;font-size:13px;"><?php esc_html_e('Per-notification subjects are built into each email type; code-level override for the sender: the rcmi_tickets_mail_from filter.', 'rcmi-tickets'); ?></p>
    </div>
    <?php
}

// ============================================================
// Info & Updates tab
// ============================================================

function rcmi_tickets_render_info_tab() {
    $db_version = get_option('rcmi_tickets_db_version', '0');
    $installed_sha = get_option('rcmi_tickets_installed_sha');
    $commit = rcmi_tickets_get_github_commit();
    $update_available = $commit && $commit['sha'] !== ($installed_sha ?: RCMI_TICKETS_VERSION);

    // Count tickets
    global $wpdb;
    $ticket_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}rcmi_tickets");

    // Count users by role
    $user_count = (int) (new WP_User_Query(['role' => 'rcmi_ticket_user', 'fields' => 'ID', 'number' => -1]))->get_total();
    $manager_count = (int) (new WP_User_Query(['role' => 'rcmi_ticket_manager', 'fields' => 'ID', 'number' => -1]))->get_total();

    $leftover = rcmi_tickets_leftover_uploads();
    if (null === $leftover) {
        $leftover_status = __('Could not check: the ticket list could not be read.', 'rcmi-tickets');
    } elseif ($leftover) {
        /* translators: %d: number of deleted tickets */
        $leftover_status = sprintf(_n('From %d deleted ticket, listed below', 'From %d deleted tickets, listed below', count($leftover), 'rcmi-tickets'), count($leftover));
    } else {
        $leftover_status = __('None', 'rcmi-tickets');
    }

    ?>
    <div style="max-width:800px;margin-top:20px;">

        <h2><?php esc_html_e('System Information', 'rcmi-tickets'); ?></h2>
        <table class="widefat" style="max-width:600px;">
            <tbody>
                <tr><td><strong><?php esc_html_e('Plugin version', 'rcmi-tickets'); ?></strong></td><td><code><?php echo esc_html(RCMI_TICKETS_VERSION); ?></code></td></tr>
                <tr><td><strong><?php esc_html_e('Database schema', 'rcmi-tickets'); ?></strong></td><td><code>v<?php echo esc_html($db_version); ?></code></td></tr>
                <tr><td><strong><?php esc_html_e('PHP version', 'rcmi-tickets'); ?></strong></td><td><code><?php echo esc_html(PHP_VERSION); ?></code></td></tr>
                <tr><td><strong><?php esc_html_e('Tickets in database', 'rcmi-tickets'); ?></strong></td><td><?php echo (int) $ticket_count; ?></td></tr>
                <tr><td><strong><?php esc_html_e('Ticket users', 'rcmi-tickets'); ?></strong></td><td><?php echo (int) $user_count; ?></td></tr>
                <tr><td><strong><?php esc_html_e('Ticket managers', 'rcmi-tickets'); ?></strong></td><td><?php echo (int) $manager_count; ?></td></tr>
                <tr><td><strong><?php esc_html_e('Leftover files', 'rcmi-tickets'); ?></strong></td><td><?php echo esc_html($leftover_status); ?></td></tr>
            </tbody>
        </table>

        <?php rcmi_tickets_render_leftover_files($leftover ?: []); ?>

        <h2 style="margin-top:30px;"><?php esc_html_e('GitHub Updates', 'rcmi-tickets'); ?></h2>
        <table class="widefat" style="max-width:600px;">
            <tbody>
                <tr>
                    <td><strong><?php esc_html_e('Repository', 'rcmi-tickets'); ?></strong></td>
                    <td><a href="https://github.com/<?php echo esc_attr(RCMI_TICKETS_GITHUB_USER); ?>/<?php echo esc_attr(RCMI_TICKETS_GITHUB_REPO); ?>" target="_blank"><?php echo esc_html(RCMI_TICKETS_GITHUB_USER . '/' . RCMI_TICKETS_GITHUB_REPO); ?></a></td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('Installed commit', 'rcmi-tickets'); ?></strong></td>
                    <td><code><?php echo esc_html($installed_sha ? substr($installed_sha, 0, 7) : RCMI_TICKETS_VERSION); ?></code></td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('Latest commit', 'rcmi-tickets'); ?></strong></td>
                    <td>
                        <?php if ($commit): ?>
                            <code><?php echo esc_html($commit['short_sha']); ?></code>
                            <br><small style="color:#666;"><?php echo esc_html($commit['message']); ?></small>
                        <?php else: ?>
                            <em><?php esc_html_e('Unable to fetch (check your connection)', 'rcmi-tickets'); ?></em>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <td><strong><?php esc_html_e('Update status', 'rcmi-tickets'); ?></strong></td>
                    <td>
                        <?php if ($update_available): ?>
                            <span style="color:#C8102E;font-weight:600;">&#9888; <?php esc_html_e('Update available', 'rcmi-tickets'); ?></span>
                        <?php else: ?>
                            <span style="color:#00B388;font-weight:600;">&#10003; <?php esc_html_e('Up to date', 'rcmi-tickets'); ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
            </tbody>
        </table>

        <p style="margin-top:15px;">
            <a href="<?php echo esc_url(add_query_arg('rcmi_tickets_check_updates', '1', admin_url('admin.php?page=rcmi-tickets&tab=info'))); ?>" class="button button-secondary">
                <span class="dashicons dashicons-update" style="vertical-align:middle;margin-right:4px;"></span>
                <?php esc_html_e('Check for updates', 'rcmi-tickets'); ?>
            </a>
            <?php if ($update_available): ?>
                <a href="<?php echo esc_url(admin_url('plugins.php')); ?>" class="button button-primary">
                    <?php esc_html_e('Go to Plugins to update', 'rcmi-tickets'); ?>
                </a>
            <?php endif; ?>
        </p>

        <?php if (isset($_GET['rcmi_tickets_checked'])): ?>
            <div class="notice notice-success is-dismissible" style="margin-top:15px;">
                <p><?php esc_html_e('Update check completed. See status above.', 'rcmi-tickets'); ?></p>
            </div>
        <?php endif; ?>

    </div>
    <?php
}

/**
 * The result of the last cleanup, and the files left over from deleted tickets.
 *
 * @param array $leftover [ticket ID => file paths]
 */
function rcmi_tickets_render_leftover_files(array $leftover) {
    if (isset($_GET['rcmi_tickets_files_deleted'], $_GET['rcmi_tickets_files_failed'])) {
        $deleted = absint($_GET['rcmi_tickets_files_deleted']);
        $failed = absint($_GET['rcmi_tickets_files_failed']);
        if ($deleted) {
            /* translators: %d: number of deleted tickets */
            $text = sprintf(_n('Deleted the files of %d ticket.', 'Deleted the files of %d tickets.', $deleted, 'rcmi-tickets'), $deleted);
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($text) . '</p></div>';
        }
        if ($failed) {
            /* translators: %d: number of deleted tickets */
            $text = sprintf(_n('The files of %d ticket could not all be deleted. They may be in use; try again later.', 'The files of %d tickets could not all be deleted. They may be in use; try again later.', $failed, 'rcmi-tickets'), $failed);
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($text) . '</p></div>';
        }
        if (!$deleted && !$failed) {
            echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__('Nothing was deleted. Select at least one ticket from the list.', 'rcmi-tickets') . '</p></div>';
        }
    }
    if (!$leftover) {
        return;
    }
    ?>
    <h2 style="margin-top:30px;"><?php esc_html_e('Leftover files', 'rcmi-tickets'); ?></h2>
    <p><?php echo wp_kses_post(__('These tickets are no longer in the database, but their uploaded files are still on the server, in <code>wp-content/uploads/rcmi-tickets</code>. Each ticket has a folder there named after its number. If you just restored a backup, make sure no tickets are missing before you delete anything here.', 'rcmi-tickets')); ?></p>
    <form method="post" action="" onsubmit="return !this.querySelector('tbody :checked') || confirm('<?php echo esc_js(__('Delete the files of the selected tickets? This cannot be undone.', 'rcmi-tickets')); ?>');">
        <?php wp_nonce_field('rcmi_tickets_delete_leftovers'); ?>
        <table class="widefat striped" style="max-width:600px;">
            <thead>
                <tr>
                    <td class="check-column"><input type="checkbox" aria-label="<?php esc_attr_e('Select all', 'rcmi-tickets'); ?>"></td>
                    <th><?php esc_html_e('Ticket', 'rcmi-tickets'); ?></th>
                    <th><?php esc_html_e('Files', 'rcmi-tickets'); ?></th>
                    <th><?php esc_html_e('Size', 'rcmi-tickets'); ?></th>
                    <th><?php esc_html_e('Last added', 'rcmi-tickets'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($leftover as $id => $files): ?>
                    <?php $types = implode(', ', array_unique(array_filter(array_map(function ($file) { return pathinfo($file, PATHINFO_EXTENSION); }, $files)))); ?>
                    <tr>
                        <th scope="row" class="check-column"><input type="checkbox" id="rcmi-leftover-<?php echo (int) $id; ?>" name="rcmi_tickets_leftovers[]" value="<?php echo (int) $id; ?>"></th>
                        <td><label for="rcmi-leftover-<?php echo (int) $id; ?>">#<?php echo (int) $id; ?></label></td>
                        <td><?php echo esc_html(count($files) . ($types ? " ($types)" : '')); ?></td>
                        <td><?php echo esc_html(size_format(array_sum(array_map('filesize', $files)))); ?></td>
                        <td><?php echo esc_html($files ? wp_date(get_option('date_format'), max(array_map('filemtime', $files))) : '—'); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p><button type="submit" name="rcmi_tickets_delete_leftovers" class="button"><?php esc_html_e('Delete selected files', 'rcmi-tickets'); ?></button></p>
    </form>
    <?php
}

// ============================================================
// Helpers
// ============================================================

/**
 * Find the page ID that contains the [rcmi_tickets] shortcode.
 *
 * @return int Page ID, or 0 if not found.
 */
function rcmi_tickets_find_shortcode_page() {
    $candidates = get_posts([
        'post_type'      => 'page',
        'post_status'    => 'publish',
        's'              => '[rcmi_tickets]',
        'posts_per_page' => 5,
        'fields'         => 'ids',
    ]);

    foreach ($candidates as $page_id) {
        if (has_shortcode(get_post($page_id)->post_content, 'rcmi_tickets')) {
            return (int) $page_id;
        }
    }

    return 0;
}

// ============================================================
// Plugin action links (Plugins page row)
// ============================================================

/**
 * Add "Settings" and "Check for updates" links to the plugin's
 * action row on the Plugins page.
 */
function rcmi_tickets_add_action_links($links, $file) {
    if (plugin_basename(RCMI_TICKETS_FILE) !== $file) {
        return $links;
    }

    // Settings link
    $settings_link = '<a href="' . esc_url(admin_url('admin.php?page=rcmi-tickets')) . '">' . __('Settings', 'rcmi-tickets') . '</a>';

    // Check for updates link
    $check_url = add_query_arg('rcmi_tickets_check_updates', '1', admin_url('plugins.php'));
    $check_link = '<a href="' . esc_url($check_url) . '">' . __('Check for updates', 'rcmi-tickets') . '</a>';

    // Prepend so they appear first
    array_unshift($links, $check_link);
    array_unshift($links, $settings_link);

    return $links;
}
add_filter('plugin_action_links_' . plugin_basename(RCMI_TICKETS_FILE), 'rcmi_tickets_add_action_links', 10, 2);
