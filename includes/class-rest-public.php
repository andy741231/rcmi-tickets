<?php
/**
 * Public REST API endpoints for guest ticket submission.
 *
 * Endpoints:
 *   GET  /public/meta    — form fields, priorities, allowed mime types (no auth)
 *   POST /public/submit  — create a ticket from a guest (no auth, honeypot + rate limit)
 *
 * @package RCMI_Tickets
 */

if (!defined('ABSPATH')) {
    exit;
}

function rcmi_tickets_register_public_routes() {
    $namespace = 'rcmi/v1';

    register_rest_route($namespace, '/public/meta', [
        [
            'methods'             => 'GET',
            'callback'            => 'rcmi_tickets_handle_public_meta',
            'permission_callback' => '__return_true',
        ],
    ]);

    register_rest_route($namespace, '/public/submit', [
        [
            'methods'             => 'POST',
            'callback'            => 'rcmi_tickets_handle_public_submit',
            'permission_callback' => 'rcmi_tickets_public_submit_permission',
            'args'                => [
                'submitter_name'  => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field'],
                'submitter_email' => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_email'],
                'title'           => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field'],
                'description'     => ['type' => 'string', 'required' => false, 'sanitize_callback' => 'wp_kses_post'],
                'form_answers'    => ['type' => 'object', 'default' => []],
                'website'         => ['type' => 'string', 'default' => ''],  // honeypot
            ],
        ],
    ]);

    // View endpoint: read-only access for external users with a view token
    register_rest_route($namespace, '/public/tickets/(?P<ticket_id>\d+)', [
        [
            'methods'             => 'GET',
            'callback'            => 'rcmi_tickets_handle_public_view_get',
            'permission_callback' => '__return_true',
            'args'                => [
                'ticket_id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
                'token'     => ['required' => true, 'type' => 'string'],
            ],
        ],
    ]);

    register_rest_route($namespace, '/public/tickets/(?P<ticket_id>\d+)/revision', [
        [
            'methods'             => 'GET',
            'callback'            => 'rcmi_tickets_handle_public_revision_get',
            'permission_callback' => '__return_true',
            'args'                => [
                'ticket_id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
                'token'     => ['required' => true, 'type' => 'string'],
            ],
        ],
        [
            'methods'             => 'PUT',
            'callback'            => 'rcmi_tickets_handle_public_revision_update',
            'permission_callback' => '__return_true',
            'args'                => [
                'ticket_id'    => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
                'token'        => ['required' => true, 'type' => 'string'],
                'form_answers' => ['required' => true, 'type' => 'object'],
            ],
        ],
    ]);

    register_rest_route($namespace, '/public/attachments/(?P<ticket_id>\d+)', [
        [
            'methods'             => 'POST',
            'callback'            => 'rcmi_tickets_handle_public_attachment_upload',
            'permission_callback' => '__return_true',
            'args'                => [
                'ticket_id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
                'token'     => ['required' => true, 'type' => 'string'],
            ],
        ],
    ]);

    register_rest_route($namespace, '/public/attachments/(?P<ticket_id>\d+)/(?P<id>\d+)', [
        [
            'methods'             => 'DELETE',
            'callback'            => 'rcmi_tickets_handle_public_attachment_delete',
            'permission_callback' => '__return_true',
            'args'                => [
                'ticket_id'    => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
                'id'           => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
                'token'        => ['required' => true, 'type' => 'string'],
                'delete_token' => ['required' => true, 'type' => 'string'],
            ],
        ],
    ]);

    // Public comment endpoints (token-based auth for external users)
    register_rest_route($namespace, '/public/tickets/(?P<ticket_id>\d+)/comments', [
        [
            'methods'             => 'GET',
            'callback'            => 'rcmi_tickets_handle_public_comment_list',
            'permission_callback' => '__return_true',
            'args'                => [
                'ticket_id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
                'token'     => ['required' => true, 'type' => 'string'],
            ],
        ],
        [
            'methods'             => 'POST',
            'callback'            => 'rcmi_tickets_handle_public_comment_create',
            'permission_callback' => '__return_true',
            'args'                => [
                'ticket_id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
                'token'     => ['required' => true, 'type' => 'string'],
                'body'      => ['type' => 'string', 'sanitize_callback' => 'rcmi_tickets_sanitize_comment_body'],
                'parent_id' => ['type' => 'integer'],
                'attachment_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
            ],
        ],
    ]);

    // Public mentionable-users: lets external submitters @mention staff
    register_rest_route($namespace, '/public/tickets/(?P<ticket_id>\d+)/mentionable-users', [
        [
            'methods'             => 'GET',
            'callback'            => 'rcmi_tickets_handle_public_mentionable_users',
            'permission_callback' => '__return_true',
            'args'                => [
                'ticket_id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
                'token'     => ['required' => true, 'type' => 'string'],
            ],
        ],
    ]);
}

