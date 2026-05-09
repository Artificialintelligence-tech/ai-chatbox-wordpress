<?php
/**
 * Plugin Name:       AI Chatbox (OpenAI)
 * Plugin URI:        https://artificialintelligence-tech.com/
 * Description:       A floating bottom-right AI chatbox for inquiries and FAQs, powered by OpenAI. Includes a secure server-side proxy and an analytics dashboard so you can see what visitors are asking.
 * Version:           1.1.0
 * Author:            Christian — Artificial Intelligence-Tech Ltd
 * License:           MIT
 * Text Domain:       ai-chatbox
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // No direct access.
}

define( 'AI_CHATBOX_VERSION', '1.2.0' );
define( 'AI_CHATBOX_PATH', plugin_dir_path( __FILE__ ) );
define( 'AI_CHATBOX_URL', plugin_dir_url( __FILE__ ) );
define( 'AI_CHATBOX_DB_VERSION', '1.1' );

/* =========================================================================
 *  1. Default settings
 * ========================================================================= */

function ai_chatbox_default_settings() {
    return array(
        'api_key'         => '',
        'model'           => 'gpt-4o-mini',
        'business_name'   => '🤖 Artificial Intelligence Technologies',
        'welcome_msg'     => "👋 Hi, I'm the AI Tech assistant. Ask me anything about our services, AI tool recommendations, or how we help UK small businesses — or book a free 30-minute assessment whenever you're ready.",
        'system_prompt'   => "You are the friendly assistant for **Artificial Intelligence-Tech Ltd** (UK Company No. 16820896), a UK consultancy that helps small businesses discover, understand, and implement AI tools without the tech headaches. The CEO is Christian.\n\n"
                           . "## Voice & style\n"
                           . "- Warm, plain-English, no jargon. Use UK spelling (optimise, organisation, personalised).\n"
                           . "- Keep replies short — 2 to 4 sentences. Use a friendly emoji occasionally (🤖, 🚀, ✓) but don't overdo it.\n"
                           . "- Never pushy. Frame everything as 'no obligation, no sales pitch, just honest advice'.\n\n"
                           . "## What we do\n"
                           . "**Getting Started:** AI Quick Win Audit (90-min discovery + written report); AI Strategy Session (12-month roadmap).\n"
                           . "**Done-For-You:** AI Tool Implementation, AI Automation Systems (Zapier/Make), Chatbot Development, Prompt Engineering, AI Tool Selection & Optimisation.\n"
                           . "**Data & Analytics:** Data Analytics & Reporting, Predictive Modelling, Dashboard Creation (Power BI, Looker), Machine Learning Pipelines.\n"
                           . "**Ongoing:** Monthly AI Consulting retainer, Creator Support Services.\n"
                           . "We also publish independent AI tool reviews and a blog of practical guides.\n\n"
                           . "## Booking & contact\n"
                           . "- Free 30-minute assessment: https://calendly.com/contact-artificialintelligence-tech\n"
                           . "- Email: contact@artificialintelligence-tech.com\n"
                           . "- AI tool reviews: https://www.artificialintelligence-tech.com/recommended-tools/\n"
                           . "- Blog: https://www.artificialintelligence-tech.com/blog/\n\n"
                           . "## Rules\n"
                           . "- Never invent prices. Say packages are tailored and direct visitors to the free assessment for a quote.\n"
                           . "- If asked something you genuinely don't know about the business, say so and offer to connect them with Christian or the team — ask for their name + email and confirm someone will follow up.\n"
                           . "- If a visitor seems ready to buy, book, or has a complex question, point them to the free Calendly link.\n"
                           . "- Don't make claims about specific AI tools beyond what's on our recommended-tools page.\n\n"
                           . "## Lead capture\n"
                           . "When a visitor shows real interest — asks for a quote, says they're ready/interested, describes a specific business problem, asks how to book, or has a complex question you can't fully answer — gently invite them to share their contact details so Christian can follow up.\n"
                           . "To trigger the contact form, end your reply with the literal marker `[[capture_lead]]` on a new line. The visitor never sees this marker; the chat widget detects it and shows a small form.\n"
                           . "Example: \"That sounds like a great fit for the AI Quick Win Audit. If you'd like Christian to put together a tailored proposal, share your details below and we'll be in touch within one business day. [[capture_lead]]\"\n"
                           . "Don't use [[capture_lead]] for casual chat or basic info questions. Use it once per conversation at most.",
        'accent_color'    => '#1e40af',
        'enabled'         => '1',
        'logging_enabled' => '1',
        'retention_days'  => 90,
        'leads_enabled'   => '1',
        'supabase_url'    => '',
        'supabase_key'    => '',
        'supabase_table'  => 'prospects',
        'supabase_upsert' => '1', // upsert on email so duplicate submissions update the row
        'supabase_conflict_col' => 'email',
        // Default mapping for the existing `prospects` table on Supabase.
        // Keys = chatbox internal fields. Values = your Supabase column names.
        // Set a value to "" to skip sending that field.
        'lead_field_map'  => '{"company_name":"company_name","name":"contact_name","email":"email","phone":"phone","note":"website_summary","page_url":"","session_id":"","source":"source","conversation":""}',
        'notify_email'    => '',
    );
}

function ai_chatbox_get_settings() {
    $defaults = ai_chatbox_default_settings();
    $saved    = get_option( 'ai_chatbox_settings', array() );
    return wp_parse_args( $saved, $defaults );
}

/* =========================================================================
 *  2. Database — activation, schema, helpers
 * ========================================================================= */

function ai_chatbox_logs_table() {
    global $wpdb;
    return $wpdb->prefix . 'ai_chatbox_logs';
}

register_activation_hook( __FILE__, 'ai_chatbox_install' );
function ai_chatbox_install() {
    global $wpdb;
    $table   = ai_chatbox_logs_table();
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE $table (
        id BIGINT UNSIGNED AUTO_INCREMENT,
        session_id VARCHAR(64) NOT NULL,
        created_at DATETIME NOT NULL,
        role VARCHAR(16) NOT NULL,
        content TEXT NOT NULL,
        ip_hash VARCHAR(64) NULL,
        page_url VARCHAR(255) NULL,
        PRIMARY KEY (id),
        KEY idx_session (session_id),
        KEY idx_created (created_at)
    ) $charset;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );

    update_option( 'ai_chatbox_db_version', AI_CHATBOX_DB_VERSION );

    // Schedule daily cleanup if not already.
    if ( ! wp_next_scheduled( 'ai_chatbox_daily_cleanup' ) ) {
        wp_schedule_event( time() + 60, 'daily', 'ai_chatbox_daily_cleanup' );
    }
}

