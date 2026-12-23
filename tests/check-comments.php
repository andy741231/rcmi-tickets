<?php
/**
 * Comment regression checks: rich text, @mentions and who gets notified.
 * Run under WP-CLI:
 *   php wp-cli.phar eval-file wp-content/plugins/rcmi-tickets/tests/check-comments.php
 *
 * Covers the comment-body allowlist, plain-text conversion, mentions picked
 * by ID versus typed by name ("Last, First M" names, two people sharing a
 * last name, e-mail addresses, people not on the ticket), and create/edit
 * through REST — an edit notifies only the people it adds. Fixture users and
 * rows are removed in finally; nothing is really mailed (preview dry-run).
 */

if (!function_exists('rcmi_tickets_parse_mentions')) {
    fwrite(STDERR, "Plugin functions not loaded — run via wp-cli eval-file.\n");
    exit(1);
}
require_once ABSPATH . 'wp-admin/includes/user.php';

function cc_check($label, $cond) {
    if ($cond) {
        $GLOBALS['cc_pass'] = ($GLOBALS['cc_pass'] ?? 0) + 1;
        echo "  ok    $label\n";
    } else {
        $GLOBALS['cc_errors'][] = $label;
        echo "  FAIL  $label\n";
    }
}

function cc_user($login, $first, $last, $display) {
    $id = wp_insert_user([
        'user_login' => $login, 'user_pass' => wp_generate_password(24), 'user_email' => $login . '@example.test',
        'first_name' => $first, 'last_name' => $last, 'display_name' => $display, 'role' => 'rcmi_ticket_user',
    ]);
    if (is_wp_error($id)) {
        throw new RuntimeException('Could not create fixture user: ' . $id->get_error_message());
    }
    return (int) $id;
}

// The markup RichTextEditor produces for a person picked from the "@" list.
function cc_chip($id, $name) {
    return '<span class="rcmi-mention" data-type="mention" data-id="' . $id . '" data-mention-suggestion-char="@">@' . $name . '</span>';
}

// Send a REST request; returns [status, data, sorted recipients, first email].
function cc_request($method, $path, $body) {
    $response = null;
    $mails = rcmi_tickets_email_preview_collect(function () use ($method, $path, $body, &$response) {
        $request = new WP_REST_Request($method, '/rcmi/v1' . $path);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode(['body' => $body]));
        $response = rest_do_request($request);
    });
    $to = [];
    foreach ($mails as $mail) {
        $to = array_merge($to, (array) $mail['to']);
    }
    sort($to);
    return [$response ? $response->get_status() : 0, $response ? $response->get_data() : [], $to, $mails[0] ?? null];
}

function cc_same_ids($actual, $expected) {
    $actual = array_map('intval', (array) $actual);
    sort($actual);
    sort($expected);
    return $actual === $expected;
}

global $wpdb;
$saved_uid = get_current_user_id();
$users = [];
$ticket_id = 0;

