<?php
/**
 * Imazine - pesanan album, penyimpanan foto asli, pencocokan pembayaran Mayar.
 *
 * Pembayaran, alamat, ongkir JNE, label, pickup, dan resi memakai PRODUK FISIK Mayar yang dibuat sekali
 * di dashboard (link yang sama untuk semua pembeli). Server ini mencatat pesanan + foto, lalu mencocokkan webhook
 * "payment.received" ke pesanan lewat nama, email, dan nomor HP pembeli. Yang tidak yakin tidak dilunasi otomatis:
 * masuk antrean "perlu dicek" di admin.
 *
 * Rahasia dibaca dari storage/imazine-secret.php (di-gitignore, diblokir .htaccess).
 * Contoh isinya: includes/imazine-secret.example.php
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/functions.php';

$__imzSecret = __DIR__ . '/../storage/imazine-secret.php';
if (is_file($__imzSecret)) require_once $__imzSecret;
unset($__imzSecret);

foreach ([
    'IMAZINE_PRICE'            => 250000,            // harga bayar per album (Rp); harus sama dengan harga produk di Mayar. Harga launching sejak 27 Nov 2026
    'IMAZINE_PRICE_NORMAL'     => 350000,            // harga normal yang ditampilkan dicoret di web; 0 atau <= IMAZINE_PRICE = tanpa harga coret
    'IMAZINE_MAX_QTY'          => 1,                 // album per pesanan. 9 Des 2026 (permintaan user): dikunci 1; link Mayar ikut quantity=1
    'IMAZINE_MIN_PHOTOS'       => 1,                 // minimal foto per album (bisa diubah). 8 Des 2026: 1 foto sudah boleh preview dan pesan; frame kosong diisi ulang dengan foto pembeli
    'IMAZINE_MAX_PHOTOS'       => 240,               // maksimal foto per album (bisa diubah)
    'IMAZINE_MAX_PHOTO_BYTES'  => 40 * 1024 * 1024,  // batas wajar satu file; tidak ada batas total per pesanan
    'IMAZINE_RATE_PER_HOUR'    => 60,                // pesanan baru per alamat IP per jam; 0 = tanpa batas
    'IMAZINE_PAY_MINUTES'      => 120,               // waktu membayar; lewat dari ini pesanan yang belum dibayar dihapus
    'IMAZINE_PAY_GRACE_MIN'    => 10,                // toleransi hapus, supaya pembayaran di menit terakhir tidak kehilangan pesanan
    'IMAZINE_MAYAR_URL'        => '',                // link checkout produk fisik Mayar
    'IMAZINE_MAYAR_PRODUCT_ID' => '',                // opsional: id produk, supaya produk Mayar lain (ebook) diabaikan
    'IMAZINE_BASE_URL'         => '',                // kosong = pakai BASE_URL
    'IMAZINE_NOTIFY_EMAIL'     => '',                // penerima notifikasi pesanan lunas / pembayaran perlu dicek
    'IMAZINE_ADMIN_PASSWORD'   => '',                // kosong = halaman admin mati
    'IMAZINE_WEBHOOK_TOKEN'    => '',                // rahasia di URL webhook
    'IMAZINE_PAYMENT'          => true,              // true = bayar dan kirim lewat Mayar (dinyalakan lagi 25 Nov 2026); false = album langsung masuk ke tim tanpa bayar (paid_method tanpa_bayar)
    'IMAZINE_BATCH_QUOTA'      => 100,               // kuota album per batch Open PO (meeting 28 Nov 2026); angka bawaan, tim mengubahnya di admin
    'IMAZINE_ALLOW_SAMPLES'    => false,             // true = boleh pesan memakai foto contoh (untuk uji; pesanan ditandai UJI di admin). Dimatikan 25 Nov 2026.
] as $k => $v) {
    if (!defined($k)) define($k, $v);
}

function imzBaseUrl(): string {
    return rtrim(IMAZINE_BASE_URL !== '' ? IMAZINE_BASE_URL : BASE_URL, '/');
}

function imzDataDir(string $sub = ''): string {
    $dir = __DIR__ . '/../storage/imazine' . ($sub !== '' ? '/' . trim($sub, '/') : '');
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return $dir;
}

function imzLog(string $file, string $line): void {
    @file_put_contents(imzDataDir() . '/' . $file, '[' . date('c') . '] ' . $line . "\n", FILE_APPEND | LOCK_EX);
}

function imzDb(): PDO {
    static $ready = false;
    $db = getDb();
    if (!$ready) {
        $db->exec("
            CREATE TABLE IF NOT EXISTS imazine_orders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                order_no TEXT UNIQUE NOT NULL,
                token TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'draf',      -- draf | menunggu_bayar | lunas
                name TEXT NOT NULL,
                whatsapp TEXT NOT NULL,
                email TEXT NOT NULL,
                note TEXT,
                address TEXT DEFAULT '',                   -- tidak dipakai (alamat ada di Mayar)
                city TEXT DEFAULT '',
                province TEXT DEFAULT '',
                postal_code TEXT DEFAULT '',
                qty INTEGER NOT NULL,
                unit_price INTEGER NOT NULL,
                shipping INTEGER DEFAULT 0,                -- ongkir JNE (Rp)
                total INTEGER NOT NULL,                    -- harga album x jumlah (ongkir dihitung Mayar)
                photo_count INTEGER NOT NULL,
                cover_name TEXT,
                order_json TEXT NOT NULL,
                mayar_product_id TEXT,                     -- link bayar Mayar milik pesanan ini
                mayar_link TEXT,
                paid_at TEXT,
                paid_amount INTEGER,
                paid_method TEXT,                          -- cara pembayaran dicocokkan ke pesanan
                waybill TEXT,                              -- nomor resi JNE, diisi tim
                shipped_at INTEGER,
                ip_hash TEXT,                              -- untuk pembatasan laju, bukan IP asli
                created_ts INTEGER,                        -- epoch dibuat
                pay_deadline INTEGER,                      -- epoch batas bayar (diisi saat checkout)
                claimed_at INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
            CREATE INDEX IF NOT EXISTS idx_imz_orders_status ON imazine_orders(status);
            CREATE INDEX IF NOT EXISTS idx_imz_orders_email ON imazine_orders(email);

            CREATE TABLE IF NOT EXISTS imazine_photos (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                order_no TEXT NOT NULL,
                idx INTEGER NOT NULL,
                original_name TEXT,
                stored_name TEXT NOT NULL,
                mime TEXT NOT NULL,
                bytes INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')),
                UNIQUE (order_no, idx),
                FOREIGN KEY (order_no) REFERENCES imazine_orders(order_no) ON DELETE CASCADE
            );

            CREATE TABLE IF NOT EXISTS imazine_payments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                payment_key TEXT UNIQUE NOT NULL,          -- id dari Mayar (cegah dobel)
                product_id TEXT,
                customer_name TEXT,
                customer_email TEXT,
                customer_mobile TEXT,
                amount INTEGER NOT NULL,
                raw TEXT NOT NULL,
                status TEXT NOT NULL,                      -- cocok | perlu_cek | duplikat | diabaikan
                order_no TEXT,                             -- pesanan yang cocok, atau dugaan
                match_method TEXT,
                note TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );
            CREATE INDEX IF NOT EXISTS idx_imz_pay_status ON imazine_payments(status);

            -- Link KOL (1 Des 2026): album tanpa pembayaran lewat /imazine/kol/{code}, dibuat tim di admin.
            CREATE TABLE IF NOT EXISTS imazine_kol (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code TEXT UNIQUE NOT NULL,                 -- bagian rahasia di link
                label TEXT NOT NULL,                       -- nama / akun KOL
                max_albums INTEGER NOT NULL DEFAULT 1,     -- berapa album boleh dikirim lewat link ini
                used INTEGER NOT NULL DEFAULT 0,           -- album yang sudah terkirim
                active INTEGER NOT NULL DEFAULT 1,         -- 0 = dimatikan tim
                note TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
            );

            CREATE TABLE IF NOT EXISTS imazine_settings (
                key TEXT PRIMARY KEY,                      -- batch_num | batch_quota | batch_since | sale_open
                value TEXT NOT NULL
            );
        ");
        // Basis data yang dibuat sebelum kolom-kolom ini ada.
        $cols = array_column($db->query('PRAGMA table_info(imazine_orders)')->fetchAll(), 'name');
        foreach ([
            'ip_hash' => 'TEXT', 'created_ts' => 'INTEGER', 'pay_deadline' => 'INTEGER', 'claimed_at' => 'INTEGER',
            'address' => "TEXT DEFAULT ''", 'city' => "TEXT DEFAULT ''", 'province' => "TEXT DEFAULT ''", 'postal_code' => "TEXT DEFAULT ''",
            'shipping' => 'INTEGER DEFAULT 0', 'mayar_product_id' => 'TEXT', 'mayar_link' => 'TEXT', 'waybill' => 'TEXT', 'shipped_at' => 'INTEGER',
            'ship_status' => "TEXT DEFAULT ''", 'ship_updated_at' => 'INTEGER',
        ] as $col => $type) {
            if (!in_array($col, $cols, true)) $db->exec("ALTER TABLE imazine_orders ADD COLUMN $col $type");
        }
        $db->exec('CREATE INDEX IF NOT EXISTS idx_imz_orders_ip ON imazine_orders(ip_hash, created_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_imz_orders_product ON imazine_orders(mayar_product_id)');
        $ready = true;
    }
    return $db;
}

/** Pengaturan yang diubah tim lewat admin (tabel imazine_settings). */
function imzSetting(string $key, string $default = ''): string {
    $st = imzDb()->prepare('SELECT value FROM imazine_settings WHERE key = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? $default : (string) $v;
}
function imzSetSetting(string $key, string $value): void {
    imzDb()->prepare('INSERT OR REPLACE INTO imazine_settings (key, value) VALUES (?, ?)')->execute([$key, $value]);
}

/**
 * Open PO per batch (meeting 28 Nov 2026: kuota 100 album per batch).
 * Yang mengisi kuota: jumlah album (qty) pada pesanan lunas, ditambah pesanan yang sedang menunggu bayar dan belum lewat
 * batas bayarnya (slotnya ditahan selama pembeli membayar). Hanya pesanan yang dibuat sejak batch dimulai; pesanan uji tidak dihitung.
 * Penjualan tertutup bila tim menutupnya di admin, atau otomatis saat kuota habis.
 */
function imzBatch(string $exceptNo = ''): array {
    $quota = max(0, (int) imzSetting('batch_quota', (string) IMAZINE_BATCH_QUOTA));
    $since = (int) imzSetting('batch_since', '0');
    $st = imzDb()->prepare("SELECT
            COALESCE(SUM(CASE WHEN status = 'lunas' THEN qty END), 0),
            COALESCE(SUM(CASE WHEN status = 'menunggu_bayar' THEN qty END), 0)
        FROM imazine_orders
        WHERE COALESCE(created_ts, 0) >= CAST(? AS INTEGER) AND order_no != ? AND order_json NOT LIKE '%\"test\":true%' AND COALESCE(paid_method, '') != 'kol'
          AND (status = 'lunas' OR (status = 'menunggu_bayar' AND COALESCE(pay_deadline, 0) > CAST(? AS INTEGER)))");
    $st->execute([$since, $exceptNo, time()]);
    [$paid, $hold] = array_map('intval', $st->fetch(PDO::FETCH_NUM));
    $manual = imzSetting('sale_open', '1') === '1';
    $left = max(0, $quota - $paid - $hold);
    return ['num' => max(1, (int) imzSetting('batch_num', '1')), 'quota' => $quota, 'since' => $since, 'paid' => $paid, 'hold' => $hold,
            'taken' => $paid + $hold, 'left' => $left, 'manualOpen' => $manual, 'open' => $manual && $left > 0];
}

function imzOrder(string $orderNo): ?array {
    $st = imzDb()->prepare('SELECT * FROM imazine_orders WHERE order_no = ?');
    $st->execute([$orderNo]);
    return $st->fetch() ?: null;
}

function imzNewOrderNo(): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // tanpa I dan O supaya tidak tertukar dengan 1 dan 0
    for ($try = 0; $try < 20; $try++) {
        $s = '';
        for ($i = 0; $i < 6; $i++) $s .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        $no = 'IMZ-' . $s;
        if (!imzOrder($no)) return $no;
    }
    throw new RuntimeException('Gagal membuat nomor pesanan');
}

/**
 * Hapus pesanan yang belum dibayar setelah IMAZINE_PAY_MINUTES (+ toleransi), beserta foto aslinya.
 * Pesanan lunas tidak pernah dihapus. Draf yang belum sempat checkout dihitung dari saat dibuat.
 * Dipanggil saat ada pesanan baru, saat admin dibuka, dan oleh cron (includes/imazine-purge-cron.php).
 * @return int jumlah pesanan yang dihapus
 */
function imzPurgeStale(): int {
    $db = imzDb();
    $span = ((int) IMAZINE_PAY_MINUTES + (int) IMAZINE_PAY_GRACE_MIN) * 60;
    // Pesanan yang pembayarannya masih di antrean "perlu dicek" tidak dihapus: tim masih bisa melunasinya, dan fotonya dibutuhkan.
    $st = $db->prepare("SELECT order_no FROM imazine_orders WHERE ((status = 'draf' AND COALESCE(created_ts, 0) < CAST(? AS INTEGER)) OR (status = 'menunggu_bayar' AND COALESCE(pay_deadline, 0) < CAST(? AS INTEGER)))
        AND order_no NOT IN (SELECT order_no FROM imazine_payments WHERE status = 'perlu_cek' AND order_no IS NOT NULL)");
    // CAST wajib: PDO mengikat angka sebagai teks, dan SQLite menganggap angka selalu lebih kecil dari teks.
    $st->execute([time() - $span, time() - (int) IMAZINE_PAY_GRACE_MIN * 60]);
    $gone = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $no) {
        $dir = imzDataDir('orders/' . $no);
        foreach (['photos', 'cetak', 'cover'] as $sub) {
            foreach (glob($dir . '/' . $sub . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) @unlink($f); }
            @rmdir($dir . '/' . $sub);
        }
        @rmdir($dir);
        $db->prepare('DELETE FROM imazine_orders WHERE order_no = ?')->execute([$no]);
        $gone++;
    }
    return $gone;
}

/** Hapus satu pesanan beserta semua berkasnya (foto asli, foto cetak, sampul, salinan data). Dipakai admin (hapus massal). */
function imzDeleteOrder(string $orderNo): bool {
    if (!preg_match('/^IMZ-[A-Z0-9]{6}$/', $orderNo) || !imzOrder($orderNo)) return false;
    $dir = imzDataDir('orders/' . $orderNo);
    if (is_dir($dir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
        @rmdir($dir);
    }
    $db = imzDb();
    $db->prepare('DELETE FROM imazine_photos WHERE order_no = ?')->execute([$orderNo]);
    $db->prepare('DELETE FROM imazine_orders WHERE order_no = ?')->execute([$orderNo]);
    return true;
}

/* Status pengiriman (28 Nov 2026, permintaan user). Urutan: dikemas -> sudah terkirim (diserahkan ke kurir) -> sedang terkirim
   (dalam perjalanan) -> sudah diterima. shipped_at tetap dipakai sebagai waktu "dikemas" (filter "Perlu dikemas", slip massal). */
const IMZ_SHIP = ['' => 'Belum dikemas', 'dikemas' => 'Dikemas', 'terkirim' => 'Sudah terkirim', 'dalam_pengiriman' => 'Sedang terkirim', 'diterima' => 'Sudah diterima'];
function imzShipStatus(array $o): string {
    $s = (string) ($o['ship_status'] ?? '');
    if ($s !== '' && isset(IMZ_SHIP[$s])) return $s;
    return !empty($o['shipped_at']) ? 'dikemas' : '';   // pesanan lama yang hanya ditandai "dikemas"
}
function imzSetShipStatus(string $orderNo, string $status): bool {
    if (!array_key_exists($status, IMZ_SHIP)) return false;
    $o = imzOrder($orderNo);
    if (!$o || $o['status'] !== 'lunas') return false;   // hanya pesanan lunas yang dikemas dan dikirim
    $shipped = $status === '' ? null : ((int) $o['shipped_at'] ?: time());
    imzDb()->prepare('UPDATE imazine_orders SET ship_status = ?, ship_updated_at = ?, shipped_at = ? WHERE order_no = ?')->execute([$status, time(), $shipped, $orderNo]);
    return true;
}

/** Data penerima untuk file di zip unduhan admin: alamat kirim dari Mayar, kalau belum ada nama/HP dari pesanan. */
function imzRecipient(array $o): array {
    $s = imzOrderShipping($o['order_no']);
    $addr = $s ? $s['address'] : (string) ($o['address'] ?? '');   // pesanan KOL: alamat diisi di form (tanpa Mayar)
    if ($s && $s['postcode'] !== '' && strpos($addr, $s['postcode']) === false) $addr .= ' ' . $s['postcode'];
    return [
        'orderNo' => $o['order_no'],
        'name' => $s && $s['name'] !== '' ? $s['name'] : (string) $o['name'],
        'address' => $addr,
        'phone' => $s && $s['phone'] !== '' ? $s['phone'] : (string) $o['whatsapp'],
        'email' => (string) $o['email'],
        'courier' => $s ? trim($s['courier'] . ' ' . $s['service']) : '',
        'qty' => (int) $o['qty'],
    ];
}

/* ---------- link KOL (1 Des 2026, permintaan user) ----------
   Tim membuat link /imazine/kol/{code} di admin untuk satu KOL. Lewat link itu album dikirim tanpa pembayaran:
   pesanan langsung lunas (paid_method 'kol', Rp0), alamat kirim diisi di form, dan tidak memakai kuota Open PO.
   Satu link boleh dipakai max_albums kali; tim bisa mematikannya kapan saja. */
function imzKolNewCode(): string {
    return rtrim(strtr(base64_encode(random_bytes(18)), '+/', 'AB'), '=');   // 24 huruf/angka
}
/** Link KOL yang masih bisa dipakai (aktif dan belum habis), atau null. */
function imzKol(string $code): ?array {
    if (!preg_match('/^[A-Za-z0-9]{20,40}$/', $code)) return null;
    $st = imzDb()->prepare('SELECT * FROM imazine_kol WHERE code = ?');
    $st->execute([$code]);
    $k = $st->fetch();
    return $k && (int) $k['active'] === 1 && (int) $k['used'] < (int) $k['max_albums'] ? $k : null;
}
/** Pakai satu jatah album dari link KOL. false = link sudah habis atau dimatikan. */
function imzKolUse(string $code): bool {
    $u = imzDb()->prepare('UPDATE imazine_kol SET used = used + 1 WHERE code = ? AND active = 1 AND used < max_albums');
    $u->execute([$code]);
    return $u->rowCount() === 1;
}
/** Data KOL sebuah pesanan (dari order_json), atau null untuk pesanan biasa. */
function imzOrderKol(array $o): ?array {
    $j = json_decode((string) $o['order_json'], true);
    return is_array($j['kol'] ?? null) ? $j['kol'] : null;
}

function imzTokenOk(?array $order, ?string $token): bool {
    return $order && is_string($token) && $token !== '' && hash_equals($order['token'], $token);
}

function imzRupiah(int $n): string {
    return 'Rp' . number_format($n, 0, ',', '.');
}

function imzPhotos(string $orderNo): array {
    $st = imzDb()->prepare('SELECT * FROM imazine_photos WHERE order_no = ? ORDER BY idx');
    $st->execute([$orderNo]);
    return $st->fetchAll();
}

/** Sampul majalah: render Full HD (render.jpg) dan foto asli pembeli (photo.{ext}). Null kalau belum ada. */
function imzCoverFile(string $orderNo, string $kind): ?array {
    $dir = __DIR__ . '/../storage/imazine/orders/' . $orderNo . '/cover';
    foreach ($kind === 'render' ? ['jpg'] : ['jpg', 'png', 'webp', 'heic'] as $ext) {
        $f = $dir . '/' . $kind . '.' . $ext;
        if (is_file($f)) return [$f, ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'heic' => 'image/heic'][$ext], $ext];
    }
    return null;
}

/**
 * Gambar JPEG polos satu warna? Dipakai untuk render sampul majalah: HP dengan memori kanvas terbatas bisa mengirim sampul
 * hitam total tanpa error (IMZ-GR97FH, 9 Des 2026, sampul cetak ikut hitam). Dicek dari salinan 24 x 34 piksel.
 * False kalau tidak bisa dibaca (GD tidak ada, file rusak): pemeriksaan ini tidak boleh menghalangi pesanan.
 */
function imzImageBlank(string $path): bool {
    if (!function_exists('imagecreatefromjpeg') || !is_file($path)) return false;
    $im = @imagecreatefromjpeg($path);
    if (!$im) return false;
    $s = imagecreatetruecolor(24, 34);
    imagecopyresampled($s, $im, 0, 0, 0, 0, 24, 34, imagesx($im), imagesy($im));
    imagedestroy($im);
    $lo = 255; $hi = 0;
    for ($y = 0; $y < 34; $y++) for ($x = 0; $x < 24; $x++) {
        $c = imagecolorat($s, $x, $y);
        $l = ((($c >> 16) & 255) * 77 + (($c >> 8) & 255) * 151 + ($c & 255) * 28) >> 8;
        $lo = min($lo, $l); $hi = max($hi, $l);
    }
    imagedestroy($s);
    return $hi - $lo < 4;
}

/** Pesanan bersampul majalah yang render-nya polos (lihat imzImageBlank). */
function imzCoverBlank(string $orderNo): bool {
    $f = imzCoverFile($orderNo, 'render');
    return $f !== null && imzImageBlank($f[0]);
}

function imzPhotoPath(string $orderNo, string $storedName): string {
    return imzDataDir('orders/' . $orderNo . '/photos') . '/' . $storedName;
}

// ==================== Foto ukuran cetak (untuk album PDF di admin) ====================

/* Link bayar Mayar untuk satu pesanan. Form checkout produk Mayar mengisi kolom dari parameter URL (dicek langsung
 * di form Imazine, 27 Nov 2026): email, name, mobile mengisi kolom pembeli; quantity mengunci jumlah dan menyembunyikan
 * kolom jumlah. Jadi pembeli tidak mengetik email dua kali, dan email di pembayaran sama dengan email pesanan. */
/* Nomor pesanan ditempel di nama pembeli Mayar (28 Nov 2026, permintaan user): Mayar memakai nama ini sebagai Nama Penerima,
   jadi nomor IMZ-XXXXXX ikut tercetak di label JNE. Kolom kustom Mayar tidak bisa diisi lewat link (sudah diuji).
   Nama dipotong supaya total tetap pendek untuk label kurir. */
function imzPayName(array $o): string {
    $n = trim(preg_replace('/\s+/u', ' ', imzStripOrderNo((string) ($o['name'] ?? ''))) ?? '');
    if (mb_strlen($n) > 32) $n = rtrim(mb_substr($n, 0, 32));
    return $n === '' ? $o['order_no'] : $n . ' (' . $o['order_no'] . ')';
}
/** Buang nomor pesanan yang kita tempel di nama Mayar, supaya nama di admin, slip, dan file penerima bersih. */
function imzStripOrderNo(string $s): string {
    return trim(preg_replace('/\s*[(\[]?\s*IMZ-[A-Z0-9]{6}\s*[)\]]?/iu', '', $s) ?? $s);
}
function imzPayUrl(array $o): string {
    $q = ['email' => (string) $o['email'], 'quantity' => max(1, (int) $o['qty']), 'name' => imzPayName($o)];
    if (trim((string) ($o['whatsapp'] ?? '')) !== '') $q['mobile'] = trim((string) $o['whatsapp']);
    return IMAZINE_MAYAR_URL . (strpos(IMAZINE_MAYAR_URL, '?') === false ? '?' : '&') . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
}

const IMZ_PRINT_EDGE = 3500;   // sisi terpanjang; satu halaman A4 penuh di 300 dpi = 3508 px
const IMZ_PRINT_QUALITY = 90;

/** Orientasi EXIF (1-8) dari JPEG, dibaca langsung dari file supaya tidak bergantung pada ekstensi exif. */
function imzJpegOrientation(string $path): int {
    $f = @fopen($path, 'rb');
    if (!$f) return 1;
    $o = 1;
    if (fread($f, 2) === "\xFF\xD8") {
        while (!feof($f)) {
            $m = fread($f, 4);
            if (strlen($m) < 4 || $m[0] !== "\xFF") break;
            $len = unpack('n', substr($m, 2, 2))[1];
            if ($m[1] === "\xE1") {
                $seg = fread($f, max(0, $len - 2));
                if (substr($seg, 0, 6) === "Exif\0\0") {
                    $t = substr($seg, 6);
                    $le = substr($t, 0, 2) === 'II';
                    $u16 = fn($s) => unpack($le ? 'v' : 'n', $s)[1];
                    $u32 = fn($s) => unpack($le ? 'V' : 'N', $s)[1];
                    $ifd = $u32(substr($t, 4, 4));
                    $n = $u16(substr($t, $ifd, 2));
                    for ($i = 0; $i < $n; $i++) {
                        $e = substr($t, $ifd + 2 + $i * 12, 12);
                        if (strlen($e) === 12 && $u16(substr($e, 0, 2)) === 0x0112) { $o = $u16(substr($e, 8, 2)); break; }
                    }
                }
                break;
            }
            if ($m[1] === "\xDA") break;   // data gambar mulai, tidak ada EXIF
            fseek($f, $len - 2, SEEK_CUR);
        }
    }
    fclose($f);
    return ($o >= 1 && $o <= 8) ? $o : 1;
}

/**
 * Path foto ukuran cetak untuk satu foto pesanan: diperkecil ke IMZ_PRINT_EDGE, orientasi EXIF sudah diterapkan
 * (sama seperti yang dilihat pembeli di browser), JPEG. Disimpan di orders/{no}/cetak/ supaya cukup dibuat sekali.
 * Memakai Imagick kalau ada (juga membaca HEIC bila servernya mendukung), lalu GD.
 * @return array{0:string,1:string}|null [path, mime]; null kalau tidak bisa dibuat (pemanggil memakai foto asli)
 */
function imzPrintPhoto(string $orderNo, array $photo): ?array {
    $src = imzPhotoPath($orderNo, $photo['stored_name']);
    if (!is_file($src)) return null;
    $dst = imzDataDir('orders/' . $orderNo . '/cetak') . '/' . (int) $photo['idx'] . '.jpg';
    if (is_file($dst) && filemtime($dst) >= filemtime($src)) return [$dst, 'image/jpeg'];
    @set_time_limit(120);
    $tmp = $dst . '.tmp-' . bin2hex(random_bytes(3));
    // Error fatal (memori habis, dsb.) tidak tertangkap try/catch dan log PHP hosting tidak tersimpan: catat sendiri.
    register_shutdown_function(function () use ($orderNo, $photo, $tmp) {
        $e = error_get_last();
        if ($e && in_array($e['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            @unlink($tmp);
            imzLog('error.log', "foto cetak fatal $orderNo/{$photo['idx']}: {$e['message']} ({$e['file']}:{$e['line']})");
        }
    });

    if (class_exists('Imagick')) {
        try {
            $im = new Imagick();
            $im->readImage($src);
            $im = $im->getImage();   // frame pertama saja
            if (method_exists($im, 'autoOrient')) $im->autoOrient(); else $im->setImageOrientation(Imagick::ORIENTATION_TOPLEFT);
            if (max($im->getImageWidth(), $im->getImageHeight()) > IMZ_PRINT_EDGE) $im->thumbnailImage(IMZ_PRINT_EDGE, IMZ_PRINT_EDGE, true);
            $im->setImageBackgroundColor('white');
            $im = $im->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
            $im->setImageFormat('jpeg');
            $im->setImageCompressionQuality(IMZ_PRINT_QUALITY);
            $im->stripImage();
            if ($im->writeImage($tmp) && rename($tmp, $dst)) return [$dst, 'image/jpeg'];
        } catch (Throwable $e) {
            imzLog('error.log', "foto cetak Imagick gagal $orderNo/{$photo['idx']}: " . $e->getMessage());
        }
        @unlink($tmp);
    }

    if (!function_exists('imagecreatetruecolor')) return null;
    $open = ['image/jpeg' => 'imagecreatefromjpeg', 'image/png' => 'imagecreatefrompng', 'image/webp' => 'imagecreatefromwebp'][$photo['mime']] ?? null;
    if (!$open || !function_exists($open)) return null;   // HEIC tanpa Imagick: tidak bisa dibaca GD
    $info = @getimagesize($src);
    if (!$info) return null;
    // perkiraan memori: gambar asli + hasil, masing-masing ~5 byte/piksel
    $need = (int) ($info[0] * $info[1] * 5 + IMZ_PRINT_EDGE * IMZ_PRINT_EDGE * 4 + 32 * 1048576);
    $limit = ini_get('memory_limit');
    $bytes = $limit === '-1' ? PHP_INT_MAX : (int) $limit * (['g' => 1073741824, 'm' => 1048576, 'k' => 1024][strtolower(substr($limit, -1))] ?? 1);
    if ($need > $bytes) @ini_set('memory_limit', (string) (int) ceil($need / 1048576) . 'M');

    $img = @$open($src);
    if (!$img) { imzLog('error.log', "foto cetak GD gagal membuka $orderNo/{$photo['idx']}"); return null; }
    // Perkecil dulu, baru putar/cerminkan hasil kecilnya: memutar foto ukuran penuh membuat salinan kedua sebesar foto asli
    // dan menghabiskan memori PHP (foto HP 48 MP dengan orientasi EXIF 6/8 gagal di batas 256 MB, 9 Des 2026).
    $w = imagesx($img); $hh = imagesy($img);
    $k = min(1, IMZ_PRINT_EDGE / max($w, $hh));
    $nw = max(1, (int) round($w * $k)); $nh = max(1, (int) round($hh * $k));
    $out = imagecreatetruecolor($nw, $nh);
    imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));   // latar putih untuk PNG transparan
    imagecopyresampled($out, $img, 0, 0, 0, 0, $nw, $nh, $w, $hh);
    imagedestroy($img);
    if ($photo['mime'] === 'image/jpeg') {
        $or = imzJpegOrientation($src);
        // putar dulu (sudut GD berlawanan arah jarum jam), lalu cerminkan. 6 = putar 90 searah jarum jam, dst.
        [$deg, $flip] = [1 => [0, 0], 2 => [0, IMG_FLIP_HORIZONTAL], 3 => [180, 0], 4 => [0, IMG_FLIP_VERTICAL],
                         5 => [270, IMG_FLIP_HORIZONTAL], 6 => [270, 0], 7 => [270, IMG_FLIP_VERTICAL], 8 => [90, 0]][$or] ?? [0, 0];
        if ($deg) { $r = imagerotate($out, $deg, 0); if ($r) { imagedestroy($out); $out = $r; } }
        if ($flip) imageflip($out, $flip);
    }
    imageinterlace($out, true);
    $ok = imagejpeg($out, $tmp, IMZ_PRINT_QUALITY) && rename($tmp, $dst);
    imagedestroy($out);
    if (!$ok) { @unlink($tmp); imzLog('error.log', "foto cetak GD gagal menyimpan $orderNo/{$photo['idx']}"); return null; }
    return [$dst, 'image/jpeg'];
}

/** Jenis gambar yang diterima, dari isi file (bukan dari nama atau header klien). */
function imzDetectImage(string $path): ?array {
    $fi = new finfo(FILEINFO_MIME_TYPE);
    $mime = $fi->file($path) ?: '';
    $map = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (isset($map[$mime])) return [$mime, $map[$mime]];
    $head = (string) @file_get_contents($path, false, null, 0, 16);
    if (strlen($head) >= 12 && substr($head, 4, 4) === 'ftyp' && preg_match('/^(heic|heix|hevc|mif1|msf1|heif)/', substr($head, 8, 4))) {
        return ['image/heic', 'heic'];
    }
    return null;
}

// ==================== Pencocokan pembayaran ====================

/** Nomor telepon -> 9 digit terakhir, supaya 0812..., +62812..., dan 62812... dianggap sama. */
function imzPhoneKey(?string $p): string {
    $d = preg_replace('/\D/', '', (string) $p);
    return strlen($d) >= 9 ? substr($d, -9) : '';
}

/** Huruf kecil, tanpa tanda baca, spasi dirapikan: "Siti  Rahma, S.Pd." -> "siti rahma s pd". */
function imzNameNorm(string $n): string {
    $n = mb_strtolower(imzStripOrderNo($n));
    $n = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $n) ?? '';
    return trim($n);
}

/** Nama dianggap mirip bila ada kata (min 3 huruf) yang sama, atau kemiripan teks cukup tinggi. */
function imzNameSimilar(string $a, string $b): bool {
    $a = imzNameNorm($a); $b = imzNameNorm($b);
    if ($a === '' || $b === '') return false;
    if ($a === $b) return true;
    $ta = array_filter(explode(' ', $a), fn($w) => mb_strlen($w) >= 3);
    $tb = array_filter(explode(' ', $b), fn($w) => mb_strlen($w) >= 3);
    if (array_intersect($ta, $tb)) return true;
    similar_text($a, $b, $pct);
    return $pct >= 70;
}

/**
 * Cari pesanan untuk satu pembayaran Mayar (link produk Mayar sama untuk semua pembeli, jadi dicocokkan lewat EMAIL
 * yang pembeli isi di form kita dan di Mayar). Otomatis hanya bila yakin:
 *  1. nomor pesanan IMZ-XXXXXX di mana saja dalam payload (biasanya di nama pembeli, yang kita isi otomatis)
 *  2. tepat satu pesanan menunggu bayar dengan email yang sama persis
 * Selain itu tidak dilunasi: dikembalikan sebagai dugaan untuk dicek admin.
 * Nama dan HP dari Mayar hanya disalin ke pesanan bila pesanan belum punya (imzAdoptPayer).
 * @return array{0:?array,1:?string,2:string,3:bool,4:?string} [pesanan, cara cocok, catatan, produk Imazine?, dugaan nomor pesanan]
 */