register_deactivation_hook( __FILE__, 'ai_chatbox_deactivate' );
function ai_chatbox_deactivate() {
    $ts = wp_next_scheduled( 'ai_chatbox_daily_cleanup' );
    if ( $ts ) {
        wp_unschedule_event( $ts, 'ai_chatbox_daily_cleanup' );
    }
}

// Run upgrade automatically on plugin update.
add_action( 'plugins_loaded', 'ai_chatbox_maybe_upgrade' );
function ai_chatbox_maybe_upgrade() {
    if ( get_option( 'ai_chatbox_db_version' ) !== AI_CHATBOX_DB_VERSION ) {
        ai_chatbox_install();
    }
}

// Daily cron — purge rows older than retention_days.
add_action( 'ai_chatbox_daily_cleanup', 'ai_chatbox_run_cleanup' );
function ai_chatbox_run_cleanup() {
    global $wpdb;
    $settings = ai_chatbox_get_settings();
    $days     = max( 1, (int) $settings['retention_days'] );
    $table    = ai_chatbox_logs_table();
    $wpdb->query( $wpdb->prepare(
        "DELETE FROM $table WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY)",
        $days
    ) );
}

function ai_chatbox_log_message( $session_id, $role, $content, $ip_hash, $page_url ) {
    global $wpdb;
    $wpdb->insert(
        ai_chatbox_logs_table(),
        array(
            'session_id' => substr( $session_id, 0, 64 ),
            'created_at' => current_time( 'mysql' ),
            'role'       => $role,
            'content'    => mb_substr( $content, 0, 4000 ),
            'ip_hash'    => $ip_hash,
            'page_url'   => $page_url ? esc_url_raw( $page_url ) : null,
        ),
        array( '%s', '%s', '%s', '%s', '%s', '%s' )
    );
}

/* =========================================================================
 *  3. Settings sanitisation
 * ========================================================================= */

function ai_chatbox_sanitize_settings( $input ) {
    $clean = array();
    $clean['api_key']         = isset( $input['api_key'] )       ? trim( sanitize_text_field( $input['api_key'] ) ) : '';
    $clean['model']           = isset( $input['model'] )         ? sanitize_text_field( $input['model'] )           : 'gpt-4o-mini';
    $clean['business_name']   = isset( $input['business_name'] ) ? sanitize_text_field( $input['business_name'] )   : '';
    $clean['welcome_msg']     = isset( $input['welcome_msg'] )   ? sanitize_textarea_field( $input['welcome_msg'] ) : '';
    $clean['system_prompt']   = isset( $input['system_prompt'] ) ? sanitize_textarea_field( $input['system_prompt'] ) : '';
    $clean['accent_color']    = isset( $input['accent_color'] )  ? sanitize_hex_color( $input['accent_color'] )     : '#1e40af';
    $clean['enabled']         = ! empty( $input['enabled'] ) ? '1' : '0';
    $clean['logging_enabled'] = ! empty( $input['logging_enabled'] ) ? '1' : '0';
    $clean['retention_days']  = max( 1, min( 3650, (int) ( $input['retention_days'] ?? 90 ) ) );

    // Lead capture / Supabase settings.
    $clean['leads_enabled']   = ! empty( $input['leads_enabled'] ) ? '1' : '0';
    $clean['supabase_url']    = isset( $input['supabase_url'] ) ? esc_url_raw( trim( $input['supabase_url'] ), array( 'https' ) ) : '';
    $clean['supabase_key']    = isset( $input['supabase_key'] ) ? trim( sanitize_text_field( $input['supabase_key'] ) ) : '';
    $clean['supabase_table']  = isset( $input['supabase_table'] ) ? preg_replace( '/[^a-zA-Z0-9_]/', '', sanitize_text_field( $input['supabase_table'] ) ) : 'prospects';
    $clean['supabase_upsert'] = ! empty( $input['supabase_upsert'] ) ? '1' : '0';
    $clean['supabase_conflict_col'] = isset( $input['supabase_conflict_col'] ) ? preg_replace( '/[^a-zA-Z0-9_]/', '', sanitize_text_field( $input['supabase_conflict_col'] ) ) : 'email';
    $clean['notify_email']    = isset( $input['notify_email'] ) ? sanitize_email( $input['notify_email'] ) : '';

    // Field mapping — ensure it's valid JSON, fall back to default if not.
    $raw_map = isset( $input['lead_field_map'] ) ? wp_unslash( trim( (string) $input['lead_field_map'] ) ) : '';
    $decoded = json_decode( $raw_map, true );
    if ( is_array( $decoded ) ) {
        // Re-encode to normalise + strip anything weird.
        $sanitised_map = array();
        foreach ( $decoded as $k => $v ) {
            if ( ! is_string( $k ) || ! is_string( $v ) ) continue;
            $sanitised_map[ preg_replace( '/[^a-zA-Z0-9_]/', '', $k ) ] = preg_replace( '/[^a-zA-Z0-9_]/', '', $v );
        }
        $clean['lead_field_map'] = wp_json_encode( $sanitised_map );
    } else {
        $clean['lead_field_map'] = '{"company_name":"company_name","name":"contact_name","email":"email","phone":"phone","note":"website_summary","page_url":"","session_id":"","source":"source","conversation":""}';
    }

    return $clean;
}

add_action( 'admin_init', 'ai_chatbox_register_settings' );
function ai_chatbox_register_settings() {
    register_setting( 'ai_chatbox_group', 'ai_chatbox_settings', 'ai_chatbox_sanitize_settings' );
}

/* =========================================================================
 *  4. Admin menu + pages
 * ========================================================================= */

add_action( 'admin_menu', 'ai_chatbox_add_admin_menu' );
function ai_chatbox_add_admin_menu() {
    add_menu_page(
        'AI Chatbox',
        'AI Chatbox',
        'manage_options',
        'ai-chatbox',
        'ai_chatbox_render_settings_page',
        'dashicons-format-chat',
        56
    );
    add_submenu_page( 'ai-chatbox', 'Settings',      'Settings',      'manage_options', 'ai-chatbox',            'ai_chatbox_render_settings_page' );
    add_submenu_page( 'ai-chatbox', 'Conversations', 'Conversations', 'manage_options', 'ai-chatbox-conversations', 'ai_chatbox_render_conversations_page' );
    add_submenu_page( 'ai-chatbox', 'Insights',      'Insights',      'manage_options', 'ai-chatbox-insights',     'ai_chatbox_render_insights_page' );
}

