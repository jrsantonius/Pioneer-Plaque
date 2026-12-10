/* ---------- Urungkan / Ulangi berlapis (10 Des 2026, permintaan user) -------------------------------------------
   "Undo tapi ga cuma sekali langkah, bisa berlangkah-langkah ke belakang, di edit cover sama editor di dalamnya."
   Editor halaman (isi album) dan editor sampul masing-masing punya riwayat sampai UNDO_MAX langkah.

   Aksi editor tidak perlu mencatat dirinya satu per satu. Sesudah pembeli selesai melakukan sesuatu (jari/klik dilepas,
   tombol ditekan, berhenti mengetik, atau unggahan selesai), keadaan sekarang dibandingkan dengan langkah terakhir di
   riwayat. Kalau berbeda, itu satu langkah baru. Satu geseran = satu langkah; ketikan dihitung per jeda mengetik.
   Selama jari atau tombol mouse masih menekan, tidak ada yang dicatat (geseran setengah jalan bukan langkah).

   Tombol: #st-undo / #st-redo di bilah atas editor halaman, [data-undo] di bilah editor sampul.
   Keyboard: Ctrl/Cmd + Z (urungkan), Ctrl/Cmd + Shift + Z atau Ctrl + Y (ulangi), kecuali saat mengetik di kotak teks
   (di sana tetap urungkan ketikan bawaan browser).
---------------------------------------------------------------------------------------------------------------- */
var UNDO_MAX = 100, undoStacks = [], undoDown = {}, undoT = 0, undoTyped = 0;
function undoHeld() { for (var k in undoDown) return true; return false; }
/* o.active(): editornya sedang terlihat dan boleh dicatat. o.read(prev): { owner, k: kunci pembanding, v: data };
   prev = langkah terakhir, supaya bagian yang tidak berubah bisa dipakai bersama (hemat memori). o.same(a, b): k sama?
   owner berganti (album baru, mis. layout diganti atau draf dipulihkan) = riwayat mulai lagi dari keadaan itu.
   o.write(v, dari): pasang keadaan v. o.sync(u): perbarui tombol. */
function undoStack(o) {
  var u = { list: [], i: -1, owner: undefined, busy: false };
  u.check = function () {
    if (u.busy || !o.active()) return;
    var top = u.list[u.i], cur = o.read(top && top.owner === u.owner ? top : null); if (!cur) return;
    if (u.owner !== cur.owner) { u.owner = cur.owner; u.list = [cur]; u.i = 0; o.sync(u); return; }
    if (o.same(top.k, cur.k)) return;
    u.list = u.list.slice(0, u.i + 1); u.list.push(cur);
    if (u.list.length > UNDO_MAX + 1) u.list.shift();
    u.i = u.list.length - 1; o.sync(u);
  };
  u.can = function (d) { var j = u.i + d; return u.owner !== undefined && j >= 0 && j < u.list.length; };
  u.go = function (d) {
    u.check();
    if (!o.active() || !u.can(d)) return;
    var from = u.list[u.i], j = u.i + d;
    u.busy = true;
    try { o.write(u.list[j].v, from.v); } finally { u.busy = false; }
    u.i = j;
    var now = o.read(u.list[j]); if (now) u.list[j] = now;   /* keadaan sesudah digambar ulang, supaya tidak tercatat sebagai langkah baru */
    o.sync(u);
  };
  u.sync = function () { o.sync(u); };
  u.reset = function () { u.owner = undefined; u.list = []; u.i = -1; o.sync(u); };
  undoStacks.push(u);
  return u;
}
function undoCheckAll() { if (!undoHeld()) undoStacks.forEach(function (u) { u.check(); }); }
function undoSoon(ms) { clearTimeout(undoT); undoT = setTimeout(undoCheckAll, ms); }
document.addEventListener('pointerdown', function (e) { undoDown[e.pointerId] = 1; }, true);
['pointerup', 'pointercancel'].forEach(function (ev) { document.addEventListener(ev, function (e) { delete undoDown[e.pointerId]; undoSoon(80); }, true); });
window.addEventListener('blur', function () { undoDown = {}; });
document.addEventListener('click', function () { undoSoon(80); }, true);
document.addEventListener('change', function () { undoSoon(80); }, true);
document.addEventListener('input', function () { undoTyped = Date.now(); undoSoon(900); }, true);
document.addEventListener('wheel', function () { undoSoon(600); }, { capture: true, passive: true });
document.addEventListener('keyup', function (e) {
  if (/^(Shift|Control|Meta|Alt)$/.test(e.key)) return;
  undoSoon(undoTyping(e.target) ? 900 : 150);
}, true);
/* jaring pengaman untuk perubahan yang selesai belakangan (unggahan foto, pemisahan subjek sampul) */
setInterval(function () { if (!document.hidden && Date.now() - undoTyped > 900) undoCheckAll(); }, 1500);
function undoTyping(el) { return !!(el && el.closest && el.closest('input, textarea, select, [contenteditable]:not([contenteditable="false"])')); }

