<?php
/**
 * Imazine: robot PDF album (9 Des 2026, permintaan user: "otomatis PDF setelah orang payment").
 *
 * PDF album hanya bisa digambar oleh Chrome (src/album-pack.js), dan hosting cPanel tidak bisa menjalankan Chrome.
 * Jadi Chrome tanpa layar di GitHub Actions (repo privat IMZ_ROBOT_REPO, berkas robot.mjs) membuka halaman album
 * yang sama dengan tombol "Buat PDF album", membuat PDF-nya, lalu mengunggahnya ke sini. Setelah PDF tersimpan,
 * foto asli dihapus seperti biasa (includes/imazine-pdf.php).
 *
 * Login robot tanpa kunci rahasia: robot mengirim token OIDC GitHub (JWT RS256, berlaku beberapa menit). Server memeriksa
 * tanda tangannya dengan kunci publik GitHub dan memastikan token itu dibuat untuk repo dan pemilik yang benar.
 * Berhasil = cookie imz_robot (3 jam) yang hanya membuka rute untuk membuat PDF pesanan lunas (imzRobotAllowed).
 *
 *   POST /imazine/admin/robot/masuk    {"token": "<JWT OIDC>"}  -> cookie + {"queue": [...]}
 *   GET  /imazine/admin/robot/antrian  pesanan lunas yang belum punya PDF
 *   POST /imazine/admin/robot/gagal    {"no": "IMZ-...", "error": "..."}  catat gagal; 3x gagal = keluar dari antrean
 */

const IMZ_ROBOT_REPO = 'jrsantonius/imazine-robot';
const IMZ_ROBOT_OWNER_ID = '21964431';          // id akun GitHub jrsantonius (tidak berubah walau nama akun diganti)
const IMZ_ROBOT_AUD = 'imazine-robot';
const IMZ_ROBOT_ISS = 'https://token.actions.githubusercontent.com';
const IMZ_ROBOT_JWKS_URL = 'https://token.actions.githubusercontent.com/.well-known/jwks';
const IMZ_ROBOT_COOKIE = 'imz_robot';
const IMZ_ROBOT_TTL = 3 * 3600;
const IMZ_ROBOT_MAX_FAIL = 3;

function imzRobotSig(string $ts): string {
    return hash_hmac('sha256', 'imazine-robot|' . $ts, IMAZINE_ADMIN_PASSWORD . '|' . IMAZINE_WEBHOOK_TOKEN);
}
function imzRobotAuthed(): bool {
    $c = $_COOKIE[IMZ_ROBOT_COOKIE] ?? '';
    if (!is_string($c) || !preg_match('/^(\d{10})\.([a-f0-9]{64})$/', $c, $m)) return false;
    return (time() - (int) $m[1]) < IMZ_ROBOT_TTL && hash_equals(imzRobotSig($m[1]), $m[2]);
}

/** Rute yang boleh dibuka robot: halaman album mode robot, data pesanan, foto cetak, sampul, unggah PDF. Hanya pesanan lunas. */
function imzRobotAllowed(string $path, string $method): bool {
    if ($path === '/imazine/admin/unduh') return $method === 'GET';
    if ($path === '/imazine/admin/robot/antrian') return $method === 'GET';
    if ($path === '/imazine/admin/robot/gagal') return $method === 'POST';
    if (!preg_match('#^/imazine/admin/pesanan/(IMZ-[A-Z0-9]{6})/(data\.json|cetak/\d{1,3}|sampul|sampul/foto|pdf/isi|pdf/sampul)$#', $path, $m)) return false;
    if ($method !== 'GET' && !($method === 'POST' && str_starts_with($m[2], 'pdf/'))) return false;
    $o = imzOrder($m[1]);
    return $o !== null && $o['status'] === 'lunas';
}

function imzRobotB64(string $s): string|false { return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true); }