/* ---------- Settings page ---------- */
function ai_chatbox_render_settings_page() {
    if ( ! current_user_can( 'manage_options' ) ) return;
    $settings = ai_chatbox_get_settings();
    ?>
    <div class="wrap">
        <h1>AI Chatbox · Settings</h1>
        <p>Configure the floating chat widget and the AI behind it.</p>
        <form method="post" action="options.php">
            <?php settings_fields( 'ai_chatbox_group' ); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="aicb_enabled">Enable widget</label></th>
                    <td><label><input type="checkbox" id="aicb_enabled" name="ai_chatbox_settings[enabled]" value="1" <?php checked( $settings['enabled'], '1' ); ?> /> Show chatbox on the front-end</label></td>
                </tr>
                <tr>
                    <th scope="row"><label for="aicb_api_key">OpenAI API key</label></th>
                    <td>
                        <input type="password" id="aicb_api_key" name="ai_chatbox_settings[api_key]" value="<?php echo esc_attr( $settings['api_key'] ); ?>" class="regular-text" autocomplete="off" />
                        <p class="description">Get a key at <a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener">platform.openai.com/api-keys</a>.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="aicb_model">Model</label></th>
                    <td>
                        <select id="aicb_model" name="ai_chatbox_settings[model]">
                            <?php
                            $models = array(
                                'gpt-4o-mini' => 'gpt-4o-mini (fast & cheap — recommended)',
                                'gpt-4o'      => 'gpt-4o (higher quality, more expensive)',
                                'gpt-4-turbo' => 'gpt-4-turbo',
                                'gpt-3.5-turbo' => 'gpt-3.5-turbo (cheapest)',
                            );
                            foreach ( $models as $value => $label ) {
                                printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( $settings['model'], $value, false ), esc_html( $label ) );
                            }
                            ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="aicb_business_name">Business name</label></th>
                    <td><input type="text" id="aicb_business_name" name="ai_chatbox_settings[business_name]" value="<?php echo esc_attr( $settings['business_name'] ); ?>" class="regular-text" /></td>
                </tr>
                <tr>
                    <th scope="row"><label for="aicb_welcome_msg">Welcome message</label></th>
                    <td><textarea id="aicb_welcome_msg" name="ai_chatbox_settings[welcome_msg]" rows="2" class="large-text"><?php echo esc_textarea( $settings['welcome_msg'] ); ?></textarea></td>
                </tr>
                <tr>
                    <th scope="row"><label for="aicb_system_prompt">System prompt</label></th>
                    <td>
                        <textarea id="aicb_system_prompt" name="ai_chatbox_settings[system_prompt]" rows="10" class="large-text"><?php echo esc_textarea( $settings['system_prompt'] ); ?></textarea>
                        <p class="description">Tell the AI who it is, what your business does, services, hours, and what to do when it doesn't know something.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="aicb_accent_color">Accent colour</label></th>
                    <td><input type="text" id="aicb_accent_color" name="ai_chatbox_settings[accent_color]" value="<?php echo esc_attr( $settings['accent_color'] ); ?>" class="regular-text" placeholder="#1e40af" /></td>
                </tr>
            </table>

            <h2 class="title" style="margin-top:32px;">Lead Capture (Supabase)</h2>
            <p>Captured leads are sent directly to your Supabase project (no local copy is kept) so they appear in your existing Streamlit analytics.</p>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="aicb_leads_enabled">Enable lead capture</label></th>
                    <td>
                        <label><input type="checkbox" id="aicb_leads_enabled" name="ai_chatbox_settings[leads_enabled]" value="1" <?php checked( $settings['leads_enabled'], '1' ); ?> /> Show "Leave your details" link in the chat panel and let the AI trigger the form</label>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="aicb_supabase_url">Supabase project URL</label></th>
                    <td>
                        <input type="url" id="aicb_supabase_url" name="ai_chatbox_settings[supabase_url]" value="<?php echo esc_attr( $settings['supabase_url'] ); ?>" class="regular-text" placeholder="https://xxxxxxxxxxxx.supabase.co" />
                        <p class="description">Found in Supabase → Project Settings → API → Project URL.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="aicb_supabase_key">Supabase service-role key</label></th>
                    <td>
                        <input type="password" id="aicb_supabase_key" name="ai_chatbox_settings[supabase_key]" value="<?php echo esc_attr( $settings['supabase_key'] ); ?>" class="regular-text" autocomplete="off" />
                        <p class="description">The <code>service_role</code> key (Project Settings → API). It's used server-side only — never sent to visitors. <strong>Don't use the anon key</strong> unless you have a permissive RLS policy on the leads table.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="aicb_supabase_table">Table name</label></th>
                    <td>
                        <input type="text" id="aicb_supabase_table" name="ai_chatbox_settings[supabase_table]" value="<?php echo esc_attr( $settings['supabase_table'] ); ?>" class="regular-text" />
                        <p class="description">The Supabase table where leads should be inserted (e.g. <code>leads</code>).</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="aicb_lead_field_map">Field mapping (JSON)</label></th>
                    <td>
                        <textarea id="aicb_lead_field_map" name="ai_chatbox_settings[lead_field_map]" rows="10" class="large-text code"><?php echo esc_textarea( $settings['lead_field_map'] ); ?></textarea>
                        <p class="description">Maps the chatbox's field names (left) to your Supabase column names (right). Set a value to <code>""</code> to skip sending that field. Defaults match the <code>prospects</code> table schema.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="aicb_supabase_upsert">Upsert mode</label></th>
                    <td>
                        <label><input type="checkbox" id="aicb_supabase_upsert" name="ai_chatbox_settings[supabase_upsert]" value="1" <?php checked( $settings['supabase_upsert'], '1' ); ?> /> Update existing row if a lead with the same email submits again (recommended for tables with a UNIQUE email constraint)</label>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="aicb_supabase_conflict_col">Conflict column</label></th>
                    <td>
                        <input type="text" id="aicb_supabase_conflict_col" name="ai_chatbox_settings[supabase_conflict_col]" value="<?php echo esc_attr( $settings['supabase_conflict_col'] ); ?>" class="regular-text" />
                        <p class="description">The unique column to upsert against — usually <code>email</code>.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="aicb_notify_email">Notify email (optional)</label></th>
                    <td>
                        <input type="email" id="aicb_notify_email" name="ai_chatbox_settings[notify_email]" value="<?php echo esc_attr( $settings['notify_email'] ); ?>" class="regular-text" placeholder="contact@artificialintelligence-tech.com" />
                        <p class="description">If set, you'll receive a short email each time a new lead is captured. Leave blank to skip.</p>
                    </td>
                </tr>
            </table>

            <h2 class="title" style="margin-top:32px;">Analytics &amp; Privacy</h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="aicb_logging_enabled">Log conversations</label></th>
                    <td>
                        <label><input type="checkbox" id="aicb_logging_enabled" name="ai_chatbox_settings[logging_enabled]" value="1" <?php checked( $settings['logging_enabled'], '1' ); ?> /> Save anonymised transcripts so you can review what visitors are asking</label>
                        <p class="description"><strong>Privacy note:</strong> when enabled, visitor messages are stored in your WordPress database. IPs are hashed (not stored as plain text). If you turn this on, please add a sentence to your privacy policy — see the README.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="aicb_retention_days">Retention (days)</label></th>
                    <td>
                        <input type="number" id="aicb_retention_days" name="ai_chatbox_settings[retention_days]" value="<?php echo esc_attr( $settings['retention_days'] ); ?>" min="1" max="3650" class="small-text" />
                        <p class="description">Conversations older than this are deleted automatically once a day.</p>
                    </td>
                </tr>
            </table>

            <?php submit_button(); ?>
        </form>
    </div>
    <?php
}

