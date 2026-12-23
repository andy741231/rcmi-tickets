<?php
/**
 * REST API: GET /meta — bootstrap endpoint for the SPA frontend (§5).
 *
 * Returns statuses, current user info, capabilities, tags,
 * and assignable users in a single round-trip.
 */

if (!defined('ABSPATH')) {
    exit;
}

function rcmi_tickets_register_meta_route() {
    register_rest_route('rcmi/v1', '/meta', [
        [
            'methods'             => 'GET',
            'callback'            => 'rcmi_tickets_handle_meta',
            'permission_callback' => 'rcmi_tickets_perm_meta',
        ],
    ]);

    // Settings endpoint — manager only
    register_rest_route('rcmi/v1', '/settings', [
        [
            'methods'             => 'GET',
            'callback'            => 'rcmi_tickets_handle_settings_get',
            'permission_callback' => 'rcmi_tickets_perm_settings',
        ],
        [
            'methods'             => 'PUT',
            'callback'            => 'rcmi_tickets_handle_settings_update',
            'permission_callback' => 'rcmi_tickets_perm_settings',
        ],
    ]);

    // Rendered previews of every automated email (dry-run — never sends)
    register_rest_route('rcmi/v1', '/settings/email-previews', [
        'methods'             => 'GET',
        'callback'            => 'rcmi_tickets_handle_email_previews',
        'permission_callback' => 'rcmi_tickets_perm_settings',
    ]);
}
add_action('rest_api_init', 'rcmi_tickets_register_meta_route');

function rcmi_tickets_perm_settings() {
    return rcmi_tickets_can(get_current_user_id(), 'manage');
}

/**
 * Default public success message (heading + body).
 */
function rcmi_tickets_default_success_message() {
    return [
        'heading' => 'Thank you for your submission',
        'message' => 'Your ticket has been submitted. A confirmation has been sent to your email.',
    ];
}

/**
 * Get the public success message, merged with defaults.
 */
function rcmi_tickets_get_success_message() {
    $stored = get_option('rcmi_tickets_public_success', []);
    if (!is_array($stored)) $stored = [];
    $defaults = rcmi_tickets_default_success_message();
    return [
        'heading' => !empty($stored['heading']) ? $stored['heading'] : $defaults['heading'],
        'message' => !empty($stored['message']) ? $stored['message'] : $defaults['message'],
    ];
}

/**
 * Whether anonymous (non-SSO) ticket submission is allowed.
 * Default: disabled — with SSO in place, UH users sign in instead.
 * Re-enable via Form Builder → Settings → "Allow public submissions".
 */
function rcmi_tickets_public_submissions_enabled() {
    return (bool) get_option('rcmi_tickets_allow_public_submit', false);
}

function rcmi_tickets_handle_settings_get() {
    return new WP_REST_Response([
        'public_success'      => rcmi_tickets_get_success_message(),
        'allow_public_submit' => rcmi_tickets_public_submissions_enabled(),
        'completion_message'          => rcmi_tickets_get_completion_message(),
        'completion_message_default'  => rcmi_tickets_default_completion_message(),
    ], 200);
}

function rcmi_tickets_handle_settings_update($request) {
    $params = $request->get_json_params() ?: [];

    if (isset($params['allow_public_submit'])) {
        update_option('rcmi_tickets_allow_public_submit', !empty($params['allow_public_submit']) ? 1 : 0);
    }

    $current = rcmi_tickets_get_success_message();
    $heading = isset($params['public_success']['heading'])
        ? sanitize_text_field($params['public_success']['heading'])
        : $current['heading'];
    $message = isset($params['public_success']['message'])
        ? rcmi_tickets_sanitize_completion_message($params['public_success']['message'])
        : $current['message'];

    // Allow empty to reset to defaults
    if ($heading === '' && $message === '') {
        delete_option('rcmi_tickets_public_success');
    } else {
        update_option('rcmi_tickets_public_success', [
            'heading' => $heading,
            'message' => $message,
        ]);
    }

    if (isset($params['completion_message'])) {
        update_option('rcmi_tickets_completion_message',
            rcmi_tickets_sanitize_completion_message($params['completion_message']));
    }

    return new WP_REST_Response([
        'public_success'      => rcmi_tickets_get_success_message(),
        'allow_public_submit' => rcmi_tickets_public_submissions_enabled(),
        'completion_message'          => rcmi_tickets_get_completion_message(),
        'completion_message_default'  => rcmi_tickets_default_completion_message(),
    ], 200);
}

