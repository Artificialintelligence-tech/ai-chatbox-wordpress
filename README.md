# AI Chatbox for WordPress

A floating bottom-right chat widget for any WordPress site, powered by OpenAI. Visitors can ask about your services, pricing, or FAQs, and the AI answers using a system prompt you control. Includes:

- **Conversation analytics** — admin dashboard with stats, daily volume, top keywords, and an AI-generated summary of recent themes
- **Lead capture → Supabase** — inline contact form in the chat panel that POSTs leads directly to a Supabase table (configurable field mapping)
- **Privacy-aware logging** — hashed IPs, opt-in, with a daily cleanup cron and configurable retention
- **Server-side API key** — your OpenAI key never reaches the browser
- **Brand-matched theming** — single accent colour drives the whole gradient

MIT-licensed. Built for any small business or consultancy that wants a smart chatbox without the SaaS subscription.

## What's in the repo

```
ai-chatbox/                    ← the WordPress plugin (zip this folder to install)
  ai-chatbox.php               ← main plugin file: settings, proxy, analytics, lead capture
  assets/
    chatbox.css                ← widget styles
    chatbox.js                 ← widget UI + fetch logic

preview.html                   ← open in a browser to preview the look/feel
README.md                      ← this file
LICENSE                        ← MIT
```

## Preview locally

Open `preview.html` in your browser. Click the 🤖 bubble in the bottom-right to try the chat. Replies are simulated in preview mode — they'll be real once installed.

## Install on WordPress (5 minutes)

### 1. Zip the plugin folder
Right-click the `ai-chatbox` folder → Send to → Compressed (zipped) folder.

### 2. Upload to WordPress
**Plugins → Add New → Upload Plugin** → choose the zip → Install Now → Activate.

### 3. Get an OpenAI API key
Sign up at https://platform.openai.com/api-keys, create a key, and add a payment method. £5–10 of credit lasts thousands of chats on `gpt-4o-mini`.

### 4. Configure
Go to **AI Chatbox → Settings** in the WordPress admin sidebar. Paste your API key, edit:

- **Business name** — shown in the chat header
- **Welcome message** — first message visitors see
- **System prompt** — describe what your business does, your services, your tone, and your rules. Be specific.
- **Booking URL** (optional) — Calendly/Cal.com/etc. Used by quick-reply chips containing the word "book".
- **Quick-reply chips** — one label per line, shown after the welcome message
- **Accent colour** — hex, drives the entire gradient

Tick **Enable widget**, then **Save Changes**.

### 5. Visit your site
The 🤖 bubble appears in the bottom-right. (If not, purge your cache plugin.)

## Writing a good system prompt

The system prompt is what makes the bot useful. Be specific about:

- **Who you are** — e.g. "You are the assistant for Acme Consulting, a digital marketing agency in London."
- **What you offer** — list services or products clearly.
- **Pricing rules** — e.g. "Don't quote specific prices. Direct visitors to the contact form for quotes."
- **Hours and contact** — "We respond within one business day, Mon–Fri."
- **What to do when you don't know** — "If unsure, ask for the visitor's name + email and tell them someone will follow up."
- **Tone** — friendly, professional, concise. Use UK or US spelling consistently.
- **Lead capture** — when should the bot invite the visitor to leave their details? End its reply with `[[capture_lead]]` to trigger the form.

## Conversation analytics

Once visitors start chatting and **Log conversations** is enabled, three new admin views become useful:

**AI Chatbox → Conversations** — paginated list of chat sessions, newest first. Click any row to see the full transcript laid out as a chat. **Export CSV** button at the top dumps everything for spreadsheet analysis.

**AI Chatbox → Insights** — at-a-glance stats (total messages, sessions, last 7/30 days), a 30-day daily volume chart, top keywords from visitor questions, and a **Generate summary** button. The summary feature feeds the last 7 days of visitor messages to OpenAI and gets back a 3–5 theme breakdown. Typical use: weekly review to spot what's missing from your services page or FAQ. Costs ~£0.005 per generation.

### Privacy & retention

When logging is enabled, visitor messages are stored in a custom table (`wp_ai_chatbox_logs`):

- **IPs are hashed** before storage (`sha256` salted with WordPress auth salt) — no plain-text IPs.
- **Auto-deletion** of rows older than the **Retention (days)** setting (default 90) by a daily cron.
- **Opt-in** — there's an explicit checkbox in Settings.