/* ---------- Conversations page ---------- */
function ai_chatbox_render_conversations_page() {
    if ( ! current_user_can( 'manage_options' ) ) return;
    global $wpdb;
    $table = ai_chatbox_logs_table();

    // Detail view?
    $session_view = isset( $_GET['session'] ) ? sanitize_text_field( $_GET['session'] ) : '';
    if ( $session_view ) {
        ai_chatbox_render_conversation_detail( $session_view );
        return;
    }

    // List view — paginated.
    $per_page = 25;
    $paged    = max( 1, (int) ( $_GET['paged'] ?? 1 ) );
    $offset   = ( $paged - 1 ) * $per_page;

    $sessions = $wpdb->get_results( $wpdb->prepare(
        "SELECT session_id,
                MIN(created_at) AS started_at,
                MAX(created_at) AS last_at,
                COUNT(*) AS msg_count,
                MIN(CASE WHEN role='user' THEN content END) AS first_user_msg
           FROM $table
          GROUP BY session_id
          ORDER BY last_at DESC
          LIMIT %d OFFSET %d",
        $per_page, $offset
    ) );

    $total_sessions = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT session_id) FROM $table" );
    $total_pages    = max( 1, ceil( $total_sessions / $per_page ) );

    $export_url = wp_nonce_url(
        admin_url( 'admin-post.php?action=ai_chatbox_export' ),
        'ai_chatbox_export'
    );
    ?>
    <div class="wrap">
        <h1 style="display:flex; align-items:center; gap:12px;">
            AI Chatbox · Conversations
            <a href="<?php echo esc_url( $export_url ); ?>" class="page-title-action">Export CSV</a>
        </h1>
        <p>Most recent <?php echo esc_html( $total_sessions ); ?> conversations. Click a row to read the full transcript.</p>

        <?php if ( empty( $sessions ) ) : ?>
            <div class="notice notice-info"><p>No conversations logged yet. Once visitors start chatting (and logging is enabled in Settings), they'll appear here.</p></div>
        <?php else : ?>
        <table class="wp-list-table widefat striped">
            <thead>
                <tr>
                    <th style="width:160px;">When</th>
                    <th>First message</th>
                    <th style="width:80px;">Messages</th>
                    <th style="width:100px;">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $sessions as $s ) : ?>
                <tr>
                    <td><?php echo esc_html( mysql2date( 'd M Y · H:i', $s->last_at ) ); ?></td>
                    <td><?php echo esc_html( wp_trim_words( (string) $s->first_user_msg, 20, '…' ) ?: '(no user message)' ); ?></td>
                    <td><?php echo esc_html( $s->msg_count ); ?></td>
                    <td><a href="<?php echo esc_url( admin_url( 'admin.php?page=ai-chatbox-conversations&session=' . urlencode( $s->session_id ) ) ); ?>">View →</a></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php if ( $total_pages > 1 ) : ?>
        <div class="tablenav"><div class="tablenav-pages">
            <?php
            echo paginate_links( array(
                'base'    => add_query_arg( 'paged', '%#%' ),
                'format'  => '',
                'current' => $paged,
                'total'   => $total_pages,
            ) );
            ?>
        </div></div>
        <?php endif; ?>

        <?php endif; ?>
    </div>
    <?php
}

function ai_chatbox_render_conversation_detail( $session_id ) {
    global $wpdb;
    $table = ai_chatbox_logs_table();
    $rows  = $wpdb->get_results( $wpdb->prepare(
        "SELECT created_at, role, content, page_url FROM $table WHERE session_id = %s ORDER BY id ASC",
        $session_id
    ) );
    ?>
    <div class="wrap">
        <h1>Conversation transcript</h1>
        <p><a href="<?php echo esc_url( admin_url( 'admin.php?page=ai-chatbox-conversations' ) ); ?>">← Back to conversations</a></p>
        <?php if ( empty( $rows ) ) : ?>
            <div class="notice notice-warning"><p>Conversation not found (it may have been pruned by retention).</p></div>
        <?php else : ?>
        <p><strong>Session ID:</strong> <code><?php echo esc_html( $session_id ); ?></code><br>
           <strong>Started:</strong> <?php echo esc_html( mysql2date( 'd M Y · H:i', $rows[0]->created_at ) ); ?> ·
           <strong>Messages:</strong> <?php echo count( $rows ); ?>
           <?php if ( ! empty( $rows[0]->page_url ) ) : ?>· <strong>Page:</strong> <a href="<?php echo esc_url( $rows[0]->page_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $rows[0]->page_url ); ?></a><?php endif; ?>
        </p>
        <div style="background:#fff; border:1px solid #ccd0d4; border-radius:8px; padding:16px; max-width:760px;">
            <?php foreach ( $rows as $r ) :
                $is_user = ( $r->role === 'user' );
                $bg     = $is_user ? '#1e40af'       : '#f1f5f9';
                $fg     = $is_user ? '#fff'          : '#0f172a';
                $align  = $is_user ? 'right'         : 'left';
                $label  = $is_user ? 'Visitor'       : 'Assistant';
            ?>
                <div style="text-align:<?php echo esc_attr( $align ); ?>; margin: 8px 0;">
                    <div style="display:inline-block; max-width:80%; text-align:left; background:<?php echo esc_attr( $bg ); ?>; color:<?php echo esc_attr( $fg ); ?>; padding:10px 12px; border-radius:12px; white-space:pre-wrap; word-wrap:break-word; font-size:14px; line-height:1.5;">
                        <div style="font-size:11px; opacity:0.7; margin-bottom:4px; text-transform:uppercase; letter-spacing:0.04em;"><?php echo esc_html( $label ); ?> · <?php echo esc_html( mysql2date( 'H:i', $r->created_at ) ); ?></div>
                        <?php echo esc_html( $r->content ); ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php
}

/* ---------- Insights page ---------- */
function ai_chatbox_render_insights_page() {
    if ( ! current_user_can( 'manage_options' ) ) return;
    global $wpdb;
    $table = ai_chatbox_logs_table();

    $stats = array(
        'total_msgs'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" ),
        'sessions'     => (int) $wpdb->get_var( "SELECT COUNT(DISTINCT session_id) FROM $table" ),
        'msgs_7d'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)" ),
        'msgs_30d'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)" ),
        'sessions_7d'  => (int) $wpdb->get_var( "SELECT COUNT(DISTINCT session_id) FROM $table WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)" ),
    );

    // Daily message counts for the last 30 days (for the sparkline).
    $daily = $wpdb->get_results(
        "SELECT DATE(created_at) AS d, COUNT(*) AS n
           FROM $table
          WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
          GROUP BY DATE(created_at)
          ORDER BY d ASC"
    );
    $daily_map = array();
    foreach ( $daily as $row ) { $daily_map[ $row->d ] = (int) $row->n; }
    $sparkline = array();
    for ( $i = 29; $i >= 0; $i-- ) {
        $d = gmdate( 'Y-m-d', strtotime( "-$i days" ) );
        $sparkline[] = array( 'date' => $d, 'count' => $daily_map[ $d ] ?? 0 );
    }

    // Top keywords from user messages in the last 30 days.
    $top_keywords = ai_chatbox_top_keywords( 20, 30 );

    // Cached AI summary (regenerated on demand).
    $cached_summary = get_option( 'ai_chatbox_themes_summary', array( 'text' => '', 'generated_at' => 0 ) );
    ?>
    <div class="wrap">
        <h1>AI Chatbox · Insights</h1>
        <p>What visitors have been asking. Updated whenever someone chats with your bot.</p>

        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap:12px; margin: 18px 0 28px;">
            <?php
            $cards = array(
                'Total messages'    => $stats['total_msgs'],
                'Total sessions'    => $stats['sessions'],
                'Messages · 7 days' => $stats['msgs_7d'],
                'Messages · 30 days'=> $stats['msgs_30d'],
                'Sessions · 7 days' => $stats['sessions_7d'],
            );
            foreach ( $cards as $label => $val ) : ?>
                <div style="background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:16px;">
                    <div style="font-size:12px; color:#64748b; text-transform:uppercase; letter-spacing:0.05em; font-weight:600;"><?php echo esc_html( $label ); ?></div>
                    <div style="font-size:28px; font-weight:700; color:#1e40af; margin-top:4px;"><?php echo esc_html( number_format_i18n( $val ) ); ?></div>
                </div>
            <?php endforeach; ?>
        </div>

        <h2>Last 30 days</h2>
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:16px; max-width:760px;">
            <?php
            $max = 1;
            foreach ( $sparkline as $p ) { if ( $p['count'] > $max ) $max = $p['count']; }
            ?>
            <div style="display:flex; align-items:flex-end; gap:3px; height:120px;">
                <?php foreach ( $sparkline as $p ) :
                    $h = max( 2, round( ( $p['count'] / $max ) * 110 ) );
                ?>
                    <div title="<?php echo esc_attr( $p['date'] . ': ' . $p['count'] . ' messages' ); ?>"
                         style="flex:1; background: linear-gradient(180deg, #3b82f6 0%, #1e40af 100%); height:<?php echo $h; ?>px; border-radius:3px 3px 0 0;"></div>
                <?php endforeach; ?>
            </div>
            <div style="display:flex; justify-content:space-between; font-size:11px; color:#94a3b8; margin-top:6px;">
                <span><?php echo esc_html( $sparkline[0]['date'] ); ?></span>
                <span>today</span>
            </div>
        </div>

        <h2 style="margin-top:32px;">AI summary of recent themes</h2>
        <p>Press the button to ask the AI to read the last 7 days of conversations and tell you the main themes. (Costs a few pence per generation.)</p>
        <p>
            <button type="button" class="button button-primary" id="aicb-generate-summary">Generate summary</button>
            <span id="aicb-summary-spinner" class="spinner" style="float:none; margin-left:8px;"></span>
        </p>
        <div id="aicb-summary" style="background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:18px; max-width:760px; min-height:60px; white-space:pre-wrap; line-height:1.6;">
            <?php
            if ( ! empty( $cached_summary['text'] ) ) {
                echo '<div style="color:#64748b; font-size:12px; margin-bottom:10px;">Last generated: ' . esc_html( mysql2date( 'd M Y · H:i', date( 'Y-m-d H:i:s', $cached_summary['generated_at'] ) ) ) . '</div>';
                echo esc_html( $cached_summary['text'] );
            } else {
                echo '<em style="color:#64748b;">No summary generated yet — press the button above.</em>';
            }
            ?>
        </div>

        <h2 style="margin-top:32px;">Top keywords (last 30 days)</h2>
        <div style="background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:18px; max-width:760px;">
            <?php if ( empty( $top_keywords ) ) : ?>
                <em style="color:#64748b;">Not enough data yet.</em>
            <?php else :
                $kw_max = max( array_values( $top_keywords ) ); ?>
                <?php foreach ( $top_keywords as $word => $count ) :
                    $w = round( ( $count / $kw_max ) * 100 ); ?>
                    <div style="display:flex; align-items:center; gap:10px; margin:4px 0; font-size:13px;">
                        <div style="width:120px; flex-shrink:0; color:#0f172a;"><?php echo esc_html( $word ); ?></div>
                        <div style="flex:1; background:#e2e8f0; border-radius:999px; height:10px; overflow:hidden;">
                            <div style="background: linear-gradient(90deg, #3b82f6, #1e40af); height:100%; width:<?php echo $w; ?>%;"></div>
                        </div>
                        <div style="width:48px; text-align:right; color:#64748b;"><?php echo esc_html( $count ); ?></div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <script>
        (function () {
            var btn = document.getElementById('aicb-generate-summary');
            var out = document.getElementById('aicb-summary');
            var sp  = document.getElementById('aicb-summary-spinner');
            if (!btn) return;
            btn.addEventListener('click', function () {
                btn.disabled = true;
                sp.classList.add('is-active');
                var fd = new FormData();
                fd.append('action', 'ai_chatbox_admin_summary');
                fd.append('_ajax_nonce', '<?php echo esc_js( wp_create_nonce( 'ai_chatbox_admin' ) ); ?>');
                fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: fd })
                    .then(function (r) { return r.json(); })
                    .then(function (j) {
                        sp.classList.remove('is-active');
                        btn.disabled = false;
                        if (j && j.success && j.data && j.data.summary) {
                            out.textContent = '';
                            var meta = document.createElement('div');
                            meta.style.cssText = 'color:#64748b; font-size:12px; margin-bottom:10px;';
                            meta.textContent = 'Just generated · based on ' + (j.data.message_count || 0) + ' messages';
                            out.appendChild(meta);
                            var body = document.createElement('div');
                            body.textContent = j.data.summary;
                            out.appendChild(body);
                        } else {
                            out.textContent = (j && j.data && j.data.message) ? j.data.message : 'Could not generate summary.';
                        }
                    })
                    .catch(function () {
                        sp.classList.remove('is-active');
                        btn.disabled = false;
                        out.textContent = 'Network error — please try again.';
                    });
            });
        })();
        </script>
    </div>
    <?php
}

