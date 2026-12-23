<?php
/**
 * Email notifications for RCMI Tickets (ticket-plan.md §7).
 *
 * Hooks:
 * - rcmi_ticket_created($ticket_id, $author_id, $assignee_ids)
 * - rcmi_ticket_status_changed($ticket_id, $new_status, $old_status, $message)
 * - rcmi_ticket_mention($comment_id, $ticket_id, $from_user_id, $mentioned_ids)
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('rcmi_ticket_status_changed', 'rcmi_tickets_email_status_changed', 10, 4);
add_action('rcmi_ticket_mention', 'rcmi_tickets_email_mentions', 10, 4);
add_action('rcmi_ticket_approval_step', 'rcmi_tickets_email_approval_step', 10, 3);
add_action('rcmi_ticket_approval_rejected', 'rcmi_tickets_email_approval_rejected', 10, 3);
add_action('rcmi_ticket_created', 'rcmi_tickets_email_submitter_receipt', 10, 3);
add_action('rcmi_ticket_due_date_changed', 'rcmi_tickets_email_due_date_changed', 10, 3);
add_action('rcmi_ticket_assignees_changed', 'rcmi_tickets_email_assignees_changed', 10, 3);

/**
 * Build the canonical frontend URL for a ticket.
 */
function rcmi_tickets_email_ticket_url($ticket_id) {
    $base = function_exists('rcmi_tickets_get_app_url')
        ? rcmi_tickets_get_app_url()
        : home_url('/');

    return add_query_arg([], untrailingslashit($base)) . '#/ticket/' . (int) $ticket_id;
}

/**
 * Send an HTML + plain-text multipart email through wp_mail().
 *
 * @param string|string[] $to
 * @param string          $subject
 * @param string          $html
 * @param string          $plain
 * @return bool
 */
function rcmi_tickets_send_email($to, $subject, $html, $plain = '') {
    // Every ticket email shares one UH-branded layout. Applied here (not
    // per template) so all notifications — and the dry-run previews on
    // Settings → Automated emails — stay consistent.
    $html = rcmi_tickets_email_layout($html);

    if (!empty($GLOBALS['rcmi_tickets_email_dry_run'])) {
        $GLOBALS['rcmi_tickets_email_captured'][] = compact('to', 'subject', 'html', 'plain');
        return true;
    }

    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/html; charset=UTF-8',
    ];

    // Ticket mail should come from the monitored RCMI mailbox so
    // recipient replies land with the program team (the site-wide
    // default is donotreply@uh.edu). Editable under Tickets → Email;
    // the rcmi_tickets_mail_from filter remains a code-level override —
    // empty keeps the site default.
    $from = trim(preg_replace('/[\r\n]+/', ' ', (string) apply_filters('rcmi_tickets_mail_from', rcmi_tickets_mail_from_default())));
    if ('' !== $from) {
        $headers[] = 'From: ' . $from;
    }

    // Send the plain-text version as the multipart/alternative part.
    // wp_mail() has no AltBody parameter and clears it on every call, so
    // set it from phpmailer_init for this one message only.
    $alt = trim((string) $plain);
    $set_alt = function ($phpmailer) use ($alt) {
        $phpmailer->AltBody = $alt;
    };
    if ($alt !== '') {
        add_action('phpmailer_init', $set_alt);
    }
    try {
        return wp_mail($to, $subject, $html, $headers);
    } finally {
        if ($alt !== '') {
            remove_action('phpmailer_init', $set_alt);
        }
    }
}

/**
 * The From header for ticket mail, from the Tickets → Email settings
 * (option rcmi_tickets_mail). Falls back to the RCMI program mailbox
 * when unconfigured or invalid.
 */
function rcmi_tickets_mail_from_default() {
    $opt = get_option('rcmi_tickets_mail', []);
    if (!is_array($opt)) {
        $opt = [];
    }
    $email = isset($opt['from_email']) && is_email($opt['from_email']) ? $opt['from_email'] : 'uhrcmi@uh.edu';
    $name  = isset($opt['from_name']) ? trim(preg_replace('/[\r\n]+/', ' ', wp_strip_all_tags((string) $opt['from_name']))) : '';
    if ('' === $name) {
        $name = 'RCMI at University of Houston';
    }
    return $name . ' <' . $email . '>';
}

/**
 * Escape values for HTML email output.
 */
function rcmi_tickets_email_esc($value) {
    return esc_html((string) $value);
}

// ============================================================
// Shared email layout (UH brand: uh.edu/brand style guide)
// ============================================================

/** Email-safe font stack — web fonts don't load reliably in mail clients. */
const RCMI_TICKETS_EMAIL_FONT = "Helvetica, Arial, 'Segoe UI', sans-serif";

/**
 * Greeting name: the WP first name when set; otherwise SSO-style
 * "Last, First" display names are flipped to "First"; otherwise the
 * display name as-is.
 *
 * @param WP_User|string $user_or_name
 */
function rcmi_tickets_email_greeting_name($user_or_name) {
    if ($user_or_name instanceof WP_User) {
        $first = trim((string) get_user_meta($user_or_name->ID, 'first_name', true));
        if ($first !== '') {
            return $first;
        }
        $name = (string) $user_or_name->display_name;
    } else {
        $name = (string) $user_or_name;
    }
    $name = trim($name);
    if (substr_count($name, ',') === 1) {
        $parts = array_map('trim', explode(',', $name));
        if ($parts[1] !== '') {
            return $parts[1];
        }
    }
    return $name;
}

/**
 * Boxed "Ticket #N / title" summary for the top of an email.
 * $title_html must already be escaped.
 */
function rcmi_tickets_email_summary_box($ticket_id, $title_html) {
    $f = RCMI_TICKETS_EMAIL_FONT;
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:6px 0 18px;border-collapse:separate;background:#f9fafb;border:1px solid #e5e7eb;border-left:4px solid #C8102E;border-radius:6px;">'
        . '<tr><td style="padding:14px 18px;font-family:' . $f . ';">'
        . '<div style="font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#54585A;">'
        . sprintf(esc_html__('Ticket #%d', 'rcmi-tickets'), (int) $ticket_id) . '</div>'
        . '<div style="margin-top:4px;font-size:17px;line-height:1.35;font-weight:700;color:#111827;">' . $title_html . '</div>'
        . '</td></tr></table>';
}

/**
 * Wrap a template's HTML in the shared branded layout: UH red header
 * band, white 600px card, footer, and a hidden inbox preview line.
 * Templates keep emitting simple markup (<h2>, <p>, the red button,
 * the "Ticket details" table); this restyles those building blocks so
 * every notification matches without each template carrying styles.
 * Idempotent — already-wrapped HTML is returned unchanged.
 */