function imzMatchPayment(array $payload, array $d): array {
    $blob = json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '';
    $productId = (string) ($d['productId'] ?? $d['product_id'] ?? '');
    $lost = '';
    $hasCode = false;
    // Toleran pada cara penulisan: IMZ-ABC234, imz abc234, IMZ–ABC234 (strip panjang), IMZABC234.
    if (preg_match_all('/IMZ[\s\-\x{2010}-\x{2015}_.:]*([A-HJ-NP-Z2-9]{6})(?![A-Za-z0-9])/iu', $blob, $m)) {
        $hasCode = true;
        foreach (array_unique(array_map('strtoupper', $m[1])) as $code) {
            $no = 'IMZ-' . $code;
            $o = imzOrder($no);
            if ($o && $o['status'] !== 'lunas') return [$o, 'nomor_pesanan', '', true, $no];
            if ($o) return [$o, 'sudah_lunas', "Nomor $no sudah lunas sebelumnya", true, $no];
            $lost = "Nomor $no tidak ditemukan (kemungkinan pesanan sudah dihapus karena lewat " . (int) IMAZINE_PAY_MINUTES . " menit). Hubungi pembeli untuk mengunggah ulang.";
        }
    }
    $ours = $hasCode
        || (IMAZINE_MAYAR_PRODUCT_ID !== '' && $productId === IMAZINE_MAYAR_PRODUCT_ID)
        || stripos((string) ($d['productName'] ?? ''), 'imazine') !== false;
    if (!$ours) return [null, null, '', false, null];
    if ($lost !== '') return [null, null, $lost, true, null];

    $email = strtolower(trim((string) ($d['customerEmail'] ?? '')));
    $pending = imzDb()->query("SELECT * FROM imazine_orders WHERE status = 'menunggu_bayar' ORDER BY id DESC LIMIT 500")->fetchAll();
    $cands = $email === '' ? [] : array_values(array_filter($pending, fn($o) => strtolower(trim($o['email'])) === $email));
    if (count($cands) === 1) return [$cands[0], 'email', '', true, $cands[0]['order_no']];
    if (count($cands) > 1) {
        return [null, null, 'Email ini punya ' . count($cands) . ' pesanan menunggu bayar (kemungkinan orang yang sama). Pilih manual berdasarkan sampul dan waktu. Dugaan: ' . $cands[0]['order_no'] . ' (terbaru).', true, $cands[0]['order_no']];
    }
    // Pembayar yang sama baru saja melunasi pesanannya: biasanya webhook yang dikirim ulang Mayar, bukan pembayaran baru.
    if ($email !== '') {
        $recent = imzDb()->query("SELECT * FROM imazine_orders WHERE status = 'lunas' AND paid_at > datetime('now','localtime','-1 day') ORDER BY id DESC LIMIT 200")->fetchAll();
        foreach ($recent as $o) {
            if (strtolower(trim($o['email'])) === $email) return [$o, 'sudah_lunas', 'Pesanan ' . $o['order_no'] . ' sudah lunas sebelumnya', true, $o['order_no']];
        }
    }
    return [null, null, 'Tidak ada pesanan menunggu bayar dengan email "' . $email . '" dan tidak ada nomor IMZ di pembayaran. Kemungkinan dibeli langsung dari halaman produk Mayar tanpa membuat album di Imazine (kembalikan dananya atau minta pembeli membuat album), pesanan sudah dihapus (lewat ' . (int) IMAZINE_PAY_MINUTES . ' menit), atau pembeli memakai email berbeda. Hubungi pembeli.', true, null];
}