function rcmi_tickets_perm_meta() {
    return rcmi_tickets_can(get_current_user_id(), 'view_any');
}

function rcmi_tickets_handle_meta() {
    global $wpdb;
    $user_id = get_current_user_id();
    $user = get_userdata($user_id);

    // Tags
    $tag_rows = $wpdb->get_results(
        "SELECT id, name, slug FROM {$wpdb->prefix}rcmi_ticket_tags ORDER BY name"
    , ARRAY_A);
    $tags = array_map(function ($r) {
        return ['id' => (int) $r['id'], 'name' => $r['name'], 'slug' => $r['slug']];
    }, $tag_rows);

    // Current user capabilities
    $caps = [
        'manage'  => rcmi_tickets_can($user_id, 'manage'),
        'create'  => rcmi_tickets_can($user_id, 'create'),
        'view'    => rcmi_tickets_can($user_id, 'view_any'),
        'pin'     => rcmi_tickets_can($user_id, 'pin'),
    ];

    // Schema v3: form fields, approval chains, pending approval count
    $form_fields = rcmi_tickets_get_all_form_fields();
    $approval_chains = rcmi_tickets_get_all_approval_chains();

    // Schema v6: auto-tag rules
    $tag_rules = [];
    if (rcmi_tickets_can($user_id, 'manage')) {
        global $wpdb;
        $rule_rows = $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}rcmi_tag_rules ORDER BY created_at DESC"
        , ARRAY_A);
        $tag_rules = array_map('rcmi_tickets_format_tag_rule', $rule_rows);
    }

    // Count tickets pending current user's approval
    $pending_approval_count = 0;
    $pending_rows = $wpdb->get_results(
        "SELECT ta.approver_user_id, ta.approver_role
         FROM {$wpdb->prefix}rcmi_ticket_approvals ta
         INNER JOIN {$wpdb->prefix}rcmi_tickets t ON t.id = ta.ticket_id
         WHERE ta.status = 'pending' AND t.status = 'Pending Approval'"
    , ARRAY_A);
    $user_obj = get_userdata($user_id);
    $user_roles = $user_obj ? (array) $user_obj->roles : [];
    foreach ($pending_rows as $r) {
        if ($r['approver_user_id'] !== null && (int) $r['approver_user_id'] === $user_id) {
            $pending_approval_count++;
        } elseif (!empty($r['approver_role']) && in_array($r['approver_role'], $user_roles, true)) {
            $pending_approval_count++;
        }
    }

    // The numbers on the buttons above the ticket list
    $is_manager = rcmi_tickets_can($user_id, 'manage');
    $count = function ($params) use ($user_id, $is_manager) {
        return rcmi_tickets_count_list($params, $user_id, $is_manager);
    };
    $inbox_summary = [
        'total'            => $count([]),
        'pending_approval' => $count(['status' => ['Pending Approval']]),
        'due_soon'         => $count(['due' => 'soon']),
        'overdue'          => $count(['due' => 'past']),
    ];

    // Assignee + requestor + department filter options — data-driven from the
    // tickets the user can see (non-archived), matching the list's scope rules.
    $opt_where = ['t.archived = 0'];
    $opt_args = [];
    rcmi_tickets_append_scope_where('all', $user_id, $is_manager, $opt_where, $opt_args);
    $opt_sql = implode(' AND ', $opt_where);
    if ($opt_args) {
        $opt_sql = $wpdb->prepare($opt_sql, $opt_args);
    }

    $people_options = function ($rows) {
        return array_map(function ($r) {
            $u = get_userdata((int) $r['user_id']);
            return [
                'id'    => (int) $r['user_id'],
                'name'  => $u ? $u->display_name : __('Unknown user', 'rcmi-tickets'),
                'count' => (int) $r['ticket_count'],
            ];
        }, $rows);
    };

    $assignee_rows = $wpdb->get_results(
        "SELECT ta.user_id, COUNT(*) AS ticket_count
         FROM {$wpdb->prefix}rcmi_ticket_assignees ta
         INNER JOIN {$wpdb->prefix}rcmi_tickets t ON t.id = ta.ticket_id
         WHERE {$opt_sql}
         GROUP BY ta.user_id
         ORDER BY ticket_count DESC"
    , ARRAY_A);

    $requestor_rows = $wpdb->get_results(
        "SELECT t.author_id AS user_id, COUNT(*) AS ticket_count
         FROM {$wpdb->prefix}rcmi_tickets t
         WHERE {$opt_sql}
         GROUP BY t.author_id
         ORDER BY ticket_count DESC
         LIMIT 200"
    , ARRAY_A);

    $department_rows = $wpdb->get_results(
        "SELECT um.meta_value AS department, COUNT(DISTINCT t.id) AS ticket_count
         FROM {$wpdb->prefix}rcmi_tickets t
         INNER JOIN {$wpdb->usermeta} um ON um.user_id = t.author_id AND um.meta_key = 'rcmi_department'
         WHERE {$opt_sql} AND um.meta_value <> ''
         GROUP BY um.meta_value
         ORDER BY ticket_count DESC, department ASC"
    , ARRAY_A);
    $departments = array_map(function ($r) {
        return ['value' => $r['department'], 'count' => (int) $r['ticket_count']];
    }, $department_rows);

    // Per-status counts over the same visible + non-archived set, for the
    // filter pills. 'Received' folds into 'Pending Approval' like the UI.
    $filter_status_counts = [];
    $status_count_rows = $wpdb->get_results(
        "SELECT t.status, COUNT(*) AS cnt
         FROM {$wpdb->prefix}rcmi_tickets t
         WHERE {$opt_sql}
         GROUP BY t.status"
    , ARRAY_A);
    foreach ($status_count_rows as $r) {
        $key = $r['status'] === 'Received' ? 'Pending Approval' : $r['status'];
        $filter_status_counts[$key] = ($filter_status_counts[$key] ?? 0) + (int) $r['cnt'];
    }

    // Current user, including the Entra-synced photo (a data: URI) when present.
    $current_user = [
        'id'           => (int) $user_id,
        'display_name' => $user ? $user->display_name : '',
        'user_login'   => $user ? $user->user_login : '',
        'user_email'   => $user ? $user->user_email : '',
    ];
    $current_user_photo = get_user_meta($user_id, 'rcmi_photo', true);
    if (is_string($current_user_photo) && $current_user_photo !== '') {
        $current_user['photo'] = $current_user_photo;
    }

    return new WP_REST_Response([
        'statuses'  => rcmi_tickets_valid_statuses(),
        'current_user' => $current_user,
        'caps'             => $caps,
        'tags'             => $tags,
        'assignable_users' => rcmi_tickets_format_people(rcmi_tickets_staff_ids()),
        'assignees'        => $people_options($assignee_rows),
        'requestors'       => $people_options($requestor_rows),
        'departments'      => $departments,
        'form_fields'      => $form_fields,
        'approval_chains'  => $approval_chains,
        'tag_rules'        => $tag_rules,
        'allowed_extensions' => rcmi_tickets_allowed_upload_extensions(),
        'pending_approval_count' => $pending_approval_count,
        'inbox_summary'    => $inbox_summary,
        'status_counts'    => $filter_status_counts,
        'public_success'   => rcmi_tickets_get_success_message(),
        'allow_public_submit' => rcmi_tickets_public_submissions_enabled(),
        // Retained for API compatibility; the shared message is edited
        // through Form Builder settings.
        'completion_message_default' => rcmi_tickets_default_completion_message(),
    ], 200);
}

