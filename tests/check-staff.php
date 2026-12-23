<?php
/**
 * Regression checks for the staff list (Settings → Staff), which decides who
 * can be assigned to tickets.
 * Run under WP-CLI:
 *   php wp-cli.phar eval-file wp-content/plugins/rcmi-tickets/tests/check-staff.php
 *
 * Covers what the list starts with, who may change it, every way of assigning
 * someone, what happens to people taken off it, and what other people see. The
 * site's own list is put back and all fixtures are removed in finally; nothing
 * is really mailed (preview dry-run).
 */

if (!function_exists('rcmi_tickets_staff_ids')) {
    fwrite(STDERR, "Plugin functions not loaded — run via wp-cli eval-file.\n");
    exit(1);
}
if (version_compare((string) get_option('rcmi_tickets_db_version', '0'), RCMI_TICKETS_DB_VERSION, '<')) {
    fwrite(STDERR, "The ticket tables are from an older version. Open wp-admin once to upgrade them, then run this again.\n");
    exit(1);
}
require_once ABSPATH . 'wp-admin/includes/user.php';

function st_check($label, $cond) {
    if ($cond) {
        $GLOBALS['st_pass'] = ($GLOBALS['st_pass'] ?? 0) + 1;
        echo "  ok    $label\n";
    } else {
        $GLOBALS['st_errors'][] = $label;
        echo "  FAIL  $label\n";
    }
}

function st_user($login, $display, $role) {
    $id = wp_insert_user([
        'user_login' => $login, 'user_pass' => wp_generate_password(24), 'user_email' => $login . '@example.test',
        'display_name' => $display, 'role' => $role,
    ]);
    if (is_wp_error($id)) {
        throw new RuntimeException('Could not create fixture user: ' . $id->get_error_message());
    }
    return (int) $id;
}

function st_ticket($author, array $assignees = [], $status = 'In Progress', $archived = 0) {
    global $wpdb;
    $wpdb->insert($wpdb->prefix . 'rcmi_tickets', [
        'author_id' => $author, 'title' => 'Staff check ticket', 'status' => $status, 'archived' => $archived,
        'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00',
    ]);
    $GLOBALS['st_tickets'][] = $id = (int) $wpdb->insert_id;
    foreach ($assignees as $uid) {
        $wpdb->insert($wpdb->prefix . 'rcmi_ticket_assignees', ['ticket_id' => $id, 'user_id' => $uid]);
    }
    return $id;
}

// A chain as an older version could have left it: saved straight to the database.
function st_chain($approver, array $columns) {
    global $wpdb;
    $wpdb->insert($wpdb->prefix . 'rcmi_approval_chains', $columns + [
        'name' => 'Staff check chain', 'on_reject' => 'restart', 'is_active' => 0, 'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00',
    ]);
    $GLOBALS['st_chains'][] = $id = (int) $wpdb->insert_id;
    rcmi_tickets_replace_chain_steps($id, [['name' => 'Review', 'approver_type' => 'user', 'approver_user_id' => $approver]]);
    return $id;
}

// Send a REST request as a user; returns [status, data, number of emails].
function st_request($user_id, $method, $path, $body = []) {
    wp_set_current_user($user_id);
    $response = null;
    $mails = rcmi_tickets_email_preview_collect(function () use ($method, $path, $body, &$response) {
        $request = new WP_REST_Request($method, '/rcmi/v1' . $path);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode($body));
        $response = rest_do_request($request);
    });
    return [$response->get_status(), $response->get_data(), count($mails)];
}

global $wpdb;
$saved_uid = get_current_user_id();
$saved_staff = get_option('rcmi_tickets_staff');
$users = [];
$GLOBALS['st_tickets'] = $GLOBALS['st_chains'] = [];