function rcmi_tickets_email_layout($html) {
    $html = (string) $html;
    if ($html === '' || strpos($html, 'data-rcmi-email-layout') !== false) {
        return $html;
    }
    $inner = preg_match('#<body[^>]*>(.*)</body>#is', $html, $m) ? $m[1] : $html;
    $f = RCMI_TICKETS_EMAIL_FONT;

    $inner = strtr($inner, [
        '<h2>'  => '<h1 style="margin:0 0 18px;font-family:' . $f . ';font-size:24px;line-height:1.25;font-weight:700;color:#111827;">',
        '</h2>' => '</h1>',
        '<p>'   => '<p style="margin:0 0 14px;font-family:' . $f . ';font-size:15px;line-height:1.6;color:#1f2937;">',
        // Button wrapper + button
        '<p style="margin-top:1rem;">' => '<p style="margin:24px 0 8px;font-family:' . $f . ';">',
        'style="display:inline-block;padding:.6rem 1.2rem;background:#c8102e;color:#fff;text-decoration:none;border-radius:.375rem;"'
            => 'style="display:inline-block;padding:13px 26px;background:#C8102E;color:#ffffff;font-family:' . $f . ';font-size:15px;font-weight:700;line-height:1;text-decoration:none;border-radius:6px;"',
        // "Ticket details" section label + table
        '<h3 style="margin-top:1.5rem;font-size:15px;color:#333;">'
            => '<h2 style="margin:30px 0 4px;padding-top:22px;border-top:1px solid #e5e7eb;font-family:' . $f . ';font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#54585A;">',
        '<table style="border-collapse:collapse;margin-top:.5rem;">'
            => '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">',
    ]);
    // The section label opened as <h2>; close it to match.
    $inner = preg_replace('#(<h2 style="margin:30px[^"]*">)(.*?)</h3>#s', '$1$2</h2>', $inner);

    // Inbox preview: the first real sentence (skip the "Hi …," greeting).
    $preheader = '';
    if (preg_match_all('#<p[^>]*>(.*?)</p>#s', $inner, $pm)) {
        foreach ($pm[1] as $para) {
            $text = trim(html_entity_decode(wp_strip_all_tags($para), ENT_QUOTES, 'UTF-8'));
            if ($text !== '' && !preg_match('/^(Hi|Hello)\b/i', $text)) {
                $preheader = $text;
                break;
            }
        }
    }
    $preheader = esc_html(wp_html_excerpt($preheader, 140, '…'));
    // Filler keeps clients from pulling body text into the preview.
    $filler = str_repeat('&#8204;&nbsp;', 60);

    $site = esc_html__('RCMI at University of Houston', 'rcmi-tickets');
    $footer = esc_html__('You\'re receiving this email because of your involvement with an RCMI ticket. Questions? Just reply to this email.', 'rcmi-tickets');

    return '<!doctype html><html lang="en" data-rcmi-email-layout="1"><head>'
        . '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light">'
        . '<style>a{color:#C8102E;}@media (max-width:620px){.rcmi-card{padding:24px 20px !important;}}</style>'
        . '</head><body style="margin:0;padding:0;background:#f3f4f6;">'
        . '<div style="display:none;max-height:0;overflow:hidden;mso-hide:all;font-size:1px;line-height:1px;color:#f3f4f6;">' . $preheader . $filler . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f6;"><tr><td align="center" style="padding:24px 12px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;">'
        // Header band
        . '<tr><td style="background:#C8102E;border-radius:8px 8px 0 0;padding:18px 32px;font-family:' . $f . ';">'
        . '<span style="font-size:20px;font-weight:700;letter-spacing:.12em;color:#ffffff;">RCMI</span>'
        . '<span style="font-size:13px;color:#ffffff;padding-left:10px;">' . esc_html__('University of Houston', 'rcmi-tickets') . '</span>'
        . '</td></tr>'
        // Content card
        . '<tr><td class="rcmi-card" style="background:#ffffff;padding:32px;border-radius:0 0 8px 8px;border:1px solid #e5e7eb;border-top:0;">'
        . $inner
        . '</td></tr>'
        // Footer
        . '<tr><td style="padding:20px 32px 8px;font-family:' . $f . ';font-size:12px;line-height:1.6;color:#54585A;text-align:center;">'
        . '<strong style="color:#111827;">' . $site . '</strong><br>' . $footer
        . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

/**
 * Build ticket details as HTML table rows + plain-text lines for email.
 * Returns ['html' => string, 'plain' => string].
 */
function rcmi_tickets_email_ticket_details($ticket) {
    $form_answers = rcmi_tickets_get_ticket_form_answers((int) $ticket['id']);
    $form_fields = rcmi_tickets_get_all_form_fields();

    $details_html = '';
    $details_plain = '';

    // Core fields
    $detail_rows = [];
    if (!empty($ticket['due_date'])) {
        $detail_rows['Due date'] = $ticket['due_date'];
    }
    $detail_rows['Status'] = rcmi_tickets_display_status($ticket['status']);
    foreach ($detail_rows as $label => $val) {
        $details_html .= '<tr><td style="padding:9px 16px 9px 0;border-bottom:1px solid #f0f1f2;color:#54585A;font-size:14px;line-height:1.45;white-space:nowrap;vertical-align:top;width:1%;font-family:Helvetica, Arial, sans-serif;">' . rcmi_tickets_email_esc($label) . ':</td>'
            . '<td style="padding:9px 0;border-bottom:1px solid #f0f1f2;font-size:14px;line-height:1.45;color:#1f2937;font-family:Helvetica, Arial, sans-serif;">' . rcmi_tickets_email_esc($val) . '</td></tr>';
        $details_plain .= $label . ': ' . $val . "\n";
    }

    // Form answers
    foreach ($form_fields as $f) {
        $key = $f['field_key'];
        if (!array_key_exists($key, $form_answers)) continue;
        $val = $form_answers[$key];
        if (is_array($val)) $val = implode(', ', $val);
        if ($val === '' || $val === null) $val = '—';
        $details_html .= '<tr><td style="padding:9px 16px 9px 0;border-bottom:1px solid #f0f1f2;color:#54585A;font-size:14px;line-height:1.45;white-space:nowrap;vertical-align:top;width:1%;font-family:Helvetica, Arial, sans-serif;">' . rcmi_tickets_email_esc($f['label']) . ':</td>'
            . '<td style="padding:9px 0;border-bottom:1px solid #f0f1f2;font-size:14px;line-height:1.45;color:#1f2937;font-family:Helvetica, Arial, sans-serif;">' . rcmi_tickets_email_esc($val) . '</td></tr>';
        $details_plain .= $f['label'] . ': ' . $val . "\n";
    }

    // Description
    $desc_text = $ticket['description_text'] ?: wp_strip_all_tags($ticket['description']);
    if ($desc_text) {
        $details_html .= '<tr><td style="padding:9px 16px 9px 0;border-bottom:1px solid #f0f1f2;color:#54585A;font-size:14px;line-height:1.45;white-space:nowrap;vertical-align:top;width:1%;font-family:Helvetica, Arial, sans-serif;">Description:</td>'
            . '<td style="padding:9px 0;border-bottom:1px solid #f0f1f2;font-size:14px;line-height:1.45;color:#1f2937;font-family:Helvetica, Arial, sans-serif;">' . nl2br(rcmi_tickets_email_esc(mb_substr($desc_text, 0, 500))) . (mb_strlen($desc_text) > 500 ? '…' : '') . '</td></tr>';
        $details_plain .= 'Description: ' . mb_substr($desc_text, 0, 500) . (mb_strlen($desc_text) > 500 ? '…' : '') . "\n";
    }

    return ['html' => $details_html, 'plain' => $details_plain];
}

/**
 * Send a notification to assigned users when a ticket is created.
 */
function rcmi_tickets_email_ticket_created($ticket_id, $author_id, $assignee_ids) {
    $ticket = rcmi_tickets_load_ticket($ticket_id);
    if (!$ticket) {
        return;
    }

    $author = get_userdata($author_id);
    $author_name = $author ? $author->display_name : __('A user', 'rcmi-tickets');
    $recipients = [];

    foreach ((array) $assignee_ids as $user_id) {
        $user = get_userdata((int) $user_id);
        if ($user && is_email($user->user_email)) {
            $recipients[] = $user->user_email;
        }
    }
    $recipients = array_values(array_unique($recipients));
    if (!$recipients) {
        return;
    }

    $title = rcmi_tickets_email_esc($ticket['title']);
    $url = esc_url(rcmi_tickets_email_ticket_url($ticket_id));
    $author_html = rcmi_tickets_email_esc($author_name);
    $subject = sprintf(__('New ticket assigned: #%d %s', 'rcmi-tickets'), $ticket_id, $ticket['title']);

    // Ticket details
    $details = rcmi_tickets_email_ticket_details($ticket);

    $html = '<!doctype html><html><body>'
        . '<h2>' . __('New ticket assigned', 'rcmi-tickets') . '</h2>'
        . '<p>' . sprintf(__('You have been assigned to ticket #%d.', 'rcmi-tickets'), $ticket_id) . '</p>'
        . '<p><strong>' . __('Title:', 'rcmi-tickets') . '</strong> ' . $title . '</p>'
        . '<p><strong>' . __('Submitted by:', 'rcmi-tickets') . '</strong> ' . $author_html . '</p>'
        . '<p style="margin-top:1rem;"><a href="' . $url . '" style="display:inline-block;padding:.6rem 1.2rem;background:#c8102e;color:#fff;text-decoration:none;border-radius:.375rem;">' . __('View ticket', 'rcmi-tickets') . '</a></p>'
        . '<h3 style="margin-top:1.5rem;font-size:15px;color:#333;">' . __('Ticket details', 'rcmi-tickets') . '</h3>'
        . '<table style="border-collapse:collapse;margin-top:.5rem;">' . $details['html'] . '</table>'
        . '</body></html>';

    $plain = sprintf(
        "New ticket assigned\n\nYou have been assigned to ticket #%d.\nTitle: %s\nSubmitted by: %s\n\nView ticket: %s\n\nTicket details:\n%s",
        $ticket_id,
        $ticket['title'],
        $author_name,
        wp_strip_all_tags($url),
        $details['plain']
    );

    rcmi_tickets_send_email($recipients, $subject, $html, $plain);
}

/**
 * Send a submission confirmation to the logged-in ticket requestor.
 * Public submissions already receive their receipt inline from the public
 * submit handler (with a tokenized view link), so they are skipped here.
 * Styled consistently with the public receipt email.
 */
function rcmi_tickets_email_submitter_receipt($ticket_id, $author_id, $assignee_ids) {
    $ticket = rcmi_tickets_load_ticket($ticket_id);
    if (!$ticket) {
        return;
    }

    // Public submitters got their receipt email at submission time.
    if (function_exists('rcmi_tickets_is_public_ticket') && rcmi_tickets_is_public_ticket($ticket)) {
        return;
    }

    $author = get_userdata((int) $author_id);
    if (!$author || !is_email($author->user_email)) {
        return;
    }

    $title = rcmi_tickets_email_esc($ticket['title']);
    $url = esc_url(rcmi_tickets_email_ticket_url($ticket_id));
    $subject = sprintf(__('Ticket submitted: #%d %s', 'rcmi-tickets'), $ticket_id, $ticket['title']);

    // Ticket details (same table used in the other notification emails)
    $details = rcmi_tickets_email_ticket_details($ticket);

    $html = '<!doctype html><html><body>'
        . '<h2>' . __('Thank you for your submission', 'rcmi-tickets') . '</h2>'
        . '<p>' . sprintf(__('Hi %s,', 'rcmi-tickets'), rcmi_tickets_email_esc(rcmi_tickets_email_greeting_name($author))) . '</p>'
        . '<p>' . __('We have received your ticket and our team will review it shortly.', 'rcmi-tickets') . '</p>'
        . rcmi_tickets_email_summary_box($ticket_id, $title)
        . '<p>' . sprintf(__('You can check on your ticket at any time using the %s button below. We\'ll also email you when your request is completed.', 'rcmi-tickets'), '<strong>' . __('View ticket', 'rcmi-tickets') . '</strong>') . '</p>'
        . '<p style="margin-top:1rem;"><a href="' . $url . '" style="display:inline-block;padding:.6rem 1.2rem;background:#c8102e;color:#fff;text-decoration:none;border-radius:.375rem;">' . __('View ticket', 'rcmi-tickets') . '</a></p>'
        . '<h3 style="margin-top:1.5rem;font-size:15px;color:#333;">' . __('Ticket details', 'rcmi-tickets') . '</h3>'
        . '<table style="border-collapse:collapse;margin-top:.5rem;">' . $details['html'] . '</table>'
        . '</body></html>';

    $plain = sprintf(
        "Thank you for your submission\n\nHi %s,\n\nWe have received your ticket and our team will review it shortly.\n\nTicket #%d\nTitle: %s\n\nYou can check on your ticket at any time using the View ticket link below. We'll also email you when your request is completed.\n\nView ticket: %s\n\nTicket details:\n%s",
        rcmi_tickets_email_greeting_name($author),
        $ticket_id,
        $ticket['title'],
        wp_strip_all_tags($url),
        $details['plain']
    );

    rcmi_tickets_send_email($author->user_email, $subject, $html, $plain);
}

/**
 * Notify the requestor and assignees when the due date changes.
 * Hooked on rcmi_ticket_due_date_changed($ticket_id, $old_date, $new_date).
 */
function rcmi_tickets_email_due_date_changed($ticket_id, $old_date, $new_date) {
    $ticket = rcmi_tickets_load_ticket($ticket_id);
    if (!$ticket) {
        return;
    }

    // Recipients: requestor (or public submitter email) + assignees
    $recipients = [];
    $is_public_ticket = function_exists('rcmi_tickets_is_public_ticket') && rcmi_tickets_is_public_ticket($ticket);
    if ($is_public_ticket && !empty($ticket['submitter_email']) && is_email($ticket['submitter_email'])) {
        $recipients[] = $ticket['submitter_email'];
    } else {
        $author = get_userdata((int) $ticket['author_id']);
        if ($author && is_email($author->user_email)) {
            $recipients[] = $author->user_email;
        }
    }
    foreach ((array) $ticket['assignee_ids'] as $user_id) {
        $user = get_userdata((int) $user_id);
        if ($user && is_email($user->user_email)) {
            $recipients[] = $user->user_email;
        }
    }
    $recipients = array_values(array_unique($recipients));
    if (!$recipients) {
        return;
    }

    $changer = wp_get_current_user();
    $changer_name = $changer->exists() ? $changer->display_name : __('Someone', 'rcmi-tickets');
    $old_fmt = $old_date ? mysql2date('M j, Y', $old_date) : __('(none)', 'rcmi-tickets');
    $new_fmt = $new_date ? mysql2date('M j, Y', $new_date) : __('(none)', 'rcmi-tickets');
    $is_public_ticket = function_exists('rcmi_tickets_is_public_ticket') && rcmi_tickets_is_public_ticket($ticket);
    $url = esc_url($is_public_ticket && function_exists('rcmi_tickets_public_ticket_url')
        ? rcmi_tickets_public_ticket_url($ticket_id)
        : rcmi_tickets_email_ticket_url($ticket_id));
    $title = rcmi_tickets_email_esc($ticket['title']);
    $subject = sprintf(__('Due date changed: ticket #%d %s', 'rcmi-tickets'), $ticket_id, $ticket['title']);

    $details = rcmi_tickets_email_ticket_details($ticket);

    $html = '<!doctype html><html><body>'
        . '<h2>' . __('Due date updated', 'rcmi-tickets') . '</h2>'
        . '<p>' . sprintf(__('%s updated the due date on ticket #%d.', 'rcmi-tickets'), rcmi_tickets_email_esc($changer_name), (int) $ticket_id) . '</p>'
        . '<p><strong>' . __('Ticket:', 'rcmi-tickets') . '</strong> #' . (int) $ticket_id . ' — ' . rcmi_tickets_email_esc($ticket['title']) . '</p>'
        . '<p><strong>' . __('Previous due date:', 'rcmi-tickets') . '</strong> ' . rcmi_tickets_email_esc($old_fmt) . '<br>'
        . '<strong>' . __('New due date:', 'rcmi-tickets') . '</strong> ' . rcmi_tickets_email_esc($new_fmt) . '</p>'
        . '<p style="margin-top:1rem;"><a href="' . esc_url($url) . '" style="display:inline-block;padding:.6rem 1.2rem;background:#c8102e;color:#fff;text-decoration:none;border-radius:.375rem;">' . __('View ticket', 'rcmi-tickets') . '</a></p>'
        . '<h3 style="margin-top:1.5rem;font-size:15px;color:#333;">' . __('Ticket details', 'rcmi-tickets') . '</h3>'
        . '<table style="border-collapse:collapse;margin-top:.5rem;">' . $details['html'] . '</table>'
        . '</body></html>';

    $plain = sprintf(
        "Due date updated\n\n%s updated the due date on ticket #%d.\nTicket: %s\n\nPrevious due date: %s\nNew due date: %s\n\nView ticket: %s\n\nTicket details:\n%s",
        $changer_name,
        $ticket_id,
        $ticket['title'],
        $old_fmt,
        $new_fmt,
        wp_strip_all_tags($url),
        $details['plain']
    );

    rcmi_tickets_send_email($recipients, $subject, $html, $plain);
}

/**
 * Notify newly added assignees when the assignee list changes.
 * Hooked on rcmi_ticket_assignees_changed($ticket_id, $added_ids, $removed_ids).
 * Removed assignees are not notified (no action needed from them).
 */
function rcmi_tickets_email_assignees_changed($ticket_id, $added_ids, $removed_ids) {
    if (empty($added_ids)) {
        return;
    }
    $ticket = rcmi_tickets_load_ticket($ticket_id);
    if (!$ticket) {
        return;
    }

    $recipients = [];
    foreach ((array) $added_ids as $user_id) {
        $user = get_userdata((int) $user_id);
        if ($user && is_email($user->user_email)) {
            $recipients[] = $user->user_email;
        }
    }
    $recipients = array_values(array_unique($recipients));
    if (!$recipients) {
        return;
    }

    $title = rcmi_tickets_email_esc($ticket['title']);
    $url = esc_url(rcmi_tickets_email_ticket_url($ticket_id));
    $author = get_userdata((int) $ticket['author_id']);
    $author_name = $author ? $author->display_name : __('A user', 'rcmi-tickets');
    $subject = sprintf(__('You have been assigned: ticket #%d %s', 'rcmi-tickets'), $ticket_id, $ticket['title']);

    $details = rcmi_tickets_email_ticket_details($ticket);

    $html = '<!doctype html><html><body>'
        . '<h2>' . __('You have been assigned', 'rcmi-tickets') . '</h2>'
        . '<p>' . sprintf(__('You have been assigned to ticket #%d.', 'rcmi-tickets'), $ticket_id) . '</p>'
        . '<p><strong>' . __('Title:', 'rcmi-tickets') . '</strong> ' . $title . '</p>'
        . '<p><strong>' . __('Submitted by:', 'rcmi-tickets') . '</strong> ' . rcmi_tickets_email_esc($ticket['submitter_name'] ?: ($author ? $author->display_name : __('A user', 'rcmi-tickets'))) . '</p>'
        . '<p style="margin-top:1rem;"><a href="' . esc_url(rcmi_tickets_email_ticket_url($ticket_id)) . '" style="display:inline-block;padding:.6rem 1.2rem;background:#c8102e;color:#fff;text-decoration:none;border-radius:.375rem;">' . __('View ticket', 'rcmi-tickets') . '</a></p>'
        . '<h3 style="margin-top:1.5rem;font-size:15px;color:#333;">' . __('Ticket details', 'rcmi-tickets') . '</h3>'
        . '<table style="border-collapse:collapse;margin-top:.5rem;">' . $details['html'] . '</table>'
        . '</body></html>';

    $plain = sprintf(
        "You have been assigned\n\nYou have been assigned to ticket #%d.\nTitle: %s\nSubmitted by: %s\n\nView ticket: %s\n\nTicket details:\n%s",
        $ticket_id,
        $ticket['title'],
        $ticket['submitter_name'] ?: ($author ? $author->display_name : 'A user'),
        wp_strip_all_tags($url),
        $details['plain']
    );

    rcmi_tickets_send_email($recipients, $subject, $html, $plain);
}

/**
 * Send status notifications to assignees or the ticket requestor.
 * When status is 'Completed', the requestor gets one email whose
 * sections the ticket's approval chain gates: the global completion
 * message (completion_email_enabled) and/or the survey invitation
 * (survey_enabled + eligibility). Both off → no email.
 */
function rcmi_tickets_email_status_changed($ticket_id, $new_status, $old_status, $message = null) {
    $ticket = rcmi_tickets_load_ticket($ticket_id);
    if (!$ticket || $new_status === $old_status) {
        return;
    }

    // Rejection emails are handled by rcmi_tickets_email_approval_rejected
    // (hooked to rcmi_ticket_approval_rejected), which includes the reviewer's
    // comment and revision guidance. Skip here to avoid sending a duplicate.
    if (in_array($new_status, ['Rejected', 'Rejected: Pending Revision'], true)) {
        return;
    }

    $recipients = [];
    $event_label = rcmi_tickets_display_status($new_status);
    $is_public_ticket = function_exists('rcmi_tickets_is_public_ticket') && rcmi_tickets_is_public_ticket($ticket);

    if ($new_status === 'Approved') {
        // Assignees are notified when the ticket is approved — this is their
        // assignment notification (the ticket is now ready for them to work on).
        foreach ($ticket['assignee_ids'] as $user_id) {
            $user = get_userdata($user_id);
            if ($user && is_email($user->user_email)) {
                $recipients[] = $user->user_email;
            }
        }
    } elseif (in_array($new_status, ['Rejected', 'Completed'], true)) {
        // Public tickets share a "Guest Submitter" account as requestor, so the
        // requestor's WP user_email is a fake placeholder. Use the per-ticket
        // submitter_email column instead.
        if ($is_public_ticket && !empty($ticket['submitter_email']) && is_email($ticket['submitter_email'])) {
            $recipients[] = $ticket['submitter_email'];
        } else {
            $author = get_userdata($ticket['author_id']);
            if ($author && is_email($author->user_email)) {
                $recipients[] = $author->user_email;
            }
        }
    }

    $recipients = array_values(array_unique($recipients));
    if (!$recipients) {
        return;
    }

    // For Completed status the ticket's approval chain decides which
    // sections ride in the single completion email: the global
    // completion message and/or the survey invitation. When the chain
    // turns both off — or the survey is enabled but the ticket isn't
    // eligible — no email goes out at all.
    $completion_message = '';
    $survey_url = '';
    $survey_content = null;
    if ($new_status === 'Completed') {
        $email_settings = rcmi_tickets_chain_email_settings($ticket_id);
        $include_completion = $email_settings['completion_email_enabled'];
        // Satisfaction survey: appended when the chain allows it and the
        // ticket is eligible (survey enabled, has questions, inside window).
        $include_survey = $email_settings['survey_enabled']
            && function_exists('rcmi_tickets_survey_is_eligible')
            && rcmi_tickets_survey_is_eligible($ticket_id);
        if (!$include_completion && !$include_survey) {
            return;
        }
        if ($include_completion) {
            $completion_message = rcmi_tickets_get_completion_message();
        }
        if ($include_survey) {
            $survey_url = rcmi_tickets_survey_url($ticket_id);
            $survey_content = rcmi_tickets_survey_email_content($ticket, 'initial');
        }
    }

    $title = rcmi_tickets_email_esc($ticket['title']);
    // Public submitters get the same stable view link in every email.
    $url = esc_url($is_public_ticket && function_exists('rcmi_tickets_public_ticket_url')
        ? rcmi_tickets_public_ticket_url($ticket_id)
        : rcmi_tickets_email_ticket_url($ticket_id));
    $subject = sprintf(__('Ticket #%d %s: %s', 'rcmi-tickets'), $ticket_id, $event_label, $ticket['title']);

    // Headline: "Ticket Assigned" / "Ticket Completed" (display label)
    $headline = sprintf(__('Ticket %s', 'rcmi-tickets'), $event_label);
    $intro = '';
    if ($new_status === 'Approved') {
        $intro = __('You have been assigned to this ticket. It has been approved and is ready for you to work on.');
    }

    $message = $message ? sanitize_textarea_field($message) : '';
    $message_html = $message !== ''
        ? '<p><strong>' . __('Message:', 'rcmi-tickets') . '</strong> ' . nl2br(rcmi_tickets_email_esc($message)) . '</p>'
        : '';
    $message_plain = $message !== '' ? "\nMessage: {$message}\n" : '';

    // Ticket details
    $details = rcmi_tickets_email_ticket_details($ticket);

    $intro_html = $intro ? '<p>' . rcmi_tickets_email_esc($intro) . '</p>' : '';
    $intro_plain = $intro ? $intro . "\n\n" : '';

    // Completion sections at the foot of the email — two independent
    // blocks: the global completion message as ordinary text, then the
    // survey invitation copy + button (survey builder settings) inside
    // a green box. Either can appear alone; nothing when both are off.
    $completion_html = '';
    $completion_plain = '';
    $survey_html = '';
    $survey_plain = '';
    if ($completion_message !== '') {
        $allowed_html = [
            'p' => [], 'br' => [], 'strong' => [], 'em' => [], 'b' => [], 'i' => [],
            'a' => ['href' => true, 'title' => true],
            'ul' => [], 'ol' => [], 'li' => [],
        ];
        $completion_html = '<div style="margin-top:1.25rem;font-size:14px;color:#333;">'
            . wp_kses($completion_message, $allowed_html) . '</div>';
        $completion_plain = "\n" . wp_strip_all_tags($completion_message) . "\n";
    }
    if ($survey_url !== '') {
        // lead_html is already sanitized rich text from
        // rcmi_tickets_survey_email_content().
        $survey_html = '<div style="margin-top:1.25rem;padding:1rem;background:#f0fdf4;border-left:4px solid #00B388;border-radius:.375rem;">'
            . '<div style="font-size:14px;color:#166534;">' . $survey_content['lead_html'] . '</div>'
            . '<p style="margin:.75rem 0 0;"><a href="' . esc_url($survey_url) . '" style="display:inline-block;padding:.6rem 1.2rem;background:#c8102e;color:#fff;text-decoration:none;border-radius:.375rem;">' . rcmi_tickets_email_esc($survey_content['button']) . '</a></p>'
            . '</div>';
        $survey_plain = "\n" . $survey_content['lead_plain'] . "\n" . $survey_content['button'] . ': ' . wp_strip_all_tags($survey_url) . "\n";
    }

    // With a survey box attached, the survey button is the email's
    // only CTA — "View ticket" is demoted to a link on the ticket
    // reference itself. Non-survey statuses (Approved, Completed without
    // an eligible survey) keep the standalone button.
    $ticket_ref = '#' . (int) $ticket_id . ' — ' . $title;
    $ticket_line = '<p><strong>' . __('Ticket:', 'rcmi-tickets') . '</strong> '
        . ($survey_url !== '' ? '<a href="' . $url . '">' . $ticket_ref . '</a>' : $ticket_ref)
        . '</p>';
    $view_button = $survey_url === ''
        ? '<p style="margin-top:1rem;"><a href="' . $url . '" style="display:inline-block;padding:.6rem 1.2rem;background:#c8102e;color:#fff;text-decoration:none;border-radius:.375rem;">' . __('View ticket', 'rcmi-tickets') . '</a></p>'
        : '';

    $html = '<!doctype html><html><body>'
        . '<h2>' . rcmi_tickets_email_esc($headline) . '</h2>'
        . $intro_html
        . $ticket_line
        . $message_html
        . $view_button
        . '<h3 style="margin-top:1.5rem;font-size:15px;color:#333;">' . __('Ticket details', 'rcmi-tickets') . '</h3>'
        . '<table style="border-collapse:collapse;margin-top:.5rem;">' . $details['html'] . '</table>'
        . $completion_html
        . $survey_html
        . '</body></html>';

    $plain = sprintf(
        "%s\n\n%sTicket: #%d — %s%s\nView ticket: %s\n\nTicket details:\n%s%s%s",
        $headline,
        $intro_plain,
        $ticket_id,
        $ticket['title'],
        $message_plain,
        wp_strip_all_tags($url),
        $details['plain'],
        $completion_plain,
        $survey_plain
    );

    $sent = rcmi_tickets_send_email($recipients, $subject, $html, $plain);

    // Log each initial survey email so managers can audit what went out.
    if ($survey_url !== '' && function_exists('rcmi_tickets_log_survey_email')) {
        foreach ($recipients as $recipient) {
            rcmi_tickets_log_survey_email($ticket_id, 'initial', $recipient, 0, $sent ? 1 : 0);
        }
    }
}

/**
 * The survey email's configurable copy — shared by the standalone
 * survey email (manual resends + reminders) and the survey invitation
 * embedded in the Completed status email.
 *
 * Email copy is configurable in the survey Settings tab —
 * {ticket} = ticket id, {title} = ticket title. Leads are rich
 * text (sanitized by rcmi_tickets_sanitize_completion_message on
 * save and again here); the {title} placeholder is HTML-escaped
 * before it lands in the rich text so ticket titles can't inject
 * markup into the email.
 *
 * @param array  $ticket Ticket row (from rcmi_tickets_load_ticket).
 * @param string $kind   'reminder' | 'manual' | 'initial' — 'reminder'
 *                       selects the reminder lead + prefixed subject;
 *                       everything else uses the invitation lead.
 * @return array {subject, lead_html, lead_plain, button}
 */
function rcmi_tickets_survey_email_content($ticket, $kind = 'manual') {
    $ticket_id = (int) $ticket['id'];
    $ss = rcmi_tickets_survey_settings();
    $replace_plain = function ($text) use ($ticket_id, $ticket) {
        return str_replace(
            ['{ticket}', '{title}'],
            [(string) $ticket_id, (string) $ticket['title']],
            (string) $text
        );
    };
    $replace_html = function ($text) use ($ticket_id, $ticket) {
        return str_replace(
            ['{ticket}', '{title}'],
            [(string) $ticket_id, rcmi_tickets_email_esc($ticket['title'])],
            (string) $text
        );
    };
    if ($kind === 'reminder') {
        $subject = $replace_plain($ss['email_subject']);
        if ($subject !== '' && stripos($subject, 'reminder') === false) {
            $subject = 'Reminder: ' . $subject;
        }
        $lead_src = $ss['reminder_lead'];
    } else {
        $subject = $replace_plain($ss['email_subject']);
        $lead_src = $ss['email_lead'];
    }
    $lead_html = rcmi_tickets_sanitize_completion_message($replace_html($lead_src));
    $lead_plain = wp_strip_all_tags($replace_plain($lead_src));
    if ($lead_plain === '') {
        $lead_html = rcmi_tickets_email_esc(__('We\'d love your feedback on how we handled your request.', 'rcmi-tickets'));
        $lead_plain = wp_strip_all_tags($lead_html);
    }
    $button = trim((string) $ss['email_button']) !== '' ? trim((string) $ss['email_button']) : __('Rate your experience', 'rcmi-tickets');

    return [
        'subject'    => $subject,
        'lead_html'  => $lead_html,
        'lead_plain' => $lead_plain,
        'button'     => $button,
    ];
}

/**
 * Send the standalone satisfaction-survey email — used for manual resends
 * and scheduled reminders (the initial invite rides inside the Completed
 * status email instead). Logs one rcmi_survey_emails row per recipient.
 *
 * @param int    $ticket_id
 * @param string $kind     'reminder' | 'manual'
 * @param int    $sent_by  User who triggered it (0 = system/cron).
 * @return int Number of recipients emailed (0 on failure/no recipient).
 */
function rcmi_tickets_send_survey_email($ticket_id, $kind = 'manual', $sent_by = 0) {
    $ticket = rcmi_tickets_load_ticket($ticket_id);
    if (!$ticket) {
        return 0;
    }
    $recipients = rcmi_tickets_survey_recipients($ticket);
    if (!$recipients) {
        return 0;
    }
    $survey_url = rcmi_tickets_survey_url($ticket_id);
    $title = rcmi_tickets_email_esc($ticket['title']);
    $url_esc = esc_url($survey_url);
    $content = rcmi_tickets_survey_email_content($ticket, $kind);

    $html = '<!doctype html><html><body>'
        . $content['lead_html']
        . '<p><strong>' . __('Ticket:', 'rcmi-tickets') . '</strong> #' . (int) $ticket_id . ' — ' . $title . '</p>'
        . '<p style="margin-top:1rem;"><a href="' . $url_esc . '" style="display:inline-block;padding:.6rem 1.2rem;background:#c8102e;color:#fff;text-decoration:none;border-radius:.375rem;">' . rcmi_tickets_email_esc($content['button']) . '</a></p>'
        . '<p style="margin-top:1rem;font-size:12px;color:#666;">' . __('It takes about 30 seconds.', 'rcmi-tickets') . '</p>'
        . '</body></html>';

    $plain = sprintf(
        "%s\n\nTicket: #%d — %s\n\n%s: %s\n",
        $content['lead_plain'],
        $ticket_id,
        $ticket['title'],
        wp_strip_all_tags($content['button']),
        wp_strip_all_tags($survey_url)
    );

    $sent = rcmi_tickets_send_email($recipients, $content['subject'], $html, $plain);
    foreach ($recipients as $recipient) {
        rcmi_tickets_log_survey_email($ticket_id, $kind, $recipient, $sent_by, $sent ? 1 : 0);
    }

    return $sent ? count($recipients) : 0;
}

/**
 * The approval-chain email switches for a ticket's Completed
 * notification, resolved from the chain on the ticket's latest
 * approval row (the same lookup the survey eligibility check uses).
 * Tickets with no associated chain, a deleted chain, or NULL columns
 * default both on — matching the pre-v16 behavior.
 *
 * @param int $ticket_id
 * @return array {completion_email_enabled: bool, survey_enabled: bool}
 */
function rcmi_tickets_chain_email_settings($ticket_id) {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT c.completion_email_enabled, c.survey_enabled FROM {$wpdb->prefix}rcmi_ticket_approvals a LEFT JOIN {$wpdb->prefix}rcmi_approval_chains c ON c.id = a.chain_id WHERE a.ticket_id = %d ORDER BY a.id DESC LIMIT 1",
        (int) $ticket_id
    ), ARRAY_A);
    return [
        'completion_email_enabled' => !$row || $row['completion_email_enabled'] === null || (bool) $row['completion_email_enabled'],
        'survey_enabled'           => !$row || $row['survey_enabled'] === null || (bool) $row['survey_enabled'],
    ];
}