If you enable logging, add a sentence to your privacy policy. Suggested wording:

> If you use the chat assistant on this site, the messages you send and the assistant's replies are stored on our server for up to 90 days so we can review and improve the service. We do not store your IP address or name. Please don't share sensitive personal information in chat.

## Lead capture → Supabase

The chatbox has a built-in contact form, triggered two ways:

1. **Always-visible link** at the bottom of the chat panel: *📧 Leave your details for a follow-up*. The visitor clicks it any time.
2. **AI-triggered** when the bot detects buying intent (it ends its reply with the hidden marker `[[capture_lead]]`, instructed via the system prompt).

The form takes Company name (required), name (optional), email (required), phone (optional), and a free-text note (pre-filled with the visitor's last message in chat). Submissions POST to `https://{your-project}.supabase.co/rest/v1/{your-table}`.

### Setup

In Supabase, create a `leads` table (or use any existing table — see field mapping below). Minimal example:

```sql
create table public.leads (
  id            bigserial primary key,
  created_at    timestamptz not null default now(),
  company_name  text not null,
  name          text,
  email         text not null unique,
  phone         text,
  note          text,
  page_url      text,
  session_id    text,
  source        text,
  conversation  text  -- JSON-stringified excerpt of the chat
);

create index leads_email_idx on public.leads (email);
```

In Supabase → **Project Settings → API**, copy the **Project URL** and the **service_role** key (NOT the anon key — the plugin uses it server-side only, never sent to visitors).

In WordPress → **AI Chatbox → Settings → Lead Capture (Supabase)**: paste URL, paste key, set table name (`leads`), tick **Enable lead capture**, save. Defaults work — leave the field mapping alone unless your column names differ.

### Field mapping

If your existing Supabase table uses different column names, edit the **Field mapping (JSON)** setting. Keys are the chatbox's internal field names; values are your column names. Set a value to `""` to skip sending that field. Example for an existing CRM table:

```json
{
  "company_name": "company_name",
  "name": "contact_name",
  "email": "email",
  "phone": "phone",
  "note": "enquiry_note",
  "page_url": "source_url",
  "session_id": "chat_session",
  "source": "source",
  "conversation": "transcript"
}
```

### Upsert on email (handles repeat submissions)

If your table has a `UNIQUE` constraint on `email` (recommended for CRM-style tables), tick **Upsert mode**. The plugin will append `?on_conflict=email` and use `Prefer: resolution=merge-duplicates`, so a second submission from the same person updates their existing row instead of erroring. Pair with an `updated_at` trigger to track the latest contact time.

### Optional admin notification

Set **Notify email** in settings to receive a short email each time a new lead arrives, including a one-click link to read the full transcript in WordPress.

## Cost & safeguards

- **Server-side API key** — stored in `wp_options.ai_chatbox_settings`, never in browser code
- **Rate limiting** — 20 chat messages per IP per hour, 5 lead submissions per IP per hour
- **Token caps** — replies capped at 400 tokens, user messages at 2000 chars, conversation at last 20 turns
- **Nonce verification** — prevents CSRF
- **Daily cleanup cron** — old logs auto-delete based on retention setting

## Customising further

- **Colours / size** — edit `ai-chatbox/assets/chatbox.css`
- **Rate limits** — search for `>= 20` in `ai-chatbox.php`
- **Reply length** — search for `'max_tokens' => 400`
- **Hide on specific pages** — wrap the `wp_footer` action body in `if ( ! is_page('checkout') ) { ... }`
- **Different AI provider** — swap the `wp_remote_post` URL and request format inside `ai_chatbox_ajax_send`

## Troubleshooting

**Bubble doesn't appear:** clear your cache plugin and reload.

**"Chatbot is not configured" error:** API key missing — check Settings.

**Conversations page empty:** check that **Log conversations** is on, and visit the chatbox once to confirm logging is wired up.

**OpenAI / Supabase errors:** open `wp-content/debug.log` (after enabling `WP_DEBUG_LOG` in `wp-config.php`) — error details are logged with the prefix `[AI Chatbox]`.

## Contributing

Issues and pull requests welcome at https://github.com/Artificialintelligence-tech/ai-chatbox-wordpress

## Licence

MIT — see [LICENSE](LICENSE). Built and maintained by [Artificial Intelligence-Tech Ltd](https://artificialintelligence-tech.com), a UK consultancy that helps small businesses adopt AI without the tech headaches.
