<?php
/**
 * REST API controller for approval chains (schema v3).
 *
 * Endpoints:
 *   GET    /approval-chains           — list all chains + steps
 *   POST   /approval-chains           — create chain + steps
 *   PUT    /approval-chains/{id}      — update chain + steps (steps replaced)
 *   DELETE /approval-chains/{id}      — delete chain (+ cascade steps; ticket_approvals kept for history)
 *
 * Chain shape:
 *   {
 *     name, description, trigger_field_key, trigger_value, on_reject, is_active,
 *     default_assignee_ids: [user_id, …],
 *     steps: [
 *       { name, approver_type: 'user'|'role', approver_user_id, approver_role, sort_order }
 *     ]
 *   }
 *
 * on_reject: 'restart' | 'back_one' | 'terminal'
 *   - restart:  reject → status Received, chain reset to step 1, requestor can edit/resubmit
 *   - back_one: reject → status stays Pending Approval, chain back one step
 *   - terminal: reject → status Rejected (terminal), chain closed
 */

if (!defined('ABSPATH')) {
    exit;
}

function rcmi_tickets_valid_on_reject_modes() {
    return ['restart', 'back_one', 'terminal'];
}

function rcmi_tickets_valid_approver_types() {
    return ['user', 'role'];
}

function rcmi_tickets_register_approval_chain_routes() {
    $namespace = 'rcmi/v1';

    register_rest_route($namespace, '/approval-chains', [
        [
            'methods'             => 'GET',
            'callback'            => 'rcmi_tickets_handle_approval_chains_list',
            'permission_callback' => 'rcmi_tickets_perm_approval_chains_read',
        ],
        [
            'methods'             => 'POST',
            'callback'            => 'rcmi_tickets_handle_approval_chain_create',
            'permission_callback' => 'rcmi_tickets_perm_approval_chains_write',
            'args'                => rcmi_tickets_approval_chain_write_args(),
        ],
    ]);

    register_rest_route($namespace, '/approval-chains/(?P<id>\d+)', [
        [
            'methods'             => 'GET',
            'callback'            => 'rcmi_tickets_handle_approval_chain_get',
            'permission_callback' => 'rcmi_tickets_perm_approval_chains_read',
            'args'                => ['id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int']],
        ],
        [
            'methods'             => 'PUT',
            'callback'            => 'rcmi_tickets_handle_approval_chain_update',
            'permission_callback' => 'rcmi_tickets_perm_approval_chains_write',
            'args'                => rcmi_tickets_approval_chain_write_args(true),
        ],
        [
            'methods'             => 'DELETE',
            'callback'            => 'rcmi_tickets_handle_approval_chain_delete',
            'permission_callback' => 'rcmi_tickets_perm_approval_chains_write',
            'args'                => ['id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int']],
        ],
    ]);
}
add_action('rest_api_init', 'rcmi_tickets_register_approval_chain_routes');

function rcmi_tickets_perm_approval_chains_read() {
    return rcmi_tickets_can(get_current_user_id(), 'view_any');
}

function rcmi_tickets_perm_approval_chains_write() {
    return rcmi_tickets_can(get_current_user_id(), 'manage');
}

function rcmi_tickets_approval_chain_write_args($is_update = false) {
    $args = [
        'name'                => ['type' => 'string', 'required' => !$is_update, 'sanitize_callback' => 'sanitize_text_field'],
        'description'         => ['type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field'],
        'trigger_field_key'   => ['type' => 'string', 'sanitize_callback' => 'sanitize_key'],
        'trigger_value'       => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
        'on_reject'           => ['type' => 'string', 'validate_callback' => function ($v) { return in_array($v, rcmi_tickets_valid_on_reject_modes(), true); }],
        'completion_message'     => ['type' => 'string', 'sanitize_callback' => 'rcmi_tickets_sanitize_completion_message'],
        'default_assignee_ids'   => ['type' => 'array', 'items' => ['type' => 'integer']],
        'is_active'              => ['type' => 'boolean'],
        'survey_enabled'         => ['type' => 'boolean'],
        'completion_email_enabled' => ['type' => 'boolean'],
        'steps'               => ['type' => 'array', 'required' => !$is_update],
    ];
    // Defaults apply on create only — a registered default also fills
    // the param on update requests, which would silently reset flags a
    // partial PUT never sent (e.g. survey_enabled forced back on).
    if (!$is_update) {
        $args['on_reject']['default'] = 'restart';
        $args['is_active']['default'] = true;
        $args['survey_enabled']['default'] = true;
        $args['completion_email_enabled']['default'] = true;
    }
    return $args;
}

