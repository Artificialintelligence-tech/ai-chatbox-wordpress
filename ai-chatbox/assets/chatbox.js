/* ------------------------------------------------------------------
 *  AI Chatbox — front-end widget (v1.2)
 *  Themed for Artificial Intelligence Technologies.
 *  Reads config from window.AI_CHATBOX (set via wp_localize_script).
 *  Falls back to safe defaults so the file can also be used standalone.
 * ------------------------------------------------------------------ */
(function () {
    'use strict';

    var CFG = window.AI_CHATBOX || {};
    var ROOT_ID = 'ai-chatbox-root';

    var BUSINESS = CFG.businessName || '💬 Chat';
    var WELCOME = CFG.welcomeMsg || "👋 Hi! How can I help you today?";
    var ACCENT = CFG.accentColor || '#1e40af';
    var AJAX_URL = CFG.ajaxUrl || '';
    var NONCE = CFG.nonce || '';
    var BOOKING_URL = CFG.bookingUrl || '';
    var LEADS_ENABLED = CFG.leadsEnabled !== false;

    var QUICK_REPLIES = (Array.isArray(CFG.quickReplies) && CFG.quickReplies.length)
        ? CFG.quickReplies
        : ['What services do you offer?', 'How can I get started?', 'Contact us'];

    // Conversation kept in memory only — wiped on page reload.
    var conversation = [];
    var isWaiting = false;
    var welcomeShown = false;
    var leadCaptured = false; // once submitted, hide further prompts

    // Session ID — persists per browser tab so analytics + leads can stitch
    // a multi-turn chat together as one session.
    var SESSION_KEY = 'aicb_session_id';
    function getSessionId() {
        try {
            var existing = window.sessionStorage && window.sessionStorage.getItem(SESSION_KEY);
            if (existing) return existing;
        } catch (e) {}
        var id;
        if (window.crypto && window.crypto.randomUUID) {
            id = window.crypto.randomUUID();
        } else {
            id = 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
                var r = Math.random() * 16 | 0;
                var v = c === 'x' ? r : (r & 0x3 | 0x8);
                return v.toString(16);
            });
        }
        try { if (window.sessionStorage) window.sessionStorage.setItem(SESSION_KEY, id); } catch (e) {}
        return id;
    }
    var SESSION_ID = getSessionId();

    function escapeHTML(s) {
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function linkify(text) {
        var safe = escapeHTML(text);
        return safe.replace(/(https?:\/\/[^\s<]+)/g, function (url) {
            return '<a href="' + url + '" target="_blank" rel="noopener noreferrer">' + url + '</a>';
        });
    }

    function isValidEmail(s) {
        return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(s);
    }

    function buildWidget() {
        var root = document.getElementById(ROOT_ID);
        if (!root) {
            root = document.createElement('div');
            root.id = ROOT_ID;
            document.body.appendChild(root);
        }

        if (ACCENT && ACCENT !== '#1e40af') {
            root.style.setProperty('--aicb-accent', ACCENT);
            root.style.setProperty('--aicb-accent-hover', ACCENT);
        }

        root.innerHTML = [
            '<button type="button" class="aicb-bubble" aria-label="Open chat" id="aicb-bubble">',
            '  <span aria-hidden="true">🤖</span>',
            '</button>',
            '<div class="aicb-panel" id="aicb-panel" role="dialog" aria-label="Chat with us">',
            '  <div class="aicb-header">',
            '    <div class="aicb-header-content">',
            '      <div class="aicb-header-title">' + escapeHTML(BUSINESS) + '</div>',
            '      <div class="aicb-header-subtitle"><span class="aicb-status-dot"></span> Online — typically replies right away</div>',
            '    </div>',
            '    <button type="button" class="aicb-close" id="aicb-close" aria-label="Close chat">',
            '      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>',
            '    </button>',
            '  </div>',
            '  <div class="aicb-messages" id="aicb-messages" aria-live="polite"></div>',
            '  <form class="aicb-input-wrap" id="aicb-form">',
            '    <textarea class="aicb-input" id="aicb-input" placeholder="Type your message…" rows="1" maxlength="2000" aria-label="Message"></textarea>',
            '    <button type="submit" class="aicb-send" id="aicb-send" aria-label="Send">',
            '      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>',
            '    </button>',
            '  </form>',
            (LEADS_ENABLED ?
                '  <div class="aicb-actionbar"><button type="button" class="aicb-leadlink" id="aicb-leadlink">📧 Leave your details for a follow-up</button></div>'
                : ''),
            '  <div class="aicb-footer">Powered by AI · <strong>No obligation, just honest advice</strong></div>',
            '</div>'
        ].join('');

        var bubble    = document.getElementById('aicb-bubble');
        var panel     = document.getElementById('aicb-panel');
        var closeBtn  = document.getElementById('aicb-close');
        var form      = document.getElementById('aicb-form');
        var input     = document.getElementById('aicb-input');
        var sendBtn   = document.getElementById('aicb-send');
        var messagesEl= document.getElementById('aicb-messages');
        var leadLink  = document.getElementById('aicb-leadlink');

        function openPanel() {
            panel.classList.add('aicb-open');
            bubble.classList.add('aicb-active');
            if (!welcomeShown) {
                appendBot(WELCOME);
                appendChips(QUICK_REPLIES);
                welcomeShown = true;
            }
            setTimeout(function () { input.focus(); }, 200);
        }
        function closePanel() {
            panel.classList.remove('aicb-open');
            bubble.classList.remove('aicb-active');
        }
        bubble.addEventListener('click', function () {
            if (panel.classList.contains('aicb-open')) closePanel(); else openPanel();
        });
        closeBtn.addEventListener('click', closePanel);
        if (leadLink) {
            leadLink.addEventListener('click', function () { showLeadForm(); });
        }

        input.addEventListener('input', function () {
            input.style.height = 'auto';
            input.style.height = Math.min(input.scrollHeight, 120) + 'px';
        });
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit(); }
        });
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var text = input.value.trim();
            if (!text || isWaiting) return;
            input.value = '';
            input.style.height = 'auto';
            sendUserMessage(text);
        });

        /* ----- helpers ----- */
        function appendBot(text) {
            removeChips();
            var div = document.createElement('div');
            div.className = 'aicb-msg aicb-msg-bot';
            // Strip the [[capture_lead]] marker before rendering.
            var cleaned = text.replace(/\[\[\s*capture_lead\s*\]\]/gi, '').trim();
            div.innerHTML = linkify(cleaned);
            messagesEl.appendChild(div);
            scrollBottom();
        }
        function appendUser(text) {
            removeChips();
            var div = document.createElement('div');
            div.className = 'aicb-msg aicb-msg-user';
            div.textContent = text;
            messagesEl.appendChild(div);
            scrollBottom();
        }
        function appendError(text) {
            var div = document.createElement('div');
            div.className = 'aicb-msg aicb-msg-error';
            div.textContent = text;
            messagesEl.appendChild(div);
            scrollBottom();
        }
        function appendNotice(text) {
            var div = document.createElement('div');
            div.className = 'aicb-notice';
            div.innerHTML = '✓ ' + escapeHTML(text);
            messagesEl.appendChild(div);
            scrollBottom();
        }
        function appendChips(items) {
            var wrap = document.createElement('div');
            wrap.className = 'aicb-chips';
            wrap.id = 'aicb-chips';
            items.forEach(function (label) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'aicb-chip';
                btn.textContent = label;
                btn.addEventListener('click', function () {
                    // If a "book"-style chip is clicked AND a booking URL is configured, open it.
                    // Otherwise, just send the chip label as a chat message.
                    if (BOOKING_URL && label.toLowerCase().indexOf('book') !== -1) {
                        window.open(BOOKING_URL, '_blank', 'noopener'); return;
                    }
                    sendUserMessage(label);
                });
                wrap.appendChild(btn);
            });
            messagesEl.appendChild(wrap);
            scrollBottom();
        }
        function removeChips() {
            var c = document.getElementById('aicb-chips'); if (c) c.remove();
        }
        function showTyping() {
            var div = document.createElement('div');
            div.className = 'aicb-typing';
            div.id = 'aicb-typing';
            div.innerHTML = '<span></span><span></span><span></span>';
            messagesEl.appendChild(div);
            scrollBottom();
        }
        function hideTyping() {
            var t = document.getElementById('aicb-typing'); if (t) t.remove();
        }
        function scrollBottom() { messagesEl.scrollTop = messagesEl.scrollHeight; }
        function setWaiting(v) { isWaiting = v; sendBtn.disabled = v; }

        /* ----- lead-capture form ----- */
        function lastUserMessage() {
            for (var i = conversation.length - 1; i >= 0; i--) {
                if (conversation[i].role === 'user') return conversation[i].content;
            }
            return '';
        }

        function showLeadForm() {
            if (leadCaptured) {
                appendNotice("You've already shared your details — we'll be in touch soon.");
                return;
            }
            // Don't double-render.
            if (document.getElementById('aicb-leadform')) return;

            var prefilledNote = lastUserMessage().slice(0, 240);

            var wrap = document.createElement('form');
            wrap.className = 'aicb-leadform';
            wrap.id = 'aicb-leadform';
            wrap.innerHTML = [
                '<div class="aicb-leadform-title">📧 Leave your details</div>',
                '<div class="aicb-leadform-sub">We\'ll follow up within one business day. No spam, ever.</div>',
                '<input type="text"  class="aicb-leadinput" name="company_name" placeholder="Company name *" required autocomplete="organization" />',
                '<input type="text"  class="aicb-leadinput" name="name"  placeholder="Your name (optional)" autocomplete="name" />',
                '<input type="email" class="aicb-leadinput" name="email" placeholder="Email *" required autocomplete="email" />',
                '<input type="tel"   class="aicb-leadinput" name="phone" placeholder="Phone (optional)" autocomplete="tel" />',
                '<textarea class="aicb-leadinput" name="note" rows="2" placeholder="What you\'re interested in (optional)">' + escapeHTML(prefilledNote) + '</textarea>',
                '<div class="aicb-leadform-actions">',
                '  <button type="button" class="aicb-leadform-cancel" id="aicb-leadform-cancel">Cancel</button>',
                '  <button type="submit" class="aicb-leadform-submit">Send my details</button>',
                '</div>',
                '<div class="aicb-leadform-disclaimer">By sharing your details, you agree we may contact you about your enquiry.</div>'
            ].join('');
            messagesEl.appendChild(wrap);
            scrollBottom();

            var cancelBtn = document.getElementById('aicb-leadform-cancel');
            cancelBtn.addEventListener('click', function () { wrap.remove(); });

            wrap.addEventListener('submit', function (e) {
                e.preventDefault();
                var data = {
                    company_name: wrap.elements.company_name.value.trim(),
                    name:  wrap.elements.name.value.trim(),
                    email: wrap.elements.email.value.trim(),
                    phone: wrap.elements.phone.value.trim(),
                    note:  wrap.elements.note.value.trim()
                };
                if (!data.company_name) {
                    appendError("Please enter your company name.");
                    return;
                }
                if (!isValidEmail(data.email)) {
                    appendError("Please enter a valid email address.");
                    return;
                }
                submitLead(wrap, data);
            });
        }

        function submitLead(formEl, data) {
            var submitBtn = formEl.querySelector('.aicb-leadform-submit');
            submitBtn.disabled = true;
            submitBtn.textContent = 'Sending…';

            if (!AJAX_URL) {
                // Preview mode — skip actual submission.
                setTimeout(function () {
                    formEl.remove();
                    appendNotice("(Preview mode) On the live site, your details would be sent to Supabase now.");
                    leadCaptured = true;
                }, 600);
                return;
            }

            var fd = new FormData();
            fd.append('action', 'ai_chatbox_capture_lead');
            fd.append('nonce', NONCE);
            fd.append('session_id', SESSION_ID);
            fd.append('page_url', window.location.href);
            fd.append('company_name', data.company_name);
            fd.append('name',  data.name);
            fd.append('email', data.email);
            fd.append('phone', data.phone);
            fd.append('note',  data.note);

            fetch(AJAX_URL, { method: 'POST', credentials: 'same-origin', body: fd })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (j && j.success) {
                        formEl.remove();
                        appendNotice("Thanks! We've got your details and will be in touch soon.");
                        leadCaptured = true;
                        if (leadLink) leadLink.style.display = 'none';
                    } else {
                        var msg = (j && j.data && j.data.message) || "Couldn't save your details. Please try again.";
                        appendError(msg);
                        submitBtn.disabled = false;
                        submitBtn.textContent = 'Send my details';
                    }
                })
                .catch(function () {
                    appendError("Network error — please try again.");
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Send my details';
                });
        }

        /* ----- send user message ----- */
        function sendUserMessage(text) {
            appendUser(text);
            conversation.push({ role: 'user', content: text });
            setWaiting(true);
            showTyping();

            if (!AJAX_URL) {
                setTimeout(function () {
                    hideTyping();
                    var reply = "(Preview mode) On the live site I'll respond using OpenAI. Try the 📧 Leave your details button at the bottom to test the lead form.";
                    appendBot(reply);
                    conversation.push({ role: 'assistant', content: reply });
                    setWaiting(false);
                }, 700);
                return;
            }

            var fd = new FormData();
            fd.append('action', 'ai_chatbox_send');
            fd.append('nonce', NONCE);
            fd.append('messages', JSON.stringify(conversation));
            fd.append('session_id', SESSION_ID);
            fd.append('page_url', window.location.href);

            fetch(AJAX_URL, { method: 'POST', credentials: 'same-origin', body: fd })
                .then(function (resp) { return resp.json().then(function (data) { return { ok: resp.ok, status: resp.status, data: data }; }); })
                .then(function (res) {
                    hideTyping();
                    if (res.data && res.data.success && res.data.data && res.data.data.reply) {
                        var reply = res.data.data.reply;
                        appendBot(reply);
                        conversation.push({ role: 'assistant', content: reply });
                        // AI-triggered lead capture: if the model included [[capture_lead]] in its reply.
                        if (LEADS_ENABLED && !leadCaptured && /\[\[\s*capture_lead\s*\]\]/i.test(reply)) {
                            setTimeout(showLeadForm, 350);
                        }
                    } else {
                        var msg = (res.data && res.data.data && res.data.data.message) || 'Something went wrong. Please try again.';
                        appendError(msg);
                    }
                })
                .catch(function () {
                    hideTyping();
                    appendError("Couldn't reach the assistant. Please check your connection and try again.");
                })
                .finally(function () {
                    setWaiting(false);
                    input.focus();
                });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', buildWidget);
    } else {
        buildWidget();
    }
})();