/**
 * Alamat kirim dari webhook Mayar (produk fisik). Terbukti 25 Nov 2026: payment.received membawa data.orderVariant[]
 * berisi consigneeName, consigneePhoneNumber, destinationAddress, consigneePostcode, expeditionName (jne), rateName
 * (layanan), rateAmount (ongkir + asuransi), expeditionPrice, insurancePrice, qty. Null bila tidak ada.
 */
function imzShipFromRaw(?string $raw): ?array {
    $p = json_decode((string) $raw, true);
    $v = $p['data']['orderVariant'][0] ?? null;
    if (!is_array($v) || trim((string) ($v['destinationAddress'] ?? '')) === '') return null;
    $qty = 0;
    foreach ($p['data']['orderVariant'] as $x) $qty += (int) ($x['qty'] ?? 0);
    return [
        'name' => imzStripOrderNo(trim((string) ($v['consigneeName'] ?? ''))),
        'phone' => trim((string) ($v['consigneePhoneNumber'] ?? '')),
        'address' => trim((string) $v['destinationAddress']),
        'postcode' => trim((string) ($v['consigneePostcode'] ?? '')),
        'courier' => strtoupper(trim((string) ($v['expeditionName'] ?? ''))),
        'service' => trim((string) ($v['rateName'] ?? '')),
        'ongkir' => (int) ($v['expeditionPrice'] ?? $v['rateAmount'] ?? 0),
        'insurance' => (int) ($v['insurancePrice'] ?? 0),
        'qty' => $qty,
    ];
}