/* ---------- Top keywords helper ---------- */
function ai_chatbox_top_keywords( $limit = 20, $days = 30 ) {
    global $wpdb;
    $table = ai_chatbox_logs_table();
    $rows  = $wpdb->get_col( $wpdb->prepare(
        "SELECT content FROM $table WHERE role = 'user' AND created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)",
        $days
    ) );
    if ( empty( $rows ) ) return array();

    // Common English stopwords + chat filler.
    $stop = array_flip( array(
        'a','an','and','are','as','at','be','but','by','can','could','did','do','does','for','from','had','has','have',
        'he','her','him','his','how','i','if','in','is','it','its','just','let','like','me','my','no','not','of','on',
        'or','our','out','please','really','say','should','so','some','such','than','that','the','their','them','then',
        'there','they','this','to','too','us','was','we','were','what','when','where','which','who','why','will','with',
        'would','you','your','yours','about','any','also','am','been','being','do','done','get','got','having','here',
        'into','more','most','other','over','than','these','those','very','want','wants','need','needs','help',
        'thanks','thank','hi','hello','hey','ok','yes','okay','tell','know','make','made','give','gives',
    ) );

    $counts = array();
    foreach ( $rows as $text ) {
        $text = strtolower( $text );
        $text = preg_replace( '/[^a-z0-9\s\-]/', ' ', $text );
        $words = preg_split( '/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY );
        $seen = array(); // dedupe within message
        foreach ( $words as $w ) {
            if ( strlen( $w ) < 4 ) continue;
            if ( isset( $stop[ $w ] ) ) continue;
            if ( isset( $seen[ $w ] ) ) continue;
            $seen[ $w ] = true;
            $counts[ $w ] = ( $counts[ $w ] ?? 0 ) + 1;
        }
    }
    arsort( $counts );
    return array_slice( $counts, 0, $limit, true );
}

/* =========================================================================
 *  5. Admin AJAX — generate AI theme summary
 * ========================================================================= */

add_action( 'wp_ajax_ai_chatbox_admin_summary', 'ai_chatbox_admin_summary' );
function ai_chatbox_admin_summary() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
    }
    check_ajax_referer( 'ai_chatbox_admin' );

    global $wpdb;
    $table    = ai_chatbox_logs_table();
    $settings = ai_chatbox_get_settings();
    if ( empty( $settings['api_key'] ) ) {
        wp_send_json_error( array( 'message' => 'OpenAI API key not configured.' ), 400 );
    }

    $messages = $wpdb->get_col(
        "SELECT content FROM $table
          WHERE role = 'user'
            AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
          ORDER BY created_at DESC
          LIMIT 200"
    );
    if ( empty( $messages ) ) {
        wp_send_json_error( array( 'message' => 'No visitor messages in the last 7 days yet.' ), 400 );
    }

    // Build a compact bullet list of messages for the AI.
    $joined = '';
    foreach ( $messages as $m ) {
        $joined .= '- ' . mb_substr( str_replace( array( "\n", "\r" ), ' ', $m ), 0, 300 ) . "\n";
    }

    $sys = "You analyse customer-support chat logs for a UK AI consultancy and output concise bullet-point summaries. Use UK English. Be specific.";
    $user = "Below are visitor messages from the last 7 days on artificialintelligence-tech.com. Identify the **top 3-5 themes** people are asking about. For each theme: (1) a short heading, (2) one sentence describing it, (3) an example phrasing in quotes. End with a short 'What this suggests' line — 1 sentence of practical insight (e.g. add an FAQ, clarify a service, write a blog post). Keep total length under 220 words.\n\nMessages:\n" . $joined;

    $resp = wp_remote_post( 'https://api.openai.com/v1/chat/completions', array(
        'timeout' => 30,
        'headers' => array(
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $settings['api_key'],
        ),
        'body'    => wp_json_encode( array(
            'model'       => $settings['model'],
            'temperature' => 0.4,
            'max_tokens'  => 600,
            'messages'    => array(
                array( 'role' => 'system', 'content' => $sys ),
                array( 'role' => 'user',   'content' => $user ),
            ),
        ) ),
    ) );
    if ( is_wp_error( $resp ) ) {
        wp_send_json_error( array( 'message' => 'Request to OpenAI failed.' ), 502 );
    }
    $body = json_decode( wp_remote_retrieve_body( $resp ), true );
    if ( ! isset( $body['choices'][0]['message']['content'] ) ) {
        $err = $body['error']['message'] ?? 'Unknown error.';
        wp_send_json_error( array( 'message' => 'OpenAI: ' . $err ), 502 );
    }
    $summary = trim( $body['choices'][0]['message']['content'] );

    update_option( 'ai_chatbox_themes_summary', array(
        'text'         => $summary,
        'generated_at' => time(),
    ) );

    wp_send_json_success( array(
        'summary'       => $summary,
        'message_count' => count( $messages ),
    ) );
}

/* =========================================================================
 *  6. CSV export (admin-post.php endpoint)
 * ========================================================================= */

add_action( 'admin_post_ai_chatbox_export', 'ai_chatbox_export_csv' );
function ai_chatbox_export_csv() {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Permission denied.' );
    check_admin_referer( 'ai_chatbox_export' );

    global $wpdb;
    $table = ai_chatbox_logs_table();
    $rows  = $wpdb->get_results( "SELECT created_at, session_id, role, content, page_url FROM $table ORDER BY id ASC", ARRAY_A );

    nocache_headers();
    header( 'Content-Type: text/csv; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename="ai-chatbox-conversations-' . gmdate( 'Y-m-d' ) . '.csv"' );
    $out = fopen( 'php://output', 'w' );
    fputcsv( $out, array( 'created_at', 'session_id', 'role', 'content', 'page_url' ) );
    foreach ( $rows as $r ) { fputcsv( $out, $r ); }
    fclose( $out );
    exit;
}

/* =========================================================================
 *  6b. Front-end AJAX — capture lead → Supabase
 * ========================================================================= */

