/**
 * ICOTAS Assistant — floating chat widget.
 * Available on every administrative page; powered by /dean/assistant/api.
 * Creates its own DOM so layouts only need one <script> tag.
 */
(function () {
    'use strict';

    if (document.getElementById('icotasAssistantFab')) return;

    const metaCsrf = document.querySelector('meta[name="csrf-token"]');
    const CSRF = metaCsrf ? metaCsrf.content : '';
    const API = (document.body.dataset.assistantApi || '/dean/assistant/api');
    const OPEN_URL = (document.body.dataset.assistantUrl || '/dean/assistant');
    const ADMIN = document.body.dataset.assistantEnabled === '1';

    if (!ADMIN) return;

    /* ---------- Build DOM ---------- */
    const fab = document.createElement('button');
    fab.id = 'icotasAssistantFab';
    fab.className = 'assistant-fab no-print';
    fab.type = 'button';
    fab.setAttribute('aria-label', 'Open ICOTAS Assistant');
    fab.innerHTML = '<i class="bi bi-stars"></i>';

    const panel = document.createElement('div');
    panel.id = 'icotasAssistantPanel';
    panel.className = 'assistant-panel no-print';
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-label', 'ICOTAS Assistant chat');
    panel.innerHTML = `
        <div class="assistant-head">
            <span class="bot-avatar"><i class="bi bi-stars"></i></span>
            <div class="bot-meta">
                <strong>ICOTAS Assistant</strong>
                <small>Online · Rule-based · Live data</small>
            </div>
            <a class="assistant-close" href="${OPEN_URL}" title="Open full page" aria-label="Open full page assistant"><i class="bi bi-arrows-fullscreen"></i></a>
            <button type="button" class="assistant-close" data-assistant-close aria-label="Close assistant"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="assistant-body" data-assistant-body aria-live="polite"></div>
        <div class="assistant-chips" data-assistant-chips></div>
        <form class="assistant-input" data-assistant-form autocomplete="off">
            <input type="text" maxlength="500" placeholder="Ask me anything about ICOTAS…" aria-label="Message the ICOTAS Assistant">
            <button type="submit" aria-label="Send message"><i class="bi bi-send-fill"></i></button>
        </form>`;
    document.body.appendChild(fab);
    document.body.appendChild(panel);

    const body = panel.querySelector('[data-assistant-body]');
    const chipsBar = panel.querySelector('[data-assistant-chips]');
    const form = panel.querySelector('[data-assistant-form]');
    const input = form.querySelector('input');
    const sendBtn = form.querySelector('button[type="submit"]');

    /* ---------- Helpers ---------- */
    const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

    function render(text) {
        let html = esc(text);
        html = html.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
        html = html.replace(/(^|[\s(])\*([^*\n]+)\*/g, '$1<em>$2</em>');
        html = html.replace(/^- (.*)$/gm, '<li>$1</li>');
        html = html.replace(/(<li>[\s\S]*?<\/li>)(?!\s*<li>)/g, '<ul>$1</ul>');
        html = html.replace(/\n{2,}/g, '</p><p>').replace(/\n/g, '<br>');
        return '<p>' + html + '</p>';
    }

    function scrollDown() { body.scrollTop = body.scrollHeight; }

    function addMessage(kind, html, actions, chips) {
        const wrap = document.createElement('div');
        wrap.className = 'msg' + (kind === 'user' ? ' msg-user' : '');
        const icon = kind === 'user' ? 'bi-person-fill' : 'bi-stars';
        wrap.innerHTML = '<span class="msg-avatar"><i class="bi ' + icon + '"></i></span>' +
                         '<div><div class="msg-bubble">' + html + '</div></div>';
        const bubble = wrap.querySelector('.msg-bubble');

        if (kind === 'bot') {
            const time = document.createElement('span');
            time.className = 'msg-time';
            time.textContent = new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
            bubble.appendChild(time);
            if (Array.isArray(actions) && actions.length) {
                const bar = document.createElement('div');
                bar.className = 'msg-actions';
                actions.forEach((a) => {
                    const link = document.createElement('a');
                    link.href = a.url || '#';
                    link.innerHTML = '<i class="bi bi-box-arrow-up-right"></i> ' + esc(a.label || 'Open');
                    bar.appendChild(link);
                });
                bubble.appendChild(bar);
            }
        }
        body.appendChild(wrap);
        scrollDown();
        if (kind === 'bot' && Array.isArray(chips) && chips.length) setChips(chips);
    }

    function setChips(list) {
        chipsBar.innerHTML = '';
        list.forEach((c) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.textContent = c;
            b.addEventListener('click', () => { input.value = c; form.requestSubmit(); });
            chipsBar.appendChild(b);
        });
    }

    function typing(on) {
        let el = panel.querySelector('[data-assistant-typing]');
        if (on) {
            if (el) return;
            el = document.createElement('div');
            el.className = 'msg';
            el.setAttribute('data-assistant-typing', '');
            el.innerHTML = '<span class="msg-avatar"><i class="bi bi-stars"></i></span>' +
                           '<div class="msg-bubble"><span class="typing-dots"><span></span><span></span><span></span></span></div>';
            body.appendChild(el);
            scrollDown();
        } else if (el) el.remove();
    }

    async function ask(message) {
        message = (message || '').trim();
        if (!message) return;
        addMessage('user', render(message));
        input.value = '';
        sendBtn.disabled = true;
        typing(true);
        try {
            const res = await fetch(API, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': CSRF, 'Accept': 'application/json' },
                body: new URLSearchParams({ message: message })
            });
            const data = await res.json();
            typing(false);
            if (data && data.ok) {
                addMessage('bot', render(data.text), data.actions, data.chips);
            } else {
                addMessage('bot', render((data && data.message) || 'Something went wrong. Please try again.'));
            }
        } catch (e) {
            typing(false);
            addMessage('bot', render('I could not reach the server. Check your connection and try again.'));
        } finally {
            sendBtn.disabled = false;
            input.focus();
        }
    }

    /* ---------- Events ---------- */
    let greeted = false;
    function openPanel() {
        panel.classList.add('open');
        fab.innerHTML = '<i class="bi bi-x-lg"></i>';
        if (!greeted) {
            greeted = true;
            const first = (document.body.dataset.assistantName || 'Dean');
            addMessage('bot', render(
                '**Hello, ' + first + '! 👋** I am your ICOTAS Assistant.\n\n' +
                'Ask me about your **ratings, participation, QR sessions, instructors, themes**, or say **help** for everything I can do.'
            ), [], ['Average rating', 'Instructors needing attention', 'Open QR sessions', 'What can you do?']);
        }
        setTimeout(() => input.focus(), 60);
    }
    function closePanel() {
        panel.classList.remove('open');
        fab.innerHTML = '<i class="bi bi-stars"></i>';
    }

    fab.addEventListener('click', () => panel.classList.contains('open') ? closePanel() : openPanel());
    panel.querySelector('[data-assistant-close]').addEventListener('click', closePanel);
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && panel.classList.contains('open')) closePanel();
    });
    form.addEventListener('submit', (e) => { e.preventDefault(); ask(input.value); });
})();