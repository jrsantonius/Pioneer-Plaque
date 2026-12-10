/* ---------- Halaman internal tim (10 Des 2026) ----------------------------------------------------------------------
   /imazine/admin/buat, wajib login admin (pages/imazine-admin.php). Pembuat album yang sama dengan /imazine, tapi tanpa
   pesanan dan pembayaran: album dan fotonya tidak dikirim ke server. Di langkah terakhir tim mengunduh PDF album, dibuat di
   browser ini dengan mesin yang sama seperti unduhan admin (album-pack.js: sheetJpeg, PdfWriter, ZipWriter; Chrome/Edge):
     satu   satu PDF A4: sampul depan, semua halaman isi, sampul belakang
     per    .zip berisi satu PDF A4 per halaman (00 sampul depan, 01..40 isi, 41 sampul belakang)
     cetak  .zip berisi file untuk percetakan: PDF isi + PDF sampul 431 x 303 mm (belakang + punggung + depan, bleed 3 mm)
   Foto di PDF diambil dari file asli (bukan pratinjau 1600 px), dikecilkan ke sisi terpanjang 3500 px seperti foto cetak
   pesanan. Build: build.py -> dist/imazine-internal.html -> pages/imazine-internal.html. INT_CSS disisipkan build.py
   (font + page.css), dipakai untuk menggambar lembar album di foreignObject.
--------------------------------------------------------------------------------------------------------------------- */
var INT_EDGE = 3500, INT_COVER_W = 2560;
var INT_SHEET_CSS = '.int-sheet{position:relative;width:210mm;height:297mm;overflow:hidden;background:#fff}'
  + '.int-sheet.spread{width:431mm;height:303mm;aspect-ratio:auto}'
  + '.int-sheet .pg{width:100%;height:100%;aspect-ratio:auto}';
var INT_UI_CSS = '.int-host{position:fixed;left:-20000px;top:0;pointer-events:none}'
  + '.int-box{display:grid;gap:20px;max-width:720px;padding:clamp(18px,3vw,28px);border-radius:var(--r);background:var(--sheet);border:1px solid var(--line)}'
  + '.int-opts{display:grid;gap:12px}'
  + '.int-opt{display:grid;gap:4px;width:100%;padding:16px 18px;text-align:left;border-radius:var(--r-s);border:1.5px solid var(--line-strong);background:var(--field);color:var(--ink);font:inherit;cursor:pointer}'
  + '.int-opt:hover{border-color:var(--ink)}'
  + '.int-opt:disabled{opacity:.5;cursor:not-allowed}'
  + '.int-opt strong{font-size:16px;line-height:1.3}'
  + '.int-opt span{font-size:14px;line-height:1.45;color:var(--ink-2)}'
  + '.int-warn{margin:0;font-size:14px;line-height:1.45;color:var(--ink)}'
  + '.int-done{margin:0;font-size:14px;line-height:1.5;color:var(--ink-2)}'
  + '.int-done a{color:var(--accent-text);font-weight:700}'
  + '.int-done .int-low{display:block;margin-top:6px;color:var(--ink)}'
  + '.int-s{display:none;font-size:14px;line-height:1.4;color:var(--ink-2)}'
  + '.busy.int-pdf .int-s{display:block}'
  + '.busy.int-pdf .busy-s{display:none}'
  + '.kol-bar a{color:inherit;text-decoration:underline;margin-left:4px}';
var intOk = true, intRunning = false, intLast = null, intLow = [], intUrls = new Map(), intHostEl = null;