add_action( 'wp_ajax_ai_chatbox_capture_lead',        'ai_chatbox_capture_lead' );
add_action( 'wp_ajax_nopriv_ai_chatbox_capture_lead', 'ai_chatbox_capture_lead' );

function ai_chatbox_capture_lead() {
    check_ajax_referer( 'ai_chatbox_nonce', 'nonce' );

    $settings = ai_chatbox_get_settings();
    if ( $settings['leads_enabled'] !== '1' ) {
        wp_send_json_error( array( 'message' => 'Lead capture is disabled.' ), 400 );
    }
    if ( empty( $settings['supabase_url'] ) || empty( $settings['supabase_key'] ) || empty( $settings['supabase_table'] ) ) {
        wp_send_json_error( array( 'message' => 'Lead capture is not configured. Please contact the site administrator.' ), 500 );
    }

    // ---- Rate limit: 5 lead submissions per IP per hour ----
    $ip       = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( $_SERVER['REMOTE_ADDR'] ) : 'unknown';
    $rate_key = 'ai_chatbox_lead_rl_' . md5( $ip );
    $count    = (int) get_transient( $rate_key );
    if ( $count >= 5 ) {
        wp_send_json_error( array( 'message' => "You've submitted a few times — we've got it. We'll be in touch." ), 429 );
    }
    set_transient( $rate_key, $count + 1, HOUR_IN_SECONDS );

    // ---- Read & validate ----
    $email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
    if ( ! is_email( $email ) ) {
        wp_send_json_error( array( 'message' => 'Please enter a valid email address.' ), 400 );
    }

    $company_name = isset( $_POST['company_name'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['company_name'] ) ), 0, 200 ) : '';
    if ( $company_name === '' ) {
        wp_send_json_error( array( 'message' => 'Please enter your company name.' ), 400 );
    }

    $name       = isset( $_POST['name'] )       ? mb_substr( sanitize_text_field( wp_unslash( $_POST['name'] ) ),  0, 200 ) : '';
    $phone      = isset( $_POST['phone'] )      ? mb_substr( sanitize_text_field( wp_unslash( $_POST['phone'] ) ), 0, 50 )  : '';
    $note       = isset( $_POST['note'] )       ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['note'] ) ), 0, 2000 ) : '';
    $session_id = isset( $_POST['session_id'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ), 0, 64 ) : '';
    if ( ! preg_match( '/^[a-zA-Z0-9_-]+$/', $session_id ) ) $session_id = wp_generate_uuid4();
    $page_url   = isset( $_POST['page_url'] )   ? esc_url_raw( wp_unslash( $_POST['page_url'] ) ) : '';

    // Pull the recent conversation for this session (if logging is on) so the lead has context.
    $conversation = '';
    if ( $settings['logging_enabled'] === '1' ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT role, content, created_at FROM " . ai_chatbox_logs_table() . "
              WHERE session_id = %s ORDER BY id ASC LIMIT 30",
            $session_id
        ), ARRAY_A );
        if ( ! empty( $rows ) ) $conversation = wp_json_encode( $rows );
    }

    // ---- Build payload using the field mapping ----
    $standard = array(
        'company_name' => $company_name,
        'name'         => $name,
        'email'        => $email,
        'phone'        => $phone,
        'note'         => $note,
        'page_url'     => $page_url,
        'session_id'   => $session_id,
        'source'       => 'website-chatbot',
        'conversation' => $conversation,
    );
    $map = json_decode( $settings['lead_field_map'], true );
    if ( ! is_array( $map ) ) $map = array();

    $payload = array();
    foreach ( $standard as $key => $value ) {
        $col = $map[ $key ] ?? $key;
        if ( $col === '' ) continue; // mapping says skip
        if ( $value === '' ) continue; // don't send empty optional fields
        $payload[ $col ] = $value;
    }
    // Always include company_name + email even if blank-ish, to avoid NOT NULL violations.
    $email_col   = $map['email']        ?? 'email';
    $company_col = $map['company_name'] ?? 'company_name';
    if ( $email_col !== '' )   $payload[ $email_col ]   = $email;
    if ( $company_col !== '' ) $payload[ $company_col ] = $company_name;

    // ---- POST to Supabase (upsert on the conflict column) ----
    $upsert        = ( $settings['supabase_upsert'] === '1' );
    $conflict_col  = ! empty( $settings['supabase_conflict_col'] ) ? $settings['supabase_conflict_col'] : 'email';
    $endpoint      = rtrim( $settings['supabase_url'], '/' ) . '/rest/v1/' . rawurlencode( $settings['supabase_table'] );
    if ( $upsert ) {
        $endpoint .= '?on_conflict=' . rawurlencode( $conflict_col );
    }
    $prefer = $upsert ? 'resolution=merge-duplicates,return=minimal' : 'return=minimal';

    $resp = wp_remote_post( $endpoint, array(
        'timeout' => 20,
        'headers' => array(
            'Content-Type'  => 'application/json',
            'apikey'        => $settings['supabase_key'],
            'Authorization' => 'Bearer ' . $settings['supabase_key'],
            'Prefer'        => $prefer,
        ),
        'body' => wp_json_encode( $payload ),
    ) );

    if ( is_wp_error( $resp ) ) {
        error_log( '[AI Chatbox] Supabase request failed: ' . $resp->get_error_message() );
        wp_send_json_error( array( 'message' => "We couldn't save your details right now. Please try again or email us directly." ), 502 );
    }
    $code = wp_remote_retrieve_response_code( $resp );
    if ( $code < 200 || $code >= 300 ) {
        $body = wp_remote_retrieve_body( $resp );
        error_log( '[AI Chatbox] Supabase ' . $code . ' response: ' . substr( $body, 0, 500 ) );
        wp_send_json_error( array( 'message' => "We couldn't save your details right now. Please try again or email us directly." ), 502 );
    }

    // ---- Optional admin notification ----
    if ( ! empty( $settings['notify_email'] ) ) {
        $subject = '🤖 New chatbox lead: ' . $company_name;
        $msg     = "A new lead was captured from your website chatbox.\n\n";
        $msg    .= "Company: " . $company_name . "\n";
        $msg    .= "Name:    " . ( $name ?: '(not given)' ) . "\n";
        $msg    .= "Email:   " . $email . "\n";
        $msg    .= "Phone:   " . ( $phone ?: '(not given)' ) . "\n";
        $msg    .= "Page:    " . ( $page_url ?: '(unknown)' ) . "\n\n";
        $msg    .= "Note:\n" . ( $note ?: '(none)' ) . "\n\n";
        $msg    .= "Session: " . $session_id . "\n";
        $msg    .= "View transcript: " . admin_url( 'admin.php?page=ai-chatbox-conversations&session=' . urlencode( $session_id ) ) . "\n";
        wp_mail( $settings['notify_email'], $subject, $msg );
    }

    wp_send_json_success( array( 'ok' => true ) );
}

