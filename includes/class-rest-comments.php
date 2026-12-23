<?php
/**
 * REST API controller for ticket comments (ticket-plan.md §5 comment rows).
 *
 * Endpoints:
 *   GET    /tickets/{id}/comments            — threaded tree, pinned top-level first
 *   POST   /tickets/{id}/comments            — add comment or reply (parent_id, parses @mentions)
 *   PUT    /comments/{id}                    — edit body (owner or manage)
 *   DELETE /comments/{id}                    — delete (owner or manage, replies cascade)
 *   POST   /comments/{id}/pin                — toggle pinned (manage only)
 *   POST   /comments/{id}/reactions          — toggle emoji reaction (view cap)
 *   GET    /tickets/{id}/mentionable-users   — users with ticket access (view cap)
 */

if (!defined('ABSPATH')) {
    exit;
}

function rcmi_tickets_register_comment_routes() {
    $namespace = 'rcmi/v1';

    register_rest_route($namespace, '/tickets/(?P<ticket_id>\d+)/comments', [
        [
            'methods'             => 'GET',
            'callback'            => 'rcmi_tickets_handle_comment_list',
            'permission_callback' => 'rcmi_tickets_perm_comment_list',
            'args'                => [
                'ticket_id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
            ],
        ],
        [
            'methods'             => 'POST',
            'callback'            => 'rcmi_tickets_handle_comment_create',
            'permission_callback' => 'rcmi_tickets_perm_comment_create',
            'args'                => [
                'ticket_id'      => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
                'body'           => ['type' => 'string', 'sanitize_callback' => 'rcmi_tickets_sanitize_comment_body'],
                'parent_id'      => ['type' => 'integer', 'validate_callback' => function ($v) { return $v === 0 || rcmi_tickets_validate_int($v); }],
                'attachment_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
            ],
        ],
    ]);

    register_rest_route($namespace, '/comments/(?P<id>\d+)', [
        [
            'methods'             => 'PUT',
            'callback'            => 'rcmi_tickets_handle_comment_update',
            'permission_callback' => 'rcmi_tickets_perm_comment_modify',
            'args'                => [
                'id'   => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
                'body' => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'rcmi_tickets_sanitize_comment_body'],
            ],
        ],
        [
            'methods'             => 'DELETE',
            'callback'            => 'rcmi_tickets_handle_comment_delete',
            'permission_callback' => 'rcmi_tickets_perm_comment_modify',
            'args'                => [
                'id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
            ],
        ],
    ]);

    register_rest_route($namespace, '/comments/(?P<id>\d+)/pin', [
        [
            'methods'             => 'POST',
            'callback'            => 'rcmi_tickets_handle_comment_pin',
            'permission_callback' => 'rcmi_tickets_perm_comment_pin',
            'args'                => [
                'id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
            ],
        ],
    ]);

    register_rest_route($namespace, '/comments/(?P<id>\d+)/reactions', [
        [
            'methods'             => 'POST',
            'callback'            => 'rcmi_tickets_handle_comment_reaction',
            'permission_callback' => 'rcmi_tickets_perm_comment_react',
            'args'                => [
                'id'   => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
                'type' => ['type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field'],
            ],
        ],
    ]);

    register_rest_route($namespace, '/tickets/(?P<ticket_id>\d+)/mentionable-users', [
        [
            'methods'             => 'GET',
            'callback'            => 'rcmi_tickets_handle_mentionable_users',
            'permission_callback' => 'rcmi_tickets_perm_comment_list',
            'args'                => [
                'ticket_id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
            ],
        ],
    ]);
}
add_action('rest_api_init', 'rcmi_tickets_register_comment_routes');

// ── helpers ──────────────────────────────────────────────────────────

/**
 * Sanitize a comment body from the RichTextEditor: the same tags as the
 * other rich-text fields, plus the start number of an ordered list and the
 * span that marks a mention picked from the list.
 */
function rcmi_tickets_sanitize_comment_body($body) {
    if (!is_string($body)) {
        return '';
    }
    return wp_kses($body, [
        'p'      => [],
        'br'     => [],
        'strong' => [],
        'em'     => [],
        'b'      => [],
        'i'      => [],
        'a'      => ['href' => true, 'title' => true],
        'ul'     => [],
        'ol'     => ['start' => true],
        'li'     => [],
        'span'   => ['data-type' => true, 'data-id' => true],
    ]);
}

