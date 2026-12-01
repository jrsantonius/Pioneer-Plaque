/* ---------- draf di perangkat (masukan uji 30 Nov 2026: "ke-refresh langsung hilang semua") ----------
   Album yang sedang dibuat disimpan di browser pembeli (IndexedDB) dan dipulihkan setelah halaman dimuat ulang atau
   tab tertutup. Draf berlaku 1 jam sejak perubahan terakhir; yang lebih lama dihapus saat halaman dibuka lagi.
   - foto: setiap foto disimpan sekali (file asli, versi editor, thumbnail), kuncinya p.did
   - keadaan: pilihan tema/sampul/layout, isi semua halaman, sampul majalah, isian checkout; ditulis ulang tiap
     beberapa detik bila berubah (dibandingkan sebagai JSON)
   Draf dihapus begitu pesanan terkirim (lanjut ke bayar), atau saat pembeli memilih mulai lagi.
   Tidak berjalan di mode admin. Tanpa IndexedDB (atau bila penuh): halaman tetap jalan seperti dulu, dengan peringatan
   bawaan browser saat ditutup. */
var DRAFT_TTL = 60 * 60 * 1000, DRAFT_DB = KOL ? 'imazine-kol-draft' : 'imazine-draft';   /* draf halaman KOL terpisah dari draf pembeli biasa */
var draft = { db: null, ok: false, last: null, saving: false, restoring: false, timer: 0 };

function draftOpen() {
  return new Promise(function (res, rej) {
    if (!window.indexedDB) return rej(new Error('no idb'));
    var rq = indexedDB.open(DRAFT_DB, 1);
    rq.onupgradeneeded = function () { var db = rq.result; db.createObjectStore('photos'); db.createObjectStore('state'); };
    rq.onsuccess = function () { res(rq.result); };
    rq.onerror = function () { rej(rq.error); };
    rq.onblocked = function () { rej(new Error('blocked')); };
  });
}
function draftReq(store, mode, fn) {
  return new Promise(function (res, rej) {
    var tx = draft.db.transaction(store, mode), out;
    tx.oncomplete = function () { res(out); };
    tx.onerror = tx.onabort = function () { rej(tx.error || new Error('idb')); };
    out = fn(tx.objectStore(store));
  });
}
function draftGet(store, key) {
  return new Promise(function (res, rej) {
    var rq = draft.db.transaction(store, 'readonly').objectStore(store).get(key);
    rq.onsuccess = function () { res(rq.result); };
    rq.onerror = function () { rej(rq.error); };
  });
}
function draftKeys(store) {
  return new Promise(function (res, rej) {
    var rq = draft.db.transaction(store, 'readonly').objectStore(store).getAllKeys();
    rq.onsuccess = function () { res(rq.result || []); };
    rq.onerror = function () { rej(rq.error); };
  });
}
function draftId() { return 'p' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8); }
async function urlBlob(u) { if (!u) return null; try { var r = await fetch(u); return r.ok ? await r.blob() : null; } catch (e) { return null; } }