// ── helpers ──────────────────────────────────────────────────────────

/**
 * Sanitize the completion message HTML from the RichTextEditor.
 * Allows a safe subset of tags (p, br, strong, em, a, ul, ol, li)
 * matching what the email renderer permits.
 */
function rcmi_tickets_sanitize_completion_message($value) {
    if (!is_string($value) || $value === '') {
        return '';
    }
    $allowed = [
        'p'      => [],
        'br'     => [],
        'strong' => [],
        'em'     => [],
        'b'      => [],
        'i'      => [],
        'a'      => ['href' => true, 'title' => true],
        'ul'     => [],
        'ol'     => [],
        'li'     => [],
    ];
    return wp_kses($value, $allowed);
}

/**
 * Default assignees as saved with a chain. Chains last saved before schema v17
 * hold one person in completion_assignee_id instead.
 *
 * @return int[]
 */
function rcmi_tickets_chain_saved_assignees($row) {
    $ids = isset($row['default_assignee_ids'])
        ? (array) json_decode($row['default_assignee_ids'], true)
        : [$row['completion_assignee_id']];
    return array_filter(array_map('intval', $ids));
}

/**
 * People a chain assigns to its tickets: the saved ones who are still staff.
 *
 * @return int[]
 */
function rcmi_tickets_chain_default_assignees($row) {
    return array_values(array_intersect(rcmi_tickets_chain_saved_assignees($row), rcmi_tickets_staff_ids()));
}

/**
 * Columns for the default assignees sent with a create/update request: none if
 * the request doesn't mention them, or an error if one isn't staff.
 */
function rcmi_tickets_default_assignee_columns($request) {
    if (!isset($request['default_assignee_ids'])) {
        return [];
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $request['default_assignee_ids']))));
    $error = rcmi_tickets_check_assignees($ids);
    if ($error) {
        return $error;
    }
    return [
        'default_assignee_ids'   => wp_json_encode($ids),
        // Kept in step so an older version of the plugin still assigns someone.
        'completion_assignee_id' => $ids[0] ?? null,
    ];
}

function rcmi_tickets_load_approval_chain($id) {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}rcmi_approval_chains WHERE id = %d",
        (int) $id
    ), ARRAY_A);
    if (!$row) {
        return null;
    }
    return rcmi_tickets_format_approval_chain($row);
}

function rcmi_tickets_format_approval_chain($row) {
    global $wpdb;
    $steps = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}rcmi_approval_steps WHERE chain_id = %d ORDER BY sort_order ASC, id ASC",
        (int) $row['id']
    ), ARRAY_A);

    $formatted_steps = array_map(function ($s) {
        $approver_name = '';
        if ($s['approver_type'] === 'user' && $s['approver_user_id']) {
            $u = get_userdata((int) $s['approver_user_id']);
            $approver_name = $u ? $u->display_name : '';
        } else {
            $approver_name = $s['approver_role'] ?: '';
        }
        return [
            'id'               => (int) $s['id'],
            'chain_id'         => (int) $s['chain_id'],
            'sort_order'       => (int) $s['sort_order'],
            'approver_type'    => $s['approver_type'],
            'approver_user_id' => $s['approver_user_id'] !== null ? (int) $s['approver_user_id'] : null,
            'approver_role'    => $s['approver_role'],
            'approver_name'    => $approver_name,
            'name'             => $s['name'],
        ];
    }, $steps);

    return [
        'id'                  => (int) $row['id'],
        'name'                => $row['name'],
        'description'         => $row['description'],
        'trigger_field_key'   => $row['trigger_field_key'],
        'trigger_value'       => $row['trigger_value'],
        'on_reject'           => $row['on_reject'],
        'completion_message'     => $row['completion_message'] ?? '',
        'default_assignee_ids'   => rcmi_tickets_chain_default_assignees($row),
        'is_active'              => (bool) $row['is_active'],
        // Default on — chains created before v14 have no stored value.
        'survey_enabled'         => !isset($row['survey_enabled']) || (bool) $row['survey_enabled'],
        // Default on — chains created before v16 have no stored value.
        'completion_email_enabled' => !isset($row['completion_email_enabled']) || (bool) $row['completion_email_enabled'],
        'steps'               => $formatted_steps,
        'created_at'          => $row['created_at'],
        'updated_at'          => $row['updated_at'],
    ];
}