/**
 * Default completion message for the Completed status email — used when
 * no global completion message has been saved (editable in Form
 * Builder → Settings). The survey invitation is a separate section
 * assembled from the survey builder's email copy, so the completion
 * message itself stays survey-free.
 * Uses only tags allowed by rcmi_tickets_sanitize_completion_message().
 */
function rcmi_tickets_default_completion_message() {
    return '<p>Thank you for collaborating with our team on your request!</p>';
}

/**
 * Global completion message appended to the Completed email when the
 * ticket's chain has completion_email_enabled on (option
 * rcmi_tickets_completion_message). When the option has never been saved
 * we lazily seed from the legacy per-chain message on approval chain #1
 * (sanitized, default when blank) — no write, the first explicit save
 * persists the global. Once a global exists, per-chain text is ignored.
 */
function rcmi_tickets_get_completion_message() {
    global $wpdb;
    $stored = get_option('rcmi_tickets_completion_message', null);
    if ($stored !== null) {
        $message = rcmi_tickets_sanitize_completion_message((string) $stored);
        return $message !== '' ? $message : rcmi_tickets_default_completion_message();
    }
    $legacy = $wpdb->get_var(
        "SELECT completion_message FROM {$wpdb->prefix}rcmi_approval_chains WHERE id = 1"
    );
    $message = rcmi_tickets_sanitize_completion_message((string) $legacy);
    return $message !== '' ? $message : rcmi_tickets_default_completion_message();
}