/* tombol: ikon panah melengkung; label di aria-label dan title */
function undoButtons(cls, which) {
  var g = h('div', 'undo-g ' + (cls || '')); g.setAttribute('role', 'group'); g.setAttribute('aria-label', 'Undo and redo');
  [['undo', 'Undo', -1], ['redo', 'Redo', 1]].forEach(function (a) {
    var b = h('button', 'btn btn-icon btn-icon-s'); b.type = 'button'; b.disabled = true;
    b.dataset.undo = which; b.dataset.d = a[2]; b.setAttribute('aria-label', a[1]); b.title = a[1];
    b.appendChild(icon(a[0])); g.appendChild(b);
  });
  return g;
}
function undoSyncButtons(which, u) {
  $$('[data-undo="' + which + '"]').forEach(function (b) { b.disabled = !u.can(+b.dataset.d); });
}

/* ---- editor halaman: riwayat isi semua halaman album (bingkai, foto, teks, posisi, tumpukan, gaya, tambahan) ----
   Disimpan per halaman sebagai teks JSON; halaman yang tidak berubah memakai teks yang sama dengan langkah sebelumnya,
   jadi satu langkah hanya memakan memori sebesar halaman yang berubah. */
function undoSameList(a, b) { if (a.length !== b.length) return false; for (var i = 0; i < a.length; i++) if (a[i] !== b[i]) return false; return true; }
var pageUndo = undoStack({
  active: function () { return S.view === 'studio' && !!S.album && $('#busy').hidden; },
  read: function (prev) {
    var pk = prev && prev.owner === S.album ? prev.k : null;
    var k = S.album.pages.map(function (pg, i) { var j = JSON.stringify(pg); return pk && pk[i] === j ? pk[i] : j; });
    return { owner: S.album, k: k, v: k };
  },
  same: undoSameList,
  write: function (v, from) {
    endEdit();
    var first = -1;
    v.forEach(function (json, pi) {
      var st = S.album.pages[pi]; if (!st || json === from[pi]) return;
      if (first < 0) first = pi;
      var pg = JSON.parse(json);
      Object.keys(st).forEach(function (k) { delete st[k]; });
      Object.assign(st, pg);
      applyAdds(S.album, pi);
    });
    S.sel = null; S.crop = null; S.swap = null; S.dirty = true;
    $('#toast').hidden = true;   /* tombol Undo di notifikasi sebelumnya sudah tidak berlaku */
    if (first > -1 && viewPages(S.page).indexOf(first) < 0) S.page = first;   /* tunjukkan halaman yang berubah */
    drawStudio();
  },
  sync: function (u) { undoSyncButtons('pages', u); }
});

/* ---- editor sampul: foto, posisi dan zoom foto, teks, posisi teks, judul di depan/belakang orang ----
   Pilihan gaya sampul (Blue, Fresh, Noir, ...) tidak termasuk: itu memilih sampul, bukan mengedit isinya.
   magEdNow: editor sampul yang terakhir dibuat (coverShelf membuatnya ulang setiap langkah sampul digambar). */
var magEdNow = null, undoIds = new WeakMap(), undoIdN = 0;
/* wadah kosong per gaya (moves()[gaya] = {} dibuat saat kotak teks dibuka) bukan perubahan */
function undoTrim(o) { var r = {}; Object.keys(o || {}).forEach(function (k) { var v = o[k]; if (v && typeof v === 'object' && !Array.isArray(v) && !Object.keys(v).length) return; r[k] = v; }); return r; }
function undoId(o) { if (!o) return 0; if (!undoIds.has(o)) undoIds.set(o, ++undoIdN); return undoIds.get(o); }
var magUndo = undoStack({
  active: function () { var m = magEdNow; return !!(m && m.el.isConnected && !m.el.hidden && m.el.offsetParent && !m.busy() && $('#busy').hidden); },
  read: function () {
    var m = S.mag, k = JSON.stringify([m.fx, m.fy, m.z, m.front, undoTrim(m.ed), undoTrim(m.moves), !!m.touched, undoId(m.photo)]);
    return { owner: 'mag', k: k, v: { k: k, photo: m.photo } };
  },
  same: function (a, b) { return a === b; },
  write: function (v) {
    var a = JSON.parse(v.k);
    S.mag.fx = a[0]; S.mag.fy = a[1]; S.mag.z = a[2]; S.mag.front = a[3]; S.mag.ed = a[4]; S.mag.moves = a[5]; S.mag.touched = a[6];
    S.mag.photo = v.photo;
    $('#toast').hidden = true;
    magChanged(); magEdNow.refresh();
  },
  sync: function (u) { undoSyncButtons('mag', u); }
});

document.addEventListener('click', function (e) {
  var b = e.target.closest && e.target.closest('[data-undo]'); if (!b || b.disabled) return;
  (b.dataset.undo === 'mag' ? magUndo : pageUndo).go(+b.dataset.d);
});
document.addEventListener('keydown', function (e) {
  if (!(e.ctrlKey || e.metaKey) || e.altKey || undoTyping(e.target)) return;
  var k = e.key.toLowerCase(), d = k === 'z' ? (e.shiftKey ? 1 : -1) : k === 'y' && !e.metaKey ? 1 : 0;
  if (!d) return;
  var u = magUndo.can(0) && magEdNow && magEdNow.el.offsetParent ? magUndo : S.view === 'studio' ? pageUndo : null;
  if (!u) return;
  e.preventDefault(); u.go(d);
});