/** Jumlah album yang dibayar di Mayar: jumlah qty di orderVariant (produk fisik), kalau tidak ada qty pembayaran. 0 = tidak diketahui. */
function imzMayarQty(array $d): int {
    $q = 0;
    foreach (is_array($d['orderVariant'] ?? null) ? $d['orderVariant'] : [] as $v) $q += is_array($v) ? (int) ($v['qty'] ?? 0) : 0;
    return $q > 0 ? $q : max(0, (int) ($d['qty'] ?? 0));
}

/** Alamat kirim sebuah pesanan: dari pembayaran yang cocok, kalau belum ada dari pembayaran yang masih perlu dicek. */
function imzOrderShipping(string $orderNo): ?array {
    $st = imzDb()->prepare("SELECT status, raw FROM imazine_payments WHERE order_no = ? AND status IN ('cocok','perlu_cek') ORDER BY status = 'cocok' DESC, id DESC");
    $st->execute([$orderNo]);
    foreach ($st->fetchAll() as $r) {
        $s = imzShipFromRaw($r['raw']);
        if ($s) { $s['confirmed'] = $r['status'] === 'cocok'; return $s; }
    }
    return null;
}

/** Salin nama dan HP pembayar dari Mayar ke pesanan yang belum punya (pesanan lama, sebelum form menanyakan nama dan WhatsApp). */
function imzAdoptPayer(string $orderNo, ?string $name, ?string $mobile): void {
    $name = imzStripOrderNo(trim((string) $name)); $mobile = trim((string) $mobile);
    $db = imzDb();
    if ($name !== '') $db->prepare("UPDATE imazine_orders SET name = ? WHERE order_no = ? AND (name IS NULL OR name = '')")->execute([mb_substr($name, 0, 100), $orderNo]);
    if ($mobile !== '') $db->prepare("UPDATE imazine_orders SET whatsapp = ? WHERE order_no = ? AND (whatsapp IS NULL OR whatsapp = '')")->execute([mb_substr($mobile, 0, 30), $orderNo]);
}