add_action('rest_api_init', 'rcmi_tickets_register_public_routes');

/**
 * Permission callback for anonymous ticket submission. Public submissions
 * are disabled by default (SSO-only policy); a manager can re-enable them
 * via Form Builder → Settings → "Allow public submissions".
 */
function rcmi_tickets_public_submit_permission() {
    if (!rcmi_tickets_public_submissions_enabled()) {
        return new WP_Error(
            'rcmi_tickets_public_closed',
            'Public submissions are currently closed. Please sign in with your UH account.',
            ['status' => 403]
        );
    }
    return true;
}

/**
 * Public meta: form fields, priorities, allowed file endings.
 * No user-specific data is exposed.
 */
function rcmi_tickets_handle_public_meta() {
    $form_fields = rcmi_tickets_get_all_form_fields();

    return new WP_REST_Response([
        'form_fields'         => $form_fields,
        'priorities'          => ['Low', 'Medium', 'High', 'Urgent'],
        'allowed_extensions'  => rcmi_tickets_allowed_upload_extensions(),
        'is_public'           => true,
        'public_success'      => rcmi_tickets_get_success_message(),
        'allow_public_submit' => rcmi_tickets_public_submissions_enabled(),
    ], 200);
}

/**
 * Public ticket submission with honeypot + rate limiting.
 */