/**
 * @deprecated Kept for call-site compatibility; the completion message is
 * now one global value — ticket/chain identity is ignored.
 */
function rcmi_tickets_get_chain_completion_message($ticket_id) {
    return rcmi_tickets_get_completion_message();
}

/**
 * Notify mentioned users about a new comment.
 */
function rcmi_tickets_email_mentions($comment_id, $ticket_id, $from_user_id, $mentioned_ids) {
    $ticket = rcmi_tickets_load_ticket($ticket_id);
    $comment = rcmi_tickets_load_comment($comment_id);
    $from_user = get_userdata($from_user_id);
    if (!$ticket || !$comment || !$from_user) {
        return;
    }

    $guest_user_id = function_exists('rcmi_tickets_get_or_create_guest_user') ? rcmi_tickets_get_or_create_guest_user() : 0;
    $commenter_name = ($guest_user_id && (int) $from_user_id === $guest_user_id && !empty($ticket['submitter_name']))
        ? $ticket['submitter_name']
        : $from_user->display_name;

    // Staff recipients get the internal ticket URL. The external submitter
    // (shared "Guest Submitter" account) gets their own tokenized view URL
    // and their real email/name from the ticket row — never the generic
    // guest account's placeholder email.
    $staff_recipients = [];
    $submitter_recipient = '';
    foreach ((array) $mentioned_ids as $user_id) {
        $user_id = (int) $user_id;
        if ($guest_user_id && $user_id === $guest_user_id) {
            if (!empty($ticket['submitter_email']) && is_email($ticket['submitter_email'])) {
                $submitter_recipient = $ticket['submitter_email'];
            }
            continue;
        }
        $user = get_userdata($user_id);
        if ($user && is_email($user->user_email)) {
            $staff_recipients[] = $user->user_email;
        }
    }
    $staff_recipients = array_values(array_unique($staff_recipients));

    $title = rcmi_tickets_email_esc($ticket['title']);
    $words = preg_split('/\s+/u', rcmi_tickets_comment_plain_text($comment['body']), -1, PREG_SPLIT_NO_EMPTY);
    $excerpt = implode(' ', array_slice($words, 0, 40)) . (count($words) > 40 ? '…' : '');
    $commenter_html = rcmi_tickets_email_esc($commenter_name);
    $excerpt_html = rcmi_tickets_email_esc($excerpt);
    $subject = sprintf(__('You were mentioned on ticket #%d: %s', 'rcmi-tickets'), $ticket_id, $ticket['title']);

    $send_mention_email = function ($recipients, $url) use ($title, $excerpt, $excerpt_html, $commenter_html, $commenter_name, $subject, $ticket_id, $ticket) {
        $url_esc = esc_url($url);
        $html = '<!doctype html><html><body>'
            . '<h2>' . __('You were mentioned in a ticket comment', 'rcmi-tickets') . '</h2>'
            . '<p>' . sprintf(__('%s mentioned you on ticket #%d.', 'rcmi-tickets'), $commenter_html, $ticket_id) . '</p>'
            . '<p><strong>' . __('Ticket:', 'rcmi-tickets') . '</strong> ' . $title . '</p>'
            . '<blockquote>' . $excerpt_html . '</blockquote>'
            . '<p><a href="' . $url_esc . '">' . __('View comment', 'rcmi-tickets') . '</a></p>'
            . '</body></html>';

        $plain = sprintf(
            "%s mentioned you on ticket #%d.\nTicket: %s\n\nComment:\n%s\n\nView comment: %s",
            $commenter_name,
            $ticket_id,
            $ticket['title'],
            $excerpt,
            wp_strip_all_tags($url)
        );

        rcmi_tickets_send_email($recipients, $subject, $html, $plain);
    };

    if ($staff_recipients) {
        $send_mention_email($staff_recipients, rcmi_tickets_email_ticket_url($ticket_id));
    }

    if ($submitter_recipient) {
        $view_url = function_exists('rcmi_tickets_public_ticket_url')
            ? rcmi_tickets_public_ticket_url($ticket_id)
            : rcmi_tickets_email_ticket_url($ticket_id);
        $send_mention_email([$submitter_recipient], $view_url);
    }
}