/** Kunci publik RSA (n, e dari JWKS) -> PEM SubjectPublicKeyInfo, untuk openssl_verify. */
function imzRobotPem(string $n, string $e): ?string {
    $mod = imzRobotB64($n); $exp = imzRobotB64($e);
    if ($mod === false || $exp === false || $mod === '' || $exp === '') return null;
    $der = function (int $tag, string $v): string {
        $l = strlen($v);
        if ($l < 128) $len = chr($l);
        else { $b = ltrim(pack('N', $l), "\0"); $len = chr(0x80 | strlen($b)) . $b; }
        return chr($tag) . $len . $v;
    };
    if (ord($mod[0]) > 0x7f) $mod = "\0" . $mod;
    if (ord($exp[0]) > 0x7f) $exp = "\0" . $exp;
    $rsa = $der(0x30, $der(0x02, $mod) . $der(0x02, $exp));
    $spki = $der(0x30, hex2bin('300d06092a864886f70d0101010500') . $der(0x03, "\0" . $rsa));
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/** Kunci publik GitHub, disimpan 6 jam di storage. $fresh = ambil ulang (kunci baru setelah rotasi). */
function imzRobotJwks(bool $fresh = false): array {
    $cache = imzDataDir() . '/github-jwks.json';
    if (!$fresh && is_file($cache) && time() - filemtime($cache) < 6 * 3600) {
        $j = json_decode((string) file_get_contents($cache), true);
        if (is_array($j['keys'] ?? null)) return $j;
    }
    $body = false;
    if (function_exists('curl_init')) {
        $ch = curl_init(IMZ_ROBOT_JWKS_URL);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_USERAGENT => 'imazine-robot']);
        $body = curl_exec($ch);
        if (curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200) $body = false;
    } else {
        $body = @file_get_contents(IMZ_ROBOT_JWKS_URL, false, stream_context_create(['http' => ['timeout' => 10, 'header' => "User-Agent: imazine-robot\r\n"]]));
    }
    $j = is_string($body) ? json_decode($body, true) : null;
    if (!is_array($j['keys'] ?? null)) return ['keys' => []];
    @file_put_contents($cache, $body, LOCK_EX);
    return $j;
}

/**
 * Periksa token OIDC GitHub. $jwks bisa diberikan (uji); kalau null diambil dari GitHub.
 * @return array{0: ?array, 1: string} [klaim, alasan gagal]
 */
function imzRobotVerify(string $jwt, ?array $jwks = null, ?int $now = null): array {
    $now ??= time();
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) return [null, 'bentuk token salah'];
    $head = json_decode((string) imzRobotB64($parts[0]), true);
    $claims = json_decode((string) imzRobotB64($parts[1]), true);
    $sig = imzRobotB64($parts[2]);
    if (!is_array($head) || !is_array($claims) || $sig === false) return [null, 'token tidak terbaca'];
    if (($head['alg'] ?? '') !== 'RS256' || !is_string($head['kid'] ?? null)) return [null, 'algoritma token salah'];

    $find = function (array $set) use ($head): ?array {
        foreach ($set['keys'] ?? [] as $k) if (($k['kid'] ?? '') === $head['kid'] && ($k['kty'] ?? '') === 'RSA') return $k;
        return null;
    };
    $key = $find($jwks ?? imzRobotJwks());
    if (!$key && $jwks === null) $key = $find(imzRobotJwks(true));
    if (!$key) return [null, 'kunci token tidak dikenal'];
    $pem = imzRobotPem((string) ($key['n'] ?? ''), (string) ($key['e'] ?? ''));
    if (!$pem || openssl_verify($parts[0] . '.' . $parts[1], $sig, $pem, OPENSSL_ALGO_SHA256) !== 1) return [null, 'tanda tangan token salah'];

    $aud = $claims['aud'] ?? null;
    if (($claims['iss'] ?? '') !== IMZ_ROBOT_ISS) return [null, 'penerbit token salah'];
    if (!($aud === IMZ_ROBOT_AUD || (is_array($aud) && in_array(IMZ_ROBOT_AUD, $aud, true)))) return [null, 'audience token salah'];
    if ((int) ($claims['exp'] ?? 0) < $now - 60 || (int) ($claims['nbf'] ?? $claims['iat'] ?? 0) > $now + 60) return [null, 'token kedaluwarsa'];
    if (($claims['repository'] ?? '') !== IMZ_ROBOT_REPO || (string) ($claims['repository_owner_id'] ?? '') !== IMZ_ROBOT_OWNER_ID) return [null, 'repo token bukan robot Imazine'];
    if (($claims['ref'] ?? '') !== 'refs/heads/main' || !in_array($claims['event_name'] ?? '', ['schedule', 'workflow_dispatch'], true)) return [null, 'token bukan dari jadwal robot'];
    return [$claims, ''];
}