/* Di halaman internal draf disimpan 7 hari (draft.js), bukan 1 jam. Halaman admin selalu berbahasa Indonesia (i18n.js). */
function intTexts() {
  I18N_ID['Your album stays saved on this device for 1 hour. To keep arranging, choose Continue your album on the home page.'] = 'Album tersimpan di perangkat ini selama 7 hari. Untuk melanjutkan, pilih Lanjutkan album di beranda.';
  I18N_ID['Welcome back. We restored your album as you left it. It stays saved on this device for 1 hour after your last change.'] = 'Album sudah dipulihkan seperti terakhir ditinggalkan. Album tersimpan di perangkat ini selama 7 hari sejak perubahan terakhir.';
  I18N_ID['Your album stays saved on this device for 1 hour, so you can come back and continue.'] = 'Album tersimpan di perangkat ini selama 7 hari, jadi bisa dilanjutkan nanti.';
}
function intBar(bad) {
  var bar = $('#kol-bar');
  bar.textContent = bad
    ? 'Browser ini tidak bisa membuat PDF album. Buka halaman ini di Chrome atau Edge di komputer sebelum mulai menyusun, karena album hanya tersimpan di browser tempat album dibuat.'
    : 'Halaman internal tim: album ini tidak dipesan, tidak dibayar, dan tidak dikirim ke server. Setelah selesai, unduh PDF-nya di langkah terakhir.';
  var a = h('a', null, 'Kembali ke admin'); a.href = '/imazine/admin';
  bar.appendChild(document.createTextNode(' ')); bar.appendChild(a);
  bar.classList.toggle('is-bad', !!bad);
  bar.hidden = false;
}

/* ---- langkah 4: Unduh ---- */
function intView() {
  var sec = h('section', 'view scene-desk'); sec.dataset.view = 'unduh'; sec.hidden = true;
  sec.innerHTML = '<div class="wrap co"><div class="co-head">'
    + '<button class="btn btn-quiet back" type="button" id="int-back"><svg class="ic"><use href="#i-left"/></svg><span>Kembali ke pratinjau</span></button>'
    + '<p class="eyebrow">Langkah 4 dari 4</p>'
    + '<h1 class="h1 nw" id="int-h" tabindex="-1">Unduh PDF album.</h1>'
    + '<p class="sub nw">PDF dibuat di browser ini dari foto aslinya, jadi biarkan halaman ini tetap terbuka sampai unduhannya selesai. Satu album butuh sekitar satu sampai tiga menit.</p>'
    + '</div><div class="int-box">'
    + '<div class="fld"><label class="fld-l" for="int-name">Nama file</label>'
    + '<input class="in" id="int-name" type="text" maxlength="80" autocomplete="off" spellcheck="false" aria-describedby="int-name-h">'
    + '<div class="fld-msg"><p class="hint" id="int-name-h">Dipakai untuk nama PDF dan .zip.</p></div></div>'
    + '<p class="int-warn" id="int-warn" hidden></p>'
    + '<div class="int-opts" role="group" aria-label="Bentuk file">'
    + '<button class="int-opt" type="button" data-k="satu"><strong>Satu PDF</strong><span></span></button>'
    + '<button class="int-opt" type="button" data-k="per"><strong>Per halaman (.zip)</strong><span></span></button>'
    + '<button class="int-opt" type="button" data-k="cetak"><strong>File cetak (.zip)</strong><span></span></button>'
    + '</div><p class="int-done" id="int-done" role="status" hidden></p></div></div>';
  var co = $('[data-view="checkout"]');
  co.parentNode.insertBefore(sec, co.nextSibling);
  $('#int-back').addEventListener('click', function () { go('preview', 'pv-h'); });
  $$('.int-opt', sec).forEach(function (b) { b.addEventListener('click', function () { intMake(b.dataset.k); }); });
}
function intDefaultName() {
  var d = new Date(), p = function (n) { return (n < 10 ? '0' : '') + n; };
  return 'imazine-' + (S.cat || 'album') + '-' + d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate());
}
function intName() {
  var v = ($('#int-name').value || '').trim().replace(/\.(pdf|zip)$/i, '').replace(/[^\w\- ]+/g, '').replace(/\s+/g, '-').replace(/^[-_]+|[-_]+$/g, '').slice(0, 80);
  return v || intDefaultName();
}
function intDraw() {
  var n = S.album.pages.length, tt = totals(S.album);
  var desc = {
    satu: 'Sampul depan, ' + n + ' halaman isi, dan sampul belakang dalam satu file A4.',
    per: 'Tiap halaman jadi satu PDF A4: ' + (n + 2) + ' file (sampul depan, ' + n + ' halaman isi, sampul belakang) dalam satu .zip.',
    cetak: 'File untuk percetakan: PDF isi ' + n + ' halaman A4 dan PDF sampul 431 × 303 mm (belakang, punggung 5 mm, depan, bleed 3 mm).'
  };
  $$('.int-opt').forEach(function (b) { $('span', b).textContent = desc[b.dataset.k]; b.disabled = !intOk || intRunning; });
  var w = $('#int-warn');
  w.textContent = !intOk ? 'Browser ini tidak bisa membuat PDF album. Buka halaman ini di Chrome atau Edge di komputer.'
    : tt.empty ? 'Masih ada ' + tt.empty + ' bingkai foto kosong. Bingkai kosong ikut masuk PDF sebagai kotak abu-abu. Kembali ke pratinjau untuk mengisi atau menghapus bingkainya. Bisa juga diunduh apa adanya.' : '';
  w.hidden = !w.textContent;
  if (!$('#int-name').value) $('#int-name').value = intDefaultName();
}
function intOpen() {
  if (!S.album) return;
  intDraw();
  go('unduh', 'int-h');
}

