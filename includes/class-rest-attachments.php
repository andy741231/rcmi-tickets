<?php
/**
 * REST API controller for ticket attachments (ticket-plan.md §5 attachment rows).
 *
 * Endpoints:
 *   POST   /tickets/{id}/attachments       — multipart upload, max 10MB (view cap)
 *   DELETE /attachments/{id}               — remove file + record (owner or manage)
 *   GET    /attachments/{id}/download      — protected download (per-ticket view cap)
 *
 * Files stored under uploads/rcmi-tickets/{ticket_id}/ with random filenames.
 * Original name kept in DB. Raw file URLs are never exposed — downloads go
 * through the protected endpoint which enforces per-ticket view access.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Max upload size in bytes (10 MB per §5).
 */
function rcmi_tickets_max_upload_size() {
    return 10 * 1024 * 1024;
}

/**
 * Allowed MIME types for uploads (§5: images, pdf, office docs, zip).
 */
function rcmi_tickets_allowed_mime_types() {
    return [
        // Images
        'image/jpeg'             => 'jpg',
        'image/png'              => 'png',
        'image/gif'              => 'gif',
        'image/webp'             => 'webp',
        'image/svg+xml'          => 'svg',
        // PDF
        'application/pdf'        => 'pdf',
        // Office docs
        'application/msword'                                                        => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document'   => 'docx',
        'application/vnd.ms-excel'                                                  => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'         => 'xlsx',
        'application/vnd.ms-powerpoint'                                             => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/vnd.oasis.opendocument.text'                                   => 'odt',
        'text/plain'                                                                => 'txt',
        'text/csv'                                                                  => 'csv',
        // Archive
        'application/zip'       => 'zip',
        'application/x-zip-compressed' => 'zip',
    ];
}

/**
 * What an uploaded file's name may end in.
 */
function rcmi_tickets_allowed_upload_extensions() {
    return array_values(array_unique(array_merge(array_values(rcmi_tickets_allowed_mime_types()), ['jpeg', 'jpe', 'jfif'])));
}

function rcmi_tickets_register_attachment_routes() {
    $namespace = 'rcmi/v1';

    register_rest_route($namespace, '/tickets/(?P<ticket_id>\d+)/attachments', [
        [
            'methods'             => 'POST',
            'callback'            => 'rcmi_tickets_handle_attachment_upload',
            'permission_callback' => 'rcmi_tickets_perm_attachment_upload',
            'args'                => [
                'ticket_id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
            ],
        ],
    ]);

    register_rest_route($namespace, '/attachments/(?P<id>\d+)', [
        [
            'methods'             => 'DELETE',
            'callback'            => 'rcmi_tickets_handle_attachment_delete',
            'permission_callback' => 'rcmi_tickets_perm_attachment_delete',
            'args'                => [
                'id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
            ],
        ],
    ]);

    register_rest_route($namespace, '/attachments/(?P<id>\d+)/download', [
        [
            'methods'             => 'GET',
            'callback'            => 'rcmi_tickets_handle_attachment_download',
            'permission_callback' => 'rcmi_tickets_perm_attachment_download',
            'args'                => [
                'id' => ['required' => true, 'validate_callback' => 'rcmi_tickets_validate_int'],
            ],
        ],
    ]);
}
add_action('rest_api_init', 'rcmi_tickets_register_attachment_routes');

// ── helpers ──────────────────────────────────────────────────────────

/**
 * Get the root directory for protected ticket uploads.
 *
 * @return string
 */
function rcmi_tickets_upload_root() {
    $manifest = rcmi_tickets_data_manifest();
    return trailingslashit(WP_CONTENT_DIR) . $manifest['upload_directory'];
}

function rcmi_tickets_upload_protection_files() {
    return [
        'index.php' => "<?php\nexit;\n",
        '.htaccess' => "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n",
        'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n    <system.webServer>\n        <security>\n            <requestFiltering>\n                <hiddenSegments>\n                    <remove segment=\"rcmi-tickets\" />\n                    <add segment=\"rcmi-tickets\" />\n                </hiddenSegments>\n            </requestFiltering>\n        </security>\n    </system.webServer>\n</configuration>\n",
    ];
}