/**
 * A comment body as plain text. Line and block ends become newlines, so the
 * last word of one paragraph doesn't run into the first word of the next.
 */
function rcmi_tickets_comment_plain_text($body) {
    $text = preg_replace('#<br\s*/?>|</(?:p|li|ul|ol)>#i', "\n", (string) $body);
    $text = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(str_replace("\u{00A0}", ' ', $text));
}

/**
 * Load a comment row by ID.
 */
function rcmi_tickets_load_comment($id) {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}rcmi_ticket_comments WHERE id = %d",
        (int) $id
    ), ARRAY_A);
    if (!$row) {
        return null;
    }
    $row['id'] = (int) $row['id'];
    $row['ticket_id'] = (int) $row['ticket_id'];
    $row['user_id'] = (int) $row['user_id'];
    $row['parent_id'] = $row['parent_id'] !== null ? (int) $row['parent_id'] : null;
    $row['pinned'] = (int) $row['pinned'];
    $row['mentions'] = $row['mentions'] ? json_decode($row['mentions'], true) : [];
    return $row;
}

/**
 * Get the ticket_id for a comment (walks up parent chain if needed).
 */
function rcmi_tickets_comment_ticket_id($comment_id) {
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare(
        "SELECT ticket_id FROM {$wpdb->prefix}rcmi_ticket_comments WHERE id = %d",
        (int) $comment_id
    ));
}

/**
 * Format a comment for API response.
 */
function rcmi_tickets_format_comment($row) {
    global $wpdb;
    $user = get_userdata($row['user_id']);
    $comment_id = (int) $row['id'];

    // Comments posted by the shared "Guest Submitter" account should show
    // that specific ticket's real submitter name/email, not the generic
    // placeholder account (which is reused across every public ticket).
    $user_name = $user ? $user->display_name : '';
    $user_email = $user ? $user->user_email : '';
    $guest_user_id = rcmi_tickets_get_or_create_guest_user();
    if ((int) $row['user_id'] === $guest_user_id) {
        $ticket = rcmi_tickets_load_ticket($row['ticket_id']);
        if ($ticket) {
            if (!empty($ticket['submitter_name'])) {
                $user_name = $ticket['submitter_name'];
            }
            if (!empty($ticket['submitter_email'])) {
                $user_email = $ticket['submitter_email'];
            }
        }
    }

    // Include comment attachments
    $att_rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id, original_name, mime_type, size FROM {$wpdb->prefix}rcmi_ticket_attachments
         WHERE comment_id = %d ORDER BY id",
        $comment_id
    ), ARRAY_A);
    $attachments = array_map(function ($a) {
        return [
            'id'            => (int) $a['id'],
            'original_name' => $a['original_name'],
            'mime_type'     => $a['mime_type'],
            'size'          => (int) $a['size'],
        ];
    }, $att_rows);

    return [
        'id'          => $comment_id,
        'ticket_id'   => (int) $row['ticket_id'],
        'user_id'     => (int) $row['user_id'],
        'user_name'   => $user_name,
        'user_email'  => $user_email,
        'body'        => $row['body'],
        'parent_id'   => $row['parent_id'],
        'pinned'      => (bool) $row['pinned'],
        'mentions'    => is_array($row['mentions']) ? $row['mentions'] : [],
        'reactions'   => rcmi_tickets_get_comment_reactions($comment_id),
        'attachments' => $attachments,
        'replies'     => [],
        'created_at'  => $row['created_at'],
        'updated_at'  => $row['updated_at'],
    ];
}

/**
 * Recursively fetch and assemble a comment tree.
 * Top-level comments are sorted: pinned first, then by created_at.
 * Replies are sorted by created_at only.
 *
 * @param int $ticket_id
 * @param int|null $parent_id null for top-level
 * @return array
 */