/** Tandai lunas satu kali saja. Mengembalikan true bila baru saja berubah. */
function imzMarkPaid(string $orderNo, int $amount, string $method): bool {
    $u = imzDb()->prepare("UPDATE imazine_orders SET status = 'lunas', paid_at = datetime('now','localtime'), paid_amount = ?, paid_method = ?, updated_at = datetime('now','localtime') WHERE order_no = ? AND status != 'lunas'");
    $u->execute([$amount, $method, $orderNo]);
    if ($u->rowCount() !== 1) return false;
    imzRobotKickSoon('lunas ' . $orderNo);
    imzNotifyPaid(imzOrder($orderNo));
    return true;
}

/**
 * Pemicu robot PDF (11 Des 2026): dijalankan sesudah respons terkirim, supaya webhook Mayar dan pembeli tidak menunggu
 * GitHub. Diam tanpa IMAZINE_ROBOT_GH_TOKEN. Lihat imzRobotKick di includes/imazine-robot.php.
 */
function imzRobotKickSoon(string $why): void {
    static $set = false;
    if ($set || !defined('IMAZINE_ROBOT_GH_TOKEN') || trim((string) constant('IMAZINE_ROBOT_GH_TOKEN')) === '') return;
    $set = true;
    register_shutdown_function(function () use ($why) {
        @ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request();
        try {
            require_once __DIR__ . '/imazine-pdf.php';
            require_once __DIR__ . '/imazine-robot.php';
            imzRobotKick($why);
        } catch (Throwable $e) { imzLog('robot.log', 'pemicu (' . $why . '): error ' . $e->getMessage()); }
    });
}