function rcmi_tickets_handle_public_submit($request) {
    global $wpdb;
    $now = current_time('mysql');

    // ── Honeypot: if the hidden "website" field is filled, it's a bot ──
    $honeypot = $request['website'] ?? '';
    if (!empty($honeypot)) {
        // Pretend success so bots don't retry
        return new WP_REST_Response(['id' => 0, 'message' => 'Thank you for your submission.'], 201);
    }

    // ── Validate email ──
    $submitter_email = $request['submitter_email'];
    if (!is_email($submitter_email)) {
        return new WP_Error('rcmi_tickets_invalid_email', 'A valid email address is required.', ['status' => 400]);
    }

    // ── Rate limit: max 25 submissions per IP per hour ──
    $ip = rcmi_tickets_get_client_ip();
    $transient_key = 'rcmi_pub_rl_' . md5($ip);
    $count = (int) get_transient($transient_key);
    if ($count >= 25) {
        return new WP_Error('rcmi_tickets_rate_limited', 'Too many submissions from your IP. Please try again later.', ['status' => 429]);
    }

    $title = $request['title'];
    $description = $request['description'] ?? '';
    $submitter_name = $request['submitter_name'];
    $form_answers = $request['form_answers'] ?? [];

    if (empty($title)) {
        return new WP_Error('rcmi_tickets_missing_title', 'A title is required.', ['status' => 400]);
    }

    // ── Find or create a "Guest Submitter" user to use as requestor ──
    $guest_user_id = rcmi_tickets_get_or_create_guest_user();

    $description_text = wp_strip_all_tags($description);

    // Append submitter info to description so staff can see who submitted
    $full_description = $description;
    if ($full_description) {
        $full_description .= "\n\n---\n";
    }
    $full_description .= '<p><em>Submitted by: ' . esc_html($submitter_name) . ' (' . esc_html($submitter_email) . ')</em></p>';

    $full_description_text = $description_text . "\n\n---\nSubmitted by: {$submitter_name} ({$submitter_email})";

    $wpdb->insert($wpdb->prefix . 'rcmi_tickets', [
        'author_id'        => $guest_user_id,
        'title'            => $title,
        'description'      => $full_description,
        'description_text' => $full_description_text,
        'status'           => 'Received',
        'due_date'         => null,
        'submitter_name'   => $submitter_name,
        'submitter_email'  => $submitter_email,
        'created_at'       => $now,
        'updated_at'       => $now,
    ], ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']);

    $ticket_id = (int) $wpdb->insert_id;
    if (!$ticket_id) {
        return new WP_Error('rcmi_tickets_create_failed', 'Failed to create ticket.', ['status' => 500]);
    }

    // Store submitter info in ticket meta (via WP post meta on the page? No — use a simple option-based map)
    // Actually, store as a custom row in the comments table as a "system" note, or use the ticket's own meta.
    // Simplest: store in a dedicated meta table if one exists, otherwise just keep it in the description.
    // For now, the description already contains it. Let's also store it as a transient for the email receipt.

    // Save form answers
    rcmi_tickets_sync_form_answers($ticket_id, $form_answers);

    // Sync due_date from reserved "Due Date" form field (if present)
    $form_due_date = rcmi_tickets_extract_due_date_from_answers($form_answers);
    if ($form_due_date !== null) {
        $wpdb->update($wpdb->prefix . 'rcmi_tickets', ['due_date' => $form_due_date], ['id' => $ticket_id], ['%s'], ['%d']);
    }

    // Increment rate limit counter (1 hour TTL)
    set_transient($transient_key, $count + 1, HOUR_IN_SECONDS);

    // ── Generate view token + send receipt email to submitter ──
    $view_token = rcmi_tickets_create_view_token($ticket_id);
    rcmi_tickets_email_public_receipt($ticket_id, $submitter_name, $submitter_email, $title, $view_token);

    // ── Resolve + init approval chain (applies default assignees if set) ──
    $chain = rcmi_tickets_resolve_approval_chain($form_answers);
    if ($chain) {
        rcmi_tickets_init_ticket_approval_chain($ticket_id, $chain);
    }

    // ── Fire ticket_created action (assignee email is sent on approval, not here) ──
    $ticket_row = rcmi_tickets_load_ticket($ticket_id);
    do_action('rcmi_ticket_created', $ticket_id, $guest_user_id, $ticket_row['assignee_ids']);

    $success = rcmi_tickets_get_success_message();

    return new WP_REST_Response([
        'id'         => $ticket_id,
        'view_token' => $view_token,
        'message'    => $success['message'],
    ], 201);
}

function rcmi_tickets_is_public_ticket($ticket) {
    $author = get_userdata((int) $ticket['author_id']);
    return $author && $author->user_login === 'guest_submitter';
}

/**
 * Site-wide secret used to mint stable per-ticket view tokens.
 */
function rcmi_tickets_view_token_secret() {
    $secret = get_option('rcmi_tickets_view_token_secret');
    if (!is_string($secret) || $secret === '') {
        $secret = bin2hex(random_bytes(32));
        add_option('rcmi_tickets_view_token_secret', $secret, '', 'no');
    }
    return $secret;
}

/**
 * Deterministic public view token for a ticket. Same ticket always gets
 * the same token, so every email can reuse the requestor's original link.
 */
function rcmi_tickets_make_view_token($ticket_id) {
    return hash_hmac('sha256', 'view:' . (int) $ticket_id, rcmi_tickets_view_token_secret());
}

/**
 * Return the stable public view token for a public ticket.
 */
function rcmi_tickets_create_view_token($ticket_id) {
    $ticket = rcmi_tickets_load_ticket($ticket_id);
    if (!$ticket || !rcmi_tickets_is_public_ticket($ticket)) {
        return '';
    }
    return rcmi_tickets_make_view_token($ticket_id);
}

function rcmi_tickets_public_view_url($ticket_id, $token) {
    $base = function_exists('rcmi_tickets_get_app_url') ? rcmi_tickets_get_app_url() : home_url('/');
    return untrailingslashit($base) . '#/ticket/' . (int) $ticket_id . '/view?token=' . rawurlencode($token);
}

/**
 * Canonical public ticket URL for emails. Always the same view link.
 */
function rcmi_tickets_public_ticket_url($ticket_id) {
    $token = rcmi_tickets_create_view_token($ticket_id);
    if ($token === '') {
        return function_exists('rcmi_tickets_email_ticket_url')
            ? rcmi_tickets_email_ticket_url($ticket_id)
            : home_url('/');
    }
    return rcmi_tickets_public_view_url($ticket_id, $token);
}

/**
 * Validate a view token and return the ticket if valid.
 * Accepts the stable HMAC token, or a leftover stored hash from older emails.
 */
function rcmi_tickets_validate_view_token($ticket_id, $token) {
    global $wpdb;
    $ticket = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}rcmi_tickets WHERE id = %d",
        (int) $ticket_id
    ), ARRAY_A);
    if (!$ticket || !rcmi_tickets_is_public_ticket($ticket)) {
        return new WP_Error('rcmi_tickets_view_unavailable', 'This ticket is not available for public viewing.', ['status' => 404]);
    }

    $provided = (string) $token;
    if ($provided !== '' && hash_equals(rcmi_tickets_make_view_token($ticket_id), $provided)) {
        return rcmi_tickets_load_ticket($ticket_id);
    }

    // Legacy per-email tokens stored as sha256 hashes (valid until their expiry).
    if (
        !empty($ticket['view_token_hash'])
        && !empty($ticket['view_token_expires'])
        && strtotime($ticket['view_token_expires'] . ' UTC') >= time()
        && hash_equals($ticket['view_token_hash'], hash('sha256', $provided))
    ) {
        return rcmi_tickets_load_ticket($ticket_id);
    }

    return new WP_Error('rcmi_tickets_bad_view_token', 'This view link is invalid or has expired.', ['status' => 403]);
}

