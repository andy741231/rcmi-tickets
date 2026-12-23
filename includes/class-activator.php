<?php
/**
 * Database schema for RCMI Tickets.
 *
 * Creates the custom tables owned by the plugin via dbDelta.
 * Versioned via the `rcmi_tickets_db_version` option so schema upgrades
 * re-run dbDelta when the version constant is bumped.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Current schema version. Bump this when the schema changes; dbDelta will
 * re-run on the next admin request to bring tables up to date.
 */
if (!defined('RCMI_TICKETS_DB_VERSION')) {
    define('RCMI_TICKETS_DB_VERSION', '17');
}

/**
 * Build the dbDelta statements for all plugin tables.
 *
 * dbDelta is picky: each statement on its own line, two spaces after
 * PRIMARY KEY, lowercase `key` in index clauses, no trailing commas in
 * column lists inside KEY().
 *
 * @return string[] Map of table key => CREATE TABLE statement.
 */
function rcmi_tickets_schema_statements() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    $prefix = $wpdb->prefix;

    return [
        'tickets' => "CREATE TABLE {$prefix}rcmi_tickets (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            author_id BIGINT UNSIGNED NOT NULL,
            title VARCHAR(255) NOT NULL,
            description LONGTEXT NULL,
            description_text LONGTEXT NULL,
            status VARCHAR(50) NOT NULL DEFAULT 'Received',
            due_date DATE NULL,
            revision_token_hash VARCHAR(64) NULL,
            revision_token_expires DATETIME NULL,
            view_token_hash VARCHAR(64) NULL,
            view_token_expires DATETIME NULL,
            submitter_name VARCHAR(255) NULL,
            submitter_email VARCHAR(255) NULL,
            updated_by BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY status (status),
            KEY author_id (author_id),
            KEY created_at (created_at)
        ) {$charset_collate};",

        'assignees' => "CREATE TABLE {$prefix}rcmi_ticket_assignees (
            ticket_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (ticket_id, user_id)
        ) {$charset_collate};",

        'comments' => "CREATE TABLE {$prefix}rcmi_ticket_comments (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ticket_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            body LONGTEXT NULL,
            parent_id BIGINT UNSIGNED NULL,
            pinned TINYINT(1) NOT NULL DEFAULT 0,
            mentions TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY ticket_created (ticket_id, created_at),
            KEY parent_id (parent_id)
        ) {$charset_collate};",

        'reactions' => "CREATE TABLE {$prefix}rcmi_ticket_comment_reactions (
            comment_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            type VARCHAR(10) NOT NULL,
            PRIMARY KEY  (comment_id, user_id)
        ) {$charset_collate};",

        'attachments' => "CREATE TABLE {$prefix}rcmi_ticket_attachments (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ticket_id BIGINT UNSIGNED NULL,
            comment_id BIGINT UNSIGNED NULL,
            uploader_id BIGINT UNSIGNED NULL,
            file_path VARCHAR(255) NOT NULL,
            original_name VARCHAR(255) NOT NULL,
            mime_type VARCHAR(100) NOT NULL DEFAULT '',
            size BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY ticket_id (ticket_id),
            KEY comment_id (comment_id)
        ) {$charset_collate};",

        'tags' => "CREATE TABLE {$prefix}rcmi_ticket_tags (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            slug VARCHAR(100) NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY name (name),
            UNIQUE KEY slug (slug)
        ) {$charset_collate};",

        'tag_map' => "CREATE TABLE {$prefix}rcmi_ticket_tag_map (
            ticket_id BIGINT UNSIGNED NOT NULL,
            tag_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (ticket_id, tag_id)
        ) {$charset_collate};",

        // ── Schema v3: dynamic form builder + approval chains ───────────

        'form_fields' => "CREATE TABLE {$prefix}rcmi_form_fields (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            field_key VARCHAR(100) NOT NULL,
            label VARCHAR(255) NOT NULL,
            type VARCHAR(20) NOT NULL,
            required TINYINT(1) NOT NULL DEFAULT 0,
            sort_order INT UNSIGNED NOT NULL DEFAULT 0,
            config LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY field_key (field_key),
            KEY sort_order (sort_order)
        ) {$charset_collate};",

        'form_answers' => "CREATE TABLE {$prefix}rcmi_form_answers (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ticket_id BIGINT UNSIGNED NOT NULL,
            field_id BIGINT UNSIGNED NOT NULL,
            value LONGTEXT NULL,
            PRIMARY KEY  (id),
            KEY ticket_id (ticket_id),
            KEY field_id (field_id)
        ) {$charset_collate};",

        'approval_chains' => "CREATE TABLE {$prefix}rcmi_approval_chains (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(150) NOT NULL,
            description TEXT NULL,
            trigger_field_key VARCHAR(100) NULL,
            trigger_value VARCHAR(255) NULL,
            on_reject VARCHAR(20) NOT NULL DEFAULT 'restart',
            completion_message TEXT NULL,
            completion_assignee_id BIGINT UNSIGNED NULL,
            default_assignee_ids TEXT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            survey_enabled TINYINT(1) NOT NULL DEFAULT 1,
            completion_email_enabled TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY trigger_field_key (trigger_field_key),
            KEY is_active (is_active)
        ) {$charset_collate};",

        'approval_steps' => "CREATE TABLE {$prefix}rcmi_approval_steps (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            chain_id BIGINT UNSIGNED NOT NULL,
            sort_order INT UNSIGNED NOT NULL DEFAULT 0,
            approver_type VARCHAR(10) NOT NULL,
            approver_user_id BIGINT UNSIGNED NULL,
            approver_role VARCHAR(100) NULL,
            name VARCHAR(150) NULL,
            PRIMARY KEY  (id),
            KEY chain_id (chain_id),
            KEY sort_order (sort_order)
        ) {$charset_collate};",

        'ticket_approvals' => "CREATE TABLE {$prefix}rcmi_ticket_approvals (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ticket_id BIGINT UNSIGNED NOT NULL,
            chain_id BIGINT UNSIGNED NOT NULL,
            step_id BIGINT UNSIGNED NOT NULL,
            sort_order INT UNSIGNED NOT NULL DEFAULT 0,
            cycle INT UNSIGNED NOT NULL DEFAULT 1,
            approver_user_id BIGINT UNSIGNED NULL,
            approver_role VARCHAR(100) NULL,
            status VARCHAR(15) NOT NULL DEFAULT 'pending',
            decided_at DATETIME NULL,
            decided_by BIGINT UNSIGNED NULL,
            comment TEXT NULL,
            token CHAR(64) NULL,
            token_expires DATETIME NULL,
            PRIMARY KEY  (id),
            KEY ticket_id (ticket_id),
            KEY chain_id (chain_id),
            KEY approver_user_id (approver_user_id),
            KEY status (status)
        ) {$charset_collate};",

        // ── Schema v6: auto-tag rules ───────────────────────────────────

        'tag_rules' => "CREATE TABLE {$prefix}rcmi_tag_rules (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            field_key VARCHAR(100) NOT NULL,
            operator VARCHAR(20) NOT NULL DEFAULT 'equals',
            value VARCHAR(255) NOT NULL,
            tag_name VARCHAR(100) NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY field_key (field_key),
            KEY is_active (is_active)
        ) {$charset_collate};",

        // ── Schema v12: status change log ──────────────────────────────

        'status_log' => "CREATE TABLE {$prefix}rcmi_ticket_status_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ticket_id BIGINT UNSIGNED NOT NULL,
            old_status VARCHAR(50) NOT NULL DEFAULT '',
            new_status VARCHAR(50) NOT NULL,
            changed_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            changed_at DATETIME NOT NULL,
            message TEXT NULL,
            PRIMARY KEY  (id),
            KEY ticket_id (ticket_id),
            KEY changed_at (changed_at)
        ) {$charset_collate};",

        // ── Schema v14: customer-satisfaction survey ────────────────────

        'survey_fields' => "CREATE TABLE {$prefix}rcmi_survey_fields (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            field_key VARCHAR(100) NOT NULL,
            label VARCHAR(255) NOT NULL,
            type VARCHAR(20) NOT NULL,
            required TINYINT(1) NOT NULL DEFAULT 0,
            sort_order INT UNSIGNED NOT NULL DEFAULT 0,
            config LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY field_key (field_key),
            KEY sort_order (sort_order)
        ) {$charset_collate};",

        'survey_responses' => "CREATE TABLE {$prefix}rcmi_survey_responses (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ticket_id BIGINT UNSIGNED NOT NULL,
            respondent_user_id BIGINT UNSIGNED NULL,
            respondent_email VARCHAR(255) NULL,
            submitted_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY ticket_id (ticket_id)
        ) {$charset_collate};",

        'survey_answers' => "CREATE TABLE {$prefix}rcmi_survey_answers (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            response_id BIGINT UNSIGNED NOT NULL,
            field_id BIGINT UNSIGNED NOT NULL,
            field_key VARCHAR(100) NOT NULL,
            label VARCHAR(255) NOT NULL,
            type VARCHAR(20) NOT NULL,
            value LONGTEXT NULL,
            PRIMARY KEY  (id),
            KEY response_id (response_id)
        ) {$charset_collate};",

        'survey_emails' => "CREATE TABLE {$prefix}rcmi_survey_emails (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ticket_id BIGINT UNSIGNED NOT NULL,
            kind VARCHAR(20) NOT NULL,
            recipient VARCHAR(255) NOT NULL,
            sent_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            sent_at DATETIME NOT NULL,
            success TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY ticket_id (ticket_id)
        ) {$charset_collate};",

        // ── Schema v15: linked tickets ──────────────────────────────────
        // Symmetric pairs — ticket_id always holds the smaller id so a
        // link between A and B can only be stored once.

        'ticket_links' => "CREATE TABLE {$prefix}rcmi_ticket_links (
            ticket_id BIGINT UNSIGNED NOT NULL,
            linked_ticket_id BIGINT UNSIGNED NOT NULL,
            created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (ticket_id, linked_ticket_id),
            KEY linked_ticket_id (linked_ticket_id)
        ) {$charset_collate};",
    ];
}