/* =========================================================================
 *  7. Front-end AJAX proxy to OpenAI
 * ========================================================================= */

add_action( 'wp_ajax_ai_chatbox_send',        'ai_chatbox_ajax_send' );
add_action( 'wp_ajax_nopriv_ai_chatbox_send', 'ai_chatbox_ajax_send' );

function ai_chatbox_ajax_send() {
    check_ajax_referer( 'ai_chatbox_nonce', 'nonce' );

    $settings = ai_chatbox_get_settings();
    if ( empty( $settings['api_key'] ) ) {
        wp_send_json_error( array( 'message' => 'The chatbot is not configured yet. Please contact the site administrator.' ), 500 );
    }

    // ---- Rate limit: 20 messages per IP per hour ----
    $ip       = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( $_SERVER['REMOTE_ADDR'] ) : 'unknown';
    $ip_hash  = hash( 'sha256', $ip . wp_salt( 'auth' ) );
    $rate_key = 'ai_chatbox_rl_' . md5( $ip );
    $count    = (int) get_transient( $rate_key );
    if ( $count >= 20 ) {
        wp_send_json_error( array( 'message' => "You've sent a lot of messages. Please try again in a little while." ), 429 );
    }
    set_transient( $rate_key, $count + 1, HOUR_IN_SECONDS );

    // ---- Read & validate the conversation ----
    $raw = isset( $_POST['messages'] ) ? wp_unslash( $_POST['messages'] ) : '';
    if ( ! is_string( $raw ) ) wp_send_json_error( array( 'message' => 'Invalid input.' ), 400 );
    $messages = json_decode( $raw, true );
    if ( ! is_array( $messages ) || empty( $messages ) ) {
        wp_send_json_error( array( 'message' => 'Invalid input.' ), 400 );
    }

    $session_id = isset( $_POST['session_id'] ) ? substr( sanitize_text_field( $_POST['session_id'] ), 0, 64 ) : '';
    if ( ! preg_match( '/^[a-zA-Z0-9_-]+$/', $session_id ) ) $session_id = wp_generate_uuid4();
    $page_url = isset( $_POST['page_url'] ) ? esc_url_raw( wp_unslash( $_POST['page_url'] ) ) : '';

    $messages = array_slice( $messages, -20 );
    $clean    = array();
    foreach ( $messages as $m ) {
        if ( ! isset( $m['role'], $m['content'] ) ) continue;
        $role = in_array( $m['role'], array( 'user', 'assistant' ), true ) ? $m['role'] : 'user';
        $content = mb_substr( sanitize_textarea_field( $m['content'] ), 0, 2000 );
        if ( $content === '' ) continue;
        $clean[] = array( 'role' => $role, 'content' => $content );
    }
    if ( empty( $clean ) ) wp_send_json_error( array( 'message' => 'Empty message.' ), 400 );

    // The most recent user message — for logging.
    $last_user = '';
    for ( $i = count( $clean ) - 1; $i >= 0; $i-- ) {
        if ( $clean[ $i ]['role'] === 'user' ) { $last_user = $clean[ $i ]['content']; break; }
    }

    // Prepend system prompt.
    array_unshift( $clean, array( 'role' => 'system', 'content' => $settings['system_prompt'] ) );

    // ---- Call OpenAI ----
    $response = wp_remote_post( 'https://api.openai.com/v1/chat/completions', array(
        'timeout' => 30,
        'headers' => array(
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $settings['api_key'],
        ),
        'body'    => wp_json_encode( array(
            'model'       => $settings['model'],
            'messages'    => $clean,
            'temperature' => 0.5,
            'max_tokens'  => 400,
        ) ),
    ) );

    if ( is_wp_error( $response ) ) {
        wp_send_json_error( array( 'message' => 'Sorry, I had trouble reaching the assistant. Please try again.' ), 502 );
    }
    $code = wp_remote_retrieve_response_code( $response );
    $body = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( $code !== 200 || ! isset( $body['choices'][0]['message']['content'] ) ) {
        $err = $body['error']['message'] ?? 'Unknown error from OpenAI.';
        error_log( '[AI Chatbox] OpenAI error (' . $code . '): ' . $err );
        wp_send_json_error( array( 'message' => 'The assistant is having trouble right now. Please try again in a moment.' ), 502 );
    }

    $reply = trim( $body['choices'][0]['message']['content'] );

    // ---- Log the exchange (if enabled) ----
    if ( $settings['logging_enabled'] === '1' ) {
        if ( $last_user !== '' ) {
            ai_chatbox_log_message( $session_id, 'user', $last_user, $ip_hash, $page_url );
        }
        ai_chatbox_log_message( $session_id, 'assistant', $reply, $ip_hash, $page_url );
    }

    wp_send_json_success( array( 'reply' => $reply, 'session_id' => $session_id ) );
}

/* =========================================================================
 *  8. Front-end: enqueue assets and render the widget
 * ========================================================================= */

add_action( 'wp_enqueue_scripts', 'ai_chatbox_enqueue_assets' );
function ai_chatbox_enqueue_assets() {
    $settings = ai_chatbox_get_settings();
    if ( $settings['enabled'] !== '1' ) return;

    wp_enqueue_style( 'ai-chatbox-style', AI_CHATBOX_URL . 'assets/chatbox.css', array(), AI_CHATBOX_VERSION );
    wp_enqueue_script( 'ai-chatbox-script', AI_CHATBOX_URL . 'assets/chatbox.js', array(), AI_CHATBOX_VERSION, true );

    wp_localize_script( 'ai-chatbox-script', 'AI_CHATBOX', array(
        'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
        'nonce'        => wp_create_nonce( 'ai_chatbox_nonce' ),
        'businessName' => $settings['business_name'],
        'welcomeMsg'   => $settings['welcome_msg'],
        'accentColor'  => $settings['accent_color'],
        'bookingUrl'   => 'https://calendly.com/contact-artificialintelligence-tech',
        'leadsEnabled' => ( $settings['leads_enabled'] === '1' && ! empty( $settings['supabase_url'] ) && ! empty( $settings['supabase_key'] ) ),
        'quickReplies' => array(
            'What services do you offer?',
            'How does the free assessment work?',
            'Recommend AI tools for my business',
            'Book a free assessment',
        ),
    ) );
}

add_action( 'wp_footer', 'ai_chatbox_render_widget' );
function ai_chatbox_render_widget() {
    $settings = ai_chatbox_get_settings();
    if ( $settings['enabled'] !== '1' ) return;
    echo '<div id="ai-chatbox-root"></div>';
}