function rcmi_tickets_fetch_comment_tree($ticket_id, $parent_id = null) {
    global $wpdb;

    if ($parent_id === null) {
        // Top-level: pinned first, then chronological
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}rcmi_ticket_comments
             WHERE ticket_id = %d AND parent_id IS NULL
             ORDER BY pinned DESC, created_at ASC",
            (int) $ticket_id
        ), ARRAY_A);
    } else {
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}rcmi_ticket_comments
             WHERE ticket_id = %d AND parent_id = %d
             ORDER BY created_at ASC",
            (int) $ticket_id, (int) $parent_id
        ), ARRAY_A);
    }

    $tree = [];
    foreach ($rows as $row) {
        $row['id'] = (int) $row['id'];
        $row['ticket_id'] = (int) $row['ticket_id'];
        $row['user_id'] = (int) $row['user_id'];
        $row['parent_id'] = $row['parent_id'] !== null ? (int) $row['parent_id'] : null;
        $row['pinned'] = (int) $row['pinned'];
        $row['mentions'] = $row['mentions'] ? json_decode($row['mentions'], true) : [];
        $formatted = rcmi_tickets_format_comment($row);
        $formatted['replies'] = rcmi_tickets_fetch_comment_tree($ticket_id, $row['id']);
        $tree[] = $formatted;
    }

    return $tree;
}

/**
 * Recursively delete a comment and all its replies (plus reactions/attachments).
 */
function rcmi_tickets_delete_comment_recursive($comment_id) {
    global $wpdb;
    $comment_id = (int) $comment_id;

    // Find replies
    $replies = $wpdb->get_col($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}rcmi_ticket_comments WHERE parent_id = %d",
        $comment_id
    ));
    foreach ($replies as $reply_id) {
        rcmi_tickets_delete_comment_recursive((int) $reply_id);
    }

    // Delete reactions
    $wpdb->delete($wpdb->prefix . 'rcmi_ticket_comment_reactions', ['comment_id' => $comment_id], ['%d']);

    // Delete comment attachments: remove files from disk first, then DB rows
    $attachments = $wpdb->get_results($wpdb->prepare(
        "SELECT id, ticket_id, file_path FROM {$wpdb->prefix}rcmi_ticket_attachments WHERE comment_id = %d",
        $comment_id
    ), ARRAY_A);
    foreach ($attachments as $att) {
        $ticket_id = $att['ticket_id'] ?: 0;
        $full_path = trailingslashit(WP_CONTENT_DIR) . 'uploads/rcmi-tickets/' . $ticket_id . '/' . $att['file_path'];
        if (file_exists($full_path)) {
            @unlink($full_path);
        }
    }
    $wpdb->delete($wpdb->prefix . 'rcmi_ticket_attachments', ['comment_id' => $comment_id], ['%d']);

    // Delete the comment itself
    $wpdb->delete($wpdb->prefix . 'rcmi_ticket_comments', ['id' => $comment_id], ['%d']);
}

// ── mention helpers ──────────────────────────────────────────────────

/**
 * Get user IDs that can be @mentioned on a ticket (§4): requestor + assignees + managers.
 *
 * @param array $ticket Ticket row (must have author_id and assignee_ids).
 * @return int[]
 */
function rcmi_tickets_get_mentionable_user_ids(array $ticket) {
    $ids = [(int) $ticket['author_id']];
    $ids = array_merge($ids, (array) ($ticket['assignee_ids'] ?? []));
    $ids = array_merge($ids, rcmi_tickets_get_manage_user_ids());
    return array_values(array_unique(array_filter(array_map('intval', $ids))));
}

/**
 * Build a lookup map of name variants (lowercased) → user ID for a set of users.
 * Variants: display_name, user_login, first_name, last_name, "first last", "last first".
 * A variant shared by two people maps to 0: "@Pena" must not pick one of two Penas.
 *
 * @param int[] $user_ids
 * @param array|null $ticket Optional ticket row. When the shared "Guest Submitter"
 *                           account is in $user_ids and the ticket has its own
 *                           submitter_name, that ticket's real submitter name is
 *                           used instead of the generic account name — this keeps
 *                           mentions scoped to the actual submitter of THIS ticket
 *                           rather than every external submitter system-wide.
 * @return array Map of lowercase name string => user ID (0 = ambiguous).
 */