/**
 * Create / upgrade all ticket tables. Safe to call repeatedly — dbDelta
 * only applies diffs. Called on activation and on version bump.
 */
function rcmi_tickets_create_tables() {
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    foreach (rcmi_tickets_schema_statements() as $statement) {
        dbDelta($statement);
    }

    // dbDelta doesn't add new columns to existing tables — handle migrations
    rcmi_tickets_run_schema_migrations();

    update_option('rcmi_tickets_db_version', RCMI_TICKETS_DB_VERSION);
}

/**
 * Manual column additions for schema upgrades (dbDelta only adds columns
 * to new tables, not existing ones).
 */
function rcmi_tickets_run_schema_migrations() {
    global $wpdb;

    // v7: add completion_message to approval_chains
    $has_completion = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}rcmi_approval_chains LIKE 'completion_message'");
    if (!$has_completion) {
        $wpdb->query("ALTER TABLE {$wpdb->prefix}rcmi_approval_chains ADD COLUMN completion_message TEXT NULL AFTER on_reject");
    }

    $has_completion_assignee = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}rcmi_approval_chains LIKE 'completion_assignee_id'");
    if (!$has_completion_assignee) {
        $wpdb->query("ALTER TABLE {$wpdb->prefix}rcmi_approval_chains ADD COLUMN completion_assignee_id BIGINT UNSIGNED NULL AFTER completion_message");
    }

    $has_revision_token_hash = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}rcmi_tickets LIKE 'revision_token_hash'");
    if (!$has_revision_token_hash) {
        $wpdb->query("ALTER TABLE {$wpdb->prefix}rcmi_tickets ADD COLUMN revision_token_hash VARCHAR(64) NULL AFTER due_date");
    }
    $has_revision_token_expires = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}rcmi_tickets LIKE 'revision_token_expires'");
    if (!$has_revision_token_expires) {
        $wpdb->query("ALTER TABLE {$wpdb->prefix}rcmi_tickets ADD COLUMN revision_token_expires DATETIME NULL AFTER revision_token_hash");
    }

    // v10: view token for public ticket receipt emails
    $has_view_token_hash = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}rcmi_tickets LIKE 'view_token_hash'");
    if (!$has_view_token_hash) {
        $wpdb->query("ALTER TABLE {$wpdb->prefix}rcmi_tickets ADD COLUMN view_token_hash VARCHAR(64) NULL AFTER revision_token_expires");
    }
    $has_view_token_expires = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}rcmi_tickets LIKE 'view_token_expires'");
    if (!$has_view_token_expires) {
        $wpdb->query("ALTER TABLE {$wpdb->prefix}rcmi_tickets ADD COLUMN view_token_expires DATETIME NULL AFTER view_token_hash");
    }

    // v11: store the external submitter's own name/email per ticket (author_id
    // points at a shared "Guest Submitter" account for all public tickets, so
    // per-ticket identity must live in its own columns). "author_id" is the
    // DB column name for the requestor's WP user ID.
    $has_submitter_name = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}rcmi_tickets LIKE 'submitter_name'");
    if (!$has_submitter_name) {
        $wpdb->query("ALTER TABLE {$wpdb->prefix}rcmi_tickets ADD COLUMN submitter_name VARCHAR(255) NULL AFTER view_token_expires");
    }
    $has_submitter_email = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}rcmi_tickets LIKE 'submitter_email'");
    if (!$has_submitter_email) {
        $wpdb->query("ALTER TABLE {$wpdb->prefix}rcmi_tickets ADD COLUMN submitter_email VARCHAR(255) NULL AFTER submitter_name");
    }

    // v12: backfill default assignees for existing tickets that belong to chains
    // with a completion_assignee_id set, so their assignees appear in the sidebar
    // and timeline. Once only: run again on a later upgrade, it would put back
    // people who have since been taken off their tickets.
    if (version_compare((string) get_option('rcmi_tickets_db_version', '0'), '12', '<')) {
        $wpdb->query("
            INSERT IGNORE INTO {$wpdb->prefix}rcmi_ticket_assignees (ticket_id, user_id)
            SELECT DISTINCT a.ticket_id, c.completion_assignee_id
            FROM {$wpdb->prefix}rcmi_ticket_approvals a
            JOIN {$wpdb->prefix}rcmi_approval_chains c ON c.id = a.chain_id
            WHERE c.completion_assignee_id IS NOT NULL AND c.completion_assignee_id > 0
        ");
    }

    // v13: archived flag for "Ticket Heaven" (completed tickets sent to archive)
    $has_archived = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}rcmi_tickets LIKE 'archived'");
    if (!$has_archived) {
        $wpdb->query("ALTER TABLE {$wpdb->prefix}rcmi_tickets ADD COLUMN archived TINYINT(1) NOT NULL DEFAULT 0 AFTER status");
    }

    // v14: per-chain opt-out for the satisfaction survey (on by default)
    $has_survey_enabled = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}rcmi_approval_chains LIKE 'survey_enabled'");
    if (!$has_survey_enabled) {
        $wpdb->query("ALTER TABLE {$wpdb->prefix}rcmi_approval_chains ADD COLUMN survey_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER is_active");
    }

    // v16: per-chain opt-out for the completion message (on by default)
    $has_completion_email_enabled = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}rcmi_approval_chains LIKE 'completion_email_enabled'");
    if (!$has_completion_email_enabled) {
        $wpdb->query("ALTER TABLE {$wpdb->prefix}rcmi_approval_chains ADD COLUMN completion_email_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER survey_enabled");
    }

    // v17: several default assignees per chain, as a JSON list of user IDs.
    // NULL until a chain is next saved: see rcmi_tickets_chain_default_assignees().
    $has_default_assignees = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}rcmi_approval_chains LIKE 'default_assignee_ids'");
    if (!$has_default_assignees) {
        $wpdb->query("ALTER TABLE {$wpdb->prefix}rcmi_approval_chains ADD COLUMN default_assignee_ids TEXT NULL AFTER completion_assignee_id");
    }
}

/**
 * Run schema upgrade if the stored version is behind the code version.
 * Hooked on admin_init so upgrades apply without a manual re-activation.
 */
function rcmi_tickets_maybe_upgrade_schema() {
    $installed = get_option('rcmi_tickets_db_version', '0');
    if (version_compare((string) $installed, RCMI_TICKETS_DB_VERSION, '<')) {
        rcmi_tickets_create_tables();
    }
}
add_action('admin_init', 'rcmi_tickets_maybe_upgrade_schema');