try {
    foreach ([
        'manager'   => ['Zzcole, Max', 'rcmi_ticket_manager'],
        'requestor' => ['Zzokafor, Daniel', 'rcmi_ticket_user'],
        'approver'  => ['Zzpereira, Katie', 'rcmi_ticket_user'],
        'ana'       => ['Zzángel, Ana', 'rcmi_ticket_user'],
        'ben'       => ['Zzbell, Ben', 'rcmi_ticket_user'],
        'cara'      => ['Zzdiaz, Cara', 'rcmi_ticket_user'],
        'former'    => ['Zzformer, Pat', ''],
    ] as $key => [$name, $role]) {
        $users[$key] = st_user("zz_st_$key", $name, $role);
    }
    extract($users);

    // ── What the list starts with ───────────────────────────
    echo "First use\n";
    $ticket_id = st_ticket($requestor, [$ana, $former]);
    $chain_id = st_chain($approver, ['default_assignee_ids' => wp_json_encode([$ben]), 'completion_assignee_id' => $ben]);
    st_chain($approver, ['default_assignee_ids' => null, 'completion_assignee_id' => $cara]); // last saved before schema v17
    delete_option('rcmi_tickets_staff');
    $staff = rcmi_tickets_staff_ids();
    st_check('managers and everyone already assigned are on it', !array_diff([$manager, $ana, $ben, $cara], $staff));
    st_check('people who only send or approve requests are not', !array_intersect([$requestor, $approver], $staff));
    st_check('nor is someone who can no longer open tickets', !in_array($former, $staff, true));
    $wpdb->delete($wpdb->prefix . 'rcmi_ticket_assignees', ['user_id' => $ana], ['%d']);
    st_check('it is saved, so losing their last ticket takes nobody off', in_array($ana, rcmi_tickets_staff_ids(), true));

    // ── Changing it ─────────────────────────────────────────
    echo "Changing the list\n";
    update_option('rcmi_tickets_staff', [$manager, $ana]);
    $refused = [];
    foreach ([[$requestor, 403], [$ana, 403], [0, 401]] as [$uid, $expected]) {
        foreach ([['GET', '/staff'], ['POST', '/staff', ['user_ids' => [$requestor]]], ['DELETE', "/staff/$ana"]] as $call) {
            $refused[] = st_request($uid, ...$call)[0] === $expected;
        }
    }
    st_check('only managers can see or change it', !in_array(false, $refused, true) && rcmi_tickets_staff_ids() === [$manager, $ana]);

    st_ticket($requestor, [$ben], 'Pending Approval');
    st_ticket($requestor, [$ben], 'Completed');
    st_ticket($requestor, [$ben], 'Completed', 1);
    [$status, $data] = st_request($manager, 'POST', '/staff', ['user_ids' => [$ben, $ben, $ana]]);
    $people = array_column($data['people'], null, 'id');
    st_check('people can be added, each once', $status === 200 && rcmi_tickets_staff_ids() === [$manager, $ana, $ben]);
    st_check('it says who is staff, their open tickets and the chains that assign them',
        $people[$ben]['is_staff'] && $people[$ben]['open_tickets'] === 1 && $people[$ben]['chains'] === ['Staff check chain']
        && !$people[$requestor]['is_staff'] && $people[$ana]['open_tickets'] === 0 && !isset($people[$former]));
    [$status] = st_request($manager, 'POST', '/staff', ['user_ids' => [$cara, $former]]);
    [$unknown] = st_request($manager, 'POST', '/staff', ['user_ids' => [$cara, 999999999]]);
    st_check('someone without access to tickets is refused and nothing is saved',
        $status === 400 && $unknown === 400 && rcmi_tickets_staff_ids() === [$manager, $ana, $ben]);
    [$status] = st_request($manager, 'DELETE', "/staff/$ana");
    st_check('people can be taken off', $status === 200 && rcmi_tickets_staff_ids() === [$manager, $ben]);

    // ── Assigning ───────────────────────────────────────────
    echo "Assigning\n";
    $ticket_id = st_ticket($requestor, [$ben], 'Received');
    rcmi_tickets_email_preview_collect(function () use ($ticket_id, $chain_id) {
        rcmi_tickets_init_ticket_approval_chain($ticket_id, rcmi_tickets_load_approval_chain($chain_id));
    });
    $assigned = function () use ($ticket_id) {
        return rcmi_tickets_get_assignee_ids($ticket_id);
    };
    foreach (['a manager' => $manager, 'the current approver' => $approver] as $who => $uid) {
        [$status, , $mails] = st_request($uid, 'POST', "/tickets/$ticket_id/assignees", ['assignee_ids' => [$ben, $ana]]);
        st_check("$who cannot assign someone who is not staff", $status === 400 && $mails === 0 && $assigned() === [$ben]);
        [$status] = st_request($uid, 'POST', "/tickets/$ticket_id/assignees", ['assignee_ids' => [$ben, $manager]]);
        st_check("$who can assign staff", $status === 200 && $assigned() === [$manager, $ben]);
        st_request($uid, 'POST', "/tickets/$ticket_id/assignees", ['assignee_ids' => [$ben]]);
    }
    [$status] = st_request($manager, 'PUT', "/tickets/$ticket_id", ['title' => 'Changed', 'assignee_ids' => [$ana]]);
    st_check('nor by editing the ticket, and then nothing is saved',
        $status === 400 && $assigned() === [$ben] && rcmi_tickets_load_ticket($ticket_id)['title'] === 'Staff check ticket');
    $count = "SELECT COUNT(*) FROM {$wpdb->prefix}rcmi_tickets";
    $before = $wpdb->get_var($count);
    [$status] = st_request($requestor, 'POST', '/tickets', ['title' => 'Staff check: new', 'assignee_ids' => [$ana]]);
    st_check('nor on a new ticket, which is then not created', $status === 400 && $wpdb->get_var($count) === $before);

    st_request($manager, 'DELETE', "/staff/$ben");
    st_check('someone taken off the list stays on their tickets', $assigned() === [$ben]);
    [$status] = st_request($manager, 'POST', "/tickets/$ticket_id/assignees", ['assignee_ids' => [$ben, $manager]]);
    st_check('others can still be added next to them', $status === 200 && $assigned() === [$manager, $ben]);
    st_request($manager, 'POST', "/tickets/$ticket_id/assignees", ['assignee_ids' => [$manager]]);
    [$status] = st_request($manager, 'POST', "/tickets/$ticket_id/assignees", ['assignee_ids' => [$manager, $ben]]);
    st_check('but once off the ticket they cannot be put back', $status === 400 && $assigned() === [$manager]);

    // ── Approval chains ─────────────────────────────────────
    echo "Approval chains\n";
    $enter = function () use ($requestor, $chain_id) {
        $id = st_ticket($requestor, [], 'Received');
        rcmi_tickets_email_preview_collect(function () use ($id, $chain_id) {
            rcmi_tickets_init_ticket_approval_chain($id, rcmi_tickets_load_approval_chain($chain_id));
        });
        return rcmi_tickets_get_assignee_ids($id);
    };
    st_check('a chain stops assigning someone taken off the list', $enter() === []);
    st_request($manager, 'POST', '/staff', ['user_ids' => [$ben]]);
    st_check('and assigns them again if they are put back', $enter() === [$ben]);
    [$status] = st_request($manager, 'PUT', "/approval-chains/$chain_id", ['default_assignee_ids' => [$ben, $ana]]);
    st_check('it cannot be told to assign anyone else', $status === 400 && rcmi_tickets_load_approval_chain($chain_id)['default_assignee_ids'] === [$ben]);
    [$status, $chain] = st_request($manager, 'PUT', "/approval-chains/$chain_id", ['steps' => [['name' => 'Review', 'approver_type' => 'user', 'approver_user_id' => $ana]]]);
    st_check('approvers do not have to be staff', $status === 200 && $chain['steps'][0]['approver_user_id'] === $ana);

    // ── What people see ─────────────────────────────────────
    echo "Lists of people\n";
    st_request($manager, 'DELETE', "/staff/$ben");
    [, $meta] = st_request($requestor, 'GET', '/meta');
    st_check('a requestor receives the staff, not everyone who has signed in',
        array_column($meta['assignable_users'], 'id') === [$manager]);
    $filter = array_column($meta['assignees'], 'count', 'id');
    st_check('their assignee filter has the people on their tickets, staff or not', ($filter[$ben] ?? 0) === 3 && ($filter[$manager] ?? 0) === 1);
    [, $meta] = st_request($ana, 'GET', '/meta');
    st_check('and nobody else\'s', $meta['assignees'] === []);
} finally {
    false === $saved_staff ? delete_option('rcmi_tickets_staff') : update_option('rcmi_tickets_staff', $saved_staff);
    foreach ($GLOBALS['st_tickets'] as $id) {
        $wpdb->delete($wpdb->prefix . 'rcmi_ticket_status_log', ['ticket_id' => $id], ['%d']);
        rcmi_tickets_delete_ticket_data($id);
    }
    foreach ($GLOBALS['st_chains'] as $id) {
        $wpdb->delete($wpdb->prefix . 'rcmi_approval_steps', ['chain_id' => $id], ['%d']);
        $wpdb->delete($wpdb->prefix . 'rcmi_approval_chains', ['id' => $id], ['%d']);
    }
    foreach ($users as $uid) {
        wp_delete_user($uid);
    }
    wp_set_current_user($saved_uid);
}

// ── Summary ────────────────────────────────────────────────

$errors = $GLOBALS['st_errors'] ?? [];
if ($errors) {
    fwrite(STDERR, "\n" . count($errors) . " check(s) failed:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}
printf("\nStaff check passed: %d assertions.%s", $GLOBALS['st_pass'] ?? 0, "\n");
