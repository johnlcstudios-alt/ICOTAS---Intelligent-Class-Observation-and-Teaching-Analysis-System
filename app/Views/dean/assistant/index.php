<?php
/** @var array $starters */
use App\Core\Auth;

$user = Auth::user();
$firstName = e($user['first_name'] ?? 'Dean');
?>
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
<div class="assistant-page-layout">
    <div class="card assistant-window">
        <div class="assistant-head">
            <span class="bot-avatar"><i class="bi bi-stars"></i></span>
            <div class="bot-meta">
                <strong>ICOTAS Assistant</strong>
                <small>Online · Rule-based · Live data</small>
            </div>
            <span class="badge badge-light d-none d-md-inline-flex" style="color:#fff;background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.25);">v1</span>
        </div>
        <div class="assistant-body" id="assistantBody" aria-live="polite"></div>
        <div class="assistant-chips" id="assistantChips"></div>
        <form class="assistant-input" id="assistantForm" autocomplete="off">
            <input type="text" id="assistantInput" name="message" maxlength="500"
                   placeholder="Ask about ratings, sessions, instructors, or say help…"
                   aria-label="Message the ICOTAS Assistant" autofocus>
            <button type="submit" id="assistantSend" aria-label="Send message"><i class="bi bi-send-fill"></i></button>
        </form>
    </div>

    <div>
        <div class="card mb-3">
            <div class="card-header"><strong><i class="bi bi-lightning-charge me-1"></i> Quick questions</strong></div>
            <div class="card-body d-grid gap-2 p-2">
                <?php foreach ($starters as $s): ?>
                    <button type="button" class="suggestion-card" data-prompt="<?= e($s['prompt']) ?>">
                        <span class="d-flex align-items-start gap-2">
                            <i class="bi <?= e($s['icon']) ?> mt-1"></i>
                            <span>
                                <strong><?= e($s['title']) ?></strong>
                                <small><?= e($s['sub']) ?></small>
                            </span>
                        </span>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-body small text-muted">
                <div class="mb-2"><strong class="text-body">How this assistant works</strong></div>
                <p class="mb-2">The assistant is <strong>rule-based</strong>: it matches your question to known intents and answers either from live ICOTAS queries or documented how-to guidance. No external AI service is contacted.</p>
                <p class="mb-2">Answers respect your <strong>data scope</strong> and the system's privacy rules — it never reveals individual students or anonymous response authors.</p>
                <p class="mb-0">Every question is recorded in the audit log.</p>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    'use strict';

    const API = <?= json_encode(url('dean/assistant/api')) ?>;
    const body = document.getElementById('assistantBody');
    const chipsBar = document.getElementById('assistantChips');
    const form = document.getElementById('assistantForm');
    const input = document.getElementById('assistantInput');
    const sendBtn = document.getElementById('assistantSend');
    const CSRF = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

    const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

    // Markdown-lite: **bold**, *italic*, - bullets, links kept as [label](url)
    function render(text) {
        let html = esc(text);
        html = html.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
        html = html.replace(/(^|[\s(])\*([^*\n]+)\*/g, '$1<em>$2</em>');
        html = html.replace(/^- (.*)$/gm, '<li>$1</li>');
        html = html.replace(/(<li>[\s\S]*?<\/li>)(?!\s*<li>)/g, '<ul>$1</ul>');
        html = html.replace(/\n{2,}/g, '</p><p>').replace(/\n/g, '<br>');
        return '<p>' + html + '</p>';
    }

    function now() {
        return new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    }

    function addMessage(kind, html, actions, chips) {
        const wrap = document.createElement('div');
        wrap.className = 'msg' + (kind === 'user' ? ' msg-user' : '');
        const icon = kind === 'user' ? 'bi-person-fill' : 'bi-stars';
        let inner = '<span class="msg-avatar"><i class="bi ' + icon + '"></i></span>' +
                    '<div><div class="msg-bubble">' + html + '</div></div>';
        wrap.innerHTML = inner;
        const bubble = wrap.querySelector('.msg-bubble');

        if (kind === 'bot') {
            const time = document.createElement('span');
            time.className = 'msg-time';
            time.textContent = now();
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
        body.scrollTop = body.scrollHeight;

        if (kind === 'bot' && Array.isArray(chips) && chips.length) {
            setChips(chips);
        }
        return wrap;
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
        let el = document.getElementById('assistantTyping');
        if (on) {
            if (el) return;
            el = document.createElement('div');
            el.className = 'msg';
            el.id = 'assistantTyping';
            el.innerHTML = '<span class="msg-avatar"><i class="bi bi-stars"></i></span>' +
                           '<div class="msg-bubble"><span class="typing-dots"><span></span><span></span><span></span></span></div>';
            body.appendChild(el);
            body.scrollTop = body.scrollHeight;
        } else if (el) {
            el.remove();
        }
    }

    async function ask(message) {
        if (!message) return;
        addMessage('user', render(message));
        input.value = '';
        sendBtn.disabled = true;
        typing(true);
        try {
            const res = await fetch(API, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-CSRF-Token': CSRF,
                    'Accept': 'application/json'
                },
                body: new URLSearchParams({ message: message })
            });
            const data = await res.json();
            typing(false);
            if (data && data.ok) {
                addMessage('bot', render(data.text), data.actions, data.chips);
            } else {
                addMessage('bot', render((data && data.message) || 'That request did not go through. Please try again.'));
            }
        } catch (err) {
            typing(false);
            addMessage('bot', render('I could not reach the server. Check your connection and try again.'));
        } finally {
            sendBtn.disabled = false;
            input.focus();
        }
    }

    form.addEventListener('submit', (e) => {
        e.preventDefault();
        ask(input.value.trim());
    });

    document.querySelectorAll('.suggestion-card').forEach((card) => {
        card.addEventListener('click', () => ask(card.dataset.prompt));
    });

    // Greeting
    addMessage('bot', render(
        '**Hello, <?= $firstName ?>! 👋** I am your ICOTAS Assistant.\n\n' +
        'I can answer questions from your **live evaluation data** — ratings, participation, QR sessions, instructors, themes — and guide you through any task.\n\n' +
        'Pick a quick question below, or type **help** to see everything I can do.'
    ), [], ['Average rating', 'Instructors needing attention', 'Open QR sessions', 'What can you do?']);
})();
</script>