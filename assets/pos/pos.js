/* POS Kasir — Lapak Bangsawan. JS vanilla, tanpa dependensi.
   Spesifikasi: design/TASK-002/spec.md. Kontrak API: reports/TASK-002-TITAN-api.md.
   Harga/total di sini hanya pratinjau; server menghitung ulang. */
(function () {
  'use strict';

  var boot = JSON.parse(document.getElementById('pos-boot').textContent);
  var BASE = boot.base_url;
  var KEY_CART = 'lb_pos_cart_v1';
  var KEY_SIZE = 'lb_pos_receipt_size';
  var API_PRODUCTS = BASE + 'admin/pos_api/products.php';
  var API_CHECKOUT = BASE + 'admin/pos_api/checkout.php';

  // ---------- util ----------
  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  var nf0 = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });
  function fmtRp(n) { return 'Rp' + nf0.format(Math.max(0, Math.round(n))); }
  function fmtNum(n, d) { return new Intl.NumberFormat('id-ID', { maximumFractionDigits: d }).format(n); }
  function fmtKg(n) { return new Intl.NumberFormat('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(n); }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function round1(x) { return Math.round(x * 10) / 10; }
  function round2(x) { return Math.round(x * 100) / 100; }
  function uuid() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    var b = new Uint8Array(16); (window.crypto || {}).getRandomValues ? crypto.getRandomValues(b) : b.forEach(function (_, i) { b[i] = Math.random() * 256; });
    b[6] = (b[6] & 0x0f) | 0x40; b[8] = (b[8] & 0x3f) | 0x80;
    var h = Array.prototype.map.call(b, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
    return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
  }
  function lsGet(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function lsSet(k, v) { try { localStorage.setItem(k, v); } catch (e) { /* diabaikan */ } }
  function lsDel(k) { try { localStorage.removeItem(k); } catch (e) { /* diabaikan */ } }
  function icon(id, cls) { return '<svg class="ico ' + (cls || '') + '" aria-hidden="true"><use href="#' + id + '"/></svg>'; }

  // ---------- state ----------
  var S = {
    products: [], rules: [], csrf: '', byId: new Map(), loadFailed: !boot.catalog,
    customers: boot.customers || [],
    cart: newCart(),
    query: '', category: null, hi: 0, view: [], scanBuf: '', scanAt: 0,
    online: navigator.onLine !== false,
    serverFlags: new Map(), recent: null,
    saving: false, success: null, restored: null, sheetOpen: false, discOpen: false,
    undo: null, toastTimer: null, modals: []
  };
  function newCart() { return { items: [], customer_id: null, manual_discount: 0, payment_method: 'cash', idempotency_key: null }; }

  S.images = boot.images || {};
  if (boot.catalog) {
    S.products = boot.catalog.products || [];
    S.rules = boot.catalog.wholesale_rules || [];
    S.csrf = boot.catalog.csrf_token || '';
  }
  if (!S.csrf) { var m = $('meta[name="csrf-token"]'); S.csrf = m ? m.content : ''; }

  // ---------- produk ----------
  function isPcs(p) { return !!p.is_package || p.unit !== 'kg'; }
  function unitLabel(p) { return p.is_package ? 'pcs' : (p.unit === 'kg' ? 'kg' : (p.unit || 'pcs')); }
  // Stok dalam satuan input (ons untuk berat, pcs untuk lainnya).
  function stockQ(p) { return isPcs(p) ? Math.floor(p.stock + 1e-9) : Math.floor(p.stock * 100 + 1e-6) / 10; }
  function toBase(p, q) { return isPcs(p) ? q : Math.round(q * 10) / 100; } // ons -> kg (2 desimal)
  function inCartQ(p) { var it = findItem(p.id); return it ? it.qty : 0; }
  function findItem(id) { for (var i = 0; i < S.cart.items.length; i++) if (S.cart.items[i].product_id === id) return S.cart.items[i]; return null; }
  function qtyText(p, q) { return isPcs(p) ? (q + ' ' + unitLabel(p)) : (fmtNum(q, 1) + ' ons'); }

  function indexProducts() {
    S.products.sort(function (a, b) { return String(a.name).localeCompare(String(b.name), 'id'); });
    S.byId = new Map();
    S.products.forEach(function (p) {
      p._q = String(p.name || '').toLowerCase();
      p._code = String(p.short_code || '').toUpperCase();
      S.byId.set(p.id, p);
    });
  }

  // ---------- perhitungan (pratinjau) ----------
  function calc() {
    var sub = 0, cw = {}, count = 0;
    S.cart.items.forEach(function (it) {
      var p = S.byId.get(it.product_id); if (!p) return;
      var b = toBase(p, it.qty);
      sub += round2(p.price * b);
      if (!isPcs(p)) cw[p.category] = (cw[p.category] || 0) + b; // grosir: hanya produk berat (kg), sama dengan server
      count++;
    });
    var byCat = {};
    S.rules.forEach(function (r) { (byCat[r.category] = byCat[r.category] || []).push(r); });
    var sys = 0;
    Object.keys(cw).forEach(function (cat) {
      var list = (byCat[cat] || []).slice().sort(function (a, b) { return b.min_weight_kg - a.min_weight_kg; });
      for (var i = 0; i < list.length; i++) {
        if (cw[cat] >= list[i].min_weight_kg) { sys += round2(cw[cat] * list[i].discount_per_kg); break; }
      }
    });
    sub = round2(sub); sys = round2(sys);
    var max = Math.max(0, Math.floor(sub - sys));
    var man = Math.min(S.cart.manual_discount || 0, max);
    return { sub: sub, sys: sys, man: man, max: max, total: Math.max(0, round2(sub - sys - man)), count: count };
  }

  // ---------- simpan lokal (tanpa harga/nama) ----------
  function persist() {
    if (!S.cart.items.length && !S.cart.manual_discount) { lsDel(KEY_CART); return; }
    lsSet(KEY_CART, JSON.stringify({
      items: S.cart.items.map(function (i) { return { product_id: i.product_id, qty: i.qty }; }),
      customer_id: S.cart.customer_id, manual_discount: S.cart.manual_discount,
      payment_method: S.cart.payment_method, idempotency_key: S.cart.idempotency_key, updated_at: Date.now()
    }));
  }
  function restore() {
    var raw = lsGet(KEY_CART); if (!raw) return;
    var d; try { d = JSON.parse(raw); } catch (e) { lsDel(KEY_CART); return; }
    if (!d || !Array.isArray(d.items) || !d.items.length) return;
    var kept = [], removed = 0;
    d.items.forEach(function (i) {
      var p = S.byId.get(Number(i.product_id)); var q = Number(i.qty);
      if (!p || !(q > 0)) { removed++; return; }
      kept.push({ product_id: p.id, qty: isPcs(p) ? Math.floor(q) : round1(q) });
    });
    if (!kept.length) { lsDel(KEY_CART); return; }
    S.cart.items = kept;
    S.cart.customer_id = S.customers.some(function (c) { return c.id === d.customer_id; }) ? d.customer_id : null;
    S.cart.manual_discount = Math.max(0, Math.floor(Number(d.manual_discount) || 0));
    S.cart.payment_method = d.payment_method === 'transfer' ? 'transfer' : 'cash';
    S.cart.idempotency_key = typeof d.idempotency_key === 'string' && /^[A-Za-z0-9-]{8,64}$/.test(d.idempotency_key) ? d.idempotency_key : null;
    S.restored = { count: kept.length, removed: removed };
  }
  function ensureKey() { if (!S.cart.idempotency_key) S.cart.idempotency_key = uuid(); }

  // ---------- toast ----------
  function toast(text, action, ms) {
    var root = $('#toast-root');
    clearTimeout(S.toastTimer);
    root.innerHTML = '<div class="toast" role="status">' + esc(text) +
      (action ? ' <button type="button" class="link-btn" data-act="toast-action">' + esc(action.label) + '</button>' : '') + '</div>';
    S.toastAction = action ? action.fn : null;
    S.toastTimer = setTimeout(function () { root.innerHTML = ''; S.toastAction = null; }, ms || (action ? 5000 : 2500));
  }

  // ---------- modal ----------
  function openModal(o) {
    var root = $('#modal-root');
    var id = 'dlg-' + Math.random().toString(36).slice(2, 8);
    var ov = document.createElement('div');
    ov.className = 'overlay';
    ov.innerHTML = '<div class="dialog ' + (o.cls || '') + '" role="dialog" aria-modal="true" aria-labelledby="' + id + '" tabindex="-1">' +
      o.html.replace('__ID__', id) + '</div>';
    var entry = {
      el: ov, dlg: ov.firstChild, opener: document.activeElement, closable: o.closable !== false,
      onClose: o.onClose, onEnter: o.onEnter, locked: function () { return false; }
    };
    ov.addEventListener('mousedown', function (e) { if (e.target === ov && entry.closable && !entry.locked()) closeModal(entry); });
    root.appendChild(ov);
    S.modals.push(entry);
    $('#app').inert = true;
    $('#toast-root').innerHTML = ''; clearTimeout(S.toastTimer);
    // Fokus awal hanya ke elemen non-editable (tombol/dialog); field ketik aktif hanya bila diketuk (keyboard sistem tablet).
    var first = o.focus ? entry.dlg.querySelector(o.focus) : null;
    if (first && isEditable(first)) first = null;
    (first || entry.dlg).focus();
    return entry;
  }
  function closeModal(entry) {
    var i = S.modals.indexOf(entry); if (i < 0) return;
    S.modals.splice(i, 1);
    entry.el.remove();
    if (entry.onClose) entry.onClose();
    if (!S.modals.length) {
      $('#app').inert = false;
      // Jangan pernah memfokuskan kolom cari otomatis (keyboard sistem tablet akan muncul).
      if (S.success) { var b = $('#btn-print'); if (b) b.focus(); }
      else if (entry.opener && entry.opener !== document.body && document.contains(entry.opener) && entry.opener.focus && !isEditable(entry.opener)) entry.opener.focus();
    } else {
      S.modals[S.modals.length - 1].dlg.focus();
    }
  }
  function topModal() { return S.modals.length ? S.modals[S.modals.length - 1] : null; }
  function trapTab(e, dlg) {
    var f = $$('button:not(:disabled),input:not(:disabled),[href],[tabindex]:not([tabindex="-1"])', dlg).filter(function (x) { return x.offsetParent !== null; });
    if (!f.length) return;
    var first = f[0], last = f[f.length - 1];
    if (e.shiftKey && (document.activeElement === first || document.activeElement === dlg)) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
  }
  // Hanya dipanggil dari shortcut eksplisit (F2 atau "/"); tidak pernah otomatis.
  function focusSearch(select) {
    if (S.modals.length || S.success || S.sheetOpen) return;
    var q = $('#q'); if (!q) return;
    q.focus(); if (select) q.select();
  }
  function isEditable(el) {
    if (!el || el.nodeType !== 1) return false;
    var t = (el.tagName || '').toLowerCase();
    return t === 'input' || t === 'textarea' || t === 'select' || el.isContentEditable === true;
  }

  // ---------- render: produk ----------
  function categories() {
    var seen = {}, out = [];
    S.products.forEach(function (p) { if (!seen[p.category]) { seen[p.category] = 1; out.push(p.category); } });
    return out;
  }
  function computeView() {
    var q = S.query.trim().toLowerCase(), QU = q.toUpperCase();
    var list = S.products.filter(function (p) { return !S.category || p.category === S.category; });
    if (q) {
      var g1 = [], g2 = [], g3 = [];
      list.forEach(function (p) {
        if (p._code && p._code === QU) g1.push(p);
        else if (p._q.indexOf(q) === 0) g2.push(p);
        else if (p._q.indexOf(q) > 0) g3.push(p);
      });
      list = g1.concat(g2, g3);
    }
    var inStock = list.filter(function (p) { return p.stock > 0; });
    var out = list.filter(function (p) { return !(p.stock > 0); });
    S.view = inStock.concat(out);
    if (S.hi >= S.view.length) S.hi = Math.max(0, S.view.length - 1);
  }
  function renderChips() {
    var cats = categories();
    var h = '<button type="button" class="chip" data-act="cat" data-cat="" aria-pressed="' + (S.category ? 'false' : 'true') + '">Semua</button>';
    cats.forEach(function (c) {
      h += '<button type="button" class="chip" data-act="cat" data-cat="' + esc(c) + '" aria-pressed="' + (S.category === c ? 'true' : 'false') + '">' + esc(c) + '</button>';
    });
    $('#chips').innerHTML = cats.length ? h : '';
  }
  function renderProducts() {
    computeView();
    var grid = $('#grid'), note = $('#result-note');
    var q = S.query.trim();
    $('#q-clear').hidden = !S.query;
    if (S.loadFailed) {
      grid.innerHTML = '<div class="empty"><div class="t">Data produk gagal dimuat.</div><div class="small">Periksa koneksi, lalu muat ulang.</div><button type="button" class="btn" data-act="reload" style="margin-top:8px">Muat ulang</button></div>';
      note.hidden = true; return;
    }
    if (!S.products.length) {
      grid.innerHTML = '<div class="empty"><div class="t">Belum ada produk aktif.</div><a class="link-btn" style="display:inline-flex;align-items:center" href="' + BASE + 'admin/products">Kelola produk</a></div>';
      note.hidden = true; return;
    }
    if (q) { note.hidden = false; note.textContent = S.view.length + ' produk untuk “' + q + '”'; } else { note.hidden = true; }
    if (!S.view.length) {
      grid.innerHTML = '<div class="empty"><div class="t">Tidak ada produk “' + esc(q) + '”.</div><div class="small">Periksa kode, atau cari dengan nama.</div></div>';
      return;
    }
    var h = '';
    S.view.forEach(function (p, i) {
      var out = !(p.stock > 0), pcs = isPcs(p), it = findItem(p.id);
      var meta = fmtRp(p.price) + '/' + esc(unitLabel(p)); // short code tidak ditampilkan di kartu (tetap bisa dicari/di-scan)
      var stock = pcs ? 'Stok ' + fmtNum(Math.floor(p.stock), 0) + ' ' + esc(unitLabel(p)) : 'Stok ' + fmtNum(p.stock, 2) + ' kg';
      var badge = it ? '<span class="badge num">' + (pcs ? it.qty + ' ' + esc(unitLabel(p)) : fmtKg(toBase(p, it.qty)) + ' kg') + '</span>' : '';
      var img = S.images[p.id] ? '<img class="card-img" src="' + esc(BASE + encodeURI(S.images[p.id])) + '" alt="" loading="lazy" decoding="async">' : '';
      h += '<button type="button" class="card' + (img ? ' has-img' : '') + (i === S.hi ? ' sel' : '') + (out ? ' out' : '') + '" data-act="card" data-id="' + p.id + '" data-i="' + i + '"' +
        (out ? ' disabled aria-disabled="true"' : '') + ' title="' + esc(p.name) + '">' + img + '<span class="name">' + esc(p.name) + '</span><span class="meta num">' + meta + '</span>' +
        (out ? '<span class="badge badge-out">Habis</span>' : '<span class="meta num">' + stock + '</span>') + badge + '</button>';
    });
    grid.innerHTML = h;
  }

  // ---------- render: keranjang ----------
  function flagOf(it, p) {
    var f = S.serverFlags.get(it.product_id);
    if (f) return f;
    if (p && it.qty > stockQ(p) + 1e-9) return { text: 'Stok tersedia ' + (isPcs(p) ? Math.floor(p.stock) + ' ' + unitLabel(p) : fmtNum(p.stock, 2) + ' kg') };
    return null;
  }
  function renderCart() {
    var c = calc(), items = S.cart.items;
    var h = '', anyBad = false;
    if (!items.length) {
      h = '<div class="empty">' + icon('i-cart', 'x32').replace('class="ico x32"', 'class="ico" style="width:32px;height:32px;color:var(--disabled-text)"') +
        '<div class="t">Belum ada item.</div><div class="small">Scan kode atau ketuk produk.</div></div>';
    }
    items.forEach(function (it) {
      var p = S.byId.get(it.product_id); if (!p) return;
      var line = round2(p.price * toBase(p, it.qty)), pcs = isPcs(p), f = flagOf(it, p);
      if (f) anyBad = true;
      var qtxt = pcs ? it.qty + ' ' + esc(unitLabel(p)) : fmtNum(it.qty, 1) + ' ons (' + fmtKg(toBase(p, it.qty)) + ' kg)';
      h += '<div class="item' + (f ? ' bad' : '') + (S.recent === it.product_id ? ' new' : '') + '">' +
        '<button type="button" class="item-main" data-act="edit" data-id="' + p.id + '"><div class="item-name">' + esc(p.name) + '</div>' +
        '<div class="item-qty num">' + qtxt + ' × ' + fmtRp(p.price) + '/' + esc(unitLabel(p)) + '</div>' +
        (f ? '<div class="warn num">' + esc(f.text) + '</div>' : '') +
        '<div class="item-sub num">' + fmtRp(line) + '</div></button>' +
        '<button type="button" class="icon-btn" data-act="del" data-id="' + p.id + '" aria-label="Hapus ' + esc(p.name) + '">' + icon('i-del', 'muted') + '</button></div>';
    });
    S.recent = null;
    $('#items').innerHTML = h;
    $('#cart-alert').hidden = !anyBad;

    var cust = S.customers.filter(function (x) { return x.id === S.cart.customer_id; })[0];
    $('#cust-btn').innerHTML = '<span class="lbl">Pelanggan:</span><b>' + esc(cust ? cust.name : 'Walk-in') + '</b><span class="grow"></span>' + icon('i-chev', 'muted');

    $('#row-sub').hidden = !items.length; $('#v-sub').textContent = fmtRp(c.sub);
    $('#row-sys').hidden = !(c.sys > 0); $('#v-sys').textContent = '−' + fmtRp(c.sys);
    $('#row-man').hidden = !(c.man > 0); $('#v-man').textContent = '−' + fmtRp(c.man);
    $('#fine').hidden = !(c.sys > 0);
    $('#v-total').textContent = fmtRp(c.total);
    $('#bar-tot').textContent = fmtRp(c.total);
    $('#bar-cnt').textContent = items.length ? items.length + ' item' : 'Keranjang kosong';
    var canPay = items.length > 0 && S.online && !S.success;
    $('#pay-btn').disabled = !canPay; $('#bar-pay').disabled = !canPay;
    $('#pay-help').hidden = S.online;
    $('#disc-wrap').hidden = !S.discOpen && !(S.cart.manual_discount > 0);
    $('#disc-toggle').hidden = items.length === 0;
    $('#disc-toggle').setAttribute('aria-expanded', String(!$('#disc-wrap').hidden));
    var d = $('#disc');
    if (S.cart.manual_discount !== c.man) { S.cart.manual_discount = c.man; persist(); }
    if (document.activeElement !== d) d.value = S.cart.manual_discount ? nf0.format(S.cart.manual_discount) : '';
    var mm = $('#cart-menu-btn'); if (mm) mm.disabled = !items.length;
  }
  function renderBanners() {
    var h = '';
    if (!S.online) h += '<div class="banner warn" role="status">' + icon('i-wifi-off') + '<span class="txt">Koneksi terputus. Transaksi belum bisa disimpan; keranjang tetap aman.</span></div>';
    if (S.restored) {
      h += '<div class="banner info" role="status">' + icon('i-info') + '<span class="txt num">Keranjang sebelumnya dipulihkan (' + S.restored.count + ' item).' +
        (S.restored.removed ? ' ' + S.restored.removed + ' item dihapus karena produk tidak tersedia.' : '') +
        '</span><button type="button" class="btn" data-act="restore-clear">Kosongkan</button><button type="button" class="icon-btn" data-act="restore-close" aria-label="Tutup">' + icon('i-close') + '</button></div>';
    }
    $('#banners').innerHTML = h;
    var conn = $('#conn'); conn.classList.toggle('off', !S.online);
    $('#conn-t').textContent = S.online ? 'Online' : 'Offline';
  }
  function renderAll() { renderBanners(); renderChips(); renderProducts(); renderCart(); }

  // ---------- keranjang: aksi ----------
  function addToCart(p, q, mode) {
    var it = findItem(p.id);
    if (it) {
      it.qty = mode === 'edit' ? q : (isPcs(p) ? it.qty + q : round1(it.qty + q));
      if (mode !== 'edit') { S.cart.items.splice(S.cart.items.indexOf(it), 1); S.cart.items.unshift(it); }
    } else {
      ensureKey();
      S.cart.items.unshift({ product_id: p.id, qty: q });
    }
    S.serverFlags.delete(p.id);
    S.recent = p.id;
    persist(); renderProducts(); renderCart();
  }
  function removeItem(id) {
    var idx = -1; S.cart.items.forEach(function (i, k) { if (i.product_id === id) idx = k; });
    if (idx < 0) return;
    var item = S.cart.items.splice(idx, 1)[0];
    S.serverFlags.delete(id);
    if (!S.cart.items.length) { S.cart.manual_discount = 0; S.cart.idempotency_key = null; S.discOpen = false; }
    S.undo = { item: item, idx: idx };
    persist(); renderProducts(); renderCart();
    var p = S.byId.get(id);
    toast('Item dihapus', { label: 'Urungkan', fn: function () {
      if (!S.undo) return;
      ensureKey();
      S.cart.items.splice(Math.min(S.undo.idx, S.cart.items.length), 0, S.undo.item); S.undo = null;
      persist(); renderProducts(); renderCart();
    } });
    return p;
  }
  function clearCart() {
    S.cart = newCart(); S.serverFlags.clear(); S.restored = null; S.discOpen = false;
    lsDel(KEY_CART); renderAll();
  }

  // ---------- dialog berat / jumlah ----------
  function sanitizeQty(s, pcs) {
    s = String(s).replace(/\./g, ',').replace(pcs ? /[^0-9]/g : /[^0-9,]/g, '');
    if (!pcs) {
      var i = s.indexOf(',');
      if (i >= 0) s = s.slice(0, i + 1) + s.slice(i + 1).replace(/,/g, '').slice(0, 1);
    }
    s = s.replace(/^0+(?=\d)/, '');
    var parts = s.split(','); parts[0] = parts[0].slice(0, 5);
    s = parts.join(',');
    if (s.charAt(0) === ',') s = '0' + s;
    return s;
  }
  function qtyNum(t) { return parseFloat(String(t).replace(',', '.')) || 0; }

  function openWeight(p, mode) {
    var pcs = isPcs(p), existing = findItem(p.id);
    mode = (mode === 'edit' && existing) ? 'edit' : 'add';
    var text = mode === 'edit' ? String(existing.qty).replace('.', ',') : '';
    function remaining() { return round1(stockQ(p) - (mode === 'edit' ? 0 : (existing ? existing.qty : 0))); }
    var stockTxt = pcs ? 'Stok ' + Math.floor(p.stock) + ' ' + unitLabel(p) : 'Stok ' + fmtNum(p.stock, 2) + ' kg';
    var quicks = pcs ? [[1, '1'], [2, '2'], [5, '5']] : [[5, '½ kg'], [10, '1 kg'], [20, '2 kg']];
    var pad = ['7', '8', '9', '4', '5', '6', '1', '2', '3', ',', '0', 'bs'];
    var html = '<div class="dlg"><div class="dlg-title"><div><h3 id="__ID__">' + esc(p.name) + '</h3><div class="small muted num">' +
      (p.short_code ? esc(p.short_code) + ' · ' : '') + fmtRp(p.price) + '/' + esc(unitLabel(p)) + ' · ' + stockTxt + '</div></div>' +
      '<button type="button" class="icon-btn" data-w="close" aria-label="Tutup">' + icon('i-close') + '</button></div>' +
      '<div class="display" id="w-disp"><span class="sr-only" id="w-lbl">Jumlah dalam ' + (pcs ? esc(unitLabel(p)) : 'ons') + '</span>' +
      '<div class="val" id="w-in" role="status" aria-live="polite" aria-labelledby="w-lbl" aria-describedby="w-eq w-err"></div>' +
      '<span class="unit">' + (pcs ? esc(unitLabel(p)) : 'ons') + '</span></div>' +
      '<p class="equiv num" id="w-eq" aria-live="polite"></p><p class="err-text" id="w-err" role="alert" hidden></p>' +
      '<div class="quick">' + quicks.map(function (q) { return '<button type="button" class="btn num" data-w="quick" data-v="' + q[0] + '">' + q[1] + '</button>'; }).join('') + '</div>' +
      '<div class="pad">' + pad.map(function (k) {
        if (k === 'bs') return '<button type="button" data-w="bs" aria-label="Hapus angka">⌫</button>';
        return '<button type="button" data-w="key" data-k="' + k + '"' + (k === ',' && pcs ? ' disabled' : '') + '>' + k + '</button>';
      }).join('') + '</div>' +
      '<div class="actions">' + (mode === 'edit'
        ? '<button type="button" class="btn btn-lg btn-danger-outline" data-w="del">Hapus item</button><button type="button" class="btn btn-primary btn-lg" data-w="ok" id="w-ok">Simpan perubahan</button>'
        : '<button type="button" class="btn btn-lg" data-w="close">Batal <kbd class="kbd-dark kbd-hint">Esc</kbd></button><button type="button" class="btn btn-primary btn-lg" data-w="ok" id="w-ok">Tambah <kbd class="kbd-hint">Enter</kbd></button>') +
      '</div></div>';
    var entry = openModal({ html: html });
    // Kolom jumlah hanya tampilan (bukan input): keyboard sistem tidak pernah muncul; nilai berubah lewat numpad dialog.
    var dlg = entry.dlg, input = $('#w-in', dlg);

    function update() {
      var v = qtyNum(text), rem = remaining(), bad = false, msg = '';
      if (v > 0 && v > rem + 1e-9) {
        bad = true;
        msg = pcs ? 'Stok tinggal ' + Math.max(0, Math.floor(rem)) + ' ' + unitLabel(p) + '.' : 'Stok tinggal ' + fmtNum(Math.max(0, rem / 10), 2).replace(/,00$/, '') + ' kg (' + fmtNum(Math.max(0, rem), 1) + ' ons).';
      }
      var eq = $('#w-eq', dlg);
      if (v > 0) {
        var b = toBase(p, v);
        eq.textContent = (pcs ? '= ' : '= ' + fmtKg(b) + ' kg · ') + fmtRp(round2(p.price * b));
      } else { eq.textContent = ''; }
      var er = $('#w-err', dlg); er.hidden = !bad; er.textContent = msg;
      $('#w-disp', dlg).classList.toggle('bad', bad);
      $('#w-ok', dlg).disabled = !(v > 0) || bad || (!pcs && v < 0.1);
      $$('[data-w="quick"]', dlg).forEach(function (btn) { btn.disabled = Number(btn.dataset.v) > rem + 1e-9; });
      if (input.textContent !== text) input.textContent = text;
    }
    function submit() {
      var v = qtyNum(text);
      if (!(v > 0) || v > remaining() + 1e-9) return;
      v = pcs ? Math.floor(v) : round1(v);
      if (!v) return;
      closeModal(entry);
      addToCart(p, v, mode);
      toast((mode === 'edit' ? 'Diperbarui: ' : 'Ditambahkan: ') + p.name + ' ' + qtyText(p, v));
    }
    dlg.addEventListener('click', function (e) {
      var b = e.target.closest('[data-w]'); if (!b) return;
      var w = b.dataset.w;
      if (w === 'close') closeModal(entry);
      else if (w === 'ok') submit();
      else if (w === 'del') { closeModal(entry); removeItem(p.id); }
      else if (w === 'quick') { text = String(b.dataset.v); update(); dlg.focus(); }
      else if (w === 'key') { text = sanitizeQty(text + b.dataset.k, pcs); update(); dlg.focus(); }
      else if (w === 'bs') { text = text.slice(0, -1); update(); dlg.focus(); }
    });
    dlg.addEventListener('mousedown', function (e) { if (e.target.closest('.pad button')) e.preventDefault(); });
    entry.onEnter = submit;
    update();
    return entry;
  }

  // ---------- dialog pembayaran ----------
  function roundUp(n, step) { return Math.ceil(n / step) * step; }
  function suggestions(T) {
    var c = [T, roundUp(T, 5000), roundUp(T, 10000), roundUp(T, 50000), roundUp(T, 100000)], out = [];
    c.forEach(function (v) { if (out.indexOf(v) < 0 && (!out.length || v > out[out.length - 1])) out.push(v); });
    return out.slice(0, 4);
  }
  function openPay() {
    if (!S.cart.items.length || !S.online || S.success || S.modals.length) return;
    var c = calc(), T = Math.ceil(c.total - 1e-6);
    var method = S.cart.payment_method, recv = '', busy = false, retry = false;
    var sug = suggestions(T);
    var html = '<div class="dlg"><div class="dlg-title"><h3 id="__ID__">Pembayaran</h3>' +
      '<button type="button" class="icon-btn" data-p="close" aria-label="Tutup">' + icon('i-close') + '</button></div>' +
      '<div class="big-row"><span class="lbl">TOTAL</span><span class="v32 num">' + fmtRp(T) + '</span></div>' +
      '<div class="seg" role="group" aria-label="Metode pembayaran"><button type="button" data-p="m-cash" aria-pressed="false">Tunai</button><button type="button" data-p="m-transfer" aria-pressed="false">Transfer</button></div>' +
      '<div id="p-cash" style="display:flex;flex-direction:column;gap:12px">' +
      '<p class="field-label" id="p-lbl">Uang diterima</p>' +
      '<div class="display" id="p-disp"><span class="unit">Rp</span><div class="val" id="p-in" role="status" aria-live="polite" aria-labelledby="p-lbl" aria-describedby="p-field-err"></div></div>' +
      '<p class="field-err" id="p-field-err" role="alert" hidden></p>' +
      '<div class="quick">' + sug.map(function (v, i) { return '<button type="button" class="btn num" data-p="sug" data-v="' + v + '">' + (i === 0 ? 'Uang pas' : nf0.format(v)) + '</button>'; }).join('') + '</div>' +
      '<div class="pad">' + ['7', '8', '9', '4', '5', '6', '1', '2', '3', '000', '0', 'bs'].map(function (k) {
        return k === 'bs' ? '<button type="button" data-p="bs" aria-label="Hapus angka">⌫</button>' : '<button type="button" data-p="key" data-k="' + k + '">' + k + '</button>';
      }).join('') + '</div>' +
      '<div class="big-row"><span class="lbl" id="p-chg-l">KEMBALIAN</span><span class="v36 num" id="p-chg" aria-live="polite">Rp0</span></div></div>' +
      '<p class="muted" id="p-tr" hidden>Pastikan dana sudah masuk sebelum menyimpan.</p>' +
      '<div class="alert" id="p-alert" role="alert" hidden></div>' +
      '<div class="actions"><button type="button" class="btn btn-lg" data-p="close" id="p-cancel">Batal <kbd class="kbd-dark kbd-hint">Esc</kbd></button>' +
      '<button type="button" class="btn btn-primary btn-lg" data-p="save" id="p-save">Simpan <kbd class="kbd-hint">F9</kbd></button></div></div>';
    var entry = openModal({ html: html, cls: 'w-pay' });
    var dlg = entry.dlg, input = $('#p-in', dlg);
    entry.locked = function () { return busy; };

    function showAlert(msg) { var a = $('#p-alert', dlg); a.hidden = !msg; a.textContent = msg || ''; }
    function update() {
      var cash = method === 'cash', r = Number(recv || 0);
      $$('[data-p^="m-"]', dlg).forEach(function (b) { b.setAttribute('aria-pressed', String(b.dataset.p === 'm-' + method)); b.disabled = busy; });
      $('#p-cash', dlg).hidden = !cash; $('#p-tr', dlg).hidden = cash;
      var chg = $('#p-chg', dlg), lbl = $('#p-chg-l', dlg), short = recv !== '' && r < T;
      lbl.textContent = short ? 'KURANG' : 'KEMBALIAN';
      chg.textContent = recv === '' ? 'Rp0' : fmtRp(short ? T - r : r - c.total);
      chg.className = 'v36 num ' + (short ? 'bad-c' : (recv === '' ? '' : 'ok'));
      $('#p-disp', dlg).classList.toggle('bad', short || !$('#p-field-err', dlg).hidden);
      var valid = cash ? (recv !== '' && r >= T) : true;
      var save = $('#p-save', dlg);
      save.disabled = busy || !valid;
      save.classList.toggle('is-busy', busy);
      save.innerHTML = busy ? '<span class="spinner"></span>Menyimpan…' : (retry ? 'Coba lagi' : 'Simpan <kbd class="kbd-hint">F9</kbd>');
      $('#p-cancel', dlg).disabled = busy;
      $$('[data-p="close"]', dlg).forEach(function (b) { b.disabled = busy; });
      $$('[data-p="sug"],[data-p="key"],[data-p="bs"]', dlg).forEach(function (b) { b.disabled = busy; });
      input.setAttribute('aria-busy', String(busy));
      var shown = recv === '' ? '' : nf0.format(Number(recv));
      if (input.textContent !== shown) input.textContent = shown;
    }
    function setRecv(v) { recv = String(v).replace(/\D/g, '').replace(/^0+/, '').slice(0, 9); $('#p-field-err', dlg).hidden = true; showAlert(''); update(); }
    function setMethod(m) { if (busy) return; method = m; S.cart.payment_method = m; persist(); showAlert(''); update(); if (m === 'cash') dlg.focus(); else $('#p-save', dlg).focus(); }

    async function save() {
      if ($('#p-save', dlg).disabled || busy) return;
      busy = true; showAlert(''); update();
      ensureKey(); persist();
      var items = S.cart.items.map(function (it) { var p = S.byId.get(it.product_id); return { product_id: it.product_id, qty: toBase(p, it.qty) }; });
      var body = { idempotency_key: S.cart.idempotency_key, items: items, payment_method: method, amount_received: method === 'cash' ? Number(recv) : null, manual_discount: S.cart.manual_discount || 0 };
      if (S.cart.customer_id) body.customer = { customer_id: S.cart.customer_id };
      var res, json = null, timedOut = false, ctrl = new AbortController();
      var timer = setTimeout(function () { timedOut = true; ctrl.abort(); }, 15000);
      S.saving = true;
      try {
        res = await fetch(API_CHECKOUT, { method: 'POST', credentials: 'same-origin', signal: ctrl.signal,
          headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': S.csrf }, body: JSON.stringify(body) });
        try { json = await res.json(); } catch (e) { json = null; }
      } catch (e) { res = null; }
      clearTimeout(timer); S.saving = false;
      busy = false;
      if (!res) { retry = true; showAlert('Tidak ada respons dari server. Transaksi mungkin sudah tersimpan atau belum. “Coba lagi” aman: server mengenali transaksi yang sama.'); update(); return; }
      var err = json && json.error ? json.error : null, code = err ? err.code : '';
      if (res.ok && json && json.ok) { closeModal(entry); onSuccess(json.data, method); return; }
      if (res.status === 401) { closeModal(entry); openSessionExpired(); return; }
      if (res.status === 403 && code === 'CSRF') { closeModal(entry); openCsrf(); return; }
      if (res.status === 409 && code === 'STOCK_INSUFFICIENT') { closeModal(entry); onStockShort(err.details || []); return; }
      if (res.status === 422) {
        var d = (err && err.details && err.details[0]) || {};
        if (d.field === 'amount_received') { var fe = $('#p-field-err', dlg); fe.hidden = false; fe.textContent = (err && err.message) || 'Uang diterima tidak valid.'; update(); }
        else showAlert((err && err.message) || 'Data tidak valid.');
        update(); return;
      }
      retry = true;
      showAlert(res.status >= 500 || !json ? 'Gagal menyimpan di server. Keranjang masih utuh.' : ((err && err.message) || 'Gagal menyimpan. Keranjang masih utuh.'));
      update();
    }
    dlg.addEventListener('click', function (e) {
      var b = e.target.closest('[data-p]'); if (!b || busy) return;
      var a = b.dataset.p;
      if (a === 'close') closeModal(entry);
      else if (a === 'm-cash') setMethod('cash');
      else if (a === 'm-transfer') setMethod('transfer');
      else if (a === 'sug') { setRecv(b.dataset.v); }
      else if (a === 'key') { setRecv(recv + b.dataset.k); dlg.focus(); }
      else if (a === 'bs') { setRecv(recv.slice(0, -1)); dlg.focus(); }
      else if (a === 'save') save();
    });
    dlg.addEventListener('mousedown', function (e) { if (e.target.closest('.pad button')) e.preventDefault(); });
    entry.onEnter = save; entry.onF9 = save;
    update();
    return entry;
  }

  // ---------- hasil checkout ----------
  async function refreshCatalog() {
    try {
      var r = await fetch(API_PRODUCTS, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
      if (r.status === 401) { openSessionExpired(); return; }
      var j = await r.json();
      if (j && j.ok && j.data) {
        S.products = j.data.products || S.products; S.rules = j.data.wholesale_rules || S.rules;
        if (j.data.csrf_token) S.csrf = j.data.csrf_token;
        S.loadFailed = false; indexProducts(); renderChips(); renderProducts(); renderCart();
      }
    } catch (e) { /* stok di layar tetap; muat ulang manual */ }
  }
  function onSuccess(d, method) {
    S.success = { order_id: d.order_id, order_number: d.order_number, total: d.total, amount_received: d.amount_received, change: d.change, method: method };
    S.cart = newCart(); S.serverFlags.clear(); S.restored = null; S.discOpen = false;
    lsDel(KEY_CART);
    renderAll(); renderSuccess();
    refreshCatalog();
  }
  function receiptSize() { return lsGet(KEY_SIZE) === '80mm' ? '80mm' : '58mm'; }
  function renderSuccess() {
    var s = S.success, cart = $('#cart'), v = $('#success-view');
    $('#products-panel').inert = !!s; $('#cartbar').inert = !!s;
    cart.classList.toggle('is-success', !!s);
    if (!s) { v.innerHTML = ''; return; }
    var cash = s.method === 'cash' && s.amount_received != null;
    var size = receiptSize();
    v.innerHTML = '<div class="ok-title">' + icon('i-check') + 'Transaksi tersimpan</div>' +
      '<div class="small muted num">' + esc(s.order_number) + '</div>' +
      '<div class="row num"><span>Total</span><span>' + fmtRp(s.total) + '</span></div>' +
      (cash ? '<div class="row num"><span>Tunai diterima</span><span>' + fmtRp(s.amount_received) + '</span></div>' +
        '<div class="big-row"><span class="lbl">KEMBALIAN</span><span class="v36 ok num">' + fmtRp(s.change || 0) + '</span></div>'
        : '<div class="row"><span>Metode</span><span>Transfer</span></div>') +
      '<button type="button" class="btn btn-primary btn-lg btn-block" id="btn-print" data-act="print">Cetak Nota <kbd class="kbd-hint">Enter</kbd></button>' +
      '<button type="button" class="btn btn-lg btn-block" data-act="new-tx">Transaksi Baru <kbd class="kbd-dark kbd-hint">N</kbd></button>' +
      '<div class="radio" role="radiogroup" aria-label="Ukuran nota"><span>Ukuran nota:</span>' +
      '<label><input type="radio" name="rsz" value="58mm"' + (size === '58mm' ? ' checked' : '') + '> 58mm</label>' +
      '<label><input type="radio" name="rsz" value="80mm"' + (size === '80mm' ? ' checked' : '') + '> 80mm</label></div>';
    openSheet(true);
    setTimeout(function () { var b = $('#btn-print'); if (b && !S.modals.length) b.focus(); }, 0);
  }
  function onStockShort(details) {
    S.serverFlags.clear();
    details.forEach(function (d) {
      var p = S.byId.get(Number(d.product_id));
      if (p) p.stock = Number(d.available);
      var inCart = findItem(Number(d.product_id));
      var availTxt = function (pp, a) { return isPcs(pp) ? Math.floor(a) + ' ' + unitLabel(pp) : fmtNum(a, 2) + ' kg'; };
      if (inCart && p) { S.serverFlags.set(p.id, { text: 'Stok tersedia ' + availTxt(p, Number(d.available)) }); return; }
      // komponen paket yang kurang: tandai paket yang memakainya
      S.cart.items.forEach(function (it) {
        var pk = S.byId.get(it.product_id);
        if (pk && pk.is_package && (pk.components || []).some(function (c) { return Number(c.product_id) === Number(d.product_id); })) {
          S.serverFlags.set(pk.id, { text: 'Stok ' + (d.name || 'komponen') + ' kurang (tersedia ' + (p ? availTxt(p, Number(d.available)) : d.available) + ')' });
        }
      });
    });
    renderProducts(); renderCart();
    openCart(true);
  }
  function openSessionExpired() {
    if (S.modals.some(function (m) { return m.kind === 'session'; })) return;
    var e = openModal({
      closable: false, cls: 'w-sm', focus: '[data-s="reload"]',
      html: '<div class="dlg"><h3 id="__ID__" style="margin:0;font-size:18px">Sesi berakhir</h3><p class="muted">Keranjang aman di perangkat ini. Masuk lagi, lalu muat ulang POS.</p>' +
        '<a class="btn btn-lg btn-block" href="' + BASE + 'admin/login" target="_blank" rel="noopener">Masuk di tab baru</a>' +
        '<button type="button" class="btn btn-primary btn-lg btn-block" data-s="reload">Muat ulang POS</button></div>'
    });
    e.kind = 'session';
    e.dlg.addEventListener('click', function (ev) { if (ev.target.closest('[data-s="reload"]')) location.reload(); });
  }
  function openCsrf() {
    var e = openModal({
      closable: false, cls: 'w-sm', focus: '[data-s="reload"]',
      html: '<div class="dlg"><h3 id="__ID__" style="margin:0;font-size:18px">Halaman kedaluwarsa</h3><p class="muted">Muat ulang untuk melanjutkan. Keranjang tetap tersimpan.</p>' +
        '<button type="button" class="btn btn-primary btn-lg btn-block" data-s="reload">Muat ulang</button></div>'
    });
    e.kind = 'csrf';
    e.dlg.addEventListener('click', function (ev) { if (ev.target.closest('[data-s="reload"]')) location.reload(); });
  }

  // ---------- dialog lain ----------
  function confirmDialog(title, text, okLabel, onOk) {
    var e = openModal({
      cls: 'w-sm', focus: '[data-c="ok"]',
      html: '<div class="dlg"><h3 id="__ID__" style="margin:0;font-size:18px">' + esc(title) + '</h3><p class="muted">' + esc(text) + '</p>' +
        '<div class="actions"><button type="button" class="btn btn-lg" data-c="no">Batal</button><button type="button" class="btn btn-primary btn-lg" data-c="ok">' + esc(okLabel) + '</button></div></div>'
    });
    e.dlg.addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-c]'); if (!b) return;
      closeModal(e);
      if (b.dataset.c === 'ok') onOk();
    });
  }
  function openShortcuts() {
    var rows = [['F2 atau /', 'Fokus kotak cari'], ['↑ ↓ ← →', 'Pindah sorotan kartu produk'], ['Enter', 'Pilih produk (kode persis / kartu tersorot); Tambah; Simpan; Cetak Nota'],
      ['Esc', 'Tutup dialog; kosongkan kotak cari'], ['F8', 'Bayar'], ['F9', 'Simpan di dialog pembayaran'], ['N', 'Transaksi Baru (layar sukses)'], ['?', 'Daftar shortcut ini']];
    var e = openModal({
      cls: 'w-sm', focus: '[data-c="no"]',
      html: '<div class="dlg"><div class="dlg-title"><h3 id="__ID__">Shortcut keyboard</h3><button type="button" class="icon-btn" data-c="no" aria-label="Tutup">' + icon('i-close') + '</button></div>' +
        '<table class="sc"><tbody>' + rows.map(function (r) { return '<tr><td>' + esc(r[0]) + '</td><td>' + esc(r[1]) + '</td></tr>'; }).join('') + '</tbody></table></div>'
    });
    e.dlg.addEventListener('click', function (ev) { if (ev.target.closest('[data-c="no"]')) closeModal(e); });
  }
  function openCustomers() {
    var e = openModal({
      cls: 'w-sm',
      html: '<div class="dlg"><div class="dlg-title"><h3 id="__ID__">Pelanggan</h3><button type="button" class="icon-btn" data-c="no" aria-label="Tutup">' + icon('i-close') + '</button></div>' +
        '<div class="search" style="border-color:var(--border-2)">' + icon('i-search', 'muted') + '<label class="sr-only" for="c-q">Cari pelanggan</label><input id="c-q" type="search" autocomplete="off" placeholder="Cari nama atau nomor HP"></div>' +
        '<div class="cust-list" id="c-list"></div></div>'
    });
    var q = $('#c-q', e.dlg), list = $('#c-list', e.dlg);
    function draw() {
      var s = q.value.trim().toLowerCase(), sd = s.replace(/\D/g, '');
      var res = S.customers.filter(function (c) { return !s || c.name.toLowerCase().indexOf(s) >= 0 || (sd && String(c.phone).replace(/\D/g, '').indexOf(sd) >= 0); }).slice(0, 20);
      var h = '<button type="button" class="list-row" data-c="pick" data-id=""><b>Walk-in</b>' + (S.cart.customer_id ? '' : icon('i-check', 'ok')) + '</button>';
      res.forEach(function (c) {
        h += '<button type="button" class="list-row" data-c="pick" data-id="' + c.id + '"><span>' + esc(c.name) + '<span class="sub num">' + esc(c.phone) + '</span></span>' + (S.cart.customer_id === c.id ? icon('i-check', 'ok') : '') + '</button>';
      });
      if (!res.length) h += '<div class="empty" style="padding:20px 16px"><div class="small">Pelanggan tidak ditemukan. Gunakan Walk-in atau tambah pelanggan di menu Pelanggan admin.</div></div>';
      list.innerHTML = h;
    }
    q.addEventListener('input', draw); draw();
    e.dlg.addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-c]'); if (!b) return;
      if (b.dataset.c === 'no') return closeModal(e);
      S.cart.customer_id = b.dataset.id ? Number(b.dataset.id) : null;
      persist(); renderCart(); closeModal(e);
    });
  }

  // ---------- sheet keranjang (<1024) ----------
  function openSheet(on) {
    S.sheetOpen = !!on;
    $('#cart').classList.toggle('open', !!on);
    $('#backdrop').classList.toggle('on', !!on);
    if (on) { var b = $('#cart .cart-close'); if (b && b.offsetParent !== null && !S.success) b.focus(); }
  }
  function openCart(on) { if (window.innerWidth < 1024) openSheet(on); }

  // ---------- pencarian ----------
  var searchTimer = null;
  function applyQuery() { clearTimeout(searchTimer); S.query = $('#q').value; S.hi = 0; renderProducts(); }
  function gridCols() {
    var g = $('#grid'); if (!g) return 1;
    var n = getComputedStyle(g).gridTemplateColumns.split(' ').length;
    return Math.max(1, n);
  }
  function pickProduct(p) {
    if (!p) return;
    if (!(p.stock > 0)) { toast(p.name + ' habis.'); return; }
    openWeight(p, 'add');
  }
  function onSearchEnter() {
    applyQuery();
    var raw = $('#q').value.trim().toUpperCase();
    var exact = raw ? S.products.filter(function (p) { return p._code && p._code === raw; })[0] : null;
    if (exact) { $('#q').value = ''; S.query = ''; S.hi = 0; renderProducts(); pickProduct(exact); return; }
    if (S.view.length) { var p = S.view[S.hi]; if (p && p.stock > 0) { $('#q').value = ''; S.query = ''; S.hi = 0; renderProducts(); } pickProduct(p); }
  }
  function moveHi(delta) {
    if (!S.view.length) return;
    S.hi = Math.min(S.view.length - 1, Math.max(0, S.hi + delta));
    renderProducts();
    var el = $('#grid .card.sel'); if (el && el.scrollIntoView) el.scrollIntoView({ block: 'nearest' });
  }

  // ---------- event ----------
  document.addEventListener('click', function (e) {
    var t = e.target.closest('[data-act]'); if (!t) {
      var menu = $('#cart-menu'); if (menu && !menu.hidden && !e.target.closest('#cart-menu')) { menu.hidden = true; $('#cart-menu-btn').setAttribute('aria-expanded', 'false'); }
      return;
    }
    var a = t.dataset.act, id = Number(t.dataset.id || 0);
    var menu2 = $('#cart-menu'); if (a !== 'cart-menu' && menu2 && !menu2.hidden) { menu2.hidden = true; $('#cart-menu-btn').setAttribute('aria-expanded', 'false'); }
    switch (a) {
      case 'card': pickProduct(S.byId.get(id)); break;
      case 'cat': S.category = t.dataset.cat || null; S.hi = 0; renderChips(); renderProducts(); break;
      case 'clear-search': $('#q').value = ''; applyQuery(); break;
      case 'edit': { var p = S.byId.get(id); if (p) openWeight(p, 'edit'); break; }
      case 'del': removeItem(id); break;
      case 'pay': openPay(); break;
      case 'open-cart': openSheet(true); break;
      case 'close-cart': if (S.success) break; openSheet(false); break;
      case 'customers': openCustomers(); break;
      case 'cart-menu': { var m = $('#cart-menu'); m.hidden = !m.hidden; t.setAttribute('aria-expanded', String(!m.hidden)); if (!m.hidden) m.querySelector('button').focus(); break; }
      case 'clear-cart': confirmDialog('Kosongkan keranjang?', 'Semua item di keranjang akan dihapus.', 'Kosongkan', clearCart); break;
      case 'disc-toggle': S.discOpen = true; renderCart(); $('#disc').focus(); break;
      case 'restore-clear': clearCart(); break;
      case 'restore-close': S.restored = null; renderBanners(); break;
      case 'toast-action': if (S.toastAction) S.toastAction(); $('#toast-root').innerHTML = ''; clearTimeout(S.toastTimer); break;
      case 'shortcuts': openShortcuts(); break;
      case 'logout':
        if (S.cart.items.length) confirmDialog('Keluar dari POS?', 'Keranjang berisi ' + S.cart.items.length + ' item dan tetap tersimpan di perangkat ini.', 'Keluar', function () { location.href = BASE + 'admin/logout'; });
        else location.href = BASE + 'admin/logout';
        break;
      case 'print': if (S.success) window.open(BASE + 'admin/print_nota?id=' + encodeURIComponent(S.success.order_id) + '&size=' + receiptSize() + '&auto_print=1', '_blank'); break;
      case 'new-tx': S.success = null; renderSuccess(); openSheet(false); renderAll(); break;
      case 'reload': location.reload(); break;
    }
  });
  document.addEventListener('change', function (e) {
    if (e.target.name === 'rsz') lsSet(KEY_SIZE, e.target.value);
  });

  var q = $('#q');
  q.addEventListener('input', function () { clearTimeout(searchTimer); searchTimer = setTimeout(applyQuery, 80); });
  q.addEventListener('keydown', function (e) {
    if (e.key === 'Enter') { e.preventDefault(); onSearchEnter(); }
    else if (e.key === 'Escape') { if (q.value) { e.preventDefault(); q.value = ''; applyQuery(); } }
    else if (e.key === 'ArrowDown') { e.preventDefault(); applyQuery(); moveHi(gridCols()); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); applyQuery(); moveHi(-gridCols()); }
    else if (e.key === 'ArrowRight') { if (q.selectionStart === q.value.length) { e.preventDefault(); applyQuery(); moveHi(1); } }
    else if (e.key === 'ArrowLeft') { if (q.selectionStart === 0) { e.preventDefault(); applyQuery(); moveHi(-1); } }
  });

  var disc = $('#disc');
  disc.addEventListener('input', function () {
    var digits = disc.value.replace(/\D/g, '').slice(0, 9), v = Number(digits || 0), c = calc(), err = $('#disc-err');
    if (v > c.max) {
      err.hidden = false; err.textContent = 'Diskon maksimal ' + fmtRp(c.max);
      S.cart.manual_discount = 0; disc.value = digits ? nf0.format(v) : '';
    } else {
      err.hidden = true; S.cart.manual_discount = v; disc.value = digits ? nf0.format(v) : '';
    }
    persist();
    var keep = disc.value; renderCart(); disc.value = keep;
  });
  disc.addEventListener('blur', function () { $('#disc-err').hidden = true; renderCart(); });

  document.addEventListener('keydown', function (e) {
    if (e.isComposing || e.keyCode === 229) return; // IME sedang menyusun teks: jangan diproses sebagai shortcut/scan
    var tm = topModal(), tag = (e.target.tagName || '').toLowerCase(), inField = tag === 'input' || tag === 'textarea';
    if (e.key === 'Tab' && tm) { trapTab(e, tm.dlg); return; }
    if (e.key === 'Escape') {
      if (tm) { if (tm.closable && !tm.locked()) { e.preventDefault(); closeModal(tm); } else e.preventDefault(); return; }
      if (S.sheetOpen && !S.success) { openSheet(false); return; }
      var menu = $('#cart-menu'); if (menu && !menu.hidden) { menu.hidden = true; $('#cart-menu-btn').setAttribute('aria-expanded', 'false'); return; }
      // Esc tanpa fokus di field dan tanpa dialog: kosongkan pencarian (seperti tombol X), walau buffer scan sudah kosong.
      if (!S.success && !isEditable(e.target) && (S.scanBuf !== '' || q.value || S.query)) { e.preventDefault(); S.scanBuf = ''; q.value = ''; applyQuery(); }
      return;
    }
    if (tm) {
      if (e.key === 'F9' && tm.onF9) { e.preventDefault(); tm.onF9(); }
      else if (e.key === 'Enter' && tm.onEnter && tag !== 'button' && tag !== 'a') { e.preventDefault(); tm.onEnter(); }
      return;
    }
    if (S.success) {
      if (e.key === 'Enter' && tag !== 'button' && !inField) { e.preventDefault(); $('#btn-print').click(); }
      else if ((e.key === 'n' || e.key === 'N') && !inField && !e.ctrlKey && !e.metaKey && !e.altKey) { e.preventDefault(); $('[data-act="new-tx"]').click(); }
      return;
    }
    // Scanner barcode (HID keyboard wedge) tanpa fokus di #q: karakter cepat + Enter. Nilai dimasukkan ke #q
    // tanpa memanggil focus() agar keyboard sistem tidak muncul.
    if (!isEditable(e.target)) {
      // Buffer di-reset bila jeda antar karakter >2 dtk: disengaja, untuk memisahkan satu scan dari scan/ketikan berikutnya.
      var scanning = S.scanBuf !== '' && Date.now() - S.scanAt < 2000;
      var printable = e.key.length === 1 && !e.ctrlKey && !e.altKey && !e.metaKey;
      var fill = function () { S.scanAt = Date.now(); q.value = S.scanBuf; q.dispatchEvent(new Event('input')); };
      if (e.key === 'Enter' && scanning) { e.preventDefault(); S.scanBuf = ''; onSearchEnter(); return; }
      if (e.key === 'Backspace' && scanning) { e.preventDefault(); S.scanBuf = S.scanBuf.slice(0, -1); fill(); return; }
      if (printable && (scanning || (e.key !== '/' && e.key !== '?' && e.key !== ' '))) {
        e.preventDefault();
        if (S.sheetOpen) openSheet(false);
        S.scanBuf = (scanning ? S.scanBuf : '') + e.key; fill(); return;
      }
    }
    if (e.key === 'F2' || (e.key === '/' && !inField)) { e.preventDefault(); openSheet(false); focusSearch(true); }
    else if (e.key === 'F8') { e.preventDefault(); openPay(); }
    else if (e.key === '?' && !inField) { e.preventDefault(); openShortcuts(); }
  });

  window.addEventListener('offline', function () { S.online = false; renderBanners(); renderCart(); });
  window.addEventListener('online', function () { S.online = true; renderBanners(); renderCart(); toast('Koneksi kembali'); });

  // ---------- mulai ----------
  indexProducts();
  restore();
  renderAll();
})();