try {
    // Two people share a last name; "Zz" keeps them clear of real accounts.
    $users['author']  = cc_user('zz_cc_author', 'Daniel', 'Zzokafor', 'Zzokafor, Daniel');
    $users['jasmine'] = cc_user('zz_cc_jasmine', 'Zzjasmine', 'Zzpena', 'Zzpena, Zzjasmine A');
    $users['carlos']  = cc_user('zz_cc_carlos', 'Zzcarlos', 'Zzpena', 'Zzpena, Zzcarlos R');
    $users['katie']   = cc_user('zz_cc_katie', 'Zzkatie', 'Zzpereira', 'Zzpereira, Zzkatie');
    $users['outside'] = cc_user('zz_cc_outside', 'Zzlee', 'Zztran', 'Zztran, Zzlee');
    ['author' => $author, 'jasmine' => $jasmine, 'carlos' => $carlos, 'katie' => $katie, 'outside' => $outside] = $users;

    $now = current_time('mysql');
    $wpdb->insert($wpdb->prefix . 'rcmi_tickets', [
        'author_id' => $author, 'title' => 'Comment check ticket',
        'status' => 'In Progress', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $ticket_id = (int) $wpdb->insert_id;
    foreach ([$jasmine, $carlos, $katie] as $uid) {
        $wpdb->insert($wpdb->prefix . 'rcmi_ticket_assignees', ['ticket_id' => $ticket_id, 'user_id' => $uid]);
    }
    $ticket = rcmi_tickets_load_ticket($ticket_id);
    wp_set_current_user($author);

    // ── Allowlist ───────────────────────────────────────────
    echo "Sanitizing\n";
    $rich = '<p>A <strong>b</strong> <em>i</em> <a href="https://uh.edu/x">l</a></p><ul><li><p>one</p></li></ul><ol start="3"><li><p>two</p></li></ol>';
    cc_check('bold, italic, links and lists are kept', rcmi_tickets_sanitize_comment_body($rich) === $rich);
    cc_check('a mention keeps its type and ID only',
        rcmi_tickets_sanitize_comment_body(cc_chip(5, 'X')) === '<span data-type="mention" data-id="5">@X</span>');
    $dirty = rcmi_tickets_sanitize_comment_body('<p onclick="x()" style="color:red">t<img src=x onerror=x()><a href="javascript:x()">l</a></p><script>x()</script>');
    cc_check('scripts, handlers, styles and images are removed', !preg_match('/onclick|onerror|style|<img|<script|javascript:/i', $dirty));
    cc_check('a non-string body becomes empty', rcmi_tickets_sanitize_comment_body(['x']) === '');

    // ── Plain text ──────────────────────────────────────────
    echo "Plain text\n";
    cc_check('blocks and line breaks become new lines',
        rcmi_tickets_comment_plain_text('<p>one<br>two</p><ul><li><p>three</p></li></ul>') === "one\ntwo\nthree");
    cc_check('entities are decoded, "<" is kept', rcmi_tickets_comment_plain_text('<p>R&amp;D &lt; 1 inch</p>') === 'R&D < 1 inch');
    cc_check('spaces and blank paragraphs count as empty', rcmi_tickets_comment_plain_text('<p>&nbsp;</p><p><br></p><p></p>') === '');

    // ── Who is mentioned ────────────────────────────────────
    echo "Mentions\n";
    $parse = function ($body, $commenter = null) use ($ticket) {
        return rcmi_tickets_parse_mentions(rcmi_tickets_sanitize_comment_body($body), $ticket, $commenter);
    };
    cc_check('picked: the ID decides between two people with one last name',
        cc_same_ids($parse('<p>' . cc_chip($jasmine, 'Zzpena, Zzjasmine A') . '</p>'), [$jasmine])
        && cc_same_ids($parse('<p>' . cc_chip($carlos, 'Zzpena, Zzcarlos R') . '</p>'), [$carlos]));
    cc_check('picked: someone who is not on the ticket is ignored',
        $parse('<p>' . cc_chip($outside, 'Zztran, Zzlee') . '</p>') === []);
    cc_check('typed: a full "Last, First M" name finds the right person',
        cc_same_ids($parse('@Zzpena, Zzjasmine A  @Zzpereira, Zzkatie '), [$jasmine, $katie]));
    cc_check('typed: name at the end of a sentence, any case, either order',
        cc_same_ids($parse('Thanks @ZZPENA, zzcarlos r.'), [$carlos])
        && cc_same_ids($parse('(cc @Zzkatie Zzpereira)'), [$katie]));
    cc_check('typed: first name or login is enough when it is unique',
        cc_same_ids($parse('cc @zzjasmine and @zz_cc_katie'), [$jasmine, $katie]));
    cc_check('typed: a last name two people share notifies neither', $parse('ask @Zzpena please') === []);
    cc_check('typed: part of a longer word is not a mention', $parse('@zzkatiex') === []);
    cc_check('an e-mail address is not a mention', $parse('write to office@zzpereira.org') === []);
    cc_check('picked and typed together count once',
        cc_same_ids($parse('<p>' . cc_chip($katie, 'Zzpereira, Zzkatie') . ' @zzkatie</p>'), [$katie]));
    cc_check('mentioning yourself notifies nobody', $parse('<p>' . cc_chip($author, 'Zzokafor, Daniel') . '</p>') === []);

    // ── Posting ─────────────────────────────────────────────
    echo "Posting\n";
    [$status, $comment, $to, $mail] = cc_request('POST', "/tickets/$ticket_id/comments",
        '<p>Hi ' . cc_chip($jasmine, 'Zzpena, Zzjasmine A') . '</p><ul><li><p>logo &lt; 1 inch</p></li><li><p>R&amp;D copy</p></li></ul>');
    $comment_id = (int) ($comment['id'] ?? 0);
    cc_check('the comment is stored with its mention', $status === 201 && cc_same_ids($comment['mentions'], [$jasmine]));
    cc_check('only the person picked is e-mailed', $to === ['zz_cc_jasmine@example.test']);
    cc_check('the plain-text e-mail reads naturally',
        $mail && strpos($mail['plain'], 'Hi @Zzpena, Zzjasmine A logo < 1 inch R&D copy') !== false);
    cc_check('the HTML e-mail escapes the excerpt once',
        $mail && strpos($mail['html'], 'logo &lt; 1 inch R&amp;D copy') !== false);
    [$status] = cc_request('POST', "/tickets/$ticket_id/comments", '<p>&nbsp;</p>');
    cc_check('a blank comment is refused', $status === 400);

    // ── Editing ─────────────────────────────────────────────
    echo "Editing\n";
    $stored = $comment['body'];
    [$status, $edited, $to] = cc_request('PUT', "/comments/$comment_id", $stored);
    cc_check('saving without changes keeps the text and e-mails nobody', $status === 200 && $edited['body'] === $stored && $to === []);
    [, $edited, $to] = cc_request('PUT', "/comments/$comment_id", $stored . '<p>' . cc_chip($katie, 'Zzpereira, Zzkatie') . '</p>');
    cc_check('adding someone e-mails only them',
        $to === ['zz_cc_katie@example.test'] && cc_same_ids($edited['mentions'], [$jasmine, $katie]));
    [, $edited, $to] = cc_request('PUT', "/comments/$comment_id", '<p>' . cc_chip($katie, 'Zzpereira, Zzkatie') . '</p>');
    cc_check('removing someone e-mails nobody and forgets the mention',
        $to === [] && cc_same_ids($edited['mentions'], [$katie]));
    $wpdb->delete($wpdb->prefix . 'rcmi_ticket_assignees', ['ticket_id' => $ticket_id, 'user_id' => $katie], ['%d', '%d']);
    [, $edited, $to] = cc_request('PUT', "/comments/$comment_id", '<p>' . cc_chip($katie, 'Zzpereira, Zzkatie') . ' updated</p>');
    cc_check('someone who has left the ticket stays mentioned, without a new e-mail',
        $to === [] && cc_same_ids($edited['mentions'], [$katie]));
    [$status] = cc_request('PUT', "/comments/$comment_id", '<p></p>');
    cc_check('a comment cannot be edited to blank', $status === 400);
} finally {
    if ($ticket_id) {
        $wpdb->delete($wpdb->prefix . 'rcmi_ticket_comments', ['ticket_id' => $ticket_id], ['%d']);
        $wpdb->delete($wpdb->prefix . 'rcmi_ticket_assignees', ['ticket_id' => $ticket_id], ['%d']);
        $wpdb->delete($wpdb->prefix . 'rcmi_tickets', ['id' => $ticket_id], ['%d']);
    }
    foreach ($users as $uid) {
        wp_delete_user($uid);
    }
    wp_set_current_user($saved_uid);
}

// ── Summary ────────────────────────────────────────────────

$errors = $GLOBALS['cc_errors'] ?? [];
if ($errors) {
    fwrite(STDERR, "\n" . count($errors) . " check(s) failed:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}
printf("\nComments check passed: %d assertions.%s", $GLOBALS['cc_pass'] ?? 0, "\n");
