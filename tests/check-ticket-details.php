<?php
/**
 * Regression checks for the ticket's Details card and for the people an
 * approval chain assigns.
 * Run under WP-CLI:
 *   php wp-cli.phar eval-file wp-content/plugins/rcmi-tickets/tests/check-ticket-details.php
 *
 * Covers what saving Details does and doesn't do (a new due date must not
 * resubmit a ticket), who may change what, the response the page redraws
 * itself from, which staff details reach other people, what deleting a ticket
 * removes from the server and what is listed as left over, and several default
 * assignees per chain: saving, assigning, resubmitting and upgrading. Fixture
 * chains are inactive, everything is removed in finally, and nothing is really
 * mailed (preview dry-run).
 */

if (!function_exists('rcmi_tickets_single_ticket_response')) {
    fwrite(STDERR, "Plugin functions not loaded — run via wp-cli eval-file.\n");
    exit(1);
}
if (version_compare((string) get_option('rcmi_tickets_db_version', '0'), RCMI_TICKETS_DB_VERSION, '<')) {
    fwrite(STDERR, "The ticket tables are from an older version. Open wp-admin once to upgrade them, then run this again.\n");
    exit(1);
}
require_once ABSPATH . 'wp-admin/includes/user.php';

function td_check($label, $cond) {
    if ($cond) {
        $GLOBALS['td_pass'] = ($GLOBALS['td_pass'] ?? 0) + 1;
        echo "  ok    $label\n";
    } else {
        $GLOBALS['td_errors'][] = $label;
        echo "  FAIL  $label\n";
    }
}

function td_user($login, $display, $role) {
    $id = wp_insert_user([
        'user_login' => $login, 'user_pass' => wp_generate_password(24), 'user_email' => $login . '@example.test',
        'display_name' => $display, 'role' => $role,
    ]);
    if (is_wp_error($id)) {
        throw new RuntimeException('Could not create fixture user: ' . $id->get_error_message());
    }
    update_user_meta($id, 'rcmi_phone', '713-555-0100');
    update_user_meta($id, 'rcmi_employee_id', 'td-0123456');
    return (int) $id;
}

function td_ticket($author, $status = 'Received') {
    global $wpdb;
    $wpdb->insert($wpdb->prefix . 'rcmi_tickets', [
        'author_id' => $author, 'title' => 'Details check ticket', 'status' => $status, 'due_date' => '2027-01-10',
        'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00',
    ]);
    return $GLOBALS['td_tickets'][] = (int) $wpdb->insert_id;
}

// Send a REST request as a user; returns [status, data, ["subject > recipient", …]].
function td_request($user_id, $method, $path, $body = []) {
    wp_set_current_user($user_id);
    $response = null;
    $mails = rcmi_tickets_email_preview_collect(function () use ($method, $path, $body, &$response) {
        $request = new WP_REST_Request($method, '/rcmi/v1' . $path);
        if ($method === 'GET') {
            $request->set_query_params($body);
        } else {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body(wp_json_encode($body));
        }
        $response = rest_do_request($request);
    });
    $sent = [];
    foreach ($mails as $mail) {
        foreach ((array) $mail['to'] as $to) {
            $sent[] = $mail['subject'] . ' > ' . $to;
        }
    }
    return [$response ? $response->get_status() : 0, $response ? $response->get_data() : [], $sent];
}

function td_sent($sent, $subject, $login) {
    foreach ($sent as $line) {
        if (strpos($line, $subject) === 0 && substr($line, -strlen(" > $login@example.test")) === " > $login@example.test") {
            return true;
        }
    }
    return false;
}

function td_same($actual, $expected) {
    sort($actual);
    sort($expected);
    return $actual === $expected;
}

global $wpdb;
$saved_uid = get_current_user_id();
$saved_staff = get_option('rcmi_tickets_staff');
$users = [];
$chain_ids = [];
$GLOBALS['td_tickets'] = [];