// ============================================================
// Email previews — render the real templates without sending
// ============================================================

/**
 * Run an email function with wp_mail captured instead of sent.
 * Returns the captured payloads: [{to, subject, html, plain}].
 */
function rcmi_tickets_email_preview_collect(callable $fn) {
    $GLOBALS['rcmi_tickets_email_dry_run']  = true;
    $GLOBALS['rcmi_tickets_email_captured'] = [];
    try {
        $fn();
    } catch (\Throwable $e) {
        // Preview failures degrade to "unavailable" — never fatal.
    }
    unset($GLOBALS['rcmi_tickets_email_dry_run']);
    $captured = $GLOBALS['rcmi_tickets_email_captured'] ?? [];
    unset($GLOBALS['rcmi_tickets_email_captured']);
    return $captured;
}

/**
 * GET /rcmi/v1/settings/email-previews
 * Renders every automated email against the latest ticket (or
 * ?ticket_id=) so managers can see exactly what goes out.
 */
function rcmi_tickets_handle_email_previews(WP_REST_Request $request) {
    global $wpdb;
    $ticket_id = absint($request->get_param('ticket_id'));
    if (!$ticket_id) {
        $ticket_id = (int) $wpdb->get_var("SELECT id FROM {$wpdb->prefix}rcmi_tickets ORDER BY id DESC LIMIT 1");
    }
    $ticket = $ticket_id ? rcmi_tickets_load_ticket($ticket_id) : null;

    $me        = get_current_user_id();
    $assignees = $ticket && !empty($ticket['assignee_ids']) ? array_map('intval', (array) $ticket['assignee_ids']) : [$me];
    $author    = $ticket && !empty($ticket['author_id']) ? (int) $ticket['author_id'] : $me;

    $defs = [];
    if ($ticket) {
        $defs['ticket_created']    = function () use ($ticket_id, $author, $assignees) { rcmi_tickets_email_ticket_created($ticket_id, $author, $assignees); };
        $defs['submitter_receipt'] = function () use ($ticket_id, $author, $assignees) { rcmi_tickets_email_submitter_receipt($ticket_id, $author, $assignees); };
        $defs['public_receipt']    = function () use ($ticket) { rcmi_tickets_email_public_receipt((int) $ticket['id'], 'Jane Doe', 'submitter@example.com', (string) $ticket['title']); };
        $defs['due_date_changed']  = function () use ($ticket_id) { rcmi_tickets_email_due_date_changed($ticket_id, gmdate('Y-m-d'), gmdate('Y-m-d', strtotime('+7 days'))); };
        $defs['assignees_changed'] = function () use ($ticket_id, $assignees) { rcmi_tickets_email_assignees_changed($ticket_id, $assignees, []); };
        $defs['status_approved']   = function () use ($ticket_id) { rcmi_tickets_email_status_changed($ticket_id, 'Approved', 'Pending Approval', null); };
        $defs['status_completed']  = function () use ($ticket_id) { rcmi_tickets_email_status_changed($ticket_id, 'Completed', 'In Progress', null); };
        $defs['approval_rejected'] = function () use ($ticket_id) { rcmi_tickets_email_approval_rejected($ticket_id, 'restart', 'Please revise the scope and resubmit — a few details are missing.'); };

        // Mention preview needs a real comment for the excerpt, and the shared
        // guest account must already exist — the mailer would otherwise create
        // it, and a preview must not mutate state.
        $comment = $wpdb->get_row("SELECT id, ticket_id, user_id FROM {$wpdb->prefix}rcmi_ticket_comments ORDER BY id DESC LIMIT 1", ARRAY_A);
        if ($comment && get_user_by('login', 'guest_submitter')) {
            $defs['mention'] = function () use ($comment, $me) {
                rcmi_tickets_email_mentions((int) $comment['id'], (int) $comment['ticket_id'], (int) $comment['user_id'], [$me]);
            };
        }

        // Approval-needed email needs a pending approval row to render.
        $approval = $wpdb->get_row("SELECT id, ticket_id FROM {$wpdb->prefix}rcmi_ticket_approvals WHERE status = 'pending' ORDER BY id DESC LIMIT 1", ARRAY_A);
        if ($approval) {
            $defs['approval_step'] = function () use ($approval) {
                rcmi_tickets_email_approval_step((int) $approval['ticket_id'], (int) $approval['id'], 'chain_started');
            };
        }
    }

    $unavailable_notes = [
        'mention'       => 'Needs a ticket comment and an existing guest submitter account to preview.',
        'approval_step' => 'Needs a pending approval step to preview.',
    ];
    $all_keys = ['ticket_created', 'submitter_receipt', 'public_receipt', 'approval_step', 'approval_rejected', 'status_approved', 'status_completed', 'due_date_changed', 'assignees_changed', 'mention'];
    $previews = [];
    foreach ($all_keys as $key) {
        if (!isset($defs[$key])) {
            $previews[$key] = [
                'available' => false,
                'note'      => $ticket
                    ? ($unavailable_notes[$key] ?? 'Not available for this ticket.')
                    : 'Create a ticket first to preview this email.',
            ];
            continue;
        }
        $captured = rcmi_tickets_email_preview_collect($defs[$key]);
        if (!$captured) {
            $previews[$key] = [
                'available' => false,
                'note'      => 'This email would not be sent for the selected ticket (no matching recipients, or it is disabled on the ticket\'s approval chain).',
            ];
            continue;
        }
        $mail = $captured[0];
        $previews[$key] = [
            'available' => true,
            'subject'   => (string) $mail['subject'],
            'to'        => array_values(array_map('strval', (array) $mail['to'])),
            'html'      => (string) $mail['html'],
            'plain'     => (string) $mail['plain'],
            'sent'      => count($captured),
        ];
    }

    return rest_ensure_response([
        'ticket_id' => $ticket_id,
        'previews'  => $previews,
    ]);
}
