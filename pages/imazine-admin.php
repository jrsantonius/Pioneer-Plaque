<?php
/**
 * Imazine - admin pesanan untuk tim.
 *   /imazine/admin                            daftar pesanan (login dulu)
 *   /imazine/admin/pesanan/{no}               detail
 *   /imazine/admin/pesanan/{no}/data.json     data pesanan lengkap (untuk membuat file cetak)
 *   /imazine/admin/pesanan/{no}/foto.zip      semua foto asli
 *   /imazine/admin/pesanan/{no}/foto/{idx}    satu foto asli
 *   /imazine/admin/pesanan/{no}/album         album jadi (sudah diedit pembeli), disimpan sebagai PDF A4
 *   /imazine/admin/pesanan/{no}/cetak/{idx}   satu foto ukuran cetak (dipakai halaman album)
 *   /imazine/admin/unduh?no=IMZ-A,IMZ-B       unduh .zip: per pesanan PDF isi, PDF sampul, label pengiriman PNG (dibuat di browser admin)
 *   POST /imazine/admin/massal                hapus / tandai status pengiriman untuk beberapa pesanan sekaligus
 *   POST /imazine/admin/pesanan/{no}/pengiriman   ubah status pengiriman satu pesanan
 *   POST /imazine/admin/batch                 Open PO: ubah kuota, buka / tutup penjualan, mulai batch baru
 *   /imazine/admin/kol                        link KOL (album tanpa pembayaran): buat, matikan, nyalakan lagi
 *   /imazine/admin/buat                       album internal tim: pembuat album tanpa pesanan dan pembayaran, PDF dibuat di browser
 *                                             (pages/imazine-internal.html, hasil build.py dari src/internal.js)
 *   POST /imazine/admin                       login   |   POST /imazine/admin/keluar   logout
 */
require_once __DIR__ . '/../includes/imazine.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

if (IMAZINE_ADMIN_PASSWORD === '') {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Admin Imazine belum diaktifkan (IMAZINE_ADMIN_PASSWORD kosong).');
}

const IMZ_ADMIN_COOKIE = 'imz_admin';
const IMZ_ADMIN_TTL = 12 * 3600;