/* keadaan yang disimpan (tanpa foto). Satu string JSON: sama dengan yang terakhir = tidak perlu ditulis. */
function draftSnap() {
  if (!S.album && !S.photos.length && !S.mag.photo) return null;
  var m = S.mag;
  return JSON.stringify({
    view: S.view, step: S.step, cat: S.cat, cover: S.cover, layout: S.layout, qty: S.qty, page: S.page, tab: S.tab, dirty: S.dirty,
    photos: S.photos.map(function (p) { return p.did || ''; }),
    album: S.album ? { key: S.album.tpl.key, cat: S.album.cat, cover: S.album.cover, pages: S.album.pages } : null,
    mag: { photo: m.photo ? m.photo.did || '' : null, fx: m.fx, fy: m.fy, z: m.z, front: m.front, ed: m.ed, moves: m.moves, touched: !!m.touched },
    form: { name: $('#f-name').value, wa: $('#f-wa').value, mail: $('#f-mail').value, addr: $('#f-addr').value }
  });
}
async function draftPutPhoto(p, mag) {
  var id = draftId(), f = p.file || null;
  var rec = { name: p.name || 'foto', w: p.w, h: p.h, ow: p.ow, oh: p.oh, date: p.date ? +p.date : null, dated: p.dated || null, mag: !!mag,
    file: f, ftype: f ? f.type : '', fmod: f ? f.lastModified : 0,
    url: mag ? null : await urlBlob(p.url), thumb: mag ? null : await urlBlob(p.thumb) };
  if (!mag && !rec.url) throw new Error('photo blob');
  await draftReq('photos', 'readwrite', function (os) { os.put(rec, id); });
  p.did = id;
}
async function draftSave() {
  if (!draft.db || draft.saving || draft.restoring || ADMIN_NO) return;
  if (S.view === 'pay' || S.view === 'done') return;   /* pesanan sudah terkirim: drafnya sudah dihapus */
  draft.saving = true;
  try {
    for (var i = 0; i < S.photos.length; i++) if (!S.photos[i].did) await draftPutPhoto(S.photos[i]);
    if (S.mag.photo && !S.mag.photo.did && S.mag.photo.file) await draftPutPhoto(S.mag.photo, true);
    var snap = draftSnap();
    if (snap === null) { if (draft.last !== null) await draftClear(); draft.ok = true; return; }
    if (snap !== draft.last) {
      var keep = {}; S.photos.forEach(function (p) { keep[p.did] = 1; }); if (S.mag.photo && S.mag.photo.did) keep[S.mag.photo.did] = 1;
      var keys = await draftKeys('photos');
      await draftReq('state', 'readwrite', function (os) { os.put({ at: Date.now(), data: snap }, 'cur'); });
      var gone = keys.filter(function (k) { return !keep[k]; });
      if (gone.length) await draftReq('photos', 'readwrite', function (os) { gone.forEach(function (k) { os.delete(k); }); });
      draft.last = snap;
    }
    draft.ok = true;
  } catch (e) {
    draft.ok = false;   /* penuh atau ditolak browser: peringatan bawaan saat menutup halaman berlaku lagi */
    if (window.console) console.warn('Imazine draft:', e);
  } finally { draft.saving = false; }
}
async function draftClear() {
  draft.last = null;
  if (!draft.db) return;
  try {
    await draftReq('state', 'readwrite', function (os) { os.clear(); });
    await draftReq('photos', 'readwrite', function (os) { os.clear(); });
  } catch (e) { /* biarkan */ }
  S.photos.forEach(function (p) { delete p.did; }); if (S.mag.photo) delete S.mag.photo.did;
}
/* masih ada perubahan yang belum tersimpan? (dipakai peringatan saat menutup halaman) */
function draftBehind() {
  if (!draft.ok || draft.restoring) return true;
  if (S.photos.some(function (p) { return !p.did; })) return true;
  return draftSnap() !== draft.last;
}