/** Mode tanpa pembayaran: album yang dikirim langsung siap diproses tim (memakai status lunas supaya album PDF, foto asli, dan slip kemasan di admin langsung terbuka). */
function imzMarkSubmitted(string $orderNo, string $method = 'tanpa_bayar'): bool {
    $u = imzDb()->prepare("UPDATE imazine_orders SET status = 'lunas', paid_at = datetime('now','localtime'), paid_amount = 0, paid_method = ?, updated_at = datetime('now','localtime') WHERE order_no = ? AND status IN ('draf','menunggu_bayar')");
    $u->execute([$method, $orderNo]);
    if ($u->rowCount() !== 1) return false;
    imzRobotKickSoon(($method === 'kol' ? 'KOL ' : 'tanpa bayar ') . $orderNo);
    $o = imzOrder($orderNo);
    if (IMAZINE_NOTIFY_EMAIL === '') { imzLog('mail.log', 'IMAZINE_NOTIFY_EMAIL kosong, notifikasi ' . $orderNo . ' dilewati'); return true; }
    $kol = $method === 'kol' ? imzOrderKol($o) : null;
    $body = "Album Imazine baru MASUK (" . ($kol ? 'KOL ' . $kol['label'] . ', gratis' : 'tanpa pembayaran') . "): {$o['order_no']}\n\n"
        . "Nama     : {$o['name']}\nWhatsApp : {$o['whatsapp']}\nEmail    : {$o['email']}\n"
        . "Sampul   : {$o['cover_name']}\nFoto     : {$o['photo_count']}\nJumlah   : {$o['qty']} album\n\n"
        . ($o['note'] !== null && $o['note'] !== '' ? "Catatan: {$o['note']}\n\n" : '')
        . ($kol ? "Alamat kirim (dari form KOL, kirim manual):\n" . (string) $o['address'] . "\n\n" : "Hubungi pengirim lewat WhatsApp untuk alamat dan pengiriman.\n\n")
        . "Data, foto asli, album PDF, dan slip kemasan:\n" . imzBaseUrl() . '/imazine/admin/pesanan/' . $o['order_no'] . "\n";
    imzMail(IMAZINE_NOTIFY_EMAIL, 'Album masuk ' . $o['order_no'] . ' - ' . $o['name'], $body);
    return true;
}