function rcmi_tickets_build_mention_lookup(array $user_ids, $ticket = null) {
    $lookup = [];
    $add = function ($name, $uid) use (&$lookup) {
        $key = rcmi_tickets_mention_name_key($name);
        if ($key !== '') {
            $lookup[$key] = isset($lookup[$key]) && $lookup[$key] !== $uid ? 0 : $uid;
        }
    };
    $guest_user_id = rcmi_tickets_get_or_create_guest_user();

    foreach ($user_ids as $uid) {
        $uid = (int) $uid;

        // Shared guest account: only mentionable via THIS ticket's own
        // submitter name (not the generic "Guest Submitter" account name).
        if ($uid === $guest_user_id) {
            $submitter_name = $ticket['submitter_name'] ?? '';
            if ($submitter_name === '') {
                continue;
            }
            $words = preg_split('/\s+/', trim($submitter_name));
            $variants = [$submitter_name];
            if (count($words) >= 2) {
                $variants[] = implode(' ', $words); // full name, already added but kept for clarity
            }
            foreach ($variants as $v) {
                $add($v, $uid);
            }
            continue;
        }

        $user = get_userdata($uid);
        if (!$user) {
            continue;
        }
        $first = get_user_meta($uid, 'first_name', true);
        $last  = get_user_meta($uid, 'last_name', true);

        $variants = [
            $user->display_name,
            $user->user_login,
            $first,
            $last,
        ];
        if ($first && $last) {
            $variants[] = $first . ' ' . $last;
            $variants[] = $last . ' ' . $first;
        }

        foreach ($variants as $v) {
            $add($v, $uid);
        }
    }
    return $lookup;
}

/** Names are compared lowercased, with runs of whitespace collapsed. */
function rcmi_tickets_mention_name_key($name) {
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $name)));
}

/**
 * Find who a comment mentions, limited to the mentionable-user set for a
 * ticket. Returns an array of mentioned user IDs.
 *
 * Mentions picked from the list carry the user's ID in the markup, so they
 * can't be mistaken for someone with a similar name. Names typed by hand
 * ("@jasmine", "@Pena, Jasmine A") are matched against the lookup, longest
 * name first.
 *
 * @param string   $body             Sanitized comment body.
 * @param array    $ticket           Ticket row for mention validation.
 * @param int      $commenter        Optional explicit commenter ID (defaults to current user;
 *                                   needed for public/guest comment creation where there is
 *                                   no logged-in user).
 * @param int[]|null $allowed_user_ids Optional explicit user IDs allowed to be mentioned.
 *                                   Defaults to ticket requestor + assignees + managers.
 * @return int[] Validated mentioned user IDs.
 */
function rcmi_tickets_parse_mentions($body, array $ticket, $commenter = null, $allowed_user_ids = null) {
    $mentionable_ids = $allowed_user_ids !== null
        ? array_values(array_unique(array_filter(array_map('intval', (array) $allowed_user_ids))))
        : rcmi_tickets_get_mentionable_user_ids($ticket);
    $mentioned = [];

    // 1. Picked from the list. Removed as they're found, so the name inside
    //    isn't matched a second time below.
    $typed = preg_replace_callback('#<span\b([^>]*)>.*?</span>#is', function ($m) use (&$mentioned, $mentionable_ids) {
        if (preg_match('/\bdata-type=["\']mention["\']/', $m[1])
            && preg_match('/\bdata-id=["\'](\d+)["\']/', $m[1], $id)
            && in_array((int) $id[1], $mentionable_ids, true)) {
            $mentioned[] = (int) $id[1];
            return ' ';
        }
        return $m[0];
    }, (string) $body);

    // 2. Typed by hand. The "@" must not follow a letter, digit or another
    //    "@", which leaves e-mail addresses alone.
    $lookup = rcmi_tickets_build_mention_lookup($mentionable_ids, $ticket);
    if ($lookup) {
        $names = array_map('strval', array_keys($lookup)); // all-digit logins come back as ints
        usort($names, function ($a, $b) {
            return strlen($b) <=> strlen($a);
        });
        $alternatives = implode('|', array_map(function ($name) {
            return str_replace(' ', '\s+', preg_quote($name, '/'));
        }, $names));
        if (preg_match_all('/(?<![\w@])@(' . $alternatives . ')(?!\w)/iu', rcmi_tickets_comment_plain_text($typed), $matches)) {
            foreach ($matches[1] as $name) {
                $mentioned[] = $lookup[rcmi_tickets_mention_name_key($name)] ?? 0;
            }
        }
    }

    // Drop ambiguous names (0) and the commenter (self-mention is pointless)
    $commenter = $commenter !== null ? (int) $commenter : get_current_user_id();
    return array_values(array_diff(array_unique($mentioned), [0, $commenter]));
}

