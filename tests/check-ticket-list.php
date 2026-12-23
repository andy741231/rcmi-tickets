<?php
/**
 * Regression checks for the buttons above the ticket list: All, Needs approval,
 * Due soon and Overdue.
 * Run under WP-CLI:
 *   php wp-cli.phar eval-file wp-content/plugins/rcmi-tickets/tests/check-ticket-list.php
 *
 * Covers which tickets each button lists, and that the number on it is the
 * number of tickets it lists, for everyone who can see tickets. All fixtures
 * are removed in finally; nothing is mailed.
 */

if (!function_exists('rcmi_tickets_build_list_where')) {
    fwrite(STDERR, "Plugin functions not loaded — run via wp-cli eval-file.\n");
    exit(1);
}
require_once ABSPATH . 'wp-admin/includes/user.php';

function tl_check($label, $cond) {
    if ($cond) {
        $GLOBALS['tl_pass'] = ($GLOBALS['tl_pass'] ?? 0) + 1;
        echo "  ok    $label\n";
    } else {
        $GLOBALS['tl_errors'][] = $label;
        echo "  FAIL  $label\n";
    }
}

function tl_user($login, $display, $role) {
    $id = wp_insert_user([
        'user_login' => $login, 'user_pass' => wp_generate_password(24), 'user_email' => $login . '@example.test',
        'display_name' => $display, 'role' => $role,
    ]);
    if (is_wp_error($id)) {
        throw new RuntimeException('Could not create fixture user: ' . $id->get_error_message());
    }
    return (int) $id;
}

// A day relative to today on the site's calendar, as YYYY-MM-DD.
function tl_day($days) {
    return gmdate('Y-m-d', strtotime(current_time('Y-m-d') . " $days days"));
}

function tl_ticket($author, $due, array $columns = []) {
    global $wpdb;
    $wpdb->insert($wpdb->prefix . 'rcmi_tickets', $columns + [
        'author_id' => $author, 'title' => 'List check ticket', 'status' => 'In Progress', 'due_date' => $due,
        'created_at' => '2025-01-01 09:00:00', 'updated_at' => '2025-01-01 09:00:00',
    ]);
    return $GLOBALS['tl_tickets'][] = (int) $wpdb->insert_id;
}

function tl_get($user_id, $path, array $params = []) {
    wp_set_current_user($user_id);
    $request = new WP_REST_Request('GET', '/rcmi/v1' . $path);
    $request->set_query_params($params);
    $response = rest_do_request($request);
    return [$response->get_status(), $response->get_data()];
}

// Fixture tickets a request lists, newest first so that a site's own tickets don't push them off the page.
function tl_listed($user_id, array $params) {
    [, $data] = tl_get($user_id, '/tickets', $params + ['sort' => 'id', 'order' => 'desc', 'per_page' => 100]);
    $ids = array_intersect(array_column($data['items'] ?? [], 'id'), $GLOBALS['tl_tickets']);
    sort($ids);
    return $ids;
}

global $wpdb;
$saved_uid = get_current_user_id();
$users = [];
$GLOBALS['tl_tickets'] = [];

try {
    foreach ([
        'manager'   => ['Zzcole, Max', 'rcmi_ticket_manager'],
        'requestor' => ['Zzokafor, Daniel', 'rcmi_ticket_user'],
        'assignee'  => ['Zzbell, Ben', 'rcmi_ticket_user'],
        'approver'  => ['Zzpereira, Katie', 'rcmi_ticket_user'],
        'other'     => ['Zzdiaz, Cara', 'rcmi_ticket_user'],
    ] as $key => [$name, $role]) {
        $users[$key] = tl_user("zz_tl_$key", $name, $role);
    }
    extract($users);

    $late     = tl_ticket($requestor, tl_day(-1));
    $very_late = tl_ticket($requestor, tl_day(-300), ['status' => 'Pending Approval']);
    $today    = tl_ticket($requestor, tl_day(0));
    $week     = tl_ticket($requestor, tl_day(7), ['status' => 'Received']);
    $later    = tl_ticket($requestor, tl_day(8), ['created_at' => current_time('mysql')]);
    $undated  = tl_ticket($requestor, null, ['created_at' => current_time('mysql')]);
    foreach (['Completed', 'Rejected', 'Rejected: Pending Revision'] as $status) {
        tl_ticket($requestor, tl_day(-1), ['status' => $status]);
        tl_ticket($requestor, tl_day(1), ['status' => $status]);
    }
    tl_ticket($requestor, tl_day(1), ['status' => 'Completed', 'archived' => 1]);
    foreach ([$late, $week, $undated] as $id) {
        $wpdb->insert($wpdb->prefix . 'rcmi_ticket_assignees', ['ticket_id' => $id, 'user_id' => $assignee]);
    }
    $wpdb->insert($wpdb->prefix . 'rcmi_ticket_approvals', [
        'ticket_id' => $very_late, 'chain_id' => 0, 'step_id' => 0, 'approver_user_id' => $approver, 'status' => 'pending',
    ]);

    echo "What the buttons list\n";
    foreach (['a manager' => $manager, 'the requestor' => $requestor] as $who => $uid) {
        tl_check("Due soon: open tickets due from today to a week from now ($who)", tl_listed($uid, ['due' => 'soon']) === [$today, $week]);
        tl_check("Overdue: open tickets whose due date has passed ($who)", tl_listed($uid, ['due' => 'past']) === [$late, $very_late]);
    }
    tl_check('other filters narrow it further', tl_listed($manager, ['due' => 'past', 'assignee_ids' => [$assignee]]) === [$late]);
    tl_check('the created dates are a separate filter',
        tl_listed($requestor, ['date_from' => tl_day(0)]) === [$later, $undated]
        && tl_listed($requestor, ['due' => 'soon', 'date_from' => tl_day(0)]) === []);
    tl_check('anything else is refused', tl_get($requestor, '/tickets', ['due' => 'someday'])[0] === 400);

    echo "The numbers on them\n";
    foreach ([
        'the requestor' => [$requestor, [12, 2, 2, 2]],
        'an assignee'   => [$assignee, [3, 1, 1, 1]],
        'an approver'   => [$approver, [1, 1, 0, 1]],
        'someone else'  => [$other, [0, 0, 0, 0]],
        'a manager'     => [$manager, null], // also sees the site's own tickets
    ] as $who => [$uid, $expected]) {
        [, $meta] = tl_get($uid, '/meta');
        $summary = $meta['inbox_summary'];
        $numbers = [$summary['total'], $summary['pending_approval'], $summary['due_soon'], $summary['overdue']];
        $lists = array_map(function ($params) use ($uid) {
            return tl_get($uid, '/tickets', $params)[1]['total'] ?? null;
        }, [[], ['status' => ['Pending Approval']], ['due' => 'soon'], ['due' => 'past']]);
        tl_check("$who: each number is what its button lists", $numbers === $lists && ($expected === null || $numbers === $expected));
    }
} finally {
    foreach ($GLOBALS['tl_tickets'] as $id) {
        rcmi_tickets_delete_ticket_data($id);
    }
    foreach ($users as $uid) {
        wp_delete_user($uid);
    }
    wp_set_current_user($saved_uid);
}

// ── Summary ────────────────────────────────────────────────

$errors = $GLOBALS['tl_errors'] ?? [];
if ($errors) {
    fwrite(STDERR, "\n" . count($errors) . " check(s) failed:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}
printf("\nTicket list check passed: %d assertions.%s", $GLOBALS['tl_pass'] ?? 0, "\n");
