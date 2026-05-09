# AI Chatbox for WordPress · v1.2

A floating bottom-right chat widget for your WordPress site, powered by OpenAI. Visitors can ask about your services, pricing, FAQs, or leave inquiries — and the AI answers using a system prompt you control.

**v1.2 adds lead capture → Supabase:** an inline contact form inside the chat panel that sends captured leads straight to your Supabase project, so they appear in your existing Streamlit analytics. Triggered by an always-visible "📧 Leave your details" link AND by the AI when it detects buying intent.

**v1.1 adds analytics:** an admin dashboard showing what people are asking, top keywords, daily message volume, and an "AI summary of recent themes" generator.

## What's in this folder

```
ai-chatbox/                    ← the WordPress plugin (zip this folder to install)
  ai-chatbox.php               ← main plugin file: settings, proxy, analytics
  assets/
    chatbox.css                ← widget styles
    chatbox.js                 ← widget UI + fetch logic

preview.html                   ← open in a browser to preview the look/feel
README.md                      ← this file
```

## Preview locally first

Open `preview.html` in your browser. Click the 🤖 bubble in the bottom-right to try the chat.

## Install on WordPress (5 minutes)

### 1. Zip the plugin folder
Right-click the `ai-chatbox` folder → Send to → Compressed (zipped) folder.

### 2. Upload to WordPress
Plugins → Add New → Upload Plugin → choose the zip → Install Now → Activate.

### 3. Get an OpenAI API key
https://platform.openai.com/api-keys — create a key and add a payment method. £5–10 of credit lasts thousands of chats on `gpt-4o-mini`.

### 4. Configure
Go to **AI Chatbox → Settings** in the WordPress admin sidebar. Paste your API key, glance over the system prompt (already loaded for AI Tech), tick **Enable widget**, then **Save**.

### 5. Visit your site
The 🤖 bubble appears in the bottom-right. (If not, purge your cache plugin.)

## Lead capture → Supabase (new in v1.2)

Two ways the contact form is triggered:

1. **Always-visible link** at the bottom of the chat panel: *📧 Leave your details for a follow-up*. The visitor clicks it any time they want to share contact info.
2. **AI-triggered** when the bot detects buying intent. The default system prompt teaches the AI to end its reply with a hidden marker `[[capture_lead]]` at natural moments (visitor wants a quote, asks how to book, describes a specific business problem). The widget detects the marker, strips it from the visible reply, and shows the form.