try {
    $users['manager']   = td_user('zz_td_manager', 'Zzcole, Max', 'rcmi_ticket_manager');
    $users['requestor'] = td_user('zz_td_requestor', 'Zzokafor, Daniel', 'rcmi_ticket_user');
    $users['approver']  = td_user('zz_td_approver', 'Zzpereira, Katie', 'rcmi_ticket_user');
    $users['ana']       = td_user('zz_td_ana', 'Zzángel, Ana', 'rcmi_ticket_user');
    $users['ben']       = td_user('zz_td_ben', 'Zzbell, Ben', 'rcmi_ticket_user');
    $users['former']    = td_user('zz_td_former', 'Zzformer, Pat', '');
    ['manager' => $manager, 'requestor' => $requestor, 'approver' => $approver, 'ana' => $ana, 'ben' => $ben, 'former' => $former] = $users;
    update_option('rcmi_tickets_staff', [$manager, $ana, $ben]);

    $steps = [['name' => 'Review', 'approver_type' => 'user', 'approver_user_id' => $approver]];

    // ── Default assignees: saving ───────────────────────────
    echo "Default assignees\n";
    [$status, $chain] = td_request($manager, 'POST', '/approval-chains',
        ['name' => 'Details check chain', 'is_active' => false, 'steps' => $steps, 'default_assignee_ids' => [$ben, $ana, $ben]]);
    $chain_ids[] = $chain_id = (int) ($chain['id'] ?? 0);
    td_check('a chain keeps several people, each once', $status === 201 && $chain['default_assignee_ids'] === [$ben, $ana]);
    [, $chain] = td_request($manager, 'PUT', "/approval-chains/$chain_id", ['description' => 'x']);
    td_check('saving something else leaves them alone', $chain['default_assignee_ids'] === [$ben, $ana]);
    [$status] = td_request($manager, 'PUT', "/approval-chains/$chain_id", ['name' => 'Renamed', 'default_assignee_ids' => [$ana, 999999999]]);
    $chain = rcmi_tickets_load_approval_chain($chain_id);
    td_check('an unknown person is refused and nothing is saved',
        $status === 400 && $chain['name'] === 'Details check chain' && $chain['default_assignee_ids'] === [$ben, $ana]);
    [, $chain] = td_request($manager, 'PUT', "/approval-chains/$chain_id", ['default_assignee_ids' => []]);
    td_check('they can all be removed', $chain['default_assignee_ids'] === []);
    [, $chain] = td_request($manager, 'POST', '/approval-chains', ['name' => 'Details check: nobody', 'is_active' => false, 'steps' => $steps]);
    $chain_ids[] = (int) $chain['id'];
    td_check('a new chain can start with nobody', $chain['default_assignee_ids'] === []);
    [$status] = td_request($manager, 'PUT', "/approval-chains/$chain_id", ['default_assignee_ids' => [$ana, $ben, $former]]);
    td_check('someone who can no longer open tickets is refused', $status === 400);

    // A chain last saved by schema v16: one person, no list.
    $wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}rcmi_approval_chains SET default_assignee_ids = NULL, completion_assignee_id = %d WHERE id = %d", $ben, $chain_id));
    td_check('a chain saved before the upgrade keeps its one person', rcmi_tickets_load_approval_chain($chain_id)['default_assignee_ids'] === [$ben]);
    td_request($manager, 'PUT', "/approval-chains/$chain_id", ['default_assignee_ids' => [$ana, $ben]]);
    $chain = rcmi_tickets_load_approval_chain($chain_id);

    // ── Default assignees: on tickets ───────────────────────
    $start = function ($ticket_id) use ($chain) {
        rcmi_tickets_email_preview_collect(function () use ($ticket_id, $chain) {
            rcmi_tickets_init_ticket_approval_chain($ticket_id, $chain);
        });
    };
    $ticket_id = td_ticket($requestor);
    $start($ticket_id);
    td_check('everyone is assigned when a ticket enters the chain', td_same(rcmi_tickets_get_assignee_ids($ticket_id), [$ana, $ben]));
    [, , $sent] = td_request($approver, 'POST', "/tickets/$ticket_id/approve");
    td_check('they are all told once it is approved', td_sent($sent, 'Ticket #', 'zz_td_ana') && td_sent($sent, 'Ticket #', 'zz_td_ben'));
    [$status, $ticket] = td_request($ben, 'POST', "/tickets/$ticket_id/status", ['status' => 'In Progress']);
    td_check('any of them can start the work', $status === 200 && $ticket['status'] === 'In Progress');
    td_check('the reply names who changed it, and when',
        $ticket['updated_by_name'] === 'Zzbell, Ben' && $ticket['updated_at'] !== '2026-01-01 09:00:00' && end($ticket['status_history'])['new_status'] === 'In Progress');

    // ── Resubmitting ────────────────────────────────────────
    echo "Resubmitting\n";
    $rejected = function () use ($requestor, $approver, $start) {
        $id = td_ticket($requestor);
        $start($id);
        td_request($approver, 'POST', "/tickets/$id/reject", ['comment' => 'Add the room number', 'on_reject' => 'restart']);
        return $id;
    };
    $ticket_id = $rejected();
    [$status, $ticket, $sent] = td_request($manager, 'PUT', "/tickets/$ticket_id", ['due_date' => '2027-01-20']);
    td_check('a new due date does not resubmit a ticket the requestor still has to fix',
        $status === 200 && $ticket['due_date'] === '2027-01-20' && $ticket['status'] === 'Rejected: Pending Revision');
    td_check('the requestor hears about the date, the approver is not asked again',
        td_sent($sent, 'Due date changed', 'zz_td_requestor') && !td_sent($sent, 'Approval needed', 'zz_td_approver'));
    td_request($manager, 'POST', "/tickets/$ticket_id/assignees", ['assignee_ids' => [$ana]]);
    [$status, $ticket, $sent] = td_request($requestor, 'PUT', "/tickets/$ticket_id", ['form_answers' => new stdClass()]);
    td_check('the requestor\'s edit does resubmit it',
        $status === 200 && $ticket['status'] === 'Pending Approval' && td_sent($sent, 'Approval needed', 'zz_td_approver'));
    td_check('a default assignee the manager took off stays off', $ticket['assignee_ids'] === [$ana]);
    rcmi_tickets_run_schema_migrations();
    td_check('and stays off after a database upgrade', rcmi_tickets_get_assignee_ids($ticket_id) === [$ana]);
    $ticket_id = $rejected();
    td_request($manager, 'POST', "/tickets/$ticket_id/assignees", ['assignee_ids' => []]);
    [, $ticket] = td_request($requestor, 'PUT', "/tickets/$ticket_id", ['form_answers' => new stdClass()]);
    td_check('a resubmitted ticket with nobody on it gets the defaults', td_same($ticket['assignee_ids'], [$ana, $ben]));

    // ── Who may change what ─────────────────────────────────
    echo "Permissions\n";
    foreach (['Received', 'Rejected: Pending Revision'] as $state) {
        $ticket_id = td_ticket($requestor, $state);
        foreach (['status' => 'Approved', 'due_date' => '2027-05-05', 'assignee_ids' => [$requestor], 'tag_ids' => []] as $field => $value) {
            [$status] = td_request($requestor, 'PUT', "/tickets/$ticket_id", [$field => $value, 'form_answers' => new stdClass()]);
            $after = rcmi_tickets_load_ticket($ticket_id);
            td_check("$state: a requestor cannot set $field on their own ticket",
                $status === 403 && $after['status'] === $state && $after['due_date'] === '2027-01-10' && $after['assignee_ids'] === []);
        }
    }

    // ── Due dates ───────────────────────────────────────────
    echo "Due dates\n";
    $ticket_id = td_ticket($requestor, 'In Progress');
    foreach (['0027-01-10', '2027-02-30', 'next friday', '2027-1-5'] as $bad) {
        [$status] = td_request($manager, 'PUT', "/tickets/$ticket_id", ['due_date' => $bad]);
        td_check("\"$bad\" is refused", $status === 400 && rcmi_tickets_load_ticket($ticket_id)['due_date'] === '2027-01-10');
    }
    [$status, $ticket] = td_request($manager, 'PUT', "/tickets/$ticket_id", ['due_date' => '']);
    td_check('a due date can be cleared', $status === 200 && $ticket['due_date'] === null);

    // ── What the page redraws itself from ───────────────────
    echo "Responses\n";
    $wpdb->insert($wpdb->prefix . 'rcmi_ticket_attachments', [
        'ticket_id' => $ticket_id, 'uploader_id' => $requestor, 'file_path' => 'none.txt', 'original_name' => 'brief.txt', 'mime_type' => 'text/plain', 'size' => 5,
    ]);
    $other = td_ticket($requestor, 'In Progress');
    foreach ([
        'the due date'  => ['PUT', "/tickets/$ticket_id", ['due_date' => '2027-03-01']],
        'assignees'     => ['POST', "/tickets/$ticket_id/assignees", ['assignee_ids' => [$ana, $ben]]],
        'linked tickets' => ['PUT', "/tickets/$ticket_id/links", ['ticket_ids' => [$other]]],
        'the status'    => ['POST', "/tickets/$ticket_id/status", ['status' => 'Completed']],
    ] as $what => [$method, $path, $body]) {
        [$status, $ticket] = td_request($manager, $method, $path, $body);
        [, $reloaded] = td_request($manager, 'GET', "/tickets/$ticket_id");
        td_check("saving $what returns the same ticket a reload would, files included",
            $status === 200 && $ticket === $reloaded && array_column($ticket['attachments'], 'original_name') === ['brief.txt']);
    }

    // ── Staff details ───────────────────────────────────────
    echo "Phone numbers and employee IDs\n";
    [, $meta] = td_request($requestor, 'GET', '/meta');
    $names = array_column($meta['assignable_users'], 'display_name');
    td_check('the people list leaves them out',
        in_array('Zzbell, Ben', $names, true) && strpos(wp_json_encode($meta['assignable_users']), 'td-0123456') === false
        && !array_filter($meta['assignable_users'], function ($u) { return isset($u['phone']) || isset($u['employee_id']); }));
    td_check('the people list is alphabetical, accents ignored',
        array_values(array_filter($names, function ($n) { return strpos($n, 'Zz') === 0; }))
            === ['Zzángel, Ana', 'Zzbell, Ben', 'Zzcole, Max']);
    [, $ticket] = td_request($requestor, 'GET', "/tickets/$ticket_id");
    td_check('signed-in people on the ticket still see them', $ticket['assignees'][0]['employee_id'] === 'td-0123456');
    $ticket_id = td_ticket(rcmi_tickets_get_or_create_guest_user(), 'In Progress'); // guest links only open guests' tickets
    td_request($manager, 'POST', "/tickets/$ticket_id/assignees", ['assignee_ids' => [$ana, $ben]]);
    [$status, $public] = td_request(0, 'GET', "/public/tickets/$ticket_id", ['token' => rcmi_tickets_make_view_token($ticket_id)]);
    $json = wp_json_encode($public);
    td_check('a guest link shows who is assigned, without them',
        $status === 200 && td_same(array_column($public['assignees'], 'display_name'), ['Zzángel, Ana', 'Zzbell, Ben'])
        && strpos($json, 'td-0123456') === false && strpos($json, '713-555-0100') === false);

    // ── Deleting ────────────────────────────────────────────
    echo "Deleting\n";
    // A ticket with a file on it; returns [ticket ID, the file's path].
    $with_file = function ($status = 'Received') use ($wpdb, $requestor) {
        $id = td_ticket($requestor, $status);
        $path = rcmi_tickets_upload_dir($id)['path'] . '/brief.txt';
        file_put_contents($path, 'brief');
        $wpdb->insert($wpdb->prefix . 'rcmi_ticket_attachments', [
            'ticket_id' => $id, 'uploader_id' => $requestor, 'file_path' => 'brief.txt', 'original_name' => 'brief.txt', 'mime_type' => 'text/plain', 'size' => 5,
        ]);
        return [$id, $path];
    };
    [, $kept] = $with_file();
    [$completed, $done] = $with_file('Completed');

    [$ticket_id, $brief] = $with_file();
    $wpdb->insert($wpdb->prefix . 'rcmi_ticket_comments', [
        'ticket_id' => $ticket_id, 'user_id' => $requestor, 'body' => '<p>See attached</p>', 'created_at' => '2026-01-01 09:00:00', 'updated_at' => '2026-01-01 09:00:00',
    ]);
    file_put_contents(dirname($brief) . '/reply.txt', 'reply');
    $wpdb->insert($wpdb->prefix . 'rcmi_ticket_attachments', [
        'ticket_id' => $ticket_id, 'comment_id' => (int) $wpdb->insert_id, 'uploader_id' => $requestor, 'file_path' => 'reply.txt', 'original_name' => 'reply.txt', 'mime_type' => 'text/plain', 'size' => 5,
    ]);
    file_put_contents(dirname($brief) . '/Thumbs.db', 'x'); // put there by Windows, not by us

    [$status] = td_request($requestor, 'DELETE', "/tickets/$ticket_id");
    td_check('someone who may not delete a ticket cannot delete its files', $status === 403 && is_file($brief));
    $refuse = function ($sql) use ($wpdb) {
        return strpos($sql, "DELETE FROM `{$wpdb->prefix}rcmi_tickets`") === 0 ? '' : $sql;
    };
    add_filter('query', $refuse);
    td_request($manager, 'DELETE', "/tickets/$ticket_id");
    remove_filter('query', $refuse);
    td_check('a ticket the database could not delete keeps its files', rcmi_tickets_load_ticket($ticket_id) && is_file($brief));
    [$status] = td_request($manager, 'DELETE', "/tickets/$ticket_id");
    td_check('deleting a ticket deletes its files and their folder',
        $status === 200 && !rcmi_tickets_load_ticket($ticket_id) && !file_exists(dirname($brief)));

    [$first, $first_file] = $with_file();
    [$second, $second_file] = $with_file('In Progress');
    [$status, $result] = td_request($manager, 'POST', '/tickets/batch-delete', ['ids' => [$first, $second, $completed]]);
    td_check('so does deleting several at once',
        $status === 200 && $result['ids'] === [$first, $second] && !file_exists(dirname($first_file)) && !file_exists(dirname($second_file)));
    [$status] = td_request($manager, 'POST', "/tickets/$completed/archive");
    td_check('a completed ticket keeps its files, in Ticket Heaven too', $result['skipped'] === [$completed] && $status === 200 && is_file($done));
    td_check('other tickets\' files and the files that block direct links stay',
        is_file($kept) && !array_filter(array_keys(rcmi_tickets_upload_protection_files()), function ($name) {
            return !is_file(rcmi_tickets_upload_root() . "/$name");
        }));

    // Files of tickets that were deleted before their files were
    [$gone, $gone_file] = $with_file();
    [$live, $live_file] = $with_file();
    $wpdb->delete($wpdb->prefix . 'rcmi_tickets', ['id' => $gone], ['%d']);
    $leftover = rcmi_tickets_leftover_uploads();
    td_check('leftover files are listed by ticket, files of tickets that exist are not',
        ($leftover[$gone] ?? null) === [$gone_file] && !isset($leftover[$live]) && !isset($leftover[$completed]));
    add_filter('query', '__return_empty_string');
    $unknown = rcmi_tickets_leftover_uploads();
    $result = rcmi_tickets_delete_leftover_uploads([$gone, $live]);
    remove_filter('query', '__return_empty_string');
    td_check('without an answer from the database nothing is listed or deleted',
        $unknown === null && $result === ['deleted' => [], 'failed' => []] && is_file($gone_file) && is_file($live_file));
    $result = rcmi_tickets_delete_leftover_uploads([$gone, $live]);
    td_check('only leftover files can be deleted from the list',
        $result === ['deleted' => [$gone], 'failed' => []] && !file_exists(dirname($gone_file)) && is_file($live_file));
} finally {
    false === $saved_staff ? delete_option('rcmi_tickets_staff') : update_option('rcmi_tickets_staff', $saved_staff);
    foreach ($GLOBALS['td_tickets'] as $id) {
        $wpdb->delete($wpdb->prefix . 'rcmi_ticket_links', ['ticket_id' => $id], ['%d']);
        $wpdb->delete($wpdb->prefix . 'rcmi_ticket_links', ['linked_ticket_id' => $id], ['%d']);
        $wpdb->delete($wpdb->prefix . 'rcmi_ticket_status_log', ['ticket_id' => $id], ['%d']);
        rcmi_tickets_delete_ticket_data($id);
    }
    foreach ($chain_ids as $id) {
        $wpdb->delete($wpdb->prefix . 'rcmi_approval_steps', ['chain_id' => $id], ['%d']);
        $wpdb->delete($wpdb->prefix . 'rcmi_approval_chains', ['id' => $id], ['%d']);
    }
    foreach ($users as $uid) {
        wp_delete_user($uid);
    }
    wp_set_current_user($saved_uid);
}

// ── Summary ────────────────────────────────────────────────

$errors = $GLOBALS['td_errors'] ?? [];
if ($errors) {
    fwrite(STDERR, "\n" . count($errors) . " check(s) failed:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}
printf("\nTicket details check passed: %d assertions.%s", $GLOBALS['td_pass'] ?? 0, "\n");