// ── reaction helpers ─────────────────────────────────────────────────

/**
 * Get reactions for a comment, grouped by type.
 *
 * @param int $comment_id
 * @return array Map of type => ['count' => int, 'user_ids' => int[]]
 */
function rcmi_tickets_get_comment_reactions($comment_id) {
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT type, user_id FROM {$wpdb->prefix}rcmi_ticket_comment_reactions WHERE comment_id = %d",
        (int) $comment_id
    ), ARRAY_A);

    $reactions = [];
    foreach ($rows as $r) {
        $type = $r['type'];
        if (!isset($reactions[$type])) {
            $reactions[$type] = ['count' => 0, 'user_ids' => []];
        }
        $reactions[$type]['count']++;
        $reactions[$type]['user_ids'][] = (int) $r['user_id'];
    }
    return $reactions;
}

/**
 * Toggle a reaction: one reaction per user per comment.
 * - If user already reacted with the same type, remove it (toggle off).
 * - If user reacted with a different type, replace it with the new type.
 * - If user has no reaction, add it.
 *
 * @param int    $comment_id
 * @param int    $user_id
 * @param string $type Emoji/reaction type (max 10 chars).
 * @return array Updated reactions map.
 */
function rcmi_tickets_toggle_reaction($comment_id, $user_id, $type) {
    global $wpdb;
    $comment_id = (int) $comment_id;
    $user_id = (int) $user_id;
    $type = substr(sanitize_text_field($type), 0, 10);

    if ($type === '') {
        return rcmi_tickets_get_comment_reactions($comment_id);
    }

    // Check if user already has any reaction on this comment
    $existing_type = $wpdb->get_var($wpdb->prepare(
        "SELECT type FROM {$wpdb->prefix}rcmi_ticket_comment_reactions
         WHERE comment_id = %d AND user_id = %d",
        $comment_id, $user_id
    ));

    if ($existing_type !== null) {
        if ($existing_type === $type) {
            // Same type → toggle off (remove)
            $wpdb->delete($wpdb->prefix . 'rcmi_ticket_comment_reactions', [
                'comment_id' => $comment_id,
                'user_id'    => $user_id,
            ], ['%d', '%d']);
        } else {
            // Different type → replace with new type
            $wpdb->update(
                $wpdb->prefix . 'rcmi_ticket_comment_reactions',
                ['type' => $type],
                ['comment_id' => $comment_id, 'user_id' => $user_id],
                ['%s'],
                ['%d', '%d']
            );
        }
    } else {
        // No existing reaction → add new
        $wpdb->insert($wpdb->prefix . 'rcmi_ticket_comment_reactions', [
            'comment_id' => $comment_id,
            'user_id'    => $user_id,
            'type'       => $type,
        ], ['%d', '%d', '%s']);
    }

    return rcmi_tickets_get_comment_reactions($comment_id);
}

// ── permission callbacks ─────────────────────────────────────────────

function rcmi_tickets_perm_comment_list($request) {
    $ticket = rcmi_tickets_load_ticket($request['ticket_id']);
    if (!$ticket) {
        return new WP_Error('rcmi_tickets_not_found', 'Ticket not found.', ['status' => 404]);
    }
    return rcmi_tickets_can(get_current_user_id(), 'view', $ticket);
}

function rcmi_tickets_perm_comment_create($request) {
    $ticket = rcmi_tickets_load_ticket($request['ticket_id']);
    if (!$ticket) {
        return new WP_Error('rcmi_tickets_not_found', 'Ticket not found.', ['status' => 404]);
    }
    return rcmi_tickets_can(get_current_user_id(), 'comment', $ticket);
}

function rcmi_tickets_perm_comment_modify($request) {
    $comment = rcmi_tickets_load_comment($request['id']);
    if (!$comment) {
        return new WP_Error('rcmi_tickets_comment_not_found', 'Comment not found.', ['status' => 404]);
    }
    $user_id = get_current_user_id();
    // Owner can modify their own comment; managers can modify any
    if ($comment['user_id'] === $user_id) {
        return true;
    }
    return rcmi_tickets_can($user_id, 'manage');
}

function rcmi_tickets_perm_comment_pin($request) {
    $comment = rcmi_tickets_load_comment($request['id']);
    if (!$comment) {
        return new WP_Error('rcmi_tickets_comment_not_found', 'Comment not found.', ['status' => 404]);
    }
    return rcmi_tickets_can(get_current_user_id(), 'pin');
}