function rcmi_tickets_get_all_approval_chains() {
    global $wpdb;
    $rows = $wpdb->get_results(
        "SELECT * FROM {$wpdb->prefix}rcmi_approval_chains ORDER BY id ASC"
    , ARRAY_A);
    return array_map('rcmi_tickets_format_approval_chain', $rows);
}

/**
 * Validate a steps array. Each step must have approver_type and exactly
 * one of approver_user_id / approver_role populated.
 *
 * @param array $steps
 * @return WP_Error|null Null if valid, WP_Error otherwise.
 */
function rcmi_tickets_validate_chain_steps($steps) {
    if (!is_array($steps) || count($steps) === 0) {
        return new WP_Error('rcmi_tickets_no_steps', 'At least one step is required.', ['status' => 400]);
    }
    foreach ($steps as $i => $step) {
        if (!is_array($step)) {
            return new WP_Error('rcmi_tickets_step_invalid', "Step {$i} is invalid.", ['status' => 400]);
        }
        $type = $step['approver_type'] ?? '';
        if (!in_array($type, rcmi_tickets_valid_approver_types(), true)) {
            return new WP_Error('rcmi_tickets_step_type', "Step {$i}: invalid approver_type.", ['status' => 400]);
        }
        $uid = isset($step['approver_user_id']) ? (int) $step['approver_user_id'] : null;
        $role = $step['approver_role'] ?? '';
        if ($type === 'user') {
            if (!$uid || !get_userdata($uid)) {
                return new WP_Error('rcmi_tickets_step_user', "Step {$i}: invalid approver_user_id.", ['status' => 400]);
            }
        } else { // role
            if (empty($role)) {
                return new WP_Error('rcmi_tickets_step_role', "Step {$i}: approver_role required.", ['status' => 400]);
            }
        }
    }
    return null;
}

/**
 * Replace all steps for a chain (delete + insert).
 */
function rcmi_tickets_replace_chain_steps($chain_id, $steps) {
    global $wpdb;
    $wpdb->delete($wpdb->prefix . 'rcmi_approval_steps', ['chain_id' => (int) $chain_id], ['%d']);

    $order = 1;
    foreach ($steps as $step) {
        $type = $step['approver_type'];
        $wpdb->insert($wpdb->prefix . 'rcmi_approval_steps', [
            'chain_id'         => (int) $chain_id,
            'sort_order'       => $order,
            'approver_type'    => $type,
            'approver_user_id' => $type === 'user' ? (int) $step['approver_user_id'] : null,
            'approver_role'    => $type === 'role' ? sanitize_text_field((string) ($step['approver_role'] ?? '')) : null,
            'name'             => sanitize_text_field((string) ($step['name'] ?? '')),
        ], ['%d', '%d', '%s', '%d', '%s', '%s']);
        $order++;
    }
}

// ── handlers ─────────────────────────────────────────────────────────

function rcmi_tickets_handle_approval_chains_list() {
    return new WP_REST_Response(rcmi_tickets_get_all_approval_chains(), 200);
}

function rcmi_tickets_handle_approval_chain_get($request) {
    $chain = rcmi_tickets_load_approval_chain((int) $request['id']);
    if (!$chain) {
        return new WP_Error('rcmi_tickets_not_found', 'Approval chain not found.', ['status' => 404]);
    }
    return new WP_REST_Response($chain, 200);
}