// ==================== Notifikasi ====================

function imzMail(string $to, string $subject, string $body): bool {
    $host = parse_url(BASE_URL, PHP_URL_HOST) ?: 'localhost';
    $headers = "From: Imazine <no-reply@$host>\r\nContent-Type: text/plain; charset=UTF-8\r\nMIME-Version: 1.0";
    $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
    imzLog('mail.log', ($ok ? 'terkirim' : 'GAGAL/dilewati') . " ke $to: $subject");
    return $ok;
}

function imzNotifyPaid(array $o): void {
    if (IMAZINE_NOTIFY_EMAIL === '') {
        imzLog('mail.log', 'IMAZINE_NOTIFY_EMAIL kosong, notifikasi ' . $o['order_no'] . ' dilewati');
        return;
    }
    $admin = imzBaseUrl() . '/imazine/admin/pesanan/' . $o['order_no'];
    $body = "Pesanan Imazine LUNAS: {$o['order_no']}\n\n"
        . "Nama     : {$o['name']}\n"
        . "WhatsApp : {$o['whatsapp']}\n"
        . "Email    : {$o['email']}\n"
        . "Sampul   : {$o['cover_name']}\n"
        . "Foto     : {$o['photo_count']}\n"
        . "Jumlah   : {$o['qty']} album\n"
        . "Dibayar  : " . imzRupiah((int) ($o['paid_amount'] ?? $o['total'])) . " (termasuk ongkir JNE)\n"
        . "Cocok via: {$o['paid_method']}\n\n"
        . ($o['note'] !== null && $o['note'] !== '' ? "Catatan: {$o['note']}\n\n" : '')
        . "Alamat, label, pickup, dan resi JNE ada di dashboard Mayar (menu Order). Nama penerima di sana memuat nomor pesanan ({$o['order_no']}), jadi cari dengan nomor itu.\n\n"
        . "Data pesanan, foto asli, dan slip kemasan:\n$admin\n";
    imzMail(IMAZINE_NOTIFY_EMAIL, 'Pesanan lunas ' . $o['order_no'] . ' - ' . $o['name'], $body);
}

function imzNotifyNeedsCheck(array $p): void {
    if (IMAZINE_NOTIFY_EMAIL === '') return;
    $body = "Ada pembayaran Imazine yang PERLU DICEK (belum otomatis cocok ke pesanan).\n\n"
        . "Pembeli  : {$p['customer_name']}\nEmail    : {$p['customer_email']}\nWhatsApp : {$p['customer_mobile']}\n"
        . "Jumlah   : " . imzRupiah((int) $p['amount']) . "\nCatatan  : {$p['note']}\n\n"
        . "Cocokkan manual di:\n" . imzBaseUrl() . "/imazine/admin\n";
    imzMail(IMAZINE_NOTIFY_EMAIL, 'Pembayaran Imazine perlu dicek', $body);
}