/**
 * Public view GET: returns full ticket data for read-only display.
 */
function rcmi_tickets_handle_public_view_get($request) {
    $ticket = rcmi_tickets_validate_view_token((int) $request['ticket_id'], (string) $request['token']);
    if (is_wp_error($ticket)) {
        return $ticket;
    }

    $formatted = rcmi_tickets_format_ticket($ticket);
    // Phone numbers and employee IDs are for signed-in staff only.
    unset($formatted['author_phone'], $formatted['author_employee_id']);
    foreach ($formatted['assignees'] as &$assignee) {
        unset($assignee['phone'], $assignee['employee_id']);
    }
    unset($assignee);
    $formatted['form_answers'] = rcmi_tickets_get_ticket_form_answers((int) $ticket['id']);
    $formatted['attachments'] = rcmi_tickets_get_ticket_attachments((int) $ticket['id']);

    return new WP_REST_Response($formatted, 200);
}

/**
 * @deprecated Revision no longer uses a separate token. Returns the stable view token.
 */
function rcmi_tickets_create_revision_token($ticket_id) {
    return rcmi_tickets_create_view_token($ticket_id);
}

function rcmi_tickets_public_revision_url($ticket_id, $token) {
    $base = function_exists('rcmi_tickets_get_app_url') ? rcmi_tickets_get_app_url() : home_url('/');
    return untrailingslashit($base) . '#/revision/' . (int) $ticket_id . '?token=' . rawurlencode($token);
}

/**
 * Allow revision when the requestor presents a valid view token and the
 * ticket is waiting for their edits.
 */
function rcmi_tickets_validate_revision_token($ticket_id, $token) {
    $ticket = rcmi_tickets_validate_view_token($ticket_id, $token);
    if (!is_wp_error($ticket)) {
        if ($ticket['status'] !== 'Rejected: Pending Revision') {
            return new WP_Error('rcmi_tickets_revision_unavailable', 'This ticket is not awaiting revision.', ['status' => 404]);
        }
        return $ticket;
    }

    // Legacy one-shot revision tokens from older emails.
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}rcmi_tickets WHERE id = %d",
        (int) $ticket_id
    ), ARRAY_A);
    if (
        $row
        && rcmi_tickets_is_public_ticket($row)
        && $row['status'] === 'Rejected: Pending Revision'
        && !empty($row['revision_token_hash'])
        && !empty($row['revision_token_expires'])
        && strtotime($row['revision_token_expires'] . ' UTC') >= time()
        && hash_equals($row['revision_token_hash'], hash('sha256', (string) $token))
    ) {
        return rcmi_tickets_load_ticket($ticket_id);
    }

    return $ticket;
}