async function draftRestore(rec) {
  var d = JSON.parse(rec.data);
  draft.restoring = true;
  var title = $('#busy-t'), old = title.textContent;
  try {
    var ids = d.photos || [], n = ids.length, out = [];
    title.textContent = 'Restoring your album…'; busy(true, 0, n);
    for (var i = 0; i < n; i++) {
      var r = ids[i] ? await draftGet('photos', ids[i]) : null;
      if (!r || !r.url) throw new Error('missing photo');
      out.push({ url: URL.createObjectURL(r.url), thumb: URL.createObjectURL(r.thumb || r.url), w: r.w, h: r.h, date: r.date ? new Date(r.date) : null,
        name: r.name, dated: r.dated, file: r.file ? new File([r.file], r.name, { type: r.ftype || r.file.type, lastModified: r.fmod || Date.now() }) : undefined, did: ids[i] });
      busy(true, i + 1, n);
    }
    S.photos = out;
    S.cat = d.cat; S.cover = d.cover; S.layout = d.layout; S.qty = d.qty || 1; S.step = d.step || 'sampul';
    var m = d.mag || {};
    S.mag.fx = m.fx != null ? m.fx : 0.5; S.mag.fy = m.fy != null ? m.fy : 0.3; S.mag.z = m.z || 1; S.mag.front = m.front !== false;
    S.mag.ed = m.ed || {}; S.mag.moves = m.moves || {}; S.mag.touched = !!m.touched;
    if (m.photo) {
      var mr = await draftGet('photos', m.photo);
      if (mr && mr.file) {
        title.textContent = 'Loading the cover photo…'; busy(true, 0, 0);
        var ph = await magLoadFile(new File([mr.file], mr.name, { type: mr.ftype || mr.file.type, lastModified: mr.fmod || Date.now() }));
        ph.did = m.photo; S.mag.photo = ph; S.mag.touched = true;   /* posisi pembeli tetap: tanpa atur otomatis */
        magSegment(ph.canvas).then(function (cut) { if (S.mag.photo === ph) { ph.cut = cut; magChanged(); } }).catch(function () { /* teks tetap di depan foto */ });
      }
    }
    if (d.album && IMZ_TPL[d.album.key]) {
      var album = newAlbum(d.album.key, S.photos);
      album.pages = d.album.pages;
      album.pages.forEach(function (pg, pi) { if (pg.add) applyAdds(album, pi); });
      album.cat = d.album.cat; album.cover = d.album.cover;
      S.album = album; S.page = clamp(d.page || 0, 0, album.pages.length - 1); S.sel = null; S.dirty = !!d.dirty; S.tab = 'foto';
    }
    if (S.mag.photo) magChanged();
    var f = d.form || {};
    if (f.name) $('#f-name').value = f.name; if (f.wa) $('#f-wa').value = f.wa; if (f.mail) $('#f-mail').value = f.mail; if (f.addr) $('#f-addr').value = f.addr;
    draft.last = rec.data; draft.ok = true;
    busy(false); title.textContent = old;
    labelStart();
    var msg = 'Welcome back. We restored your album as you left it. It stays saved on this device for 1 hour after your last change.';
    var again = { label: 'Start over', fn: draftStartOver };
    if (S.album) {
      drawStudio();
      if (d.view === 'checkout') { drawCheckout(); go('checkout', 'co-h'); }
      else if (d.view === 'preview') enterPreview();
      else go('studio');
      setTimeout(function () { toast(msg, again); }, 400);
    } else if (S.cat && d.view === 'setup') {
      drawSetup(); go('setup', 'setup-h', function () { toast(msg, again); });
    } else toast(msg, again);
  } catch (e) {
    busy(false); title.textContent = old;
    S.photos = []; S.album = null; S.mag.photo = null;
    await draftClear();
    toast('Your saved album couldn’t be restored, so it was removed. Please start a new album.');
  } finally { draft.restoring = false; }
}
function draftStartOver() {
  openDialog({ trigger: null, title: 'Start a new album?', body: 'The album saved on this device will be deleted, including the photos you added.',
    actions: [{ label: 'Delete and start over', kind: 'primary', fn: async function () { allowUnload = true; await draftClear(); location.reload(); } }, { label: 'Keep my album' }] });
}
async function draftBoot() {
  if (ADMIN_NO) return;
  try { draft.db = await draftOpen(); } catch (e) { return; }
  try {
    var rec = await draftGet('state', 'cur');
    if (rec && Date.now() - rec.at > DRAFT_TTL) { await draftClear(); rec = null; }
    else if (!rec) { var ks = await draftKeys('photos'); if (ks.length) await draftClear(); }   /* sisa foto tanpa keadaan */
    if (rec && rec.data) await draftRestore(rec);
    draft.ok = true;
  } catch (e) { draft.ok = false; }
  draft.timer = setInterval(draftSave, 2500);
  document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') draftSave(); });
  window.addEventListener('pagehide', draftSave);
}
draftBoot();