/**
 * Build a one-click approve/reject URL for an approval step token.
 * Uses the REST API with plain-permalink-safe ?rest_route= format.
 */
function rcmi_tickets_email_approval_action_url($approval_id, $token, $action) {
    $base = home_url('/wp-json/rcmi/v1/approvals/' . (int) $approval_id . '/token-' . $action);
    return add_query_arg('token', $token, $base);
}

/**
 * Notify the approver of a pending step.
 * Hooked on rcmi_ticket_approval_step($ticket_id, $approval_id, $event).
 * $event: 'chain_started' | 'approve_advanced' | 'reject_back_one'
 */
function rcmi_tickets_email_approval_step($ticket_id, $approval_id, $event) {
    global $wpdb;
    $ticket = rcmi_tickets_load_ticket($ticket_id);
    if (!$ticket) {
        return;
    }
    $approval = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}rcmi_ticket_approvals WHERE id = %d",
        (int) $approval_id
    ), ARRAY_A);
    if (!$approval || $approval['status'] !== 'pending') {
        return;
    }

    // Resolve recipient
    $approver_user_id = $approval['approver_user_id'] ? (int) $approval['approver_user_id'] : 0;
    if (!$approver_user_id) {
        // Role-based: email all users with that role
        $users = get_users(['role' => $approval['approver_role'], 'fields' => ['user_email']]);
        $recipients = array_filter(wp_list_pluck($users, 'user_email'), 'is_email');
    } else {
        $u = get_userdata($approver_user_id);
        $recipients = ($u && is_email($u->user_email)) ? [$u->user_email] : [];
    }
    if (!$recipients) {
        return;
    }

    $title = rcmi_tickets_email_esc($ticket['title']);
    $ticket_url = esc_url(rcmi_tickets_email_ticket_url($ticket_id));
    $step_label = sprintf(__('Step %d', 'rcmi-tickets'), (int) $approval['sort_order']);

    // Requestor info
    $author = get_userdata((int) $ticket['author_id']);
    $author_name = $author ? $author->display_name : __('Unknown', 'rcmi-tickets');
    $author_email = $author ? $author->user_email : '';
    $author_html = rcmi_tickets_email_esc($author_name) . ($author_email ? ' &lt;' . rcmi_tickets_email_esc($author_email) . '&gt;' : '');

    // Ticket details
    $details = rcmi_tickets_email_ticket_details($ticket);

    $subject = sprintf(__('Approval needed: ticket #%d %s', 'rcmi-tickets'), $ticket_id, $ticket['title']);

    $html = '<!doctype html><html><body>'
        . '<h2>' . sprintf(__('Your approval is requested (ticket #%d)', 'rcmi-tickets'), $ticket_id) . '</h2>'
        . '<p><strong>' . __('Title:', 'rcmi-tickets') . '</strong> ' . $title . '</p>'
        . '<p><strong>' . __('Stage:', 'rcmi-tickets') . '</strong> ' . rcmi_tickets_email_esc($step_label) . '</p>'
        . '<p><strong>' . __('Ticket submitted by:', 'rcmi-tickets') . '</strong> ' . $author_html . '</p>'
        . '<p style="margin-top:1rem;"><a href="' . $ticket_url . '" style="display:inline-block;padding:.6rem 1.2rem;background:#c8102e;color:#fff;text-decoration:none;border-radius:.375rem;">' . __('View ticket', 'rcmi-tickets') . '</a></p>'
        . '<h3 style="margin-top:1.5rem;font-size:15px;color:#333;">' . __('Ticket details', 'rcmi-tickets') . '</h3>'
        . '<table style="border-collapse:collapse;margin-top:.5rem;">' . $details['html'] . '</table>'
        . '</body></html>';

    $plain = sprintf(
        "Your approval is requested (ticket #%d)\n\nTitle: %s\nStage: %s\nTicket submitted by: %s <%s>\n\nView ticket: %s\n\nTicket details:\n%s",
        $ticket_id, $ticket['title'], $step_label, $author_name, $author_email,
        wp_strip_all_tags($ticket_url),
        $details['plain']
    );

    rcmi_tickets_send_email($recipients, $subject, $html, $plain);
}