/* ---- menggambar lembar album ---- */
/* CSS lembar untuk foreignObject: font dan gambar latar dijadikan data URL (cara yang sama dengan packStyles di album-pack.js) */
function intCss() {
  if (packCss) return packCss;
  var css = INT_CSS + INT_SHEET_CSS, urls = [];
  css.replace(/url\(["']?(\/public\/[^"')]+)["']?\)/g, function (m, u) { if (urls.indexOf(u) < 0) urls.push(u); });
  packCss = Promise.all(urls.map(packDataUrl)).then(function (d) {
    urls.forEach(function (u, i) { css = css.split(u).join(d[i]); });
    return css.split(']]>').join('');
  });
  packCss.catch(function () { packCss = null; });   /* gagal (mis. jaringan putus): dicoba lagi di unduhan berikutnya */
  return packCss;
}
function intSheet(cls) {
  if (!intHostEl) { intHostEl = h('div', 'int-host'); intHostEl.setAttribute('aria-hidden', 'true'); document.body.appendChild(intHostEl); }
  var s = h('div', 'int-sheet' + (cls ? ' ' + cls : ''));
  intHostEl.appendChild(s);
  return s;
}
function intWait(el) {
  return Promise.all([].map.call(el.querySelectorAll('img'), function (im) {
    if (im.complete) return im.naturalWidth ? null : Promise.reject(new Error('ada gambar yang gagal dimuat'));
    return new Promise(function (res, rej) { im.onload = res; im.onerror = function () { rej(new Error('ada gambar yang gagal dimuat')); }; });
  })).then(function () { return document.fonts ? document.fonts.ready : null; });
}
/* Foto versi cetak dari file asli. File yang sudah tidak terbaca (lihat photoReadable di app-ui.js) memakai pratinjau 1600 px. */
async function intPhoto(p) {
  if (intUrls.has(p)) return intUrls.get(p);
  if (!p.file) return p.url;   /* foto contoh */
  var src = null;
  try {
    if (!(await photoReadable(p))) throw new Error('tidak terbaca');
    src = URL.createObjectURL(p.file);
    var b = await canvasBlob(await loadImg(src), INT_EDGE, 0.92);
    b.canvas.width = b.canvas.height = 0;
    if (!b.blob) throw new Error('gagal');
    var u = URL.createObjectURL(b.blob);
    intUrls.set(p, u);
    return u;
  } catch (e) {
    if (intLow.indexOf(p.name || 'foto') < 0) intLow.push(p.name || 'foto');
    intUrls.set(p, p.url);
    return p.url;
  } finally { if (src) URL.revokeObjectURL(src); }
}
function intFree(keep) {
  intUrls.forEach(function (u, p) { if (u !== p.url && (!keep || keep.indexOf(p) < 0)) { URL.revokeObjectURL(u); intUrls.delete(p); } });
  packImgCache = {};
}
/* Satu halaman isi -> JPEG 300 dpi. Gambar di halaman dikenali dari URL pratinjaunya, lalu diganti versi cetak. */
async function intPage(album, pi, rest) {
  var pg = renderPage(album, pi, 'view'), sh = intSheet(), byUrl = new Map();
  album.photos.forEach(function (p) { if (p && p.url) byUrl.set(p.url, p); });
  sh.appendChild(pg);
  try {
    await Promise.all([].map.call(pg.querySelectorAll('img'), async function (im) {
      var p = byUrl.get(im.getAttribute('src'));
      if (!p) return;
      im.decoding = 'sync';
      im.src = await intPhoto(p);
    }));
    await intWait(sh);
    return await sheetJpeg(sh, PACK_DPI_W);
  } finally {
    sh.remove();
    intFree(rest);   /* lepaskan foto cetak yang tidak dipakai lagi di halaman berikutnya */
  }
}
function intRest(album, from) {   /* foto yang masih dipakai di halaman 'from' dan sesudahnya */
  var out = [];
  for (var i = from; i < album.pages.length; i++) album.pages[i].slots.forEach(function (s) { var p = s.photo != null && album.photos[s.photo]; if (p && out.indexOf(p) < 0) out.push(p); });
  return out;
}
async function intBack() {
  var sh = intSheet();
  sh.appendChild(backCover(new Date()));
  try { await intWait(sh); return await sheetJpeg(sh, PACK_DPI_W); } finally { sh.remove(); packImgCache = {}; }
}
async function intCover() {
  var cv = curCover();
  if (!cv || !cv.mag) throw new Error('sampul album ini bukan Cover Majalah');
  var b = await magSendBlob(cv.mag, S.cat, INT_COVER_W, 0.93);
  if (!b) throw new Error('sampul majalah tidak bisa digambar');
  return { blob: b, bytes: new Uint8Array(await b.arrayBuffer()), w: INT_COVER_W, h: Math.round(INT_COVER_W * MAG_RATIO) };
}
/* file cetak sampul: belakang + punggung 5 mm + depan, bleed 3 mm, satu lembar 431 x 303 mm (sama dengan album-print.js) */
async function intSpread(coverBlob) {
  var sh = intSheet('spread'), made = new Date(), u = URL.createObjectURL(coverBlob);
  var sb = h('div', 'sp-back'); sb.appendChild(backCover(made)); sh.appendChild(sb);
  var ss = h('div', 'sp-spine'); ss.appendChild(spineEl()); sh.appendChild(ss);
  var sf = h('div', 'sp-front'), im = new Image(); im.alt = ''; im.src = u; sf.appendChild(im); sh.appendChild(sf);
  try { await intWait(sh); return await sheetJpeg(sh, PACK_SPREAD_W); } finally { sh.remove(); URL.revokeObjectURL(u); packImgCache = {}; }
}