function rcmi_tickets_handle_public_revision_get($request) {
    $ticket = rcmi_tickets_validate_revision_token((int) $request['ticket_id'], (string) $request['token']);
    if (is_wp_error($ticket)) {
        return $ticket;
    }

    return new WP_REST_Response([
        'id'           => (int) $ticket['id'],
        'title'        => $ticket['title'],
        'form_answers' => rcmi_tickets_get_ticket_form_answers((int) $ticket['id']),
    ], 200);
}

function rcmi_tickets_handle_public_revision_update($request) {
    global $wpdb;
    $ticket = rcmi_tickets_validate_revision_token((int) $request['ticket_id'], (string) $request['token']);
    if (is_wp_error($ticket)) {
        return $ticket;
    }

    $ticket_id = (int) $ticket['id'];
    $form_answers = $request['form_answers'];
    rcmi_tickets_sync_form_answers($ticket_id, $form_answers);
    rcmi_tickets_apply_auto_tags($ticket_id, $form_answers);
    // Sync due_date from reserved "Due Date" form field (if present)
    $form_due_date = rcmi_tickets_extract_due_date_from_answers($form_answers);
    if ($form_due_date !== null) {
        $wpdb->update($wpdb->prefix . 'rcmi_tickets', ['due_date' => $form_due_date], ['id' => $ticket_id], ['%s'], ['%d']);
    }
    $restarted = rcmi_tickets_restart_ticket_approval_chain($ticket_id);
    $data = [
        'updated_at' => current_time('mysql'),
    ];
    $format = ['%s'];
    if (!$restarted) {
        $data['status'] = 'Received';
        $format[] = '%s';
    }
    $wpdb->update($wpdb->prefix . 'rcmi_tickets', $data, ['id' => $ticket_id], $format, ['%d']);

    return new WP_REST_Response([
        'id'      => $ticket_id,
        'message' => 'Your revised ticket has been resubmitted for approval.',
    ], 200);
}

/**
 * Get or create a "Guest Submitter" user for public ticket requests.
 */
function rcmi_tickets_get_or_create_guest_user() {
    $guest = get_user_by('login', 'guest_submitter');
    if ($guest) {
        return (int) $guest->ID;
    }

    $user_id = wp_insert_user([
        'user_login' => 'guest_submitter',
        'user_email' => 'guest-submitter@noreply.local',
        'display_name' => 'Guest Submitter',
        'user_pass' => wp_generate_password(64, true, true),
        'role' => '',
    ]);

    if (is_wp_error($user_id)) {
        // Fallback: use user ID 1 (admin) if guest creation fails
        return 1;
    }

    return (int) $user_id;
}

/**
 * Get the real client IP address.
 */