function rcmi_tickets_handle_approval_chain_create($request) {
    global $wpdb;
    $now = current_time('mysql');

    $steps = $request['steps'];
    $err = rcmi_tickets_validate_chain_steps($steps);
    if ($err) {
        return $err;
    }

    $name = $request['name'];
    $description = $request['description'] ?? '';
    $trigger_field_key = $request['trigger_field_key'] ?? null;
    $trigger_value = $request['trigger_value'] ?? null;
    $on_reject = $request['on_reject'] ?? 'restart';
    $completion_message = $request['completion_message'] ?? '';
    $default_assignees = rcmi_tickets_default_assignee_columns($request);
    if (is_wp_error($default_assignees)) {
        return $default_assignees;
    }
    $is_active = !empty($request['is_active']);
    $survey_enabled = array_key_exists('survey_enabled', $request->get_params()) ? !empty($request['survey_enabled']) : true;
    $completion_email_enabled = array_key_exists('completion_email_enabled', $request->get_params()) ? !empty($request['completion_email_enabled']) : true;

    $wpdb->insert($wpdb->prefix . 'rcmi_approval_chains', [
        'name'                   => $name,
        'description'            => $description,
        'trigger_field_key'      => $trigger_field_key ?: null,
        'trigger_value'          => $trigger_value ?: null,
        'on_reject'              => $on_reject,
        'completion_message'     => $completion_message ?: null,
        'default_assignee_ids'   => $default_assignees['default_assignee_ids'] ?? '[]',
        'completion_assignee_id' => $default_assignees['completion_assignee_id'] ?? null,
        'is_active'              => $is_active ? 1 : 0,
        'survey_enabled'         => $survey_enabled ? 1 : 0,
        'completion_email_enabled' => $completion_email_enabled ? 1 : 0,
        'created_at'             => $now,
        'updated_at'             => $now,
    ], ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s']);

    $id = (int) $wpdb->insert_id;
    if (!$id) {
        return new WP_Error('rcmi_tickets_chain_create_failed', 'Failed to create chain.', ['status' => 500]);
    }

    rcmi_tickets_replace_chain_steps($id, $steps);

    return new WP_REST_Response(rcmi_tickets_load_approval_chain($id), 201);
}

function rcmi_tickets_handle_approval_chain_update($request) {
    global $wpdb;
    $id = (int) $request['id'];
    $existing = rcmi_tickets_load_approval_chain($id);
    if (!$existing) {
        return new WP_Error('rcmi_tickets_chain_not_found', 'Chain not found.', ['status' => 404]);
    }

    $default_assignees = rcmi_tickets_default_assignee_columns($request);
    if (is_wp_error($default_assignees)) {
        return $default_assignees;
    }
    $data = $default_assignees;
    $format = $data ? ['%s', '%d'] : [];

    if (isset($request['name'])) {
        $data['name'] = sanitize_text_field($request['name']);
        $format[] = '%s';
    }
    if (isset($request['description'])) {
        $data['description'] = sanitize_textarea_field($request['description']);
        $format[] = '%s';
    }
    if (isset($request['trigger_field_key'])) {
        $data['trigger_field_key'] = $request['trigger_field_key'] ?: null;
        $format[] = '%s';
    }
    if (isset($request['trigger_value'])) {
        $data['trigger_value'] = $request['trigger_value'] ?: null;
        $format[] = '%s';
    }
    if (isset($request['on_reject'])) {
        if (!in_array($request['on_reject'], rcmi_tickets_valid_on_reject_modes(), true)) {
            return new WP_Error('rcmi_tickets_bad_on_reject', 'Invalid on_reject value.', ['status' => 400]);
        }
        $data['on_reject'] = $request['on_reject'];
        $format[] = '%s';
    }
    if (isset($request['completion_message'])) {
        $data['completion_message'] = $request['completion_message'] ?: null;
        $format[] = '%s';
    }
    if (isset($request['is_active'])) {
        $data['is_active'] = !empty($request['is_active']) ? 1 : 0;
        $format[] = '%d';
    }
    if (isset($request['survey_enabled'])) {
        $data['survey_enabled'] = !empty($request['survey_enabled']) ? 1 : 0;
        $format[] = '%d';
    }
    if (isset($request['completion_email_enabled'])) {
        $data['completion_email_enabled'] = !empty($request['completion_email_enabled']) ? 1 : 0;
        $format[] = '%d';
    }

    if ($data) {
        $data['updated_at'] = current_time('mysql');
        $format[] = '%s';
        $wpdb->update($wpdb->prefix . 'rcmi_approval_chains', $data, ['id' => $id], $format, ['%d']);
    }

    // Replace steps if provided
    if (isset($request['steps'])) {
        $err = rcmi_tickets_validate_chain_steps($request['steps']);
        if ($err) {
            return $err;
        }
        rcmi_tickets_replace_chain_steps($id, $request['steps']);
    }

    return new WP_REST_Response(rcmi_tickets_load_approval_chain($id), 200);
}

function rcmi_tickets_handle_approval_chain_delete($request) {
    global $wpdb;
    $id = (int) $request['id'];

    // Cascade: delete steps. ticket_approvals rows are kept for history
    // (they reference chain_id but the chain is gone — UI should handle null chain).
    $wpdb->delete($wpdb->prefix . 'rcmi_approval_steps', ['chain_id' => $id], ['%d']);
    $wpdb->delete($wpdb->prefix . 'rcmi_approval_chains', ['id' => $id], ['%d']);

    return new WP_REST_Response(['deleted' => true, 'id' => $id], 200);
}