function rcmi_tickets_ensure_upload_protection() {
    $root = rcmi_tickets_upload_root();
    if (!is_dir($root) && !wp_mkdir_p($root)) {
        return false;
    }

    foreach (rcmi_tickets_upload_protection_files() as $filename => $contents) {
        $path = trailingslashit($root) . $filename;
        $current = file_exists($path) ? @file_get_contents($path) : false;
        if ($current !== $contents && false === @file_put_contents($path, $contents, LOCK_EX)) {
            return false;
        }
    }

    return true;
}
add_action('init', 'rcmi_tickets_ensure_upload_protection');

/**
 * Get the upload directory for a ticket (creates it if missing).
 *
 * @param int $ticket_id
 * @return array|WP_Error ['path' => absolute path]
 */
function rcmi_tickets_upload_dir($ticket_id) {
    if (!rcmi_tickets_ensure_upload_protection()) {
        return new WP_Error('rcmi_tickets_upload_unprotected', 'Secure upload storage is unavailable.', ['status' => 500]);
    }

    $base = trailingslashit(rcmi_tickets_upload_root()) . (int) $ticket_id;
    if (!is_dir($base) && !wp_mkdir_p($base)) {
        return new WP_Error('rcmi_tickets_upload_directory_failed', 'Failed to create the ticket upload directory.', ['status' => 500]);
    }

    return ['path' => $base];
}

/**
 * Delete a ticket's upload directory and every file in it.
 *
 * @param int $ticket_id
 * @return bool Whether it is gone.
 */
function rcmi_tickets_delete_upload_dir($ticket_id) {
    $dir = trailingslashit(rcmi_tickets_upload_root()) . (int) $ticket_id;
    if (!is_dir($dir)) {
        return true;
    }

    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
        @unlink($dir . '/' . $name);
    }
    if (!@rmdir($dir)) {
        error_log("RCMI Tickets: ticket {$ticket_id} was deleted, but not all of its files. Still there: {$dir}");
        return false;
    }

    return true;
}

/**
 * Files still on the server for tickets that no longer exist.
 *
 * @return array|null [ticket ID => file paths], or null if the database can't
 *                    say which tickets exist.
 */
function rcmi_tickets_leftover_uploads() {
    global $wpdb;
    $root = trailingslashit(rcmi_tickets_upload_root());
    $ids = array_filter(@scandir($root) ?: [], function ($name) use ($root) {
        return preg_match('/^[1-9]\d*$/', $name) && is_dir($root . $name);
    });

    // Looked up after the directories: a ticket always exists before its directory does
    if (false === $wpdb->query("SELECT id FROM {$wpdb->prefix}rcmi_tickets")) {
        return null;
    }

    $leftover = [];
    foreach (array_diff($ids, $wpdb->get_col()) as $id) {
        $leftover[(int) $id] = array_map(function ($name) use ($root, $id) {
            return $root . $id . '/' . $name;
        }, array_values(array_diff(scandir($root . $id) ?: [], ['.', '..'])));
    }
    ksort($leftover);

    return $leftover;
}

/**
 * Delete leftover files. Tickets that exist are skipped, whatever is asked for.
 *
 * @param int[] $ticket_ids
 * @return array ['deleted' => int[], 'failed' => int[]] Ticket IDs.
 */
function rcmi_tickets_delete_leftover_uploads(array $ticket_ids) {
    $result = ['deleted' => [], 'failed' => []];
    foreach (array_intersect(array_keys(rcmi_tickets_leftover_uploads() ?: []), $ticket_ids) as $id) {
        $result[rcmi_tickets_delete_upload_dir($id) ? 'deleted' : 'failed'][] = $id;
    }
    return $result;
}

/**
 * Generate a random filename preserving the original extension.
 *
 * @param string $original_name
 * @return string e.g. "a1b2c3d4e5f6.pdf"
 */
function rcmi_tickets_random_filename($original_name) {
    $ext = pathinfo($original_name, PATHINFO_EXTENSION);
    $random = bin2hex(random_bytes(8));
    return $ext ? $random . '.' . $ext : $random;
}

/**
 * Load a single attachment row.
 *
 * @param int $id
 * @return array|null
 */