function imzAdminSig(string $ts): string {
    return hash_hmac('sha256', 'imazine-admin|' . $ts, IMAZINE_ADMIN_PASSWORD . '|' . IMAZINE_WEBHOOK_TOKEN);
}
function imzAdminAuthed(): bool {
    $c = $_COOKIE[IMZ_ADMIN_COOKIE] ?? '';
    if (!is_string($c) || !preg_match('/^(\d{10})\.([a-f0-9]{64})$/', $c, $m)) return false;
    return (time() - (int) $m[1]) < IMZ_ADMIN_TTL && hash_equals(imzAdminSig($m[1]), $m[2]);
}
function imzAdminCookie(?string $value, int $expires): void {
    setcookie(IMZ_ADMIN_COOKIE, (string) $value, [
        'expires' => $expires, 'path' => '/imazine/admin', 'httponly' => true, 'samesite' => 'Strict',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

// ---- logout ----
if ($path === '/imazine/admin/keluar' && $method === 'POST') {
    imzAdminCookie('', time() - 3600);
    header('Location: /imazine/admin');
    exit;
}

// ---- login ----
$loginError = '';
if ($path === '/imazine/admin' && $method === 'POST') {
    $pw = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    if (hash_equals(IMAZINE_ADMIN_PASSWORD, $pw)) {
        $ts = (string) time();
        imzAdminCookie($ts . '.' . imzAdminSig($ts), time() + IMZ_ADMIN_TTL);
        header('Location: /imazine/admin');
        exit;
    }
    sleep(1);
    http_response_code(401);
    $loginError = 'Password salah.';
}

function imzAdminHead(string $title): void {
    header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title><?= e($title) ?></title>
<link rel="icon" type="image/png" sizes="64x64" href="/public/images/tis-icon-64.png"><link rel="apple-touch-icon" href="/public/images/tis-icon-180.png">
<style>
  :root { --bg:#0c0a09; --ink:#f4ede4; --ink2:#b9ada0; --line:#2a2420; --card:#13100e; --accent:#cf7a3c; --ok:#7fc58f; --warn:#e0b25a; }
  * { box-sizing:border-box; } body { margin:0; background:var(--bg); color:var(--ink); font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif; }
  .wrap { width:min(100%,1000px); margin:0 auto; padding:24px 16px 64px; }
  a { color:var(--accent); } h1 { font:400 28px Georgia,serif; margin:0 0 4px; } h2 { font:600 15px sans-serif; margin:28px 0 10px; letter-spacing:.04em; text-transform:uppercase; color:var(--ink2); }
  .top { display:flex; justify-content:space-between; align-items:center; gap:12px; margin-bottom:20px; flex-wrap:wrap; }
  table { width:100%; border-collapse:collapse; } th,td { text-align:left; padding:10px 8px; border-bottom:1px solid var(--line); vertical-align:top; } th { color:var(--ink2); font-weight:500; font-size:13px; }
  .pill { display:inline-block; padding:2px 10px; border-radius:999px; font-size:12px; border:1px solid var(--line); }
  .pill.lunas { color:var(--ok); border-color:var(--ok); } .pill.kol { color:#0c0a09; background:#c9a7ff; border-color:#c9a7ff; } .pill.menunggu_bayar { color:var(--warn); border-color:var(--warn); } .pill.uji { color:#fff; background:#d97706; border-color:#d97706; }
  .card { background:var(--card); border:1px solid var(--line); border-radius:12px; padding:16px 18px; }
  dl { margin:0; display:grid; grid-template-columns:150px 1fr; gap:8px 16px; } dt { color:var(--ink2); } dd { margin:0; word-break:break-word; }
  .btn { display:inline-block; padding:9px 16px; border-radius:999px; background:var(--accent); color:#1a0f06; font-weight:600; text-decoration:none; border:0; cursor:pointer; font-size:14px; }
  .btn.ghost { background:none; color:var(--ink); border:1px solid var(--line); }
  input[type=password] { padding:10px 12px; border-radius:8px; border:1px solid var(--line); background:#0c0a09; color:var(--ink); font-size:16px; width:100%; margin:10px 0 14px; }
  .previews { display:grid; grid-template-columns:repeat(auto-fill,minmax(88px,1fr)); gap:8px; margin-top:10px; max-width:820px; } .previews a { display:block; } .previews img { width:100%; aspect-ratio:1; height:auto; display:block; object-fit:cover; border-radius:6px; border:1px solid var(--line); }
  .err { color:#ff8b7a; } .muted { color:var(--ink2); }
  .acts { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin:0 0 12px; }
  .top-acts { display:flex; gap:8px; flex-wrap:wrap; }
  .filters { display:flex; flex-wrap:wrap; gap:6px; margin:16px 0; } .filters .pill { text-decoration:none; padding:5px 12px; font-size:13px; } .filters .pill.on { background:var(--line); }
  .match-form input { padding:8px 10px; border-radius:8px; border:1px solid var(--line); background:#0c0a09; color:var(--ink); width:150px; font-size:16px; }
  .fname { word-break:break-all; }
  .sr { position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0 0 0 0); white-space:nowrap; }
  .sel { padding:8px 10px; border-radius:8px; border:1px solid var(--line); background:#0c0a09; color:var(--ink); font-size:16px; }
  .btn.danger { background:none; color:#ff8b7a; border:1px solid #6b2a22; }
  .btn:disabled { opacity:.4; cursor:default; }
  .flash { margin:0 0 12px; border-color:var(--ok); }
  .bulk { position:sticky; top:0; z-index:3; display:flex; flex-wrap:wrap; gap:8px; align-items:center; padding:10px 12px; margin:0 0 10px; background:var(--card); border:1px solid var(--line); border-radius:12px; }
  .bulk.on { border-color:var(--accent); }
  .bulk-n { font-weight:600; min-width:90px; } .bulk-st { display:flex; gap:8px; align-items:center; }
  th.c-sel, td.c-sel { width:36px; } .c-sel input { width:20px; height:20px; accent-color:var(--accent); cursor:pointer; }
  .ship { font-size:13px; } .ship-belum { color:var(--ink2); } .ship-dikemas { color:var(--warn); } .ship-terkirim, .ship-dalam_pengiriman { color:#8fb8ff; } .ship-diterima { color:var(--ok); }
  /* tablet */
  @media (max-width:900px) { .wrap { padding:20px 20px 56px; } .hide-m { display:none; } }
  /* ponsel */
  @media (max-width:640px) {
    .wrap { padding:16px 16px 48px; } h1 { font-size:24px; }
    dl { grid-template-columns:1fr; gap:2px 0; } dd { margin-bottom:8px; } .hide-s { display:none; }
    .card { padding:14px; }
    .acts .btn, .top-acts .btn, .top-acts form { flex:1 1 auto; text-align:center; } .top-acts form .btn { width:100%; }
    .match-form input { flex:1 1 100%; width:auto; }
    /* daftar pesanan: tiap baris jadi kartu yang bisa diketuk */
    table.orders thead { display:none; }
    table.orders, table.orders tbody { display:block; }
    table.orders tr { position:relative; display:grid; grid-template-columns:1fr auto; gap:2px 12px; padding:12px 14px; margin-bottom:10px; background:var(--card); border:1px solid var(--line); border-radius:12px; }
    table.orders td { display:block; padding:0; border:0; }
    table.orders td.hide-s { display:block; }
    table.orders .c-no { font-weight:600; } table.orders .c-no a::after { content:""; position:absolute; inset:0; border-radius:12px; }
    table.orders .c-st, table.orders .c-photos, table.orders .c-ship { text-align:right; }
    table.orders .c-buyer { grid-column:1 / -1; }
    table.orders .c-cover, table.orders .c-photos, table.orders .c-date { color:var(--ink2); font-size:13px; }
    table.orders .c-photos:not(:empty)::after { content:" foto"; }
    table.orders .c-sel { position:relative; z-index:1; grid-column:1 / -1; }
    .bulk .btn, .bulk-st { flex:1 1 auto; } .bulk-st .sel { flex:1 1 auto; }
    table.orders .c-date { grid-column:1 / -1; }
  }
  .batch { margin:16px 0; } .batch h2 { margin:0; font-size:17px; } .batch-acts { margin-top:12px; gap:8px; flex-wrap:wrap; } .batch-acts form { margin:0; display:flex; gap:6px; align-items:center; }
  .batch .num { padding:8px 10px; border-radius:8px; border:1px solid var(--line); background:#0c0a09; color:var(--ink); width:90px; font-size:16px; }
  .meter { height:8px; border-radius:99px; background:var(--line); overflow:hidden; margin-top:10px; } .meter span { display:block; height:100%; background:#1f7a4d; }
  @media (pointer:coarse) { .btn { padding:11px 18px; } .filters .pill { padding:7px 14px; } }
</style></head><body><div class="wrap"><?php
}
function imzAdminFoot(): void { echo '</div></body></html>'; }

if (!imzAdminAuthed()) {
    if ($path !== '/imazine/admin') http_response_code(401);   // unduhan dan detail tanpa login ditolak jelas
    imzAdminHead('Admin Imazine');
    ?><div class="card" style="max-width:380px;margin:12vh auto 0">
      <h1>Admin Imazine</h1><p class="muted">Khusus tim.</p>
      <form method="post" action="/imazine/admin">
        <label for="pw" class="muted">Password</label>
        <input id="pw" name="password" type="password" autocomplete="current-password" autofocus required>
        <?php if ($loginError): ?><p class="err"><?= e($loginError) ?></p><?php endif; ?>
        <button class="btn" type="submit">Masuk</button>
      </form></div><?php
    imzAdminFoot();
    exit;
}

// ---- cocokkan pembayaran manual ----
if (preg_match('#^/imazine/admin/pembayaran/(\d+)$#', $path, $pm) && $method === 'POST') {
    $st = imzDb()->prepare('SELECT * FROM imazine_payments WHERE id = ?');
    $st->execute([(int) $pm[1]]);
    $pay = $st->fetch();
    if ($pay && $pay['status'] === 'perlu_cek') {
        if (($_POST['aksi'] ?? '') === 'abaikan') {
            imzDb()->prepare("UPDATE imazine_payments SET status = 'diabaikan' WHERE id = ?")->execute([$pay['id']]);
        } else {
            $no = strtoupper(trim((string) ($_POST['order_no'] ?? '')));
            $ord = preg_match('/^IMZ-[A-Z0-9]{6}$/', $no) ? imzOrder($no) : null;
            if ($ord && $ord['status'] !== 'lunas') {
                imzAdoptPayer($no, $pay['customer_name'], $pay['customer_mobile']);
                imzMarkPaid($no, (int) $pay['amount'], 'manual');
                imzDb()->prepare("UPDATE imazine_payments SET status = 'cocok', order_no = ?, match_method = 'manual' WHERE id = ?")->execute([$no, $pay['id']]);
            }
        }
    }
    header('Location: /imazine/admin');
    exit;
}

// ---- dikemas (rute lama, tetap diterima) dan status pengiriman satu pesanan ----
if (preg_match('#^/imazine/admin/pesanan/(IMZ-[A-Z0-9]{6})/(dikemas|pengiriman)$#', $path, $dm) && $method === 'POST') {
    $to = $dm[2] === 'dikemas' ? ((($_POST['aksi'] ?? '') === 'batal') ? '' : 'dikemas') : (string) ($_POST['status'] ?? '');
    imzSetShipStatus($dm[1], $to);
    header('Location: /imazine/admin/pesanan/' . $dm[1]);
    exit;
}

// ---- tindakan massal dari daftar pesanan (28 Nov 2026) ----
if ($path === '/imazine/admin/massal' && $method === 'POST') {
    $nos = array_values(array_unique(array_filter((array) ($_POST['no'] ?? []), fn($n) => is_string($n) && preg_match('/^IMZ-[A-Z0-9]{6}$/', $n))));
    $aksi = (string) ($_POST['aksi'] ?? '');
    $kembali = (string) ($_POST['kembali'] ?? '');
    $back = '/imazine/admin' . (preg_match('/^[a-z_]{1,30}$/', $kembali) ? '?status=' . $kembali : '');
    if (!$nos) $msg = 'Belum ada pesanan yang dipilih.';
    elseif ($aksi === 'unduh') { header('Location: /imazine/admin/unduh?no=' . implode(',', $nos)); exit; }
    elseif ($aksi === 'hapus') {
        $gone = array_values(array_filter($nos, 'imzDeleteOrder'));
        imzLog('admin.log', date('Y-m-d H:i:s') . ' hapus massal: ' . implode(', ', $gone));
        $msg = count($gone) . ' pesanan dihapus.';
    } elseif ($aksi === 'status' && array_key_exists((string) ($_POST['status'] ?? '-'), IMZ_SHIP)) {
        $to = (string) $_POST['status'];
        $ok = count(array_filter($nos, fn($n) => imzSetShipStatus($n, $to)));
        $msg = $ok . ' pesanan ditandai "' . IMZ_SHIP[$to] . '".' . ($ok < count($nos) ? ' ' . (count($nos) - $ok) . ' dilewati karena belum lunas.' : '');
    } else $msg = 'Pilih tindakan dulu.';
    header('Location: ' . $back . (strpos($back, '?') === false ? '?' : '&') . 'pesan=' . rawurlencode($msg));
    exit;
}

// ---- Open PO per batch (meeting 28 Nov 2026): kuota, buka / tutup penjualan, batch baru ----
if ($path === '/imazine/admin/batch' && $method === 'POST') {
    $aksi = (string) ($_POST['aksi'] ?? '');
    $b = imzBatch();
    if ($aksi === 'kuota') {
        $q = (int) ($_POST['kuota'] ?? -1);
        if ($q >= 0 && $q <= 10000) { imzSetSetting('batch_quota', (string) $q); $msg = 'Kuota batch ' . $b['num'] . ' diubah jadi ' . $q . ' album.'; }
        else $msg = 'Kuota harus angka 0 sampai 10000.';
    } elseif ($aksi === 'tutup') { imzSetSetting('sale_open', '0'); $msg = 'Penjualan ditutup. Situs tidak menerima pesanan baru.'; }
    elseif ($aksi === 'buka') { imzSetSetting('sale_open', '1'); $msg = 'Penjualan dibuka.' . ($b['left'] < 1 ? ' Kuota masih penuh, jadi naikkan kuota atau mulai batch baru.' : ''); }
    elseif ($aksi === 'baru') {
        $n = $b['num'] + 1;
        imzSetSetting('batch_num', (string) $n);
        imzSetSetting('batch_since', (string) time());
        imzSetSetting('sale_open', '1');
        $msg = 'Batch ' . $n . ' dimulai. Kuota ' . $b['quota'] . ' album terisi dari nol.';
    } else $msg = 'Tindakan tidak dikenal.';
    imzLog('admin.log', date('Y-m-d H:i:s') . ' batch: ' . $aksi . ' -> ' . $msg);
    header('Location: /imazine/admin?pesan=' . rawurlencode($msg));
    exit;
}

// ---- link KOL (1 Des 2026): album tanpa pembayaran lewat /imazine/kol/{code} ----
if ($path === '/imazine/admin/kol') {
    if ($method === 'POST') {
        $aksi = (string) ($_POST['aksi'] ?? '');
        if ($aksi === 'buat') {
            $label = trim(mb_substr((string) ($_POST['label'] ?? ''), 0, 80));
            $max = (int) ($_POST['max'] ?? 1);
            if (mb_strlen($label) < 2) $msg = 'Tulis nama atau akun KOL dulu.';
            elseif ($max < 1 || $max > 20) $msg = 'Jumlah album 1 sampai 20.';
            else {
                $code = imzKolNewCode();
                imzDb()->prepare('INSERT INTO imazine_kol (code, label, max_albums, note) VALUES (?,?,?,?)')->execute([$code, $label, $max, trim(mb_substr((string) ($_POST['note'] ?? ''), 0, 200))]);
                imzLog('admin.log', date('Y-m-d H:i:s') . " link KOL dibuat: $label ($max album)");
                $msg = 'Link untuk ' . $label . ' sudah dibuat. Salin dari tabel di bawah, lalu kirim ke KOL-nya.';
            }
        } elseif (($aksi === 'matikan' || $aksi === 'nyalakan') && ($id = (int) ($_POST['id'] ?? 0))) {
            imzDb()->prepare('UPDATE imazine_kol SET active = ? WHERE id = ?')->execute([$aksi === 'nyalakan' ? 1 : 0, $id]);
            imzLog('admin.log', date('Y-m-d H:i:s') . " link KOL #$id $aksi");
            $msg = $aksi === 'matikan' ? 'Link dimatikan. KOL yang membukanya akan melihat pesan bahwa link sudah tidak berlaku.' : 'Link dinyalakan lagi.';
        } else $msg = 'Tindakan tidak dikenal.';
        header('Location: /imazine/admin/kol?pesan=' . rawurlencode($msg));
        exit;
    }
    $links = imzDb()->query('SELECT * FROM imazine_kol ORDER BY id DESC LIMIT 300')->fetchAll();
    $byCode = [];
    foreach (imzDb()->query("SELECT order_no, order_json FROM imazine_orders WHERE paid_method = 'kol' ORDER BY id")->fetchAll() as $r) {
        $k = json_decode((string) $r['order_json'], true)['kol']['code'] ?? '';
        if ($k !== '') $byCode[$k][] = $r['order_no'];
    }
    $base = imzBaseUrl();
    imzAdminHead('Link KOL · Imazine');
    ?>
    <div class="top"><div><a href="/imazine/admin">&larr; Semua pesanan</a><h1>Link KOL</h1><span class="muted">Album lewat link ini dikirim tanpa pembayaran, tidak memakai kuota Open PO.</span></div></div>
    <?php if (isset($_GET['pesan']) && is_string($_GET['pesan'])): ?><p class="card flash" role="status"><?= e(mb_substr($_GET['pesan'], 0, 200)) ?></p><?php endif; ?>
    <section class="card" style="margin-bottom:16px">
      <h2 style="margin:0 0 10px">Buat link baru</h2>
      <form method="post" action="/imazine/admin/kol" class="acts" style="margin:0;align-items:flex-end">
        <input type="hidden" name="aksi" value="buat">
        <label style="flex:2 1 220px"><span class="muted" style="font-size:13px">Nama / akun KOL</span><input class="sel" style="width:100%" name="label" maxlength="80" required placeholder="mis. @namakol"></label>
        <label style="flex:0 1 120px"><span class="muted" style="font-size:13px">Jumlah album</span><input class="sel" style="width:100%" name="max" type="number" min="1" max="20" value="1" inputmode="numeric"></label>
        <label style="flex:2 1 220px"><span class="muted" style="font-size:13px">Catatan (opsional)</span><input class="sel" style="width:100%" name="note" maxlength="200" placeholder="mis. kolaborasi Desember"></label>
        <button class="btn" type="submit">Buat link</button>
      </form>
      <p class="muted" style="margin:10px 0 0;font-size:13px">Satu link = satu KOL. Setiap album yang dikirim memakai satu jatah; setelah jatahnya habis link berhenti berlaku. Alamat kirim diisi KOL di form, lalu dikirim manual (bukan lewat Mayar).</p>
    </section>
    <?php if (!$links): ?><p class="muted">Belum ada link KOL.</p><?php else: ?>
    <table><thead><tr><th>KOL</th><th>Link</th><th>Album</th><th class="hide-s">Pesanan</th><th></th></tr></thead><tbody>
    <?php foreach ($links as $k): $url = $base . '/imazine/kol/' . $k['code']; $left = (int) $k['max_albums'] - (int) $k['used']; ?>
      <tr>
        <td><strong><?= e($k['label']) ?></strong><?php if (!(int) $k['active']): ?> <span class="pill">mati</span><?php elseif ($left < 1): ?> <span class="pill">habis</span><?php endif; ?><?php if ($k['note']): ?><br><span class="muted" style="font-size:13px"><?= e($k['note']) ?></span><?php endif; ?><br><span class="muted" style="font-size:12px">dibuat <?= e($k['created_at']) ?></span></td>
        <td class="fname"><input class="sel" style="width:100%;font-size:13px" readonly value="<?= e($url) ?>" onfocus="this.select()" aria-label="Link KOL <?= e($k['label']) ?>"><button class="btn ghost" type="button" style="margin-top:6px;padding:5px 12px;font-size:13px" onclick="var i=this.previousElementSibling;navigator.clipboard?navigator.clipboard.writeText(i.value).then(()=>{this.textContent='Tersalin'}):(i.select(),document.execCommand('copy'),this.textContent='Tersalin')">Salin link</button></td>
        <td style="white-space:nowrap"><?= (int) $k['used'] ?> / <?= (int) $k['max_albums'] ?></td>
        <td class="hide-s"><?php foreach ($byCode[$k['code']] ?? [] as $no): ?><a href="/imazine/admin/pesanan/<?= e($no) ?>"><?= e($no) ?></a><br><?php endforeach; ?></td>
        <td><form method="post" action="/imazine/admin/kol" style="margin:0"><input type="hidden" name="id" value="<?= (int) $k['id'] ?>"><?php if ((int) $k['active']): ?><button class="btn danger" type="submit" name="aksi" value="matikan" onclick="return confirm('Matikan link untuk <?= e(addslashes($k['label'])) ?>? Album yang sudah terkirim tetap ada.')">Matikan</button><?php else: ?><button class="btn ghost" type="submit" name="aksi" value="nyalakan">Nyalakan</button><?php endif; ?></form></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table>
    <?php endif;
    imzAdminFoot();
    exit;
}

// ---- album internal tim (10 Des 2026): situs pembuat album yang sama, tanpa pesanan dan pembayaran; di akhir tim mengunduh PDF ----
if ($path === '/imazine/admin/buat' || $path === '/imazine/admin/buat/') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/imazine-internal.html');
    exit;
}

// ---- unduh .zip (PDF isi, PDF sampul, label pengiriman PNG): halaman album yang sama, dalam mode unduh (src/album-pack.js) ----
if ($path === '/imazine/admin/unduh') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/imazine-album.html');
    exit;
}

// ---- slip kemasan (cetak): dimasukkan ke dalam paket. Alamat dan resi ada di label Mayar di luar paket. ----
function imzSlipHtml(array $o): string {
    ob_start(); ?>
    <section class="slip">
      <div class="slip-top"><strong>Imazine</strong><span><?= e($o['order_no']) ?></span></div>
      <p class="slip-k">Untuk</p>
      <p class="slip-n"><?= e($o['name']) ?></p>
      <p class="slip-c"><?= e($o['whatsapp']) ?><br><?= e($o['email']) ?></p>
      <?php $sship = imzOrderShipping($o['order_no']); if (!$sship && imzOrderKol($o) && (string) $o['address'] !== ''): ?>
      <p class="slip-k">Kirim ke (KOL, kirim manual)</p>
      <p class="slip-f"><?= nl2br(e((string) $o['address'])) ?></p>
      <?php endif; if ($sship): ?>
      <p class="slip-k">Kirim ke</p>
      <p class="slip-f"><strong><?= e($sship['name']) ?></strong><?= $sship['phone'] !== '' ? ' &middot; ' . e($sship['phone']) : '' ?><br><?= e($sship['address']) ?><br><?= e($sship['courier']) ?> <?= e($sship['service']) ?></p>
      <?php endif; ?>
      <p class="slip-k">Isi paket</p>
      <p class="slip-f">Album foto cetak A4, 20 lembar (40 halaman bolak-balik), Art Carton 190 gsm, soft cover, jilid binding &times; <?= (int) $o['qty'] ?><br>Sampul: <?= e((string) $o['cover_name']) ?></p>
      <?php if ($o['note']): ?><p class="slip-k">Catatan pembeli</p><p class="slip-f"><?= e($o['note']) ?></p><?php endif; ?>
      <p class="slip-w">Sebelum paket ditutup, pastikan nama dan alamat di label JNE (dari Mayar) sama dengan di atas.</p>
    </section><?php
    return (string) ob_get_clean();
}
function imzSlipPage(array $orders, string $title): void {
    header('Content-Type: text/html; charset=utf-8'); ?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title><?= e($title) ?></title>
<link rel="icon" type="image/png" sizes="64x64" href="/public/images/tis-icon-64.png"><link rel="apple-touch-icon" href="/public/images/tis-icon-180.png">
<style>
  body { margin:0; font:14px/1.4 -apple-system,"Segoe UI",Roboto,sans-serif; color:#000; background:#eee; }
  .bar { padding:12px 16px; background:#fff; border-bottom:1px solid #ccc; display:flex; gap:12px; align-items:center; }
  .bar a { color:#000; } .bar button { padding:10px 16px; font-size:15px; }
  .slip { width:105mm; max-width:calc(100% - 24px); min-height:100mm; box-sizing:border-box; margin:12px auto; padding:8mm; background:#fff; border:1px solid #999; page-break-after:always; break-after:page; }
  .slip-top { display:flex; justify-content:space-between; align-items:baseline; border-bottom:2px solid #000; padding-bottom:4mm; margin-bottom:4mm; font-size:22px; }
  .slip-top span { font:700 20px monospace; }
  .slip-k { margin:4mm 0 1mm; font-size:11px; letter-spacing:.1em; text-transform:uppercase; color:#444; }
  .slip-n { margin:0; font-size:22px; font-weight:700; } .slip-c, .slip-f { margin:0; font-size:15px; } .slip-w { margin:8mm 0 0; font-size:12px; border:1px dashed #666; padding:3mm; }
  @media print { body { background:#fff; } .bar { display:none; } .slip { margin:0; border:0; width:auto; max-width:none; min-height:0; } @page { size:A6; margin:6mm; } }
</style></head><body>
<div class="bar"><button onclick="window.print()">Cetak (<?= count($orders) ?> slip)</button><a href="/imazine/admin">&larr; Kembali</a></div>
<?php foreach ($orders as $o) echo imzSlipHtml($o); if (!$orders) echo '<p style="padding:24px">Tidak ada pesanan untuk dicetak.</p>'; ?>
</body></html><?php
}
if ($path === '/imazine/admin/slip') {
    $rows = imzDb()->query("SELECT * FROM imazine_orders WHERE status = 'lunas' AND shipped_at IS NULL ORDER BY id")->fetchAll();
    imzSlipPage($rows, 'Slip belum dikemas');
    exit;
}

// ---- detail & unduhan ----
if (preg_match('#^/imazine/admin/pesanan/(IMZ-[A-Z0-9]{6})(?:/(data\.json|foto\.zip|slip|album|edit|simpan|simpan-sampul|sampul(?:/foto)?|(?:foto|cetak)/(\d{1,3})))?$#', $path, $m)) {
    $o = imzOrder($m[1]);
    if (!$o) { http_response_code(404); imzAdminHead('Tidak ditemukan'); echo '<p>Pesanan tidak ditemukan. <a href="/imazine/admin">Kembali</a></p>'; imzAdminFoot(); exit; }
    $what = $m[2] ?? '';
    $photos = imzPhotos($o['order_no']);

    if ($what === 'data.json') {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $o['order_no'] . '.json"');
        $data = json_decode($o['order_json'], true) ?: [];
        $data['status'] = $o['status'];
        $data['paidAt'] = $o['paid_at'];
        $data['recipient'] = imzRecipient($o);   // untuk file data penerima di zip unduhan
        $data['photoFiles'] = array_map(fn($p) => ['idx' => (int) $p['idx'], 'originalName' => $p['original_name'], 'file' => $p['stored_name'], 'mime' => $p['mime'], 'bytes' => (int) $p['bytes']], $photos);
        echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if ($what === 'slip') { imzSlipPage([$o], 'Slip ' . $o['order_no']); exit; }
    if ($what === 'album') {
        // Halaman statis (hasil imazine-handover/site/build.py); data dan foto diambil lewat rute admin ini.
        header('Content-Type: text/html; charset=utf-8');
        readfile(__DIR__ . '/imazine-album.html');
        exit;
    }
    // ---- edit album pesanan (23 Nov 2026): halaman pembeli yang sama, dibuka dalam mode admin (src/admin-edit.js) ----
    if ($what === 'edit') {
        header('Content-Type: text/html; charset=utf-8');
        readfile(__DIR__ . '/../public/imazine/index.html');
        exit;
    }
    if ($what === 'simpan' || $what === 'simpan-sampul') {
        header('Content-Type: application/json; charset=utf-8');
        if ($method !== 'POST') { http_response_code(405); exit(json_encode(['error' => 'Pakai POST'])); }
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) { http_response_code(403); exit(json_encode(['error' => 'Asal permintaan tidak dikenal'])); }
        $dir = imzDataDir('orders/' . $o['order_no']);
        if ($what === 'simpan') {
            $raw = file_get_contents('php://input', false, null, 0, 4 * 1048576);
            $in = json_decode((string) $raw, true);
            $old = json_decode($o['order_json'], true) ?: [];
            if (!is_array($in) || !is_array($in['pages'] ?? null) || count($in['pages']) !== count($old['pages'] ?? []) || count($in['pages']) < 1) { http_response_code(422); exit(json_encode(['error' => 'Data album tidak lengkap'])); }
            if (!is_string($in['template'] ?? null) || !preg_match('/^[a-z0-9-]{3,60}$/', $in['template']) || !is_string($in['cover'] ?? null) || !preg_match('/^[a-z0-9-]{2,60}$/', $in['cover'])) { http_response_code(422); exit(json_encode(['error' => 'Layout atau sampul tidak dikenal'])); }
            $nPhotos = count($old['photos'] ?? []);
            foreach ($in['pages'] as $pg) foreach (($pg['slots'] ?? []) as $sl) {
                if (($sl['photo'] ?? null) !== null && (!is_int($sl['photo']) || $sl['photo'] < 0 || $sl['photo'] >= $nPhotos)) { http_response_code(422); exit(json_encode(['error' => 'Ada foto yang tidak ada di pesanan ini'])); }
            }
            // versi pertama dari pembeli disimpan sekali, tidak pernah ditimpa
            if (!is_file($dir . '/order-asli.json')) file_put_contents($dir . '/order-asli.json', $o['order_json']);
            $new = $old;
            foreach (['template', 'cover', 'pages'] as $k) $new[$k] = $in[$k];
            $new['coverName'] = mb_substr((string) ($in['coverName'] ?? $old['coverName'] ?? ''), 0, 80);
            if (is_array($in['magCover'] ?? null)) $new['magCover'] = $in['magCover']; else unset($new['magCover']);
            $new['editedAt'] = date('c');
            $new['editCount'] = (int) ($old['editCount'] ?? 0) + 1;
            imzDb()->prepare('UPDATE imazine_orders SET order_json = ?, cover_name = ? WHERE order_no = ?')
                ->execute([json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $new['coverName'], $o['order_no']]);
            imzLog('admin.log', "album $o[order_no] diedit admin (ke-{$new['editCount']})");
            exit(json_encode(['ok' => true, 'editCount' => $new['editCount']]));
        }
        // simpan-sampul: render sampul majalah baru (JPEG Full HD dari browser admin)
        $tmp = $dir . '/cover/render.tmp-' . bin2hex(random_bytes(3));
        if (!is_dir($dir . '/cover')) mkdir($dir . '/cover', 0755, true);
        $in = fopen('php://input', 'rb'); $outF = fopen($tmp, 'wb'); $bytes = stream_copy_to_stream($in, $outF, 20 * 1048576 + 1); fclose($in); fclose($outF);
        $head = (string) file_get_contents($tmp, false, null, 0, 3);
        if ($bytes < 1000 || $bytes > 20 * 1048576 || $head !== "\xFF\xD8\xFF" || !@getimagesize($tmp)) { @unlink($tmp); http_response_code(415); exit(json_encode(['error' => 'Sampul harus JPEG (maks 20 MB)'])); }
        $cur = $dir . '/cover/render.jpg';
        if (is_file($cur) && !is_file($dir . '/cover/render-asli.jpg')) copy($cur, $dir . '/cover/render-asli.jpg');
        rename($tmp, $cur);
        exit(json_encode(['ok' => true]));
    }
    if ($what === 'sampul' || $what === 'sampul/foto') {
        $f = imzCoverFile($o['order_no'], $what === 'sampul' ? 'render' : 'photo');
        if (!$f) { http_response_code(404); exit('Sampul tidak ada'); }
        header('Content-Type: ' . $f[1]);
        header('Content-Length: ' . filesize($f[0]));
        header('X-Content-Type-Options: nosniff');
        if (isset($_GET['unduh'])) header('Content-Disposition: attachment; filename="' . $o['order_no'] . ($what === 'sampul' ? '-sampul-majalah.jpg' : '-sampul-foto-asli.' . $f[2]) . '"');
        readfile($f[0]);
        exit;
    }
    if (str_starts_with($what, 'cetak/')) {
        foreach ($photos as $p) {
            if ((int) $p['idx'] !== (int) $m[3]) continue;
            $file = imzPrintPhoto($o['order_no'], $p);
            // Tanpa Imagick/GD (atau HEIC tanpa Imagick): kirim foto asli; halaman album memberi peringatan kalau rasionya beda.
            [$fp, $mime] = $file ?: [imzPhotoPath($o['order_no'], $p['stored_name']), $p['mime']];
            header('Cache-Control: private, max-age=86400');
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . filesize($fp));
            header('X-Content-Type-Options: nosniff');
            readfile($fp);
            exit;
        }
        http_response_code(404); exit('Foto tidak ada');
    }
    if (str_starts_with($what, 'foto/')) {
        foreach ($photos as $p) {
            if ((int) $p['idx'] === (int) $m[3]) {
                header('Content-Type: ' . $p['mime']);
                header('Content-Length: ' . (int) $p['bytes']);
                header('X-Content-Type-Options: nosniff');
                readfile(imzPhotoPath($o['order_no'], $p['stored_name']));
                exit;
            }
        }
        http_response_code(404); exit('Foto tidak ada');
    }
    if ($what === 'foto.zip') {
        @set_time_limit(0);   // ratusan foto asli bisa memakan waktu lebih dari batas bawaan
        ignore_user_abort(false);
        $zipPath = tempnam(sys_get_temp_dir(), 'imz');
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::OVERWRITE);
        foreach ($photos as $p) {
            $nm = sprintf('%03d-%s', (int) $p['idx'] + 1, preg_replace('/[^\w.\-]+/u', '_', (string) ($p['original_name'] ?: $p['stored_name'])));
            $zip->addFile(imzPhotoPath($o['order_no'], $p['stored_name']), $nm);
            $zip->setCompressionName($nm, ZipArchive::CM_STORE);   // foto sudah terkompresi
        }
        $zip->close();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $o['order_no'] . '-foto.zip"');
        header('Content-Length: ' . filesize($zipPath));
        readfile($zipPath);
        @unlink($zipPath);
        exit;
    }

    imzAdminHead('Pesanan ' . $o['order_no']);
    $json = json_decode($o['order_json'], true) ?: [];
    ?>
    <div class="top"><div><a href="/imazine/admin">&larr; Semua pesanan</a><h1><?= e($o['order_no']) ?> <span class="pill <?= e($o['status']) ?>"><?= e($o['status']) ?></span><?php if (!empty($json['test'])): ?> <span class="pill uji">UJI</span><?php endif; ?><?php if (is_array($json['kol'] ?? null)): ?> <span class="pill kol">KOL</span><?php endif; ?></h1></div></div>
    <?php if (!empty($json['test'])): ?><div class="card" style="border-color:#d97706;background:rgba(217,119,6,.16);color:inherit;margin-bottom:12px"><strong>Pesanan uji.</strong> Album ini memakai foto contoh, jangan dicetak atau dikirim.</div><?php endif; ?>
    <div class="card"><dl>
      <dt>Pembeli</dt><dd><?= $o['name'] !== '' ? e($o['name']) : '<span class="muted">belum ada (diambil dari Mayar setelah bayar)</span>' ?></dd>
      <dt>WhatsApp</dt><dd><?= $o['whatsapp'] !== '' ? '<a href="https://wa.me/' . e(ltrim(preg_replace('/^0/', '62', $o['whatsapp']), '+')) . '">' . e($o['whatsapp']) . '</a>' : '<span class="muted">belum ada</span>' ?></dd>
      <dt>Email</dt><dd><?= e($o['email']) ?></dd>
      <?php $ship = imzOrderShipping($o['order_no']); ?>
      <dt>Alamat kirim</dt><dd><?php if ($ship): ?>
        <strong><?= e($ship['name']) ?></strong><?= $ship['phone'] !== '' ? ' &middot; ' . e($ship['phone']) : '' ?><br>
        <?= e($ship['address']) ?><?= $ship['postcode'] !== '' && strpos($ship['address'], $ship['postcode']) === false ? ' ' . e($ship['postcode']) : '' ?><br>
        <span class="muted"><?= e($ship['courier'] ?: 'Kurir') ?><?= $ship['service'] !== '' ? ' ' . e($ship['service']) : '' ?> &middot; ongkir <?= e(imzRupiah($ship['ongkir'])) ?><?= $ship['insurance'] ? ' + asuransi ' . e(imzRupiah($ship['insurance'])) : '' ?> &middot; dari Mayar<?= $ship['confirmed'] ? '' : ', pembayaran belum dicocokkan' ?>. Label, pickup, dan resi di dashboard Mayar (menu Order).</span>
      <?php elseif (is_array($json['kol'] ?? null) && (string) $o['address'] !== ''): ?>
        <?= nl2br(e((string) $o['address'])) ?><br><span class="muted">Dari form KOL. Tidak lewat Mayar, jadi kirim manual (buat label dan resi sendiri).</span>
      <?php else: ?><span class="muted">Belum ada. Muncul otomatis setelah pembeli membayar di Mayar (label, pickup, dan resi di dashboard Mayar, menu Order).</span><?php endif; ?></dd>
      <?php if (is_array($json['kol'] ?? null)): ?><dt>KOL</dt><dd><strong><?= e((string) $json['kol']['label']) ?></strong> &middot; album gratis lewat <a href="/imazine/admin/kol">link KOL</a>, tidak memakai kuota Open PO</dd><?php endif; ?>
      <dt>Catatan</dt><dd><?= $o['note'] !== '' && $o['note'] !== null ? nl2br(e($o['note'])) : '<span class="muted">-</span>' ?></dd>
      <dt>Sampul / gaya</dt><dd><?= e((string) $o['cover_name']) ?> &middot; <?= e((string) ($json['template'] ?? '-')) ?></dd>
      <dt>Jumlah</dt><dd><?= (int) $o['qty'] ?> album &times; <?= e(imzRupiah((int) $o['unit_price'])) ?> = <strong><?= e(imzRupiah((int) $o['total'])) ?></strong> <span class="muted">(belum termasuk ongkir JNE)</span><?php if ($ship && $ship['qty'] > 0 && $ship['qty'] !== (int) $o['qty']): ?><br><strong style="color:#b91c1c">Di Mayar dibayar <?= (int) $ship['qty'] ?> album.</strong> <span class="muted">Jumlahnya beda dengan pesanan: cetak sesuai pesanan, lalu cek pembayarannya.</span><?php endif; ?></dd>
      <dt>Dibuat</dt><dd><?= e($o['created_at']) ?></dd>
      <dt>Dibayar</dt><dd><?= $o['paid_method'] === 'kol' ? 'Gratis (KOL), terkirim ' . e((string) $o['paid_at']) : ($o['paid_at'] ? e($o['paid_at']) . ' (' . e(imzRupiah((int) $o['paid_amount'])) . ' termasuk ongkir, cocok via ' . e((string) $o['paid_method']) . ')' : '<span class="muted">belum</span>') ?></dd>
    </dl></div>

    <?php
    $pays = imzDb()->prepare("SELECT * FROM imazine_payments WHERE order_no = ? AND status = 'cocok' ORDER BY id");
    $pays->execute([$o['order_no']]);
    foreach ($pays->fetchAll() as $pay):
        $okName = $o['name'] === '' || imzNameSimilar((string) $pay['customer_name'], $o['name']);
        $okMail = strtolower(trim((string) $pay['customer_email'])) === strtolower(trim($o['email']));
        $okHp = imzPhoneKey($pay['customer_mobile']) !== '' && imzPhoneKey($pay['customer_mobile']) === imzPhoneKey($o['whatsapp']);
        $bad = !$okName || (!$okMail && !$okHp);
    ?>
    <h2>Pembayar di Mayar</h2>
    <div class="card" style="<?= $bad ? 'border-color:#ff8b7a' : '' ?>">
      <dl>
        <dt>Nama</dt><dd><?= e((string) $pay['customer_name']) ?> <?= $okName ? '<span style="color:var(--ok)">&#10003; sama</span>' : '<span class="err">&#9888; beda dari "' . e($o['name']) . '"</span>' ?></dd>
        <dt>Email</dt><dd><?= e((string) $pay['customer_email']) ?> <?= $okMail ? '<span style="color:var(--ok)">&#10003; sama</span>' : '<span class="err">&#9888; beda</span>' ?></dd>
        <dt>HP</dt><dd><?= e((string) $pay['customer_mobile']) ?> <?= $okHp ? '<span style="color:var(--ok)">&#10003; sama</span>' : '<span class="err">&#9888; beda</span>' ?></dd>
        <dt>Nominal</dt><dd><?= e(imzRupiah((int) $pay['amount'])) ?> (termasuk ongkir) &middot; <?= e($pay['created_at']) ?> &middot; cocok via <?= e((string) $pay['match_method']) ?></dd>
      </dl>
      <?php if ($bad): ?><p class="err" style="margin:10px 0 0">Data pembayar tidak sepenuhnya sama dengan pesanan. Pastikan ini orang yang sama sebelum paket dikirim.</p><?php endif; ?>
    </div>
    <?php endforeach; ?>

    <?php if ($o['status'] === 'lunas'): $ss = imzShipStatus($o); ?>
    <h2>Pengiriman</h2>
    <form class="acts" method="post" action="/imazine/admin/pesanan/<?= e($o['order_no']) ?>/pengiriman">
      <label class="sr" for="ship-st">Status pengiriman</label>
      <select id="ship-st" name="status" class="sel">
        <?php foreach (IMZ_SHIP as $k => $lbl): ?><option value="<?= e($k) ?>"<?= $k === $ss ? ' selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?>
      </select>
      <button class="btn" type="submit">Simpan status</button>
      <span class="muted"><?= $o['shipped_at'] ? 'Dikemas ' . e(date('d M Y H:i', (int) $o['shipped_at'])) . '. ' : '' ?><?= !empty($o['ship_updated_at']) ? 'Diubah ' . e(date('d M Y H:i', (int) $o['ship_updated_at'])) . '. ' : '' ?>Label JNE, pickup, dan resi diurus di dashboard Mayar (menu Order).</span>
    </form>
    <?php endif; ?>
    <?php if (is_array($json['magCover'] ?? null)): $mc = $json['magCover']; $cr = imzCoverFile($o['order_no'], 'render'); $cp = imzCoverFile($o['order_no'], 'photo'); ?>
    <h2>Sampul majalah</h2>
    <div class="card" style="margin-bottom:12px">
      <p style="margin:0 0 10px"><strong>Gaya <?= e((string) ($mc['style'] ?? '')) ?></strong> &middot; <?= (int) ($mc['render']['width'] ?? 0) ?>&times;<?= (int) ($mc['render']['height'] ?? 0) ?> px<br><span class="muted">Foto asli pembeli: <?= e((string) ($mc['photoName'] ?? '')) ?> (<?= (int) ($mc['original']['width'] ?? 0) ?>&times;<?= (int) ($mc['original']['height'] ?? 0) ?> px). Render Full HD dibuat di browser pembeli dari foto yang dinaikkan skalanya, bukan AI.</span></p>
      <?php if ($cr): ?>
        <a href="/imazine/admin/pesanan/<?= e($o['order_no']) ?>/sampul" target="_blank"><img src="/imazine/admin/pesanan/<?= e($o['order_no']) ?>/sampul" alt="Sampul majalah" style="max-width:220px;border:1px solid #ccc;display:block"></a>
        <?php if (imzImageBlank($cr[0])): ?><p style="margin:10px 0 0"><strong style="color:#b91c1c">Sampul ini polos (hitam): browser pembeli gagal menggambarnya.</strong> <span class="muted">Robot PDF melewati pesanan ini, dan foto asli tetap disimpan walau PDF dibuat lewat tombol. Sampulnya perlu dibuat ulang dari foto asli pembeli sebelum dicetak.</span></p><?php endif; ?>
      <?php else: ?><span class="muted">Belum terunggah.</span><?php endif; ?>
    </div>
    <?php endif; ?>
    <h2>Berkas</h2>
    <?php $allIn = count($photos) >= (int) $o['photo_count']; ?>
    <div class="card" style="margin-bottom:12px">
      <?php if (!empty($json['editedAt'])): ?><p class="muted" style="margin:0 0 8px">Sudah diedit tim <?= (int) ($json['editCount'] ?? 1) ?>&times;, terakhir <?= e(date('d M Y H:i', strtotime((string) $json['editedAt']))) ?>. Versi asli pembeli tersimpan di server (order-asli.json).</p><?php endif; ?>
      <p style="margin:0 0 10px"><strong>Album jadi (.zip)</strong><br><span class="muted">Isi zip, tiga file terpisah: <b>isi album</b> (PDF A4, 40 halaman persis seperti yang disusun pembeli, tanpa sampul), <b>file cetak sampul</b> (PDF 431 &times; 303 mm: belakang + punggung + depan, bleed 3 mm) dan <b>label pengiriman</b> (gambar PNG ukuran A6: nomor pesanan besar untuk dicocokkan dengan label JNE, nama, HP, alamat). Semua 300 dpi. Dibuat di browser ini, jadi pakai Chrome atau Edge di komputer.</span></p>
      <?php if ($allIn): ?>
        <a class="btn" href="/imazine/admin/unduh?no=<?= e($o['order_no']) ?>" target="_blank">Unduh album (.zip)</a>
        <a class="btn ghost" href="/imazine/admin/pesanan/<?= e($o['order_no']) ?>/album" target="_blank">Lihat album</a>
        <a class="btn ghost" href="/imazine/admin/pesanan/<?= e($o['order_no']) ?>/edit">Edit album</a>
      <?php else: ?>
        <span class="muted">Belum bisa: baru <?= count($photos) ?> dari <?= (int) $o['photo_count'] ?> foto terunggah.</span>
      <?php endif; ?>
    </div>
    <p class="acts">
      <a class="btn ghost" href="/imazine/admin/pesanan/<?= e($o['order_no']) ?>/data.json">Unduh data pesanan (.json)</a>
      <a class="btn ghost" href="/imazine/admin/pesanan/<?= e($o['order_no']) ?>/slip" target="_blank">Cetak slip kemasan</a>
      <?php if ($photos): ?><a class="btn ghost" href="/imazine/admin/pesanan/<?= e($o['order_no']) ?>/foto.zip">Unduh semua foto asli (.zip)</a><?php endif; ?>
    </p>
    <h2>Foto asli (<?= count($photos) ?> dari <?= (int) $o['photo_count'] ?>)</h2>
    <?php if ($photos): ?>
      <div class="previews">
        <?php foreach (array_slice($photos, 0, 8) as $p): ?>
          <a href="/imazine/admin/pesanan/<?= e($o['order_no']) ?>/foto/<?= (int) $p['idx'] ?>"><img loading="lazy" alt="Foto <?= (int) $p['idx'] + 1 ?>" src="/imazine/admin/pesanan/<?= e($o['order_no']) ?>/foto/<?= (int) $p['idx'] ?>"></a>
        <?php endforeach; ?>
      </div>
      <table style="margin-top:14px"><thead><tr><th>#</th><th>Nama file</th><th class="hide-s">Jenis</th><th>Ukuran</th></tr></thead><tbody>
        <?php foreach ($photos as $p): ?>
          <tr><td><?= (int) $p['idx'] + 1 ?></td><td class="fname"><a href="/imazine/admin/pesanan/<?= e($o['order_no']) ?>/foto/<?= (int) $p['idx'] ?>"><?= e((string) ($p['original_name'] ?: $p['stored_name'])) ?></a></td><td class="hide-s"><?= e($p['mime']) ?></td><td style="white-space:nowrap"><?= e(number_format($p['bytes'] / 1048576, 2, ',', '.')) ?> MB</td></tr>
        <?php endforeach; ?>
      </tbody></table>
    <?php else: ?><p class="muted">Belum ada foto yang terunggah.</p><?php endif; ?>
    <?php
    imzAdminFoot();
    exit;
}

// ---- daftar ----
imzPurgeStale();
$filter = $_GET['status'] ?? '';
$allowed = ['draf', 'menunggu_bayar', 'lunas', 'perlu_dikemas'];
$sql = 'SELECT order_no, status, name, email, cover_name, qty, total, photo_count, created_at, paid_at, paid_method, shipped_at, ship_status, (order_json LIKE \'%"test":true%\') AS is_test FROM imazine_orders';
$args = [];
if ($filter === 'perlu_dikemas') { $sql .= " WHERE status = 'lunas' AND shipped_at IS NULL"; }
elseif (in_array($filter, $allowed, true)) { $sql .= ' WHERE status = ?'; $args[] = $filter; }
$st = imzDb()->prepare($sql . ' ORDER BY id DESC LIMIT 300');
$st->execute($args);
$rows = $st->fetchAll();

imzAdminHead('Pesanan Imazine');
?>
<div class="top"><div><h1>Pesanan Imazine</h1><span class="muted"><?= count($rows) ?> pesanan</span></div>
  <div class="top-acts"><a class="btn" href="/imazine/admin/slip" target="_blank">Cetak slip belum dikemas</a><a class="btn ghost" href="/imazine/admin/buat">Buat album internal</a><a class="btn ghost" href="/imazine/admin/kol">Link KOL</a><form method="post" action="/imazine/admin/keluar"><button class="btn ghost" type="submit">Keluar</button></form></div></div>
<?php $bt = imzBatch(); $pct = $bt['quota'] > 0 ? min(100, round($bt['taken'] * 100 / $bt['quota'])) : 100; ?>
<section class="card batch" aria-labelledby="batch-h">
  <div class="batch-top">
    <div><h2 id="batch-h">Open PO &middot; Batch <?= (int) $bt['num'] ?> <span class="pill <?= $bt['open'] ? 'lunas' : 'draf' ?>"><?= $bt['open'] ? 'Dibuka' : ($bt['manualOpen'] ? 'Penuh' : 'Ditutup') ?></span></h2>
      <p class="muted" style="margin:4px 0 0"><strong><?= (int) $bt['taken'] ?> dari <?= (int) $bt['quota'] ?> album</strong> terisi (<?= (int) $bt['paid'] ?> lunas<?= $bt['hold'] ? ', ' . (int) $bt['hold'] . ' sedang membayar' : '' ?>) &middot; sisa <?= (int) $bt['left'] ?><?= $bt['since'] ? ' &middot; sejak ' . e(date('d M Y H:i', $bt['since'])) : '' ?></p></div>
  </div>
  <div class="meter" role="img" aria-label="<?= (int) $pct ?>% kuota terisi"><span style="width:<?= (int) $pct ?>%"></span></div>
  <div class="acts batch-acts">
    <form method="post" action="/imazine/admin/batch"><input type="hidden" name="aksi" value="kuota"><label class="sr" for="b-kuota">Kuota album per batch</label><input id="b-kuota" class="num" name="kuota" type="number" min="0" max="10000" inputmode="numeric" value="<?= (int) $bt['quota'] ?>"> <button class="btn ghost" type="submit">Simpan kuota</button></form>
    <form method="post" action="/imazine/admin/batch"><?php if ($bt['manualOpen']): ?><button class="btn ghost" type="submit" name="aksi" value="tutup">Tutup penjualan</button><?php else: ?><button class="btn" type="submit" name="aksi" value="buka">Buka penjualan</button><?php endif; ?></form>
    <form method="post" action="/imazine/admin/batch" onsubmit="return confirm('Mulai Batch <?= (int) $bt['num'] + 1 ?>? Hitungan kuota mulai dari nol lagi. Pesanan batch <?= (int) $bt['num'] ?> tetap ada di daftar.')"><button class="btn ghost" type="submit" name="aksi" value="baru">Mulai batch baru</button></form>
  </div>
  <p class="muted" style="margin:8px 0 0;font-size:13px">Yang dihitung: album lunas ditambah album yang sedang dibayar (slotnya ditahan selama batas bayar). Saat kuota habis, tombol pesan di situs tertutup sendiri.</p>
</section>
<?php
$need = imzDb()->query("SELECT * FROM imazine_payments WHERE status = 'perlu_cek' ORDER BY id DESC LIMIT 100")->fetchAll();
if ($need): ?>
<h2>Pembayaran perlu dicek (<?= count($need) ?>)</h2>
<?php foreach ($need as $pay): ?>
  <div class="card" style="margin-bottom:10px">
    <p style="margin:0 0 6px"><strong><?= e($pay['customer_name'] ?: '(tanpa nama)') ?></strong> &middot; <?= e(imzRupiah((int) $pay['amount'])) ?> &middot; <span class="muted"><?= e($pay['created_at']) ?></span></p>
    <p class="muted" style="margin:0 0 10px"><?= e($pay['customer_email']) ?> &middot; <?= e($pay['customer_mobile']) ?><br><?= e((string) $pay['note']) ?></p>
    <?php $pship = imzShipFromRaw($pay['raw']); if ($pship): ?><p style="margin:0 0 10px;font-size:14px">Kirim ke: <strong><?= e($pship['name']) ?></strong> &middot; <?= e($pship['address']) ?> &middot; <?= e($pship['courier']) ?> <?= e($pship['service']) ?></p><?php endif; ?>
    <?php $sg = $pay['order_no'] ? imzOrder($pay['order_no']) : null; if ($sg): ?>
      <p style="margin:0 0 10px;font-size:14px">Dugaan pesanan: <a href="/imazine/admin/pesanan/<?= e($sg['order_no']) ?>"><?= e($sg['order_no']) ?></a> &middot; <strong><?= e($sg['email']) ?></strong> &middot; sampul <?= e((string) $sg['cover_name']) ?> &middot; <?= (int) $sg['photo_count'] ?> foto &middot; dibuat <?= e($sg['created_at']) ?> &middot; <?= e(imzRupiah((int) $sg['total'])) ?></p>
    <?php endif; ?>
    <form class="acts match-form" method="post" action="/imazine/admin/pembayaran/<?= (int) $pay['id'] ?>" style="margin:0">
      <?php if ($sg && $sg['status'] === 'lunas'): /* pesanan sudah lunas (mis. bayar lebih): cukup ditandai sudah dicek */ ?>
      <button class="btn" type="submit" name="aksi" value="abaikan">Sudah dicek</button>
      <?php else: ?>
      <input name="order_no" placeholder="IMZ-XXXXXX" value="<?= e((string) $pay['order_no']) ?>" maxlength="10" autocapitalize="characters" aria-label="Nomor pesanan">
      <button class="btn" type="submit">Cocokkan ke pesanan</button>
      <button class="btn ghost" type="submit" name="aksi" value="abaikan">Abaikan</button>
      <?php endif; ?>
    </form>
  </div>
<?php endforeach; endif; ?>
<nav class="filters" aria-label="Saring status">
<?php foreach (['' => ['Semua', ''], 'lunas' => ['Lunas', 'lunas'], 'perlu_dikemas' => ['Perlu dikemas', 'lunas'], 'menunggu_bayar' => ['Menunggu bayar', 'menunggu_bayar'], 'draf' => ['Draf', '']] as $k => [$lbl, $cls]): ?>
  <a class="pill <?= $cls ?><?= $filter === $k ? ' on' : '' ?>" href="/imazine/admin<?= $k !== '' ? '?status=' . $k : '' ?>"<?= $filter === $k ? ' aria-current="page"' : '' ?>><?= $lbl ?></a>
<?php endforeach; ?>
</nav>
<?php if (isset($_GET['pesan']) && is_string($_GET['pesan'])): ?><p class="card flash" role="status"><?= e(mb_substr($_GET['pesan'], 0, 200)) ?></p><?php endif; ?>
<?php if (!$rows): ?><p class="muted">Belum ada pesanan.</p><?php else: ?>
<form id="bulk" class="bulk" method="post" action="/imazine/admin/massal">
  <input type="hidden" name="kembali" value="<?= e($filter) ?>">
  <span class="bulk-n" id="bulk-n">0 dipilih</span>
  <button class="btn ghost" type="submit" name="aksi" value="unduh" data-need>Unduh (.zip)</button>
  <span class="bulk-st"><label class="sr" for="bulk-status">Tandai status</label>
    <select id="bulk-status" name="status" class="sel"><option value="-">Tandai status&hellip;</option><?php foreach (IMZ_SHIP as $k => $lbl): ?><option value="<?= e($k) ?>"><?= e($lbl) ?></option><?php endforeach; ?></select>
    <button class="btn ghost" type="submit" name="aksi" value="status" data-need>Tandai</button></span>
  <button class="btn danger" type="submit" name="aksi" value="hapus" data-need>Hapus</button>
</form>
<table class="orders"><thead><tr><th class="c-sel"><input type="checkbox" id="sel-all" aria-label="Pilih semua pesanan di daftar ini"></th><th>Nomor</th><th>Status</th><th>Pembeli</th><th class="hide-s">Sampul</th><th class="hide-s">Foto</th><th>Total</th><th>Pengiriman</th><th class="hide-s hide-m">Dibuat</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?>
  <tr>
    <td class="c-sel"><input type="checkbox" name="no[]" value="<?= e($r['order_no']) ?>" form="bulk" aria-label="Pilih <?= e($r['order_no']) ?>"></td>
    <td class="c-no"><a href="/imazine/admin/pesanan/<?= e($r['order_no']) ?>"><?= e($r['order_no']) ?></a></td>
    <td class="c-st"><span class="pill <?= e($r['status']) ?>"><?= e($r['status']) ?></span><?php if ($r['is_test']): ?> <span class="pill uji" title="Memakai foto contoh. Jangan dicetak.">UJI</span><?php endif; ?><?php if ($r['paid_method'] === 'kol'): ?> <span class="pill kol" title="Album KOL, tanpa pembayaran. Kirim manual ke alamat di detail pesanan.">KOL</span><?php endif; ?></td>
    <td class="c-buyer fname"><?= e($r['name'] !== '' ? $r['name'] : $r['email']) ?></td>
    <td class="c-cover hide-s"><?= e((string) $r['cover_name']) ?></td>
    <td class="c-photos hide-s"><?= (int) $r['photo_count'] ?></td>
    <td class="c-total"><?= $r['paid_method'] === 'kol' ? 'Gratis' : e(imzRupiah((int) $r['total'])) ?></td>
    <td class="c-ship"><?php if ($r['status'] === 'lunas'): $ss = imzShipStatus($r); ?><span class="ship ship-<?= e($ss ?: 'belum') ?>"><?= e(IMZ_SHIP[$ss]) ?></span><?php endif; ?></td>
    <td class="c-date hide-s hide-m muted"><?= e($r['created_at']) ?></td>
  </tr>
<?php endforeach; ?>
</tbody></table>
<script>
(function () {
  var form = document.getElementById('bulk'), all = document.getElementById('sel-all'), n = document.getElementById('bulk-n');
  var boxes = [].slice.call(document.querySelectorAll('input[name="no[]"]'));
  function sync() {
    var k = boxes.filter(function (b) { return b.checked; }).length;
    n.textContent = k + ' dipilih'; form.classList.toggle('on', k > 0);
    all.checked = k > 0 && k === boxes.length; all.indeterminate = k > 0 && k < boxes.length;
    [].forEach.call(form.querySelectorAll('[data-need]'), function (b) { b.disabled = !k; });
  }
  all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); sync(); });
  boxes.forEach(function (b) { b.addEventListener('change', sync); });
  form.addEventListener('submit', function (e) {
    var act = e.submitter ? e.submitter.value : '', picked = boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; });
    if (act === 'unduh') { e.preventDefault(); window.open('/imazine/admin/unduh?no=' + picked.join(','), '_blank'); return; }
    if (act === 'status' && document.getElementById('bulk-status').value === '-') { e.preventDefault(); alert('Pilih status dulu.'); return; }
    if (act === 'hapus' && !confirm('Hapus ' + picked.length + ' pesanan beserta semua fotonya?\n\n' + picked.join(', ') + '\n\nTidak bisa dibatalkan.')) e.preventDefault();
  });
  sync();
})();
</script>
<?php endif; imzAdminFoot();