function imzRobotFails(): array {
    $f = imzDataDir() . '/robot-fail.json';
    $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    return is_array($j) ? $j : [];
}

/** Pesanan lunas yang belum punya PDF, fotonya lengkap di server, dan belum 3x gagal dibuat robot. */
function imzRobotQueue(): array {
    $fails = imzRobotFails();
    $out = [];
    foreach (imzDb()->query("SELECT * FROM imazine_orders WHERE status = 'lunas' ORDER BY paid_at, id")->fetchAll() as $o) {
        $no = $o['order_no'];
        if (imzPdfMeta($no) !== null) continue;
        if ((int) ($fails[$no]['count'] ?? 0) >= IMZ_ROBOT_MAX_FAIL) continue;
        if ((int) $o['photo_count'] < 1 || count(imzPhotos($no)) < (int) $o['photo_count']) continue;
        $info = json_decode((string) $o['order_json'], true);
        if (is_array($info['magCover'] ?? null) && !imzCoverFile($no, 'render')) continue;
        if (is_array($info['magCover'] ?? null) && imzCoverBlank($no)) continue;   // sampul polos: tim perbaiki dulu, foto jangan dihapus
        $out[] = ['no' => $no, 'photos' => (int) $o['photo_count']];
    }
    return $out;
}

/** Catatan robot untuk halaman detail admin: null kalau robot belum pernah gagal di pesanan ini. */
function imzRobotFailInfo(string $no): ?array {
    $f = imzRobotFails()[$no] ?? null;
    return is_array($f) ? $f + ['max' => IMZ_ROBOT_MAX_FAIL] : null;
}

function imzRobotJson(int $code, array $body): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode($body, JSON_UNESCAPED_SLASHES));
}