The form takes name (optional), email (required), phone (optional) and a note (pre-filled with the visitor's last message). After submission, the widget shows a green confirmation, hides further prompts, and posts the lead to your Supabase table.

### Supabase setup

This plugin is preconfigured to work with the `prospects` table you already have on Supabase:

```sql
create table public.prospects (
  id bigserial primary key,
  company_name text not null,
  contact_name text,
  email text not null unique,
  phone text,
  industry text,
  employees integer,
  website text,
  linkedin text,
  source text,
  status text default 'lead',
  score integer default 5,
  created_at timestamptz default now(),
  updated_at timestamptz default now(),
  deal_value numeric(10,2) default 0,
  engagement_score integer default 0,
  first_contacted_at timestamptz,
  qualified_at timestamptz,
  closed_at timestamptz,
  lost_at timestamptz,
  lost_reason text,
  website_summary text
);
```

The form asks the visitor for **Company name** (required, maps to `company_name`), **Your name** (optional, maps to `contact_name`), **Email** (required, maps to `email`), **Phone** (optional, maps to `phone`), and a free-text **Note** (optional, maps to `website_summary`). The plugin also sets `source = 'website-chatbot'` so you can filter chatbot leads from cold-outbound or other sources in your Streamlit dashboard.

Pipeline columns (`status`, `score`, `created_at`, `updated_at`, `deal_value`, `engagement_score`) use their database defaults — no need to set them from the chatbox.

### Connecting it

1. In Supabase → **Project Settings → API**, copy the **Project URL** and the **service_role** key (NOT the anon key — the plugin uses the key server-side only, never sent to visitors).
2. In WordPress → **AI Chatbox → Settings → Lead Capture (Supabase)**: paste the URL, paste the key, set the table name to `prospects`, tick **Enable lead capture**, save. Defaults work — you shouldn't need to touch the field mapping.
3. Test it: open the chatbox on your live site (incognito), click *📧 Leave your details*, fill in the form. The row appears in Supabase → Table Editor → prospects, and your Streamlit dashboard picks it up on its next refresh.

### Upsert on email (handles repeat submissions)

Your `prospects` table has a `UNIQUE` constraint on `email`. Without upsert mode, a second submission from the same person would fail with a 409 conflict and the visitor would see an error. With **Upsert mode** enabled (default), a duplicate email instead **updates** the existing row — and your `update_prospects_updated_at` trigger automatically refreshes `updated_at`. The conflict column is configurable but should stay as `email` for the prospects table.

### Optional: capture more chat-specific data

If you want to track which page the visitor was on, the chat session ID, and the full transcript, add four columns to your `prospects` table and update the field mapping. This is optional but useful for debugging or richer Streamlit views.

```sql
alter table public.prospects
  add column if not exists page_url text,
  add column if not exists chat_session_id text,
  add column if not exists chat_transcript text,
  add column if not exists enquiry_note text;
```

Then update the field mapping in **Settings → AI Chatbox** to:

```json
{
  "company_name": "company_name",
  "name": "contact_name",
  "email": "email",
  "phone": "phone",
  "note": "enquiry_note",
  "page_url": "page_url",
  "session_id": "chat_session_id",
  "source": "source",
  "conversation": "chat_transcript"
}
```

This stops `note` from overwriting `website_summary` (which you may already populate elsewhere) and routes the chat data into purpose-built columns.

### Field mapping reference

The chatbox's internal field names and what they contain:

- `company_name` — required, from the form
- `name` — optional, from the form (the visitor's own name)
- `email` — required, from the form
- `phone` — optional, from the form
- `note` — optional, free-text note from the form (pre-filled with the visitor's last message in chat)
- `page_url` — full URL of the page the visitor was on when they submitted
- `session_id` — UUID identifying the chat session (stitches to your conversation logs in WordPress)
- `source` — always set to `website-chatbot`
- `conversation` — the full chat transcript up to the moment of submission, JSON-stringified

Set any value in the mapping to `""` to skip sending that field.

### Optional: email notification

Set **Notify email** in settings to get a short email each time a new lead arrives, including a link to the full chat transcript in your WordPress admin.

### What's NOT stored locally

In v1.2, leads are forwarded to Supabase only — no local copy is kept. This avoids duplicate data and keeps Supabase as the single source of truth for your Streamlit analytics. If the Supabase POST fails, the visitor sees an error and the lead isn't saved anywhere — keep an eye on your `wp-content/debug.log` for `[AI Chatbox] Supabase` lines if anything ever errors.

## Analytics dashboard (new in v1.1)

Once visitors start chatting and **Log conversations** is enabled in Settings, you'll have three new admin views:

**AI Chatbox → Conversations** — paginated list of all chat sessions, newest first. Click any row to see the full transcript. Use the **Export CSV** button at the top to download everything.

**AI Chatbox → Insights** — at-a-glance stats (total messages, sessions, last 7/30 days), a 30-day daily volume chart, top keywords from visitor questions, and a **Generate summary** button. The summary feature feeds the last 7 days of visitor messages to OpenAI and gets back a 3-5 theme breakdown — typical use: weekly review to spot what's missing from your services page or FAQ.

**Cost note:** the summary button costs ~£0.005 per click on `gpt-4o-mini`. Not automatic — only runs when you press it.

### Privacy & retention

When logging is enabled, visitor messages are stored in a custom table in your WordPress database (`wp_ai_chatbox_logs`). To respect visitors:

- **IPs are hashed** before storage (one-way, salted with your WordPress auth salt) — no plain-text IPs are ever written.
- **Auto-deletion:** rows older than the **Retention (days)** setting are deleted by a daily cron job. Default 90 days.
- **Privacy policy:** if you enable logging, please add a sentence to your privacy policy. Suggested wording:

> If you use the chat assistant on this site, the messages you send and the assistant's replies are stored on our server for up to 90 days so we can review and improve the service. We do not store your IP address or name. Please don't share sensitive personal information in chat.

## Writing a good system prompt

The system prompt is what makes the bot useful. Be specific about:

- **Who you are** — e.g. "You are the assistant for Acme Consulting, a digital marketing agency based in London."
- **What you offer** — list services, packages, or specialties.
- **Pricing rules** — e.g. "Don't quote specific prices. Direct visitors to the contact form for quotes."
- **Hours and contact** — e.g. "We respond to inquiries within 24 hours, Mon–Fri."
- **What to do when you don't know** — e.g. "Ask the visitor for their name and email and tell them someone from the team will follow up."
- **Tone** — friendly, professional, concise. (Use UK spelling if that's your audience.)

The default system prompt for AI Tech is already pre-filled with the services from artificialintelligence-tech.com and the Calendly booking link.

## Cost & safeguards

The plugin includes:

- **Server-side API key** — your key lives in the WordPress database, never in browser code.
- **Rate limiting** — 20 messages per IP per hour (edit `ai-chatbox.php` to change).
- **Token caps** — each reply is capped at 400 tokens, each user message at 2000 chars.
- **Conversation cap** — only the last 20 messages are sent to OpenAI per request.
- **Nonce verification** — prevents CSRF abuse.
- **Daily cleanup cron** — old logs auto-delete based on your retention setting.

## Customising further

- **Colours / size** — edit `ai-chatbox/assets/chatbox.css`
- **Rate limits** — search for `>= 20` in `ai-chatbox.php`
- **Reply length** — search for `'max_tokens' => 400` in `ai-chatbox.php`
- **Hide on specific pages** — wrap the `wp_footer` action body in `if ( ! is_page('checkout') ) { ... }`
- **Different AI provider** — swap the `wp_remote_post` URL and request format inside `ai_chatbox_ajax_send`

## Troubleshooting

**Bubble doesn't appear:** clear your cache plugin and reload.

**"Chatbot is not configured" error:** API key missing — check **AI Chatbox → Settings**.

**Conversations page empty:** check that **Log conversations** is on in Settings, and visit the chatbox once to confirm logging is wired up.

**"Insights" shows zero stats but you've definitely chatted:** the table may not have been created on activation (rare). Deactivate and reactivate the plugin — the activation hook recreates it.

**OpenAI errors in the chat:** open `wp-content/debug.log` (after enabling `WP_DEBUG_LOG` in `wp-config.php`) to see the exact OpenAI error. Most common causes: invalid API key, no billing set up, or the model isn't on your account.

## Upgrading

If you already have an earlier version installed: deactivate the old plugin, delete it, then upload the new zip and activate. Your settings carry over (they're stored in `wp_options`, not in the plugin folder). New database tables are created automatically on activation.

After upgrading to **v1.2**, visit **AI Chatbox → Settings**, scroll to **Lead Capture (Supabase)**, and fill in your Supabase URL, service-role key, and table name. Without those three fields filled, the lead form is hidden — chat continues to work as before.
