<?php
/**
 * Comment regression checks: rich text, @mentions, who gets notified, and
 * which files a comment may carry.
 * Run under WP-CLI:
 *   php wp-cli.phar eval-file wp-content/plugins/rcmi-tickets/tests/check-comments.php
 *
 * Covers the comment-body allowlist, plain-text conversion, mentions picked
 * by ID versus typed by name ("Last, First M" names, two people sharing a
 * last name, e-mail addresses, people not on the ticket), create/edit through
 * REST — an edit notifies only the people it adds — and attachments: only the
 * author's own unposted uploads to that ticket, removable by the guest who
 * uploaded them. Fixture users, rows and files are removed in finally; nothing
 * is really mailed (preview dry-run).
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

function cc_ticket($author, $title) {
    global $wpdb;
    $now = current_time('mysql');
    $wpdb->insert($wpdb->prefix . 'rcmi_tickets', [
        'author_id' => $author, 'title' => $title,
        'status' => 'In Progress', 'created_at' => $now, 'updated_at' => $now,
    ]);
    return $GLOBALS['cc_tickets'][] = (int) $wpdb->insert_id;
}

// A stored upload, as the upload endpoints leave it. Returns its row.
function cc_file($ticket_id, $uploader, $comment_id = null) {
    global $wpdb;
    $name = rcmi_tickets_random_filename('proof.txt');
    $path = trailingslashit(rcmi_tickets_upload_dir($ticket_id)['path']) . $name;
    file_put_contents($path, 'proof');
    $GLOBALS['cc_files'][] = $path;
    $wpdb->insert($wpdb->prefix . 'rcmi_ticket_attachments', [
        'ticket_id' => $ticket_id, 'comment_id' => $comment_id, 'uploader_id' => $uploader,
        'file_path' => $name, 'original_name' => 'proof.txt', 'mime_type' => 'text/plain', 'size' => 5,
    ]);
    return rcmi_tickets_load_attachment($wpdb->insert_id);
}

// Still where it was: same row, and the file opens.
function cc_untouched($file) {
    return rcmi_tickets_load_attachment($file['id']) === $file && is_file(rcmi_tickets_attachment_path($file));
}

// A guest removing an upload; returns the HTTP status.
function cc_guest_delete($ticket_id, $file, $token, $delete_token) {
    $request = new WP_REST_Request('DELETE', "/rcmi/v1/public/attachments/$ticket_id/{$file['id']}");
    $request->set_query_params(['token' => $token, 'delete_token' => $delete_token]);
    return rest_do_request($request)->get_status();
}

// Send a REST request; returns [status, data, sorted recipients, first email].
function cc_request($method, $path, $body, $extra = []) {
    $response = null;
    $mails = rcmi_tickets_email_preview_collect(function () use ($method, $path, $body, $extra, &$response) {
        $request = new WP_REST_Request($method, '/rcmi/v1' . $path);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode(['body' => $body] + $extra));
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
$GLOBALS['cc_tickets'] = [];
$GLOBALS['cc_files'] = [];

try {
    // Two people share a last name; "Zz" keeps them clear of real accounts.
    $users['author']  = cc_user('zz_cc_author', 'Daniel', 'Zzokafor', 'Zzokafor, Daniel');
    $users['lucia'] = cc_user('zz_cc_lucia', 'Zzlucia', 'Zzreyes', 'Zzreyes, Zzlucia A');
    $users['carlos']  = cc_user('zz_cc_carlos', 'Zzcarlos', 'Zzreyes', 'Zzreyes, Zzcarlos R');
    $users['katie']   = cc_user('zz_cc_katie', 'Zzkatie', 'Zzpereira', 'Zzpereira, Zzkatie');
    $users['outside'] = cc_user('zz_cc_outside', 'Zzlee', 'Zztran', 'Zztran, Zzlee');
    ['author' => $author, 'lucia' => $lucia, 'carlos' => $carlos, 'katie' => $katie, 'outside' => $outside] = $users;

    $ticket_id = cc_ticket($author, 'Comment check ticket');
    foreach ([$lucia, $carlos, $katie] as $uid) {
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
    $colored = '<p><span data-color="red">r</span> <span data-color="blue">b</span></p>';
    cc_check('blue and red text are kept, other colors and styles are not',
        rcmi_tickets_sanitize_comment_body($colored) === $colored
        && rcmi_tickets_sanitize_comment_body('<p><span data-color="green" style="color:green" class="x">g</span></p>') === '<p><span>g</span></p>');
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
        cc_same_ids($parse('<p>' . cc_chip($lucia, 'Zzreyes, Zzlucia A') . '</p>'), [$lucia])
        && cc_same_ids($parse('<p>' . cc_chip($carlos, 'Zzreyes, Zzcarlos R') . '</p>'), [$carlos]));
    cc_check('picked: the ID decides inside colored text too',
        cc_same_ids($parse('<p><span data-color="red">ask ' . cc_chip($lucia, 'Zzreyes') . ' or ' . cc_chip($katie, 'Zzpereira') . ' today</span></p>'), [$lucia, $katie]));
    cc_check('picked: someone who is not on the ticket is ignored',
        $parse('<p>' . cc_chip($outside, 'Zztran, Zzlee') . '</p>') === []);
    cc_check('typed: a full "Last, First M" name finds the right person',
        cc_same_ids($parse('@Zzreyes, Zzlucia A  @Zzpereira, Zzkatie '), [$lucia, $katie]));
    cc_check('typed: name at the end of a sentence, any case, either order',
        cc_same_ids($parse('Thanks @ZZREYES, zzcarlos r.'), [$carlos])
        && cc_same_ids($parse('(cc @Zzkatie Zzpereira)'), [$katie]));
    cc_check('typed: first name or login is enough when it is unique',
        cc_same_ids($parse('cc @zzlucia and @zz_cc_katie'), [$lucia, $katie]));
    cc_check('typed: a last name two people share notifies neither', $parse('ask @Zzreyes please') === []);
    cc_check('typed: part of a longer word is not a mention', $parse('@zzkatiex') === []);
    cc_check('an e-mail address is not a mention', $parse('write to office@zzpereira.org') === []);
    cc_check('picked and typed together count once',
        cc_same_ids($parse('<p>' . cc_chip($katie, 'Zzpereira, Zzkatie') . ' @zzkatie</p>'), [$katie]));
    cc_check('mentioning yourself notifies nobody', $parse('<p>' . cc_chip($author, 'Zzokafor, Daniel') . '</p>') === []);

    // ── Posting ─────────────────────────────────────────────
    echo "Posting\n";
    [$status, $comment, $to, $mail] = cc_request('POST', "/tickets/$ticket_id/comments",
        '<p>Hi ' . cc_chip($lucia, 'Zzreyes, Zzlucia A') . '</p><ul><li><p>logo &lt; 1 inch</p></li><li><p>R&amp;D copy</p></li></ul>');
    $comment_id = (int) ($comment['id'] ?? 0);
    cc_check('the comment is stored with its mention', $status === 201 && cc_same_ids($comment['mentions'], [$lucia]));
    cc_check('only the person picked is e-mailed', $to === ['zz_cc_lucia@example.test']);
    cc_check('the plain-text e-mail reads naturally',
        $mail && strpos($mail['plain'], 'Hi @Zzreyes, Zzlucia A logo < 1 inch R&D copy') !== false);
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
        $to === ['zz_cc_katie@example.test'] && cc_same_ids($edited['mentions'], [$lucia, $katie]));
    [, $edited, $to] = cc_request('PUT', "/comments/$comment_id", '<p>' . cc_chip($katie, 'Zzpereira, Zzkatie') . '</p>');
    cc_check('removing someone e-mails nobody and forgets the mention',
        $to === [] && cc_same_ids($edited['mentions'], [$katie]));
    $wpdb->delete($wpdb->prefix . 'rcmi_ticket_assignees', ['ticket_id' => $ticket_id, 'user_id' => $katie], ['%d', '%d']);
    [, $edited, $to] = cc_request('PUT', "/comments/$comment_id", '<p>' . cc_chip($katie, 'Zzpereira, Zzkatie') . ' updated</p>');
    cc_check('someone who has left the ticket stays mentioned, without a new e-mail',
        $to === [] && cc_same_ids($edited['mentions'], [$katie]));
    [$status] = cc_request('PUT', "/comments/$comment_id", '<p></p>');
    cc_check('a comment cannot be edited to blank', $status === 400);

    // ── Files ───────────────────────────────────────────────
    echo "Files\n";
    $guest = rcmi_tickets_get_or_create_guest_user();
    $other_ticket = cc_ticket($lucia, 'Comment check: someone else\'s ticket');
    $guest_ticket = cc_ticket($guest, 'Comment check: guest ticket');
    $token = rcmi_tickets_create_view_token($guest_ticket);
    foreach ([
        'signed in' => ["/tickets/$ticket_id/comments", $ticket_id, $author, []],
        'guest'     => ["/public/tickets/$guest_ticket/comments", $guest_ticket, $guest, ['token' => $token]],
    ] as $who => [$path, $on, $uid, $auth]) {
        wp_set_current_user($uid === $guest ? 0 : $uid);
        $mine = cc_file($on, $uid);
        [$status, $posted] = cc_request('POST', $path, '', $auth + ['attachment_ids' => [$mine['id']]]);
        cc_check("$who: your own upload posts, even without text",
            $status === 201 && array_column($posted['attachments'], 'id') === [$mine['id']]);

        $foreign = [
            'on another ticket'            => cc_file($other_ticket, $lucia),
            'you added to another ticket'  => cc_file($other_ticket, $uid),
            'uploaded by someone else'     => cc_file($on, $lucia),
            'already on a comment'         => rcmi_tickets_load_attachment($mine['id']),
        ];
        $ids = array_column($foreign, 'id');
        [$status, $posted] = cc_request('POST', $path, '<p>hi</p>', $auth + ['attachment_ids' => $ids]);
        foreach ($foreign as $label => $file) {
            cc_check("$who: a file $label stays where it is", cc_untouched($file));
        }
        cc_check("$who: the comment still posts, without those files", $status === 201 && $posted['attachments'] === []);
        [$status] = cc_request('POST', $path, '', $auth + ['attachment_ids' => $ids]);
        cc_check("$who: those files alone don't make a comment", $status === 400);
    }

    echo "Guest removing an upload\n";
    $delete_token = function ($file) {
        return rcmi_tickets_attachment_delete_token($file['file_path']);
    };
    $upload = cc_file($guest_ticket, $guest);
    $request_file = cc_file($guest_ticket, $guest);
    cc_check('the view link alone is not enough',
        cc_guest_delete($guest_ticket, $request_file, $token, '') === 403
        && cc_guest_delete($guest_ticket, $request_file, $token, $token) === 403
        && cc_untouched($request_file));
    cc_check('one file\'s delete token does not remove another',
        cc_guest_delete($guest_ticket, $request_file, $token, $delete_token($upload)) === 403 && cc_untouched($request_file));
    cc_check('a bad view link is refused',
        cc_guest_delete($guest_ticket, $upload, 'nope', $delete_token($upload)) === 403 && cc_untouched($upload));
    $elsewhere = cc_file($other_ticket, $guest);
    cc_check('a file on another ticket is out of reach',
        cc_guest_delete($guest_ticket, $elsewhere, $token, $delete_token($elsewhere)) === 404 && cc_untouched($elsewhere));
    $on_comment = cc_file($guest_ticket, $guest, $posted['id'] ?? 1);
    cc_check('a posted file stays',
        cc_guest_delete($guest_ticket, $on_comment, $token, $delete_token($on_comment)) === 409 && cc_untouched($on_comment));
    cc_check('the uploader can remove an unposted file, from disk too',
        cc_guest_delete($guest_ticket, $upload, $token, $delete_token($upload)) === 200
        && !rcmi_tickets_load_attachment($upload['id']) && !file_exists(rcmi_tickets_attachment_path($upload)));
    cc_check('removing it again reports it gone', cc_guest_delete($guest_ticket, $upload, $token, $delete_token($upload)) === 404);
} finally {
    foreach ($GLOBALS['cc_files'] as $path) {
        @unlink($path);
        @rmdir(dirname($path));
    }
    foreach ($GLOBALS['cc_tickets'] as $id) {
        foreach (['rcmi_ticket_attachments', 'rcmi_ticket_comments', 'rcmi_ticket_assignees'] as $table) {
            $wpdb->delete($wpdb->prefix . $table, ['ticket_id' => $id], ['%d']);
        }
        $wpdb->delete($wpdb->prefix . 'rcmi_tickets', ['id' => $id], ['%d']);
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