/** POST /imazine/admin/robot/masuk */
function imzRobotLogin(): never {
    $in = json_decode((string) file_get_contents('php://input'), true);
    $jwt = is_string($in['token'] ?? null) ? $in['token'] : '';
    [$claims, $why] = imzRobotVerify($jwt);
    if (!$claims) {
        imzLog('robot.log', 'masuk ditolak: ' . $why);
        sleep(1);
        imzRobotJson(401, ['error' => 'Robot ditolak: ' . $why]);
    }
    $ts = (string) time();
    setcookie(IMZ_ROBOT_COOKIE, $ts . '.' . imzRobotSig($ts), [
        'expires' => time() + IMZ_ROBOT_TTL, 'path' => '/imazine/admin', 'httponly' => true, 'samesite' => 'Strict',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    $q = imzRobotQueue();
    if ($q || empty($in['cek'])) imzLog('robot.log', 'masuk (' . ($claims['event_name'] ?? '?') . ', run ' . ($claims['run_id'] ?? '?') . '): ' . count($q) . ' album di antrean');
    imzRobotJson(200, ['queue' => $q]);
}

/** POST /imazine/admin/robot/gagal */
function imzRobotFail(): never {
    $in = json_decode((string) file_get_contents('php://input'), true);
    $no = is_string($in['no'] ?? null) ? $in['no'] : '';
    if (!preg_match('/^IMZ-[A-Z0-9]{6}$/', $no) || !imzOrder($no)) imzRobotJson(422, ['error' => 'Nomor pesanan salah']);
    $err = mb_substr(preg_replace('/\s+/', ' ', is_string($in['error'] ?? null) ? $in['error'] : ''), 0, 300);
    $f = imzDataDir() . '/robot-fail.json';
    $fh = fopen($f, 'c+');
    flock($fh, LOCK_EX);
    $all = json_decode((string) stream_get_contents($fh), true);
    if (!is_array($all)) $all = [];
    $all[$no] = ['count' => (int) ($all[$no]['count'] ?? 0) + 1, 'last' => date('c'), 'error' => $err];
    ftruncate($fh, 0); rewind($fh);
    fwrite($fh, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    flock($fh, LOCK_UN); fclose($fh);
    imzLog('robot.log', "gagal $no ({$all[$no]['count']}x): $err");
    imzRobotJson(200, ['count' => $all[$no]['count'], 'max' => IMZ_ROBOT_MAX_FAIL]);
}

/* ---- Pemicu robot (11 Des 2026, permintaan user: robot langsung jalan begitu pembayaran masuk) ----
   Jadwal tiap jam di GitHub Actions sering terlambat berjam-jam (9-11 Des 2026 hanya 2 run terjadwal, dan IMZ-N6Z4E2
   menunggu ±6,5 jam). Jadi server memicu workflow robot sendiri lewat API GitHub (workflow_dispatch) begitu ada album
   di antrean: saat pesanan lunas, dan sebagai cadangan saat daftar atau detail pesanan di admin dibuka.
   Butuh IMAZINE_ROBOT_GH_TOKEN di storage/imazine-secret.php: token fine-grained GitHub yang hanya berlaku untuk repo
   robot dengan izin "Actions: Read and write". Tanpa token pemicu diam, dan jadwal GitHub tetap berjalan seperti biasa.
   Token tidak pernah dicatat. Keadaan terakhir di storage/imazine/robot-kick.json. */
const IMZ_ROBOT_WORKFLOW = 'pdf-album.yml';
const IMZ_ROBOT_KICK_AGAIN = 20 * 60;   // antrean tidak berubah: picu lagi paling cepat 20 menit kemudian (run sebelumnya mungkin gagal)
const IMZ_ROBOT_KICK_PAUSE = 10 * 60;   // sesudah gagal memicu (token salah atau kedaluwarsa, GitHub gangguan): tunggu 10 menit

function imzRobotGhToken(): string { return defined('IMAZINE_ROBOT_GH_TOKEN') ? trim((string) constant('IMAZINE_ROBOT_GH_TOKEN')) : ''; }

function imzRobotKickState(): array {
    $f = imzDataDir() . '/robot-kick.json';
    $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    return is_array($j) ? $j : [];
}

/** Jalankan workflow robot lewat API GitHub ($only = satu nomor pesanan). Mengembalikan [kode HTTP, pesan galat]; 204 = berhasil. */
function imzRobotDispatch(string $tok, string $only = ''): array {
    // IMAZINE_ROBOT_GH_API hanya untuk uji lokal (server tiruan); produksi selalu api.github.com
    $api = defined('IMAZINE_ROBOT_GH_API') ? rtrim((string) constant('IMAZINE_ROBOT_GH_API'), '/') : 'https://api.github.com';
    $ch = curl_init($api . '/repos/' . IMZ_ROBOT_REPO . '/actions/workflows/' . IMZ_ROBOT_WORKFLOW . '/dispatches');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['ref' => 'main'] + ($only !== '' ? ['inputs' => ['pesanan' => $only]] : [])), CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok, 'Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28',
            'Content-Type: application/json', 'User-Agent: imazine-robot-pemicu'],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = $body === false ? curl_error($ch) : (string) ((json_decode((string) $body, true) ?: [])['message'] ?? '');
    curl_close($ch);
    return [$code, mb_substr(preg_replace('/\s+/', ' ', $err), 0, 160)];
}

/**
 * Picu robot kalau ada album di antrean yang belum dipicu, atau pemicu terakhir sudah lebih dari 20 menit lalu.
 * $force (tombol admin): picu walau antrean kosong atau baru saja dipicu; $only = robot hanya mengerjakan pesanan itu,
 * termasuk yang sudah 3x gagal. Mengembalikan kalimat singkat untuk admin.
 */
function imzRobotKick(string $why, bool $force = false, string $only = ''): string {
    $tok = imzRobotGhToken();
    if ($tok === '') return 'Pemicu robot belum aktif: token GitHub belum diatur.';
    $queue = array_column(imzRobotQueue(), 'no');
    if (!$queue && !$force) return 'Antrean kosong.';
    $fh = @fopen(imzDataDir() . '/robot-kick.json', 'c+');
    if (!$fh) return 'Pemicu robot gagal: robot-kick.json tidak bisa dibuka.';
    flock($fh, LOCK_EX);   // dua pembayaran bersamaan tidak memicu dua kali
    $st = json_decode((string) stream_get_contents($fh), true);
    if (!is_array($st)) $st = [];
    if (!$force) {
        $baru = array_diff($queue, (array) ($st['q'] ?? []));
        $skip = time() - (int) ($st['fail_at'] ?? 0) < IMZ_ROBOT_KICK_PAUSE ? 'baru gagal memicu'
            : (!$baru && time() - (int) ($st['at'] ?? 0) < IMZ_ROBOT_KICK_AGAIN ? 'sudah dipicu' : '');
        if ($skip !== '') { flock($fh, LOCK_UN); fclose($fh); return 'Robot ' . $skip . '.'; }
    }
    [$code, $err] = imzRobotDispatch($tok, $only);
    if ($code === 204) {
        $st = ['at' => time(), 'q' => $queue, 'why' => $why];
        $msg = $only !== '' ? 'Robot PDF dijalankan untuk ' . $only . '. PDF biasanya siap dalam 5 sampai 15 menit; muat ulang halaman ini untuk melihatnya.'
            : ($queue ? 'Robot PDF dijalankan (' . count($queue) . ' album di antrean).' : 'Robot PDF dijalankan. Antrean sedang kosong, jadi robot hanya mengecek lalu selesai. Token GitHub berfungsi.');
    }
    else {
        $st['fail_at'] = time(); $st['fail'] = ($code > 0 ? "HTTP $code" : 'koneksi gagal') . ($err !== '' ? ": $err" : '');
        $msg = 'Robot PDF gagal dijalankan (' . $st['fail'] . ').' . (in_array($code, [401, 403, 404], true) ? ' Token GitHub mungkin salah atau kedaluwarsa.' : ' Coba lagi beberapa menit lagi.');
    }
    ftruncate($fh, 0); rewind($fh);
    fwrite($fh, json_encode($st, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    flock($fh, LOCK_UN); fclose($fh);
    imzLog('robot.log', 'pemicu (' . $why . '): ' . ($code === 204 ? 'dijalankan' . ($only !== '' ? ' untuk ' . $only : '') . ', ' . count($queue) . ' album di antrean' . ($queue ? ' (' . implode(', ', $queue) . ')' : '') : 'gagal, ' . $st['fail']));
    return $msg;
}

/** Pemicu terakhir gagal (dan belum ada yang berhasil sesudahnya): [waktu, alasan] untuk peringatan di admin, atau null. */
function imzRobotKickProblem(): ?array {
    if (imzRobotGhToken() === '') return null;
    $st = imzRobotKickState();
    return !empty($st['fail_at']) ? [(int) $st['fail_at'], (string) ($st['fail'] ?? '')] : null;   // pemicu yang berhasil menghapus fail_at
}