function rcmi_tickets_load_attachment($id) {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}rcmi_ticket_attachments WHERE id = %d",
        (int) $id
    ), ARRAY_A);
    if (!$row) {
        return null;
    }
    $row['id'] = (int) $row['id'];
    $row['ticket_id'] = $row['ticket_id'] !== null ? (int) $row['ticket_id'] : null;
    $row['comment_id'] = $row['comment_id'] !== null ? (int) $row['comment_id'] : null;
    $row['uploader_id'] = isset($row['uploader_id']) && $row['uploader_id'] !== null ? (int) $row['uploader_id'] : null;
    $row['size'] = (int) $row['size'];
    return $row;
}

/**
 * Get the absolute file path for an attachment.
 *
 * @param array $attachment Attachment row.
 * @return string Absolute path.
 */
function rcmi_tickets_attachment_path($attachment) {
    $ticket_id = $attachment['ticket_id'] ?: 0;
    return trailingslashit(rcmi_tickets_upload_root()) . $ticket_id . '/' . $attachment['file_path'];
}

/**
 * Format an attachment for API response.
 */
function rcmi_tickets_format_attachment($row) {
    return [
        'id'            => (int) $row['id'],
        'ticket_id'     => $row['ticket_id'],
        'comment_id'    => $row['comment_id'],
        'uploader_id'   => $row['uploader_id'] ?? null,
        'original_name' => $row['original_name'],
        'mime_type'     => $row['mime_type'],
        'size'          => (int) $row['size'],
    ];
}

/**
 * From the file IDs sent with a new comment, keep those its author uploaded to
 * this ticket and hasn't posted. Any other ID would take a file from elsewhere.
 *
 * @return int[]
 */
function rcmi_tickets_postable_attachment_ids($ids, $ticket_id, $uploader_id) {
    global $wpdb;
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) $ids))));
    if (!$ids) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '%d'));
    return array_map('intval', $wpdb->get_col($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}rcmi_ticket_attachments
         WHERE id IN ($placeholders) AND ticket_id = %d AND uploader_id = %d AND comment_id IS NULL
         ORDER BY id",
        array_merge($ids, [(int) $ticket_id, (int) $uploader_id])
    )));
}

// ── permission callbacks ─────────────────────────────────────────────

function rcmi_tickets_perm_attachment_upload($request) {
    $ticket = rcmi_tickets_load_ticket($request['ticket_id']);
    if (!$ticket) {
        return new WP_Error('rcmi_tickets_not_found', 'Ticket not found.', ['status' => 404]);
    }
    return rcmi_tickets_can(get_current_user_id(), 'view', $ticket);
}

function rcmi_tickets_perm_attachment_delete($request) {
    $attachment = rcmi_tickets_load_attachment($request['id']);
    if (!$attachment) {
        return new WP_Error('rcmi_tickets_attachment_not_found', 'Attachment not found.', ['status' => 404]);
    }
    $user_id = get_current_user_id();

    // The uploader can delete their own file
    if (isset($attachment['uploader_id']) && (int) $attachment['uploader_id'] === $user_id) {
        return true;
    }

    // Managers can delete any attachment
    if (rcmi_tickets_can($user_id, 'manage')) {
        return true;
    }

    // Ticket requestor can delete ticket-level attachments
    if ($attachment['ticket_id']) {
        $ticket = rcmi_tickets_load_ticket($attachment['ticket_id']);
        if ($ticket && (int) $ticket['author_id'] === $user_id) {
            return true;
        }
    }

    // Comment author can delete comment-level attachments
    if ($attachment['comment_id']) {
        global $wpdb;
        $comment_user = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT user_id FROM {$wpdb->prefix}rcmi_ticket_comments WHERE id = %d",
            $attachment['comment_id']
        ));
        if ($comment_user === $user_id) {
            return true;
        }
    }

    return false;
}