/**
 * Notify the ticket requestor when a chain rejection occurred.
 * Hooked on rcmi_ticket_approval_rejected($ticket_id, $mode, $comment).
 * $mode: 'restart' | 'terminal'
 */
function rcmi_tickets_email_approval_rejected($ticket_id, $mode, $comment) {
    $ticket = rcmi_tickets_load_ticket($ticket_id);
    if (!$ticket) {
        return;
    }
    $author = get_userdata((int) $ticket['author_id']);
    $formatted_ticket = rcmi_tickets_format_ticket($ticket);
    $recipient_email = $formatted_ticket['author_email'];
    if (!$author || !is_email($recipient_email)) {
        return;
    }

    $title = rcmi_tickets_email_esc($ticket['title']);
    $is_public = function_exists('rcmi_tickets_is_public_ticket') && rcmi_tickets_is_public_ticket($ticket);
    $url = esc_url($is_public && function_exists('rcmi_tickets_public_ticket_url')
        ? rcmi_tickets_public_ticket_url($ticket_id)
        : rcmi_tickets_email_ticket_url($ticket_id));
    $comment_html = $comment ? '<p><strong>' . __('Reviewer note:', 'rcmi-tickets') . '</strong> ' . nl2br(rcmi_tickets_email_esc($comment)) . '</p>' : '';
    $comment_plain = $comment ? "\nReviewer note: {$comment}\n" : '';

    // Ticket details
    $details = rcmi_tickets_email_ticket_details($ticket);

    if ($mode === 'terminal') {
        $subject = sprintf(__('Ticket #%d: %s', 'rcmi-tickets'), $ticket_id, $ticket['title']);
        $headline = __('Your request was not approved', 'rcmi-tickets');
        $guidance = __('Unfortunately, your request could not be approved at this time. If you believe this is an error or would like to discuss next steps, please reach out to an operation manager:');
        // List ticket managers with name + email
        $manager_ids = function_exists('rcmi_tickets_get_manage_user_ids') ? rcmi_tickets_get_manage_user_ids() : [];
        $manager_lines_html = [];
        $manager_lines_plain = [];
        foreach ($manager_ids as $mid) {
            $mu = get_userdata((int) $mid);
            if ($mu && is_email($mu->user_email)) {
                $name = rcmi_tickets_email_esc($mu->display_name);
                $email = rcmi_tickets_email_esc($mu->user_email);
                $manager_lines_html[] = '<li style="margin-bottom:.25rem;"><strong>' . $name . '</strong> &lt;<a href="mailto:' . $email . '" style="color:#c8102e;text-decoration:none;">' . $email . '</a>&gt;</li>';
                $manager_lines_plain[] = '  • ' . $mu->display_name . ' <' . $mu->user_email . '>';
            }
        }
        $managers_html = $manager_lines_html ? '<ul style="list-style:none;padding:0;margin:.5rem 0 0;">' . implode('', $manager_lines_html) . '</ul>' : '';
        $managers_plain = $manager_lines_plain ? "\n" . implode("\n", $manager_lines_plain) : '';
    } elseif ($mode === 'back_one') {
        $subject = sprintf(__('Ticket #%d: %s', 'rcmi-tickets'), $ticket_id, $ticket['title']);
        $headline = __('Revision required', 'rcmi-tickets');
        $guidance = __('Your ticket needs a few changes before it can move forward. Please review the reviewer note below, update your ticket, and resubmit — the approval process will resume from the previous step.');
        $managers_html = '';
        $managers_plain = '';
    } else { // restart
        $subject = sprintf(__('Ticket #%d: %s', 'rcmi-tickets'), $ticket_id, $ticket['title']);
        $headline = __('Revision required', 'rcmi-tickets');
        $guidance = __('Your ticket needs a few changes before it can be approved. Please review the reviewer note below, update your ticket, and resubmit — the approval process will start fresh from the first step.');
        $managers_html = '';
        $managers_plain = '';
    }

    $html = '<!doctype html><html><body>'
        . '<h2>' . rcmi_tickets_email_esc($headline) . '</h2>'
        . '<p><strong>' . __('Ticket:', 'rcmi-tickets') . '</strong> #' . (int) $ticket_id . ' — ' . $title . '</p>'
        . '<p>' . rcmi_tickets_email_esc($guidance) . '</p>'
        . $managers_html
        . $comment_html
        . '<p><a href="' . $url . '" style="display:inline-block;padding:.6rem 1.2rem;background:#c8102e;color:#fff;text-decoration:none;border-radius:.375rem;">' . __('View / edit ticket', 'rcmi-tickets') . '</a></p>'
        . '<h3 style="margin-top:1.5rem;font-size:15px;color:#333;">' . __('Ticket details', 'rcmi-tickets') . '</h3>'
        . '<table style="border-collapse:collapse;margin-top:.5rem;">' . $details['html'] . '</table>'
        . '</body></html>';

    $plain = sprintf(
        "%s\n\nTicket: #%d — %s\n%s%s%s\n\nView ticket: %s\n\nTicket details:\n%s",
        $headline, $ticket_id, $ticket['title'], $guidance, $managers_plain, $comment_plain, wp_strip_all_tags($url),
        $details['plain']
    );

    rcmi_tickets_send_email($recipient_email, $subject, $html, $plain);
}