function rcmi_tickets_get_client_ip() {
    $headers = [
        'HTTP_CF_CONNECTING_IP',
        'HTTP_X_FORWARDED_FOR',
        'HTTP_X_REAL_IP',
        'REMOTE_ADDR',
    ];
    foreach ($headers as $header) {
        if (!empty($_SERVER[$header])) {
            $ip = trim(explode(',', $_SERVER[$header])[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
    }
    return '0.0.0.0';
}

/**
 * Send a receipt email to the public submitter.
 * Styled consistently with approval/rejection emails.
 */
function rcmi_tickets_email_public_receipt($ticket_id, $name, $email, $title, $view_token = '') {
    $ticket = rcmi_tickets_load_ticket($ticket_id);
    $ticket_url = $view_token
        ? rcmi_tickets_public_view_url($ticket_id, $view_token)
        : rcmi_tickets_email_ticket_url($ticket_id);

    $subject = sprintf(__('Ticket submitted: #%d %s', 'rcmi-tickets'), $ticket_id, $title);

    // Ticket details (same table used in approval/rejection emails)
    $details = $ticket ? rcmi_tickets_email_ticket_details($ticket) : ['html' => '', 'plain' => ''];

    $html = '<!doctype html><html><body>'
        . '<h2>' . __('Thank you for your submission', 'rcmi-tickets') . '</h2>'
        . '<p>' . sprintf(__('Hi %s,', 'rcmi-tickets'), esc_html($name)) . '</p>'
        . '<p>' . __('We have received your ticket and our team will review it shortly.', 'rcmi-tickets') . '</p>'
        . rcmi_tickets_email_summary_box($ticket_id, esc_html($title))
        . '<p>' . sprintf(__('You can check on your ticket at any time using the %s button below. We\'ll also email you when your request is completed.', 'rcmi-tickets'), '<strong>' . __('View ticket', 'rcmi-tickets') . '</strong>') . '</p>'
        . '<p style="margin-top:1rem;"><a href="' . esc_url($ticket_url) . '" style="display:inline-block;padding:.6rem 1.2rem;background:#c8102e;color:#fff;text-decoration:none;border-radius:.375rem;">' . __('View ticket', 'rcmi-tickets') . '</a></p>'
        . '<h3 style="margin-top:1.5rem;font-size:15px;color:#333;">' . __('Ticket details', 'rcmi-tickets') . '</h3>'
        . '<table style="border-collapse:collapse;margin-top:.5rem;">' . $details['html'] . '</table>'
        . '</body></html>';

    $plain = sprintf(
        "Thank you for your submission\n\nHi %s,\n\nWe have received your ticket and our team will review it shortly.\n\nTicket #%d\nTitle: %s\n\nYou can check on your ticket at any time using the View ticket link below. We'll also email you when your request is completed.\n\nView ticket: %s\n\nTicket details:\n%s",
        $name,
        $ticket_id,
        $title,
        wp_strip_all_tags($ticket_url),
        $details['plain']
    );

    rcmi_tickets_send_email($email, $subject, $html, $plain);
}

/**
 * Public attachment upload — allows guest submitters to attach files.
 * Uses the same storage logic as the authenticated endpoint but with
 * the guest user as uploader and rate limiting.
 */
function rcmi_tickets_handle_public_attachment_upload($request) {
    global $wpdb;
    $ticket_id = (int) $request['ticket_id'];

    // Validate view token — same auth as public comments/views.
    $ticket = rcmi_tickets_validate_view_token($ticket_id, (string) $request['token']);
    if (is_wp_error($ticket)) {
        return $ticket;
    }

    // Rate limit: max 10 file uploads per IP per hour
    $ip = rcmi_tickets_get_client_ip();
    $transient_key = 'rcmi_pub_att_rl_' . md5($ip);
    $count = (int) get_transient($transient_key);
    if ($count >= 10) {
        return new WP_Error('rcmi_tickets_rate_limited', 'Too many uploads from your IP. Please try again later.', ['status' => 429]);
    }

    $guest_user_id = rcmi_tickets_get_or_create_guest_user();
    $files = $request->get_file_params();

    // Multi-file upload: field name "files[]"
    if (!empty($files['files']) && is_array($files['files']['error'])) {
        $results = [];
        $errors = [];
        $uploaded = 0;
        $count_files = count($files['files']['error']);
        for ($i = 0; $i < $count_files; $i++) {
            if ($files['files']['error'][$i] !== UPLOAD_ERR_OK) {
                $errors[] = ['name' => $files['files']['name'][$i], 'error' => 'Upload error'];
                continue;
            }
            $single = [
                'name'     => $files['files']['name'][$i],
                'tmp_name' => $files['files']['tmp_name'][$i],
                'type'     => $files['files']['type'][$i],
                'size'     => (int) $files['files']['size'][$i],
                'error'    => UPLOAD_ERR_OK,
            ];
            $res = rcmi_tickets_save_public_attachment($ticket_id, $single, $guest_user_id);
            if (is_wp_error($res)) {
                $errors[] = ['name' => $single['name'], 'error' => $res->get_error_message()];
            } else {
                $results[] = $res;
                $uploaded++;
            }
        }
        // Increment rate limit by number of files actually saved
        if ($uploaded > 0) {
            set_transient($transient_key, $count + $uploaded, HOUR_IN_SECONDS);
        }
        return new WP_REST_Response(['items' => $results, 'errors' => $errors], 201);
    }

    // Single-file upload: field name "file"
    if (!empty($files['file']) && $files['file']['error'] === UPLOAD_ERR_OK) {
        $res = rcmi_tickets_save_public_attachment($ticket_id, $files['file'], $guest_user_id);
        if (is_wp_error($res)) {
            return $res;
        }
        set_transient($transient_key, $count + 1, HOUR_IN_SECONDS);
        return new WP_REST_Response($res, 201);
    }

    return new WP_Error('rcmi_tickets_no_file', 'No file uploaded.', ['status' => 400]);
}

/**
 * Save a single public attachment (shared by single + multi-file paths).
 */
function rcmi_tickets_save_public_attachment($ticket_id, $file, $guest_user_id) {
    $saved = rcmi_tickets_save_one_attachment($ticket_id, $file, $guest_user_id);
    if (is_wp_error($saved)) {
        return $saved;
    }

    $row = rcmi_tickets_load_attachment($saved['id']);
    return [
        'id'            => $saved['id'],
        'ticket_id'     => $ticket_id,
        'original_name' => $saved['original_name'],
        'mime_type'     => $saved['mime_type'],
        'size'          => $saved['size'],
        'delete_token'  => rcmi_tickets_attachment_delete_token($row['file_path']),
    ];
}

/**
 * Proves a guest uploaded a file: only the upload response carries it. Built
 * from the random stored name, because a deleted row's ID can be reused.
 */
function rcmi_tickets_attachment_delete_token($file_path) {
    return hash_hmac('sha256', 'delete-attachment:' . $file_path, rcmi_tickets_view_token_secret());
}

/**
 * Let a guest remove a file they uploaded but haven't posted. The view link
 * isn't enough: it gets forwarded, and the files sent with the original
 * request also have no comment.
 */
function rcmi_tickets_handle_public_attachment_delete($request) {
    $ticket = rcmi_tickets_validate_view_token((int) $request['ticket_id'], (string) $request['token']);
    if (is_wp_error($ticket)) {
        return $ticket;
    }

    $attachment = rcmi_tickets_load_attachment($request['id']);
    if (!$attachment || $attachment['ticket_id'] !== (int) $ticket['id']) {
        return new WP_Error('rcmi_tickets_attachment_not_found', 'Attachment not found.', ['status' => 404]);
    }
    if (!hash_equals(rcmi_tickets_attachment_delete_token($attachment['file_path']), (string) $request['delete_token'])) {
        return new WP_Error('rcmi_tickets_bad_delete_token', 'You can only remove a file you uploaded.', ['status' => 403]);
    }
    if ($attachment['comment_id'] !== null) {
        return new WP_Error('rcmi_tickets_attachment_posted', 'This file has already been posted.', ['status' => 409]);
    }

    return rcmi_tickets_handle_attachment_delete($request);
}

/**
 * Public comment list: returns threaded comments for a ticket (read-only).
 * Authenticated via view token.
 */
function rcmi_tickets_handle_public_comment_list($request) {
    $ticket = rcmi_tickets_validate_view_token((int) $request['ticket_id'], (string) $request['token']);
    if (is_wp_error($ticket)) {
        return $ticket;
    }

    $tree = rcmi_tickets_fetch_comment_tree((int) $ticket['id'], null);
    return new WP_REST_Response(['items' => $tree], 200);
}

/**
 * Public comment create: external user posts a comment using view token auth.
 * The guest user is used as the comment author for the external requestor.
 */
function rcmi_tickets_handle_public_comment_create($request) {
    global $wpdb;
    $ticket = rcmi_tickets_validate_view_token((int) $request['ticket_id'], (string) $request['token']);
    if (is_wp_error($ticket)) {
        return $ticket;
    }

    $ticket_id = (int) $ticket['id'];
    $body = $request['body'] ?? '';
    $parent_id = isset($request['parent_id']) && $request['parent_id'] ? (int) $request['parent_id'] : null;
    // Use the guest user as the requestor's proxy for comment authorship
    $guest_user_id = rcmi_tickets_get_or_create_guest_user();
    $attachment_ids = rcmi_tickets_postable_attachment_ids($request['attachment_ids'] ?? [], $ticket_id, $guest_user_id);
    $now = current_time('mysql');

    if (rcmi_tickets_comment_plain_text($body) === '' && !$attachment_ids) {
        return new WP_Error('rcmi_tickets_comment_empty', 'Comment body cannot be empty.', ['status' => 400]);
    }

    if ($parent_id !== null) {
        $parent = rcmi_tickets_load_comment($parent_id);
        if (!$parent) {
            return new WP_Error('rcmi_tickets_parent_not_found', 'Parent comment not found.', ['status' => 404]);
        }
        if ($parent['ticket_id'] !== $ticket_id) {
            return new WP_Error('rcmi_tickets_parent_mismatch', 'Parent comment belongs to a different ticket.', ['status' => 400]);
        }
    }

    // Parse @mentions of assignees only so the external submitter can only mention
    // the assigned staff on the ticket.
    $assignee_ids = (array) ($ticket['assignee_ids'] ?? []);
    $mentioned_ids = rcmi_tickets_parse_mentions($body, $ticket, $guest_user_id, $assignee_ids);
    $mentions_json = json_encode($mentioned_ids);

    $wpdb->insert($wpdb->prefix . 'rcmi_ticket_comments', [
        'ticket_id'  => $ticket_id,
        'user_id'    => $guest_user_id,
        'body'       => $body,
        'parent_id'  => $parent_id,
        'pinned'     => 0,
        'mentions'   => $mentions_json,
        'created_at' => $now,
        'updated_at' => $now,
    ], ['%d', '%d', '%s', $parent_id === null ? null : '%d', '%d', '%s', '%s', '%s']);

    $comment_id = (int) $wpdb->insert_id;
    if (!$comment_id) {
        return new WP_Error('rcmi_tickets_comment_create_failed', 'Failed to create comment.', ['status' => 500]);
    }

    if (!empty($mentioned_ids)) {
        do_action('rcmi_ticket_mention', $comment_id, $ticket_id, $guest_user_id, $mentioned_ids);
    }

    // Link the uploaded files to this comment
    foreach ($attachment_ids as $att_id) {
        $wpdb->update($wpdb->prefix . 'rcmi_ticket_attachments', ['comment_id' => $comment_id], ['id' => $att_id], ['%d'], ['%d']);
    }

    $row = rcmi_tickets_load_comment($comment_id);
    $formatted = rcmi_tickets_format_comment($row);
    $formatted['replies'] = [];
    return new WP_REST_Response($formatted, 201);
}

/**
 * Public mentionable-users: returns ONLY the ticket's assignees that an
 * external submitter can @mention in comments.
 * Validates access via the view token.
 */
function rcmi_tickets_handle_public_mentionable_users($request) {
    $ticket = rcmi_tickets_validate_view_token((int) $request['ticket_id'], (string) $request['token']);
    if (is_wp_error($ticket)) {
        return $ticket;
    }

    $guest_user_id = rcmi_tickets_get_or_create_guest_user();
    $assignee_ids = (array) ($ticket['assignee_ids'] ?? []);
    $users = [];
    foreach ($assignee_ids as $uid) {
        $uid = (int) $uid;
        if ($uid === $guest_user_id) {
            continue;
        }
        $user = get_userdata($uid);
        if (!$user) {
            continue;
        }
        $users[] = [
            'id'           => $uid,
            'display_name' => $user->display_name,
            'user_login'   => $user->user_login,
            'first_name'   => get_user_meta($uid, 'first_name', true),
            'last_name'    => get_user_meta($uid, 'last_name', true),
        ];
    }

    return new WP_REST_Response($users, 200);
}