/* ---- membuat dan mengunduh ---- */
function intMb(n) { return (n / 1048576).toFixed(1).replace('.', ',') + ' MB'; }
async function intMake(kind) {
  if (intRunning || !intOk || !S.album) return;
  var album = S.album, n = album.pages.length, name = intName(), total = n + 2, k = 0;
  var bz = $('#busy'), title = $('#busy-t'), oldT = title.textContent, out = null;
  $('#int-name').value = name;
  intRunning = true; sending = true; intLow = [];
  $$('.int-opt').forEach(function (b) { b.disabled = true; });
  $('#int-done').hidden = true;
  title.textContent = 'Membuat PDF…';
  $('#busy-note').textContent = 'Jangan tutup halaman ini atau pindah ke tab lain sampai unduhannya selesai.';
  $('#busy-note').hidden = false;
  bz.classList.add('int-pdf');
  function step(msg) { $('#int-s').textContent = msg; busy(true, 0, 0, k / total); bz.classList.add('is-count'); }
  try {
    step('Menyiapkan…');
    await intCss();
    var pages = async function (each) {
      for (var pi = 0; pi < n; pi++) {
        step('Halaman ' + (pi + 1) + ' dari ' + n);
        await each(await intPage(album, pi, intRest(album, pi + 1)), pi);
        k++;
      }
    };
    var pad = function (i) { return (i < 10 ? '0' : '') + i; };
    if (kind === 'satu') {
      var pdf = new PdfWriter();
      step('Sampul depan'); var cv = await intCover(); pdf.page(cv.bytes, cv.w, cv.h); k++;
      await pages(function (j) { pdf.page(j.bytes, j.w, j.h); });
      step('Sampul belakang'); var bj = await intBack(); pdf.page(bj.bytes, bj.w, bj.h); k++;
      var o = pdf.finish(name);
      out = { blob: o.blob, file: name + '.pdf' };
    } else if (kind === 'per') {
      var zip = new ZipWriter();
      var one = function (j, file, ttl) { var w = new PdfWriter(); w.page(j.bytes, j.w, j.h); var o1 = w.finish(ttl); zip.add(name + '/' + file, o1.blob, o1.size, o1.crc); };
      step('Sampul depan'); one(await intCover(), '00-sampul-depan.pdf', name + ' sampul depan'); k++;
      await pages(function (j, pi) { one(j, pad(pi + 1) + '.pdf', name + ' halaman ' + (pi + 1)); });
      step('Sampul belakang'); one(await intBack(), pad(n + 1) + '-sampul-belakang.pdf', name + ' sampul belakang'); k++;
      out = { blob: zip.blob(), file: name + '-per-halaman.zip' };
    } else {
      var isi = new PdfWriter();
      await pages(function (j) { isi.page(j.bytes, j.w, j.h); });
      var oi = isi.finish(name + ' isi');
      step('Sampul depan'); var cv2 = await intCover(); k++;
      step('File cetak sampul'); var sj = await intSpread(cv2.blob); k++;
      var sp = new PdfWriter(); sp.page(sj.bytes, sj.w, sj.h, PACK_SPREAD);
      var os = sp.finish(name + ' sampul');
      var z = new ZipWriter();
      z.add(name + '-isi.pdf', oi.blob, oi.size, oi.crc);
      z.add(name + '-sampul.pdf', os.blob, os.size, os.crc);
      out = { blob: z.blob(), file: name + '-cetak.zip' };
    }
    k = total; step('Selesai');
  } catch (e) {
    out = null;
    openDialog({ trigger: null, title: 'PDF belum jadi', body: 'Pembuatan PDF berhenti (' + ((e && e.message) || e) + '). Coba unduh lagi. Kalau tetap gagal, muat ulang halaman ini (albumnya tetap tersimpan), lalu coba lagi.', actions: [{ label: 'Oke', kind: 'primary' }] });
  } finally {
    intFree(null);
    intUrls.clear();
    bz.classList.remove('int-pdf', 'is-count');
    title.textContent = oldT;
    busy(false);
    sending = false; intRunning = false;
    intDraw();
  }
  if (out) intDeliver(out);
}
function intDeliver(out) {
  if (intLast) URL.revokeObjectURL(intLast.url);
  intLast = { url: URL.createObjectURL(out.blob), file: out.file };
  var a = h('a'); a.href = intLast.url; a.download = out.file;
  document.body.appendChild(a); a.click(); a.remove();
  var d = $('#int-done'); d.textContent = 'Selesai: ' + out.file + ' (' + intMb(out.blob.size) + ') sudah diunduh. ';
  var again = h('a', null, 'Unduh lagi'); again.href = intLast.url; again.download = out.file; d.appendChild(again);
  if (intLow.length) d.appendChild(h('span', 'int-low', 'File asli ' + intLow.length + ' foto sudah tidak terbaca di perangkat ini, jadi di PDF memakai versi pratinjau yang lebih kecil: ' + intLow.join(', ') + '. Masukkan lagi foto itu ke album, lalu unduh ulang bila perlu resolusi penuh.'));
  d.hidden = false;
}

/* ---- boot ---- */
function intBoot() {
  document.title = 'Album internal · Imazine';
  intTexts();
  var st = document.createElement('style'); st.id = 'int-style'; st.textContent = INT_UI_CSS + INT_SHEET_CSS; document.head.appendChild(st);
  STEP_ORDER[3] = 'unduh'; SCENE.unduh = 'desk';
  var s4 = $('.steps li[data-step="checkout"] .steps-t'); if (s4) s4.textContent = 'Unduh';
  $('#pv-next span').textContent = 'Unduh PDF';
  var note = h('p', 'int-s'); note.id = 'int-s'; $('#busy-note').parentNode.insertBefore(note, $('#busy-note'));
  intView();
  applyPay();
  intBar(false);
  packCanExport().then(function (ok) { intOk = ok; if (!ok) intBar(true); if (S.view === 'unduh' && S.album) intDraw(); });
}
if (INTERNAL) intBoot();