function rcmi_tickets_perm_attachment_download($request) {
    $attachment = rcmi_tickets_load_attachment($request['id']);
    if (!$attachment) {
        return new WP_Error('rcmi_tickets_attachment_not_found', 'Attachment not found.', ['status' => 404]);
    }

    // Determine the ticket for view-access check
    $ticket_id = $attachment['ticket_id'];
    if (!$ticket_id && $attachment['comment_id']) {
        global $wpdb;
        $ticket_id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT ticket_id FROM {$wpdb->prefix}rcmi_ticket_comments WHERE id = %d",
            $attachment['comment_id']
        ));
    }
    if (!$ticket_id) {
        return new WP_Error('rcmi_tickets_not_found', 'Associated ticket not found.', ['status' => 404]);
    }

    $ticket = rcmi_tickets_load_ticket($ticket_id);
    if (!$ticket) {
        return new WP_Error('rcmi_tickets_not_found', 'Ticket not found.', ['status' => 404]);
    }

    $token = (string) $request->get_param('token');
    if ($token !== '') {
        $validated = rcmi_tickets_validate_view_token($ticket_id, $token);
        if (!is_wp_error($validated)) {
            return true;
        }
        if (!get_current_user_id()) {
            return $validated;
        }
    }

    return rcmi_tickets_can(get_current_user_id(), 'view', $ticket);
}

// ── handlers ─────────────────────────────────────────────────────────

function rcmi_tickets_handle_attachment_upload($request) {
    global $wpdb;
    $ticket_id = (int) $request['ticket_id'];

    $files = $request->get_file_params();

    // Multi-file upload: field name "files[]" → PHP normalizes to arrays
    if (!empty($files['files']) && is_array($files['files']['error'])) {
        $results = [];
        $errors = [];
        $count = count($files['files']['error']);
        for ($i = 0; $i < $count; $i++) {
            if ($files['files']['error'][$i] !== UPLOAD_ERR_OK) {
                $errors[] = ['name' => $files['files']['name'][$i], 'error' => 'Upload error code ' . $files['files']['error'][$i]];
                continue;
            }
            $single = [
                'name'     => $files['files']['name'][$i],
                'tmp_name' => $files['files']['tmp_name'][$i],
                'type'     => $files['files']['type'][$i],
                'size'     => (int) $files['files']['size'][$i],
                'error'    => UPLOAD_ERR_OK,
            ];
            $res = rcmi_tickets_save_one_attachment($ticket_id, $single);
            if (is_wp_error($res)) {
                $errors[] = ['name' => $single['name'], 'error' => $res->get_error_message()];
            } else {
                $results[] = $res;
            }
        }
        return new WP_REST_Response(['items' => $results, 'errors' => $errors], 201);
    }

    // Single-file upload: field name "file"
    if (!empty($files['file']) && $files['file']['error'] === UPLOAD_ERR_OK) {
        return rcmi_tickets_save_one_attachment($ticket_id, $files['file']);
    }

    // No raw-body fallback: the Content-Type header is client-controlled
    // and can be spoofed to bypass MIME validation. Require multipart upload.
    return new WP_Error('rcmi_tickets_no_file', 'No file uploaded. Use multipart/form-data.', ['status' => 400]);
}

/**
 * The allowed type an uploaded file really is, or '' if it isn't allowed. The
 * type the browser sends is only a claim, so it counts only where PHP can't
 * look inside files.
 */
function rcmi_tickets_detect_upload_type($path, $name, $claimed_type) {
    $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
    return rcmi_tickets_allowed_upload_type($finfo ? finfo_file($finfo, $path) : $claimed_type, $name);
}

/**
 * Turn what PHP reports for a file into one of the allowed types, or ''.
 */
