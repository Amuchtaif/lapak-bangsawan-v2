/* Toast + confirmDialog panel admin (TASK-009). Teks selalu lewat textContent. Tanpa dependensi. */
(function () {
  'use strict';
  if (window.Toast) return;

  var ICONS = { success: 'check_circle', error: 'error', warning: 'warning', info: 'info' };
  var TITLES = { success: 'Berhasil', error: 'Gagal', warning: 'Perlu diperiksa', info: 'Info' };
  var BASE_MS = { success: 4000, info: 5000, warning: 7000, error: 0 };
  var QUEUE_KEY = 'lb_toast_queue';
  var MAX = 3;
  var seq = 0;
  var stack = null, items = [], hovering = false, focusInside = false, lastFocus = null;

  function norm(type) { return ICONS[type] ? type : 'info'; }
  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }
  function icon(name) { var s = el('span', 'material-icons-round', name); s.setAttribute('aria-hidden', 'true'); return s; }

  function ensureStack() {
    if (stack && document.body.contains(stack)) return stack;
    stack = document.createElement('section');
    stack.className = 'lb-toast-stack';
    stack.setAttribute('aria-label', 'Notifikasi');
    stack.addEventListener('mouseenter', function () { hovering = true; syncPause(); });
    stack.addEventListener('mouseleave', function () { hovering = false; syncPause(); });
    stack.addEventListener('focusin', function (e) { if (!focusInside) lastFocus = e.relatedTarget; focusInside = true; syncPause(); });
    stack.addEventListener('focusout', function (e) { if (!stack.contains(e.relatedTarget)) { focusInside = false; syncPause(); } });
    stack.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape') return;
      var t = e.target.closest ? e.target.closest('.lb-toast') : null;
      if (!t) return;
      e.preventDefault();
      var it = items.filter(function (x) { return x.card === t; })[0];
      if (it) dismissItem(it, true);
    });
    document.body.appendChild(stack);
    return stack;
  }

  function announce(type, title, message) {
    var id = type === 'error' ? 'lb-toast-assertive' : 'lb-toast-polite';
    var region = document.getElementById(id);
    if (!region) {
      region = el('div', 'lb-sr-only');
      region.id = id;
      region.setAttribute('role', type === 'error' ? 'alert' : 'status');
      region.setAttribute('aria-live', type === 'error' ? 'assertive' : 'polite');
      region.setAttribute('aria-atomic', 'true');
      document.body.appendChild(region);
    }
    region.textContent = '';
    setTimeout(function () { region.textContent = title + (message ? '. ' + message + '.' : ''); }, 100);
  }

  function durationFor(o) {
    var d;
    if (typeof o.duration === 'number') d = o.duration; else d = BASE_MS[o.type];
    if (d === 0) return 0;
    if (!(d > 0)) d = BASE_MS[o.type];
    if (d === 0) return 0;
    if (o.type === 'error' && d < 8000) d = 8000;
    if (o.message && o.message.length > 80) d += 2000;
    if (o.action && d < 8000) d = 8000;
    return d;
  }

  function syncPause() {
    var paused = hovering || focusInside || document.visibilityState === 'hidden';
    if (!stack) return;
    stack.classList.toggle('is-paused', paused);
    items.forEach(function (it) {
      if (!it.duration) return;
      if (paused) {
        if (it.timer) { clearTimeout(it.timer); it.timer = null; it.left = Math.max(300, it.left - (Date.now() - it.startedAt)); }
      } else if (!it.timer) {
        it.startedAt = Date.now();
        it.timer = setTimeout(function () { dismissItem(it); }, it.left);
      }
    });
  }
  document.addEventListener('visibilitychange', syncPause);

  function dismissItem(it, fromKeyboard) {
    var idx = items.indexOf(it);
    if (idx < 0) return;
    items.splice(idx, 1);
    if (it.timer) clearTimeout(it.timer);
    var next = items[idx] || items[idx - 1] || null;
    if (fromKeyboard) {
      var target = next ? next.card.querySelector('.lb-toast__close') : null;
      if (!target && lastFocus && document.contains(lastFocus) && lastFocus.focus) target = lastFocus;
      if (!target) target = document.querySelector('main') || null;
      if (target) { if (target === document.querySelector('main') && !target.hasAttribute('tabindex')) target.setAttribute('tabindex', '-1'); target.focus(); }
      if (!next) focusInside = false;
    }
    it.card.classList.add('is-leaving');
    var finish = function () { if (it.slot.parentNode) it.slot.parentNode.removeChild(it.slot); syncPause(); };
    var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
    setTimeout(function () { it.slot.classList.add('is-collapsing'); setTimeout(finish, reduce ? 0 : 170); }, reduce ? 120 : 160);
  }

  function evictIfNeeded() {
    while (items.length >= MAX) {
      // buang yang tertua non-error lebih dulu; bila semua error, buang error tertua
      var victim = null, i;
      for (i = items.length - 1; i >= 0; i--) { if (items[i].type !== 'error') { victim = items[i]; break; } }
      if (!victim) victim = items[items.length - 1];
      dismissInstant(victim);
    }
  }
  function dismissInstant(it) {
    var idx = items.indexOf(it); if (idx >= 0) items.splice(idx, 1);
    if (it.timer) clearTimeout(it.timer);
    if (it.slot.parentNode) it.slot.parentNode.removeChild(it.slot);
  }

  function startTimer(it) {
    if (it.timer) clearTimeout(it.timer);
    it.timer = null;
    if (!it.duration) return;
    it.left = it.duration;
    var timerEl = it.card.querySelector('.lb-toast__timer i');
    if (timerEl) { timerEl.style.animation = 'none'; void timerEl.offsetWidth; timerEl.style.animation = ''; }
    var paused = hovering || focusInside || document.visibilityState === 'hidden';
    if (!paused) { it.startedAt = Date.now(); it.timer = setTimeout(function () { dismissItem(it); }, it.left); }
  }

  function show(o) {
    o = o || {};
    var type = norm(o.type);
    var title = (o.title != null && String(o.title) !== '') ? String(o.title) : TITLES[type];
    var message = o.message != null ? String(o.message) : '';
    var action = o.action && o.action.label ? o.action : null;
    var s = ensureStack();

    // duplikat: naikkan ke atas dan mulai ulang waktunya
    for (var i = 0; i < items.length; i++) {
      var x = items[i];
      if (x.type === type && x.title === title && x.message === message) {
        s.insertBefore(x.slot, s.firstChild);
        items.splice(i, 1); items.unshift(x);
        x.card.classList.remove('is-bumped'); void x.card.offsetWidth; x.card.classList.add('is-bumped');
        startTimer(x);
        return x.id;
      }
    }
    evictIfNeeded();

    var id = 'lb-toast-' + (++seq);
    var slot = el('div', 'lb-toast-slot');
    var wrap = el('div', 'lb-toast-wrap');
    var card = el('div', 'lb-toast lb-toast--' + type);
    card.id = id;
    card.setAttribute('role', 'group');
    card.setAttribute('aria-labelledby', id + '-title');
    if (message) card.setAttribute('aria-describedby', id + '-msg');
    var ic = el('div', 'lb-toast__icon'); ic.setAttribute('aria-hidden', 'true'); ic.appendChild(icon(ICONS[type]));
    var body = el('div', 'lb-toast__body');
    var t = el('p', 'lb-toast__title', title); t.id = id + '-title'; body.appendChild(t);
    if (message) { var m = el('p', 'lb-toast__msg', message); m.id = id + '-msg'; body.appendChild(m); }
    var it = { id: id, type: type, title: title, message: message, card: card, slot: slot, timer: null, duration: 0, left: 0, startedAt: 0 };
    if (action) {
      var ab = el('button', 'lb-toast__action', String(action.label)); ab.type = 'button';
      ab.addEventListener('click', function () {
        try {
          if (typeof action.onClick === 'function') action.onClick();
          else if (typeof action.call === 'string' && /^[A-Za-z_]\w*$/.test(action.call) && typeof window[action.call] === 'function') window[action.call].apply(null, Array.isArray(action.args) ? action.args : []);
          else if (action.href) window.open(String(action.href), action.target === '_blank' ? '_blank' : '_self');
        } finally { dismissItem(it); }
      });
      body.appendChild(ab);
    }
    var close = el('button', 'lb-toast__close'); close.type = 'button'; close.setAttribute('aria-label', 'Tutup notifikasi'); close.appendChild(icon('close'));
    close.addEventListener('click', function () { dismissItem(it, document.activeElement === close); });
    card.appendChild(ic); card.appendChild(body); card.appendChild(close);

    it.duration = durationFor({ type: type, message: message, duration: o.duration, action: action });
    if (it.duration) {
      var tm = el('div', 'lb-toast__timer'); tm.setAttribute('aria-hidden', 'true');
      var bar = document.createElement('i'); bar.style.setProperty('--lb-dur', it.duration + 'ms'); card.style.setProperty('--lb-dur', it.duration + 'ms');
      tm.appendChild(bar); card.appendChild(tm);
    }
    wrap.appendChild(card); slot.appendChild(wrap);
    s.insertBefore(slot, s.firstChild);
    items.unshift(it);
    startTimer(it);
    announce(type, title, message);
    return id;
  }

  function dismiss(id) { items.slice().forEach(function (it) { if (it.id === id) dismissItem(it); }); }
  function clear() { items.slice().forEach(function (it) { dismissInstant(it); }); }

  function readQueue() {
    var q = [];
    try { var r = JSON.parse(sessionStorage.getItem(QUEUE_KEY)); if (Array.isArray(r)) q = r; } catch (e) { /* abaikan */ }
    return q;
  }
  function queue(o) {
    try {
      var q = readQueue();
      q.push({ type: norm(o && o.type), title: o && o.title != null ? String(o.title) : '', message: o && o.message != null ? String(o.message) : '' });
      sessionStorage.setItem(QUEUE_KEY, JSON.stringify(q.slice(-10)));
    } catch (e) { /* sessionStorage tidak tersedia */ }
  }

  window.Toast = {
    show: show,
    success: function (message, title) { return show({ type: 'success', title: title, message: message }); },
    error: function (message, title) { return show({ type: 'error', title: title, message: message }); },
    warning: function (message, title) { return show({ type: 'warning', title: title, message: message }); },
    info: function (message, title) { return show({ type: 'info', title: title, message: message }); },
    dismiss: dismiss, clear: clear, queue: queue
  };

  // ---------- muat awal: flash dari PHP, antrean sessionStorage, kunci lama ----------
  function stripUrlParams() {
    try {
      var u = new URL(location.href), changed = false;
      ['success', 'error'].forEach(function (k) { if (u.searchParams.has(k)) { u.searchParams.delete(k); changed = true; } });
      if (changed) history.replaceState(history.state, '', u.pathname + (u.search || '') + u.hash);
    } catch (e) { /* abaikan */ }
  }
  function loadInitial() {
    var list = [];
    var node = document.getElementById('lb-toast-initial');
    if (node) { try { var a = JSON.parse(node.textContent); if (Array.isArray(a)) list = list.concat(a); } catch (e) { /* abaikan */ } }
    var q = readQueue(); if (q.length) list = list.concat(q);
    try { sessionStorage.removeItem(QUEUE_KEY); } catch (e) { /* abaikan */ }
    // kunci lama (transisi): po_toast dan closingToast
    ['po_toast', 'closingToast'].forEach(function (k) {
      try {
        var raw = sessionStorage.getItem(k); if (!raw) return;
        sessionStorage.removeItem(k);
        var v; try { v = JSON.parse(raw); } catch (e) { v = null; }
        if (v && typeof v === 'object') {
          var msg = v.message || v.msg || v.title || v.text || '';
          var ty = v.type || v.icon || v.status || 'success';
          if (msg) list.push({ type: ty === 'ok' ? 'success' : ty, message: String(msg) });
        } else if (typeof raw === 'string' && raw) list.push({ type: 'success', message: raw });
      } catch (e) { /* abaikan */ }
    });
    stripUrlParams();
    list.forEach(function (t) { if (t && (t.message || t.title)) show({ type: t.type, title: t.title, message: t.message, action: t.action && (t.action.href || t.action.call) ? t.action : null }); });
  }
  function boot() { setTimeout(loadInitial, 150); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
  window.addEventListener('pageshow', function (e) { if (e.persisted) stripUrlParams(); });

  // Opsi SweetAlert2 yang disamakan dengan tampilan admin (dialog berisi input tetap Swal pada fase ini).
  window.lbSwalOptions = function (tone) {
    return {
      buttonsStyling: false,
      reverseButtons: true,
      icon: undefined,
      customClass: {
        popup: 'lb-swal',
        title: 'lb-swal__title',
        confirmButton: 'lb-btn ' + (tone === 'danger' ? 'lb-btn--danger' : 'lb-btn--primary'),
        cancelButton: 'lb-btn lb-btn--ghost',
        actions: 'lb-swal__actions',
        input: 'lb-swal__input'
      }
    };
  };

  // ---------- confirmDialog ----------
  var dlgOpen = false;
  window.confirmDialog = function (opts) {
    opts = opts || {};
    return new Promise(function (resolve) {
      if (dlgOpen) { resolve(false); return; }
      dlgOpen = true;
      var tone = opts.tone === 'primary' ? 'primary' : 'danger';
      var opener = document.activeElement;
      var uid = 'lb-dlg-' + (++seq);
      var back = el('div', 'lb-dialog-backdrop');
      var dlg = el('div', 'lb-dialog lb-dialog--' + tone);
      dlg.setAttribute('role', tone === 'danger' ? 'alertdialog' : 'dialog');
      dlg.setAttribute('aria-modal', 'true');
      dlg.setAttribute('aria-labelledby', uid + '-t');
      if (opts.message) dlg.setAttribute('aria-describedby', uid + '-m');
      var inn = el('div', 'lb-dialog__in');
      var ic = el('div', 'lb-dialog__ic'); ic.setAttribute('aria-hidden', 'true'); ic.appendChild(icon(tone === 'danger' ? 'warning' : 'help_outline'));
      var tx = el('div');
      var h = el('h3', 'lb-dialog__title', opts.title || 'Lanjutkan?'); h.id = uid + '-t'; tx.appendChild(h);
      if (opts.message) { var p = el('p', 'lb-dialog__msg', opts.message); p.id = uid + '-m'; tx.appendChild(p); }
      inn.appendChild(ic); inn.appendChild(tx);
      var foot = el('div', 'lb-dialog__foot');
      var cancel = el('button', 'lb-btn lb-btn--ghost', opts.cancelLabel || 'Batal'); cancel.type = 'button';
      var ok = el('button', 'lb-btn lb-btn--' + (tone === 'danger' ? 'danger' : 'primary'), opts.confirmLabel || (tone === 'danger' ? 'Hapus' : 'Lanjutkan')); ok.type = 'button';
      foot.appendChild(cancel); foot.appendChild(ok);
      dlg.appendChild(inn); dlg.appendChild(foot); back.appendChild(dlg);
      document.body.appendChild(back);
      var prevOverflow = document.body.style.overflow;
      requestAnimationFrame(function () { back.classList.add('is-open'); });
      (tone === 'danger' ? cancel : ok).focus();

      var done = false;
      function restoreFocus() {
        // Kembalikan fokus ke pemicu untuk kedua hasil (batal maupun konfirmasi),
        // hanya bila elemennya masih terhubung ke DOM.
        if (opener && opener !== document.body && document.contains(opener) && typeof opener.focus === 'function') {
          try { opener.focus(); } catch (e) { /* abaikan */ }
        }
      }
      function close(val) {
        if (done) return; done = true;
        document.removeEventListener('keydown', onKey, true);
        document.body.style.overflow = prevOverflow;
        back.classList.remove('is-open');
        setTimeout(function () {
          if (back.parentNode) back.parentNode.removeChild(back);
          dlgOpen = false;
          restoreFocus();
        }, 160);
        resolve(val);
      }
      function onKey(e) {
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(false); }
        else if (e.key === 'Tab') {
          var f = [cancel, ok]; var i = f.indexOf(document.activeElement);
          e.preventDefault();
          f[(i + (e.shiftKey ? f.length - 1 : 1)) % f.length].focus();
        }
      }
      document.addEventListener('keydown', onKey, true);
      document.body.style.overflow = 'hidden';
      cancel.addEventListener('click', function () { close(false); });
      ok.addEventListener('click', function () { ok.disabled = true; close(true); });
      back.addEventListener('mousedown', function (e) { if (e.target === back) close(false); });
    });
  };
})();