// ── handlers ─────────────────────────────────────────────────────────

function rcmi_tickets_handle_comment_list($request) {
    $ticket_id = (int) $request['ticket_id'];
    $tree = rcmi_tickets_fetch_comment_tree($ticket_id, null);
    return new WP_REST_Response(['items' => $tree], 200);
}

function rcmi_tickets_handle_comment_create($request) {
    global $wpdb;
    $ticket_id = (int) $request['ticket_id'];
    $body = $request['body'] ?? '';
    $parent_id = isset($request['parent_id']) && $request['parent_id'] ? (int) $request['parent_id'] : null;
    $now = current_time('mysql');

    // Body can be empty only if there are attachments (but attachments are Task 8;
    // for now, require body to be non-empty)
    if (rcmi_tickets_comment_plain_text($body) === '' && empty($request['attachment_ids'])) {
        return new WP_Error('rcmi_tickets_comment_empty', 'Comment body cannot be empty.', ['status' => 400]);
    }

    // Validate parent_id belongs to the same ticket
    if ($parent_id !== null) {
        $parent = rcmi_tickets_load_comment($parent_id);
        if (!$parent) {
            return new WP_Error('rcmi_tickets_parent_not_found', 'Parent comment not found.', ['status' => 404]);
        }
        if ($parent['ticket_id'] !== $ticket_id) {
            return new WP_Error('rcmi_tickets_parent_mismatch', 'Parent comment belongs to a different ticket.', ['status' => 400]);
        }
    }

    // Parse @mentions and validate against users with ticket access (§5)
    $ticket = rcmi_tickets_load_ticket($ticket_id);
    $mentioned_ids = rcmi_tickets_parse_mentions($body, $ticket);
    $mentions_json = json_encode($mentioned_ids);

    $wpdb->insert($wpdb->prefix . 'rcmi_ticket_comments', [
        'ticket_id' => $ticket_id,
        'user_id'   => get_current_user_id(),
        'body'      => $body,
        'parent_id' => $parent_id,
        'pinned'    => 0,
        'mentions'  => $mentions_json,
        'created_at' => $now,
        'updated_at' => $now,
    ], ['%d', '%d', '%s', $parent_id === null ? null : '%d', '%d', '%s', '%s', '%s']);

    $comment_id = (int) $wpdb->insert_id;
    if (!$comment_id) {
        return new WP_Error('rcmi_tickets_comment_create_failed', 'Failed to create comment.', ['status' => 500]);
    }

    // Fire mention action for email notifications (Task 9 hooks here)
    if (!empty($mentioned_ids)) {
        do_action('rcmi_ticket_mention', $comment_id, $ticket_id, get_current_user_id(), $mentioned_ids);
    }

    // Link attachment_ids to this comment (attachments are uploaded separately in Task 8)
    if (!empty($request['attachment_ids'])) {
        global $wpdb;
        foreach (array_filter(array_map('intval', (array) $request['attachment_ids'])) as $att_id) {
            $wpdb->update($wpdb->prefix . 'rcmi_ticket_attachments', [
                'comment_id' => $comment_id,
                'ticket_id'  => $ticket_id,
            ], ['id' => $att_id], ['%d', '%d'], ['%d']);
        }
    }

    $row = rcmi_tickets_load_comment($comment_id);
    $formatted = rcmi_tickets_format_comment($row);
    $formatted['replies'] = [];
    return new WP_REST_Response($formatted, 201);
}

function rcmi_tickets_handle_comment_update($request) {
    global $wpdb;
    $comment_id = (int) $request['id'];
    $body = $request['body'];

    if (rcmi_tickets_comment_plain_text($body) === '') {
        return new WP_Error('rcmi_tickets_comment_empty', 'Comment body cannot be empty.', ['status' => 400]);
    }

    $comment = rcmi_tickets_load_comment($comment_id);
    $ticket = rcmi_tickets_load_ticket($comment['ticket_id']);
    if (!$ticket) {
        return new WP_Error('rcmi_tickets_not_found', 'Ticket not found.', ['status' => 404]);
    }

    // Re-read the mentions, since the thread highlights whoever is recorded.
    // Anyone already mentioned stays valid even if they've left the ticket.
    $previous_ids = (array) $comment['mentions'];
    $mentioned_ids = rcmi_tickets_parse_mentions(
        $body,
        $ticket,
        $comment['user_id'],
        array_merge(rcmi_tickets_get_mentionable_user_ids($ticket), $previous_ids)
    );

    $wpdb->update($wpdb->prefix . 'rcmi_ticket_comments', [
        'body'       => $body,
        'mentions'   => json_encode($mentioned_ids),
        'updated_at' => current_time('mysql'),
    ], ['id' => $comment_id], ['%s', '%s', '%s'], ['%d']);

    // Notify only people this edit adds — never everyone again.
    $added_ids = array_values(array_diff($mentioned_ids, $previous_ids, [get_current_user_id()]));
    if ($added_ids) {
        do_action('rcmi_ticket_mention', $comment_id, $comment['ticket_id'], get_current_user_id(), $added_ids);
    }

    $row = rcmi_tickets_load_comment($comment_id);
    $formatted = rcmi_tickets_format_comment($row);
    $formatted['replies'] = rcmi_tickets_fetch_comment_tree($row['ticket_id'], $comment_id);
    return new WP_REST_Response($formatted, 200);
}

function rcmi_tickets_handle_comment_delete($request) {
    $comment_id = (int) $request['id'];
    rcmi_tickets_delete_comment_recursive($comment_id);
    return new WP_REST_Response(['deleted' => true, 'id' => $comment_id], 200);
}

function rcmi_tickets_handle_comment_pin($request) {
    global $wpdb;
    $comment_id = (int) $request['id'];
    $comment = rcmi_tickets_load_comment($comment_id);

    // Toggle pinned
    $new_pinned = $comment['pinned'] ? 0 : 1;
    $wpdb->update($wpdb->prefix . 'rcmi_ticket_comments', [
        'pinned' => $new_pinned,
    ], ['id' => $comment_id], ['%d'], ['%d']);

    $row = rcmi_tickets_load_comment($comment_id);
    return new WP_REST_Response([
        'id'     => (int) $row['id'],
        'pinned' => (bool) $row['pinned'],
    ], 200);
}

// ── reaction permission + handler ───────────────────────────────────

function rcmi_tickets_perm_comment_react($request) {
    $comment = rcmi_tickets_load_comment($request['id']);
    if (!$comment) {
        return new WP_Error('rcmi_tickets_comment_not_found', 'Comment not found.', ['status' => 404]);
    }
    $ticket = rcmi_tickets_load_ticket($comment['ticket_id']);
    if (!$ticket) {
        return new WP_Error('rcmi_tickets_not_found', 'Ticket not found.', ['status' => 404]);
    }
    return rcmi_tickets_can(get_current_user_id(), 'react', $ticket);
}

function rcmi_tickets_handle_comment_reaction($request) {
    $comment_id = (int) $request['id'];
    $user_id = get_current_user_id();
    $type = $request['type'];

    $reactions = rcmi_tickets_toggle_reaction($comment_id, $user_id, $type);

    return new WP_REST_Response([
        'comment_id' => $comment_id,
        'reactions'  => $reactions,
    ], 200);
}

// ── mentionable-users handler ────────────────────────────────────────

function rcmi_tickets_handle_mentionable_users($request) {
    $ticket = rcmi_tickets_load_ticket($request['ticket_id']);
    if (!$ticket) {
        return new WP_Error('rcmi_tickets_not_found', 'Ticket not found.', ['status' => 404]);
    }

    $guest_user_id = rcmi_tickets_get_or_create_guest_user();
    $user_ids = rcmi_tickets_get_mentionable_user_ids($ticket);
    $users = [];
    foreach ($user_ids as $uid) {
        $uid = (int) $uid;

        // Shared guest account: show THIS ticket's own submitter name/email
        // instead of the generic "Guest Submitter" account, and only if we
        // actually have a submitter name recorded for this ticket.
        if ($uid === $guest_user_id) {
            $submitter_name = $ticket['submitter_name'] ?? '';
            if ($submitter_name === '') {
                continue;
            }
            $users[] = [
                'id'           => $uid,
                'display_name' => $submitter_name,
                'user_login'   => 'submitter',
                'first_name'   => '',
                'last_name'    => '',
                'is_submitter' => true,
            ];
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