function rcmi_tickets_allowed_upload_type($mime, $name) {
    $allowed = rcmi_tickets_allowed_mime_types();
    // People download a file under its own name, and PHP sees a .vbs or .ps1
    // script as plain text. So the name has to be one of the allowed kinds too.
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, rcmi_tickets_allowed_upload_extensions(), true)) {
        return '';
    }

    // Google Docs files can be reported as their type written twice (PHP bug 77784).
    $mime = preg_replace('/^(.+)\1$/', '$1', (string) $mime);

    // Office files can be reported as the container they are saved in, and text
    // files by what the text looks like. The name settles which kind it is.
    $office = '#^application/(zip|octet-stream|encrypted|CDFV2(-.*)?|x-ole-storage|vnd\.ms-office)$#';
    $text = '#^(text|message)/|^application/csv$#';
    if ((in_array($ext, ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt'], true) && preg_match($office, $mime))
        || (in_array($ext, ['txt', 'csv'], true) && preg_match($text, $mime))) {
        return array_search($ext, $allowed, true);
    }

    return isset($allowed[$mime]) ? $mime : '';
}

/**
 * Save a single uploaded file (shared by single + multi-file paths, signed-in
 * and guest).
 */
function rcmi_tickets_save_one_attachment($ticket_id, $file, $uploader_id = 0) {
    global $wpdb;

    $original_name = $file['name'];
    $tmp_path = $file['tmp_name'];
    $size = (int) $file['size'];

    // Validate size
    if ($size > rcmi_tickets_max_upload_size()) {
        return new WP_Error('rcmi_tickets_file_too_large', 'File exceeds 10MB limit.', ['status' => 413]);
    }
    if ($size < 1) {
        return new WP_Error('rcmi_tickets_file_empty', 'File is empty.', ['status' => 400]);
    }

    // Verify the file is a real upload (security: prevent local file inclusion)
    if (!is_uploaded_file($tmp_path)) {
        return new WP_Error('rcmi_tickets_invalid_upload', 'Invalid upload.', ['status' => 400]);
    }

    $mime = rcmi_tickets_detect_upload_type($tmp_path, $original_name, $file['type']);
    if ($mime === '') {
        return new WP_Error('rcmi_tickets_file_type_not_allowed', 'File type not allowed.', ['status' => 415]);
    }

    $dir = rcmi_tickets_upload_dir($ticket_id);
    if (is_wp_error($dir)) {
        return $dir;
    }
    // The stored extension comes from the checked type, not the sender's file
    // name, so nothing a web server could run is ever saved.
    $filename = rcmi_tickets_random_filename('file.' . rcmi_tickets_allowed_mime_types()[$mime]);
    $dest = trailingslashit($dir['path']) . $filename;

    if (!move_uploaded_file($tmp_path, $dest)) {
        return new WP_Error('rcmi_tickets_upload_failed', 'Failed to move uploaded file.', ['status' => 500]);
    }

    $wpdb->insert($wpdb->prefix . 'rcmi_ticket_attachments', [
        'ticket_id'     => $ticket_id,
        'comment_id'    => null,
        'uploader_id'   => $uploader_id ?: get_current_user_id(),
        'file_path'     => $filename,
        'original_name' => $original_name,
        'mime_type'     => $mime,
        'size'          => $size,
    ], ['%d', null, '%d', '%s', '%s', '%s', '%d']);

    $id = (int) $wpdb->insert_id;
    if (!$id) {
        @unlink($dest);
        return new WP_Error('rcmi_tickets_db_failed', 'Failed to record attachment.', ['status' => 500]);
    }

    $row = rcmi_tickets_load_attachment($id);
    return rcmi_tickets_format_attachment($row);
}

function rcmi_tickets_handle_attachment_delete($request) {
    global $wpdb;
    $attachment = rcmi_tickets_load_attachment($request['id']);
    $id = (int) $request['id'];

    // Remove file from disk
    $path = rcmi_tickets_attachment_path($attachment);
    if (file_exists($path)) {
        @unlink($path);
    }

    // Remove DB row
    $wpdb->delete($wpdb->prefix . 'rcmi_ticket_attachments', ['id' => $id], ['%d']);

    return new WP_REST_Response(['deleted' => true, 'id' => $id], 200);
}

/**
 * A file's name as it can go in the download header. A quote there would end
 * the name early, and what follows could give the file another one.
 */
function rcmi_tickets_download_name($original_name) {
    return str_replace(['"', '\\'], '_', $original_name);
}

function rcmi_tickets_handle_attachment_download($request) {
    $attachment = rcmi_tickets_load_attachment($request['id']);
    $path = rcmi_tickets_attachment_path($attachment);

    if (!file_exists($path) || !is_readable($path)) {
        return new WP_Error('rcmi_tickets_file_missing', 'File not found on disk.', ['status' => 404]);
    }

    // Stream the file with proper headers
    nocache_headers();
    header('Content-Type: ' . $attachment['mime_type']);
    header('Content-Disposition: attachment; filename="' . rcmi_tickets_download_name($attachment['original_name']) . '"');
    header('Content-Length: ' . $attachment['size']);

    readfile($path);
    exit;
}
