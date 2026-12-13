/*
 * SADMS sales assistant: website chat widget. No dependencies.
 *
 * <script src="https://your-site/widget.js" defer
 *         data-endpoint="https://your-site/chat.php"
 *         data-agent-name="SADMS Sahayak"
 *         data-whatsapp="919800000000"
 *         data-privacy-url="https://your-site/privacy.php"></script>
 *
 * Page code can call window.SADMSChat.open() or window.SADMSChat.ask("question").
 */
(function () {
  'use strict';
  if (window.SADMSChat) return;

  var script = document.currentScript || document.querySelector('script[src*="widget.js"]');
  var data = (script && script.dataset) || {};
  var scriptBase = script && script.src ? script.src.replace(/[^/]*$/, '') : '';
  var cfg = {
    endpoint: data.endpoint || scriptBase + 'chat.php',
    agentName: data.agentName || 'SADMS Sahayak',
    whatsapp: (data.whatsapp || '').replace(/\D/g, ''),
    privacyUrl: data.privacyUrl || '',
    maxChars: parseInt(data.maxChars || '1000', 10) || 1000
  };
  var STORE = 'sadms-chat-v1';

  var GREETING =
    'Namaste! I am ' + cfg.agentName + ', the AI assistant for SADMS.\n' +
    'Ask me how SADMS handles orders, GST bills, delivery proof, payments or pricing.\n' +
    'आप हिंदी में भी पूछ सकते हैं। मराठीतही विचारू शकता.';
  var QUICK = [
    'What does SADMS do?',
    'Price for my team',
    'Book a free demo',
    'मराठीत माहिती द्या',
    'हिंदी में बताइए'
  ];

  // ---------- state (localStorage is a convenience only; everything works without it) ----------
  var state = { id: null, log: [], open: false };
  try {
    var saved = JSON.parse(window.localStorage.getItem(STORE) || 'null');
    if (saved && typeof saved === 'object') {
      state.id = typeof saved.id === 'string' ? saved.id : null;
      state.log = Array.isArray(saved.log) ? saved.log.slice(-60) : [];
    }
  } catch (e) { /* private mode or blocked storage */ }
  function persist() {
    try {
      window.localStorage.setItem(STORE, JSON.stringify({ id: state.id, log: state.log.slice(-60) }));
    } catch (e) { /* ignore */ }
  }

  // ---------- DOM ----------
  var host = document.createElement('div');
  host.id = 'sadms-chat';
  var root = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;

  var css = [
    ':host{all:initial}',
    '*{box-sizing:border-box}',
    '.wrap{--bg:#ffffff;--ink:#14213d;--muted:#5b6475;--line:#e3e8ef;--brand:#0b6e4f;--brand-ink:#ffffff;--me:#0b6e4f;--me-ink:#fff;--them:#f1f5f4;',
    'font:15px/1.45 Mukta,system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans Devanagari",sans-serif;color:var(--ink)}',
    '@media (prefers-color-scheme: dark){.wrap{--bg:#111a17;--ink:#e8efec;--muted:#9fb0a9;--line:#24332d;--brand:#2fae84;--brand-ink:#05140e;--me:#2fae84;--me-ink:#05140e;--them:#1b2723}}',
    '.launch{position:fixed;right:16px;bottom:16px;z-index:2147483000;display:flex;align-items:center;gap:8px;border:0;cursor:pointer;',
    'background:var(--brand);color:var(--brand-ink);border-radius:14px;padding:12px 16px;font:inherit;font-weight:600;box-shadow:0 6px 24px rgba(0,0,0,.18)}',
    '.launch:focus-visible,.btn:focus-visible,.chip:focus-visible,textarea:focus-visible,.x:focus-visible{outline:3px solid #f2b705;outline-offset:2px}',
    '.launch svg{width:22px;height:22px;flex:none}',
    '.panel{position:fixed;right:16px;bottom:16px;z-index:2147483001;width:min(390px,calc(100vw - 32px));height:min(640px,calc(100vh - 32px));',
    'display:none;flex-direction:column;background:var(--bg);border:1px solid var(--line);border-radius:16px;overflow:hidden;box-shadow:0 12px 48px rgba(0,0,0,.25)}',
    '.panel.on{display:flex}',
    '@media (max-width:480px){.panel{right:0;bottom:0;width:100vw;height:100dvh;border-radius:0;border:0;padding-bottom:env(safe-area-inset-bottom)}}',
    '.head{display:flex;align-items:center;gap:10px;padding:12px 12px 12px 16px;background:var(--brand);color:var(--brand-ink)}',
    '.av{width:36px;height:36px;border-radius:10px;background:rgba(255,255,255,.18);display:grid;place-items:center;font-weight:700}',
    '.who{flex:1;min-width:0}.who b{display:block;font-size:16px}.who span{font-size:12.5px;opacity:.9}',
    '.x,.wa{display:grid;place-items:center;width:36px;height:36px;border-radius:10px;border:0;background:transparent;color:inherit;cursor:pointer;text-decoration:none}',
    '.x:hover,.wa:hover{background:rgba(255,255,255,.16)}.x svg,.wa svg{width:20px;height:20px}',
    '.log{flex:1;overflow-y:auto;padding:16px;display:flex;flex-direction:column;gap:10px;overscroll-behavior:contain}',
    '.msg{max-width:86%;padding:9px 12px;border-radius:14px;white-space:normal;overflow-wrap:anywhere}',
    '.msg p{margin:0}.msg p+p,.msg ul+p,.msg p+ul{margin-top:6px}.msg ul{margin:0;padding-left:18px}',
    '.bot{align-self:flex-start;background:var(--them);border-bottom-left-radius:4px}',
    '.me{align-self:flex-end;background:var(--me);color:var(--me-ink);border-bottom-right-radius:4px}',
    '.msg a{color:inherit;text-decoration:underline}',
    '.err{align-self:center;color:var(--muted);font-size:13px;text-align:center;max-width:92%}',
    '.dots{display:inline-flex;gap:4px;padding:12px}.dots i{width:7px;height:7px;border-radius:50%;background:var(--muted);animation:b 1.2s infinite ease-in-out}',
    '.dots i:nth-child(2){animation-delay:.15s}.dots i:nth-child(3){animation-delay:.3s}',
    '@keyframes b{0%,80%,100%{opacity:.3;transform:translateY(0)}40%{opacity:1;transform:translateY(-3px)}}',
    '@media (prefers-reduced-motion: reduce){.dots i{animation:none}}',
    '.chips{display:flex;flex-wrap:wrap;gap:6px;padding:0 16px 10px}',
    '.chip{border:1px solid var(--line);background:var(--bg);color:var(--ink);border-radius:10px;padding:6px 10px;font:inherit;font-size:13.5px;cursor:pointer}',
    '.chip:hover{border-color:var(--brand)}',
    '.form{display:flex;gap:8px;align-items:flex-end;padding:10px 12px;border-top:1px solid var(--line)}',
    'textarea{flex:1;resize:none;max-height:120px;min-height:42px;border:1px solid var(--line);border-radius:12px;padding:10px 12px;font:inherit;color:var(--ink);background:var(--bg)}',
    '.btn{height:42px;min-width:42px;border:0;border-radius:12px;background:var(--brand);color:var(--brand-ink);cursor:pointer;display:grid;place-items:center}',
    '.btn[disabled]{opacity:.5;cursor:not-allowed}.btn svg{width:20px;height:20px}',
    '.foot{padding:0 14px 10px;font-size:11.5px;color:var(--muted)}.foot a{color:inherit}',
    '.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}'
  ].join('');

  function el(tag, attrs, children) {
    var node = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (k) {
        if (k === 'text') node.textContent = attrs[k];
        else if (k === 'html') node.innerHTML = attrs[k]; // used only for static SVG icons below
        else node.setAttribute(k, attrs[k]);
      });
    }
    (children || []).forEach(function (c) { node.appendChild(c); });
    return node;
  }

  var ICON_CHAT = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/></svg>';
  var ICON_X = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';
  var ICON_SEND = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h13M13 6l6 6-6 6"/></svg>';
  var ICON_WA = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2a8.2 8.2 0 0 1-4.2-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.2-.4.2-.4.7-1.3.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3 3 3 0 0 0-.9 2.2 5.2 5.2 0 0 0 1.1 2.7 11.8 11.8 0 0 0 4.5 4 5.1 5.1 0 0 0 3.1.6 2.6 2.6 0 0 0 1.7-1.2 2.1 2.1 0 0 0 .2-1.2c-.1-.1-.3-.2-.5-.3z"/></svg>';

  var wrap = el('div', { class: 'wrap' });
  var launch = el('button', { class: 'launch', type: 'button', 'aria-haspopup': 'dialog', 'aria-expanded': 'false', html: ICON_CHAT });
  launch.appendChild(el('span', { text: 'Chat with us' }));

  var panel = el('div', { class: 'panel', role: 'dialog', 'aria-modal': 'false', 'aria-label': 'Chat with ' + cfg.agentName });
  var head = el('div', { class: 'head' }, [
    el('div', { class: 'av', text: 'S', 'aria-hidden': 'true' }),
    el('div', { class: 'who' }, [el('b', { text: cfg.agentName }), el('span', { text: 'AI assistant · our team follows up' })])
  ]);
  if (cfg.whatsapp) {
    head.appendChild(el('a', { class: 'wa', href: 'https://wa.me/' + cfg.whatsapp, target: '_blank', rel: 'noopener noreferrer', title: 'WhatsApp our team', 'aria-label': 'WhatsApp our team', html: ICON_WA }));
  }
  var closeBtn = el('button', { class: 'x', type: 'button', 'aria-label': 'Close chat', html: ICON_X });
  head.appendChild(closeBtn);

  var log = el('div', { class: 'log', 'aria-live': 'polite', 'aria-relevant': 'additions' });
  var chips = el('div', { class: 'chips' });
  var input = el('textarea', { rows: '1', placeholder: 'Type your question…', 'aria-label': 'Your message', maxlength: String(cfg.maxChars) });
  var send = el('button', { class: 'btn', type: 'submit', 'aria-label': 'Send', html: ICON_SEND });
  var form = el('form', { class: 'form' }, [input, send]);
  var foot = el('div', { class: 'foot' });
  foot.appendChild(document.createTextNode('AI assistant: it can make mistakes, and our team confirms prices and demos. Please don’t share passwords or bank details. '));
  if (cfg.privacyUrl) foot.appendChild(el('a', { href: cfg.privacyUrl, target: '_blank', rel: 'noopener', text: 'Privacy' }));

  panel.appendChild(head);
  panel.appendChild(log);
  panel.appendChild(chips);
  panel.appendChild(form);
  panel.appendChild(foot);
  wrap.appendChild(el('style', { text: css }));
  wrap.appendChild(launch);
  wrap.appendChild(panel);
  root.appendChild(wrap);

  // ---------- safe rendering: text only, with **bold**, "- " lists, line breaks and http(s) links ----------
  function inline(parent, text) {
    var parts = String(text).split(/(\*\*[^*\n]+\*\*)/g);
    parts.forEach(function (part) {
      if (/^\*\*[^*\n]+\*\*$/.test(part)) {
        parent.appendChild(el('strong', { text: part.slice(2, -2) }));
        return;
      }
      var re = /(https?:\/\/[^\s<>"')\]]+)/g;
      var last = 0;
      var m;
      while ((m = re.exec(part)) !== null) {
        if (m.index > last) parent.appendChild(document.createTextNode(part.slice(last, m.index)));
        var url = m[1].replace(/[.,;:!?]+$/, '');
        parent.appendChild(el('a', { href: url, target: '_blank', rel: 'noopener noreferrer nofollow', text: url }));
        last = m.index + url.length;
      }
      if (last < part.length) parent.appendChild(document.createTextNode(part.slice(last)));
    });
  }

  function renderText(node, text) {
    var lines = String(text).replace(/\r/g, '').split('\n');
    var list = null;
    var para = null;
    lines.forEach(function (line) {
      var item = /^\s*(?:[-•*]|\d+[.)])\s+(.*)$/.exec(line);
      if (item) {
        if (!list) { list = el('ul'); node.appendChild(list); }
        var li = el('li');
        inline(li, item[1]);
        list.appendChild(li);
        para = null;
      } else if (line.trim() === '') {
        list = null;
        para = null;
      } else {
        list = null;
        if (!para) { para = el('p'); node.appendChild(para); } else { para.appendChild(el('br')); }
        inline(para, line);
      }
    });
  }

  function addMessage(role, text, remember) {
    var node = el('div', { class: 'msg ' + (role === 'me' ? 'me' : 'bot') });
    if (role !== 'me') node.appendChild(el('span', { class: 'sr', text: cfg.agentName + ': ' }));
    renderText(node, text);
    log.appendChild(node);
    log.scrollTop = log.scrollHeight;
    if (remember) {
      state.log.push({ r: role, t: String(text).slice(0, 4000) });
      persist();
    }
  }

  function addNote(text) {
    log.appendChild(el('div', { class: 'err', role: 'status', text: text }));
    log.scrollTop = log.scrollHeight;
  }

  function renderChips() {
    chips.textContent = '';
    if (state.log.length > 0) return;
    QUICK.forEach(function (q) {
      var b = el('button', { class: 'chip', type: 'button', text: q });
      b.addEventListener('click', function () { ask(q); });
      chips.appendChild(b);
    });
  }

  function restore() {
    log.textContent = '';
    addMessage('bot', GREETING, false);
    state.log.forEach(function (m) { addMessage(m.r === 'me' ? 'me' : 'bot', m.t, false); });
    renderChips();
  }

  // ---------- sending ----------
  var busy = false;
  var typing = null;

  function setBusy(on) {
    busy = on;
    send.disabled = on;
    if (on) {
      typing = el('div', { class: 'msg bot dots', 'aria-label': cfg.agentName + ' is typing' }, [el('i'), el('i'), el('i')]);
      log.appendChild(typing);
      log.scrollTop = log.scrollHeight;
    } else if (typing && typing.parentNode) {
      typing.parentNode.removeChild(typing);
      typing = null;
    }
  }

  function ask(text) {
    text = String(text || '').trim();
    if (!text || busy) return;
    if (text.length > cfg.maxChars) text = text.slice(0, cfg.maxChars);
    open();
    addMessage('me', text, true);
    renderChips();
    setBusy(true);

    var controller = window.AbortController ? new AbortController() : null;
    var timer = setTimeout(function () { if (controller) controller.abort(); }, 90000);
    fetch(cfg.endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ conversation_id: state.id, message: text, page: String(location.href).slice(0, 300) }),
      signal: controller ? controller.signal : undefined,
      credentials: 'omit'
    })
      .then(function (res) {
        return res.json().catch(function () { return {}; }).then(function (body) { return { status: res.status, body: body }; });
      })
      .then(function (r) {
        setBusy(false);
        var b = r.body || {};
        if (typeof b.conversation_id === 'string') { state.id = b.conversation_id; persist(); }
        if (typeof b.reply === 'string' && b.reply) {
          addMessage('bot', b.reply, true);
        } else {
          addNote(typeof b.error === 'string' ? b.error : 'Sorry, something went wrong. Please try again.');
        }
      })
      .catch(function () {
        setBusy(false);
        addNote('Could not reach the assistant. Check your internet and try again' + (cfg.whatsapp ? ', or WhatsApp us.' : '.'));
      })
      .then(function () { clearTimeout(timer); });
  }

  // ---------- open / close ----------
  function open() {
    if (state.open) return;
    state.open = true;
    panel.classList.add('on');
    launch.style.display = 'none';
    launch.setAttribute('aria-expanded', 'true');
    setTimeout(function () { input.focus(); }, 30);
  }
  function close() {
    state.open = false;
    panel.classList.remove('on');
    launch.style.display = '';
    launch.setAttribute('aria-expanded', 'false');
    launch.focus();
  }

  launch.addEventListener('click', open);
  closeBtn.addEventListener('click', close);
  panel.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var t = input.value;
    input.value = '';
    input.style.height = '';
    ask(t);
  });
  input.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
      e.preventDefault();
      form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', { cancelable: true }));
    }
  });
  input.addEventListener('input', function () {
    input.style.height = 'auto';
    input.style.height = Math.min(input.scrollHeight, 120) + 'px';
  });

  restore();
  (document.body || document.documentElement).appendChild(host);

  window.SADMSChat = {
    open: open,
    close: close,
    ask: ask,
    reset: function () { state.id = null; state.log = []; persist(); restore(); }
  };
})();
