<?php
/**
 * The staff list: who can be assigned to tickets.
 *
 * Everyone at UH who signs in becomes a ticket user, so managers keep this list
 * by hand in Settings → Staff. Approvers don't have to be on it.
 *
 * Endpoints (manage cap), all answering with everyone who can open tickets:
 *   GET    /staff
 *   POST   /staff        — add people
 *   DELETE /staff/{id}   — take someone off
 */

if (!defined('ABSPATH')) {
    exit;
}

function rcmi_tickets_register_staff_routes() {
    $namespace = 'rcmi/v1';

    register_rest_route($namespace, '/staff', [
        [
            'methods'             => 'GET',
            'callback'            => 'rcmi_tickets_handle_staff_get',
            'permission_callback' => 'rcmi_tickets_perm_staff',
        ],
        [
            'methods'             => 'POST',
            'callback'            => 'rcmi_tickets_handle_staff_add',
            'permission_callback' => 'rcmi_tickets_perm_staff',
            'args'                => [
                'user_ids' => ['required' => true, 'type' => 'array', 'items' => ['type' => 'integer']],
            ],
        ],
    ]);

    register_rest_route($namespace, '/staff/(?P<id>\d+)', [
        [
            'methods'             => 'DELETE',
            'callback'            => 'rcmi_tickets_handle_staff_remove',
            'permission_callback' => 'rcmi_tickets_perm_staff',
            'args'                => ['id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int']],
        ],
    ]);
}
add_action('rest_api_init', 'rcmi_tickets_register_staff_routes');

function rcmi_tickets_perm_staff() {
    return rcmi_tickets_can(get_current_user_id(), 'manage');
}

// ── helpers ──────────────────────────────────────────────────────────

/**
 * User IDs of staff, minus anyone who can no longer open tickets.
 *
 * @return int[]
 */
function rcmi_tickets_staff_ids() {
    $ids = get_option('rcmi_tickets_staff');
    if (!is_array($ids)) {
        $ids = rcmi_tickets_first_staff_ids();
        update_option('rcmi_tickets_staff', $ids);
    }
    return array_values(array_filter($ids, function ($id) {
        return rcmi_tickets_can($id, 'view_any');
    }));
}

/**
 * What the list starts with: managers, and everyone already assigned to a
 * ticket or by an approval chain, so that nothing changes until it is edited.
 */
function rcmi_tickets_first_staff_ids() {
    global $wpdb;
    $ids = array_merge(
        rcmi_tickets_get_manage_user_ids(),
        $wpdb->get_col("SELECT DISTINCT user_id FROM {$wpdb->prefix}rcmi_ticket_assignees")
    );
    foreach ($wpdb->get_results("SELECT * FROM {$wpdb->prefix}rcmi_approval_chains", ARRAY_A) as $chain) {
        $ids = array_merge($ids, rcmi_tickets_chain_saved_assignees($chain));
    }
    return array_values(array_unique(array_map('intval', $ids)));
}

/**
 * Check the people a request wants to assign. Anyone already on the ticket may
 * stay, staff or not.
 *
 * @return WP_Error|null Null if they can all be assigned.
 */
function rcmi_tickets_check_assignees($user_ids, array $already_assigned = []) {
    $user_ids = array_filter(array_map('intval', (array) $user_ids));
    if (array_diff($user_ids, $already_assigned, rcmi_tickets_staff_ids())) {
        return new WP_Error('rcmi_tickets_not_staff', 'Only staff can be assigned to tickets. A manager can add people in Settings → Staff.', ['status' => 400]);
    }
    return null;
}

/**
 * People as the pickers show them, sorted by name. Every ticket user receives
 * the staff this way, so it carries no phone numbers or employee IDs.
 */
function rcmi_tickets_format_people(array $user_ids) {
    cache_users($user_ids);
    $people = [];
    foreach ($user_ids as $id) {
        $u = get_userdata($id);
        if (!$u) continue;
        $people[] = [
            'id'           => (int) $id,
            'display_name' => $u->display_name,
            'user_login'   => $u->user_login,
            'user_email'   => $u->user_email,
            'job_title'    => (string) get_user_meta($id, 'rcmi_job_title', true),
            'department'   => (string) get_user_meta($id, 'rcmi_department', true),
            'photo'        => (string) get_user_meta($id, 'rcmi_photo', true),
        ];
    }
    usort($people, function ($a, $b) {
        return strcasecmp(remove_accents($a['display_name']), remove_accents($b['display_name']));
    });
    return $people;
}

// ── handlers ─────────────────────────────────────────────────────────

function rcmi_tickets_handle_staff_get() {
    global $wpdb;
    $staff = rcmi_tickets_staff_ids();
    $ticket_users = (new WP_User_Query([
        'role__in' => ['rcmi_ticket_user', 'rcmi_ticket_manager', 'administrator'],
        'fields'   => 'ID',
        'number'   => -1,
    ]))->get_results();

    $open_tickets = array_column($wpdb->get_results(
        "SELECT ta.user_id, COUNT(*) AS tickets
         FROM {$wpdb->prefix}rcmi_ticket_assignees ta
         INNER JOIN {$wpdb->prefix}rcmi_tickets t ON t.id = ta.ticket_id
         WHERE t.archived = 0 AND t.status NOT IN ('Completed', 'Rejected')
         GROUP BY ta.user_id"
    , ARRAY_A), 'tickets', 'user_id');

    $chains = [];
    foreach (rcmi_tickets_get_all_approval_chains() as $chain) {
        foreach ($chain['default_assignee_ids'] as $id) {
            $chains[$id][] = $chain['name'];
        }
    }

    $people = array_map(function ($person) use ($staff, $open_tickets, $chains) {
        return $person + [
            'is_staff'     => in_array($person['id'], $staff, true),
            'open_tickets' => (int) ($open_tickets[$person['id']] ?? 0),
            'chains'       => $chains[$person['id']] ?? [], // that assign this person
        ];
    }, rcmi_tickets_format_people(array_unique(array_merge(array_map('intval', $ticket_users), $staff))));

    return new WP_REST_Response(['people' => $people], 200);
}

function rcmi_tickets_handle_staff_add($request) {
    foreach ($request['user_ids'] as $id) {
        if (!rcmi_tickets_can($id, 'view_any')) {
            return new WP_Error('rcmi_tickets_bad_staff', 'Only people who can open tickets can be added.', ['status' => 400]);
        }
    }
    update_option('rcmi_tickets_staff', array_values(array_unique(array_merge(rcmi_tickets_staff_ids(), $request['user_ids']))));
    return rcmi_tickets_handle_staff_get();
}

function rcmi_tickets_handle_staff_remove($request) {
    update_option('rcmi_tickets_staff', array_values(array_diff(rcmi_tickets_staff_ids(), [(int) $request['id']])));
    return rcmi_tickets_handle_staff_get();
}
