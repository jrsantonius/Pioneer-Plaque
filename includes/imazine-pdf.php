<?php
/**
 * Imazine: PDF album tersimpan di hosting (9 Des 2026, permintaan user).
 *
 * PDF dibuat di browser admin (src/album-pack.js, tombol "Buat PDF album"), dikirim ke server per potongan 4 MB,
 * diperiksa (jumlah halaman, ukuran halaman), lalu disimpan di storage/imazine/orders/{no}/album/:
 *   {no}-isi.pdf     40 halaman isi, A4
 *   {no}-sampul.pdf  satu lembar 431 x 303 mm
 *   meta.json        kapan disimpan, ukuran, jumlah halaman, kapan foto dihapus
 * Begitu kedua PDF tersimpan, foto asli, cache foto cetak, dan foto sampul asli pembeli DIHAPUS untuk menghemat disk.
 * Setelah itu album tidak bisa dibuat ulang atau diubah: yang tersisa hanya PDF (fitur Edit album admin sudah dihapus).
 * Potongan 4 MB: jauh di bawah batas unggah foto pembeli (40 MB per file) dan post_max_size PHP lokal (8 MB).
 */

const IMZ_PDF_KINDS = ['isi', 'sampul'];
const IMZ_PDF_CHUNK_MAX = 6 * 1048576;
const IMZ_PDF_MAX = 600 * 1048576;
// Ukuran halaman yang ditulis album-pack.js (pt): A4 dan lembar sampul 431 x 303 mm
const IMZ_PDF_BOX = ['isi' => '0 0 595.276 841.89', 'sampul' => '0 0 1221.732 858.898'];

function imzPdfDir(string $no): string { return imzDataDir('orders/' . $no . '/album'); }

function imzPdfPath(string $no, string $kind): string {
    return __DIR__ . '/../storage/imazine/orders/' . $no . '/album/' . $no . '-' . $kind . '.pdf';
}

/** Data PDF tersimpan, atau null bila belum lengkap (isi dan sampul). */
function imzPdfMeta(string $no): ?array {
    $f = __DIR__ . '/../storage/imazine/orders/' . $no . '/album/meta.json';
    $m = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    if (!is_array($m)) return null;
    foreach (IMZ_PDF_KINDS as $k) if (!is_file(imzPdfPath($no, $k))) return null;
    return $m;
}

function imzPdfSaveMeta(string $no, array $m): void {
    file_put_contents(imzPdfDir($no) . '/meta.json', json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/** Baca PDF sekali jalan (tanpa memuat semuanya ke memori): jumlah halaman dan ukuran halaman yang dipakai. */
function imzPdfInspect(string $path): ?array {
    $fh = @fopen($path, 'rb');
    if (!$fh) return null;
    $head = (string) fread($fh, 8);
    if (!str_starts_with($head, '%PDF-')) { fclose($fh); return null; }
    $pages = 0; $boxes = []; $tail = '';
    fseek($fh, 0);
    while (!feof($fh)) {
        $buf = $tail . (string) fread($fh, 1048576);
        $pages += preg_match_all('#/Type /Page /Parent#', $buf);
        if (preg_match_all('#/MediaBox \[([0-9. ]+)\]#', $buf, $mm)) foreach ($mm[1] as $b) $boxes[$b] = true;
        // sisakan ekor pendek untuk penanda yang terpotong di batas blok; buang yang sudah terhitung supaya tidak dobel
        $cut = max(0, strlen($buf) - 64);
        $tail = substr($buf, $cut);
        $tail = preg_replace('#^.*(/Type /Page /Parent|/MediaBox \[[0-9. ]+\])#s', '', $tail) ?? '';
    }
    $size = ftell($fh);
    fseek($fh, max(0, $size - 1024));
    $end = (string) fread($fh, 1024);
    fclose($fh);
    if (!str_contains($end, '%%EOF')) return null;
    return ['pages' => $pages, 'boxes' => array_keys($boxes), 'bytes' => $size];
}

/**
 * Terima satu potongan PDF dari browser admin. Query: id (acak per unggahan), offset, total.
 * Potongan terakhir memeriksa dan menyimpan PDF; bila isi dan sampul lengkap, foto pesanan dihapus.
 */
function imzPdfReceive(array $o, string $kind): array {
    $no = $o['order_no'];
    if ($o['status'] !== 'lunas') return [409, ['error' => 'PDF hanya disimpan untuk pesanan yang sudah lunas.']];
    if (!in_array($kind, IMZ_PDF_KINDS, true)) return [404, ['error' => 'Jenis PDF tidak dikenal.']];
    $id = (string) ($_GET['id'] ?? '');
    $offset = (int) ($_GET['offset'] ?? -1);
    $total = (int) ($_GET['total'] ?? 0);
    if (!preg_match('/^[a-f0-9]{8,32}$/', $id) || $offset < 0 || $total < 1000 || $total > IMZ_PDF_MAX) return [422, ['error' => 'Data unggahan tidak lengkap.']];
    $dir = imzPdfDir($no);
    $part = $dir . '/' . $kind . '-' . $id . '.part';
    if ($offset === 0) @unlink($part);
    clearstatcache(true, $part);
    $have = is_file($part) ? filesize($part) : 0;
    if ($have !== $offset) return [409, ['error' => 'Urutan potongan tidak cocok. Ulangi dari awal.', 'have' => $have]];
    $in = fopen('php://input', 'rb');
    $out = fopen($part, 'ab');
    $n = stream_copy_to_stream($in, $out, IMZ_PDF_CHUNK_MAX + 1);
    fclose($in); fclose($out);
    if ($n < 1 || $n > IMZ_PDF_CHUNK_MAX || $offset + $n > $total) { @unlink($part); return [413, ['error' => 'Potongan PDF terlalu besar atau kosong.']]; }
    if ($offset + $n < $total) return [200, ['ok' => true, 'received' => $offset + $n]];

    // potongan terakhir: periksa isinya sebelum disimpan
    $info = imzPdfInspect($part);
    $json = json_decode((string) $o['order_json'], true) ?: [];
    $want = $kind === 'isi' ? count($json['pages'] ?? []) : 1;
    $problem = null;
    if (!$info) $problem = 'File yang terkirim bukan PDF yang utuh.';
    elseif ($want > 0 && $info['pages'] !== $want) $problem = 'PDF ' . $kind . ' berisi ' . $info['pages'] . ' halaman, seharusnya ' . $want . '.';
    elseif ($info['boxes'] !== [IMZ_PDF_BOX[$kind]]) $problem = 'Ukuran halaman PDF ' . $kind . ' tidak sesuai.';
    if ($problem) { @unlink($part); imzLog('admin.log', "PDF $kind $no ditolak: $problem"); return [422, ['error' => $problem]]; }
    rename($part, imzPdfPath($no, $kind));
    foreach (glob($dir . '/' . $kind . '-*.part') ?: [] as $old) @unlink($old);   // sisa unggahan gagal

    $f = $dir . '/meta.json';
    $meta = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    $meta[$kind] = ['bytes' => $info['bytes'], 'pages' => $info['pages'], 'savedAt' => date('c')];
    imzPdfSaveMeta($no, $meta);
    $res = ['ok' => true, 'saved' => $kind, 'bytes' => $info['bytes'], 'pages' => $info['pages']];
    // Sampul majalah polos (hitam): PDF sampulnya ikut polos, jadi foto asli disimpan dulu supaya sampul bisa dibuat ulang.
    $blank = imzPdfMeta($no) && empty($meta['photosDeletedAt']) && imzCoverBlank($no);
    if ($blank) { imzLog('admin.log', "PDF album $no tersimpan, tapi sampul majalahnya polos: foto tidak dihapus"); $res['coverBlank'] = true; }
    if (!$blank && imzPdfMeta($no) && empty($meta['photosDeletedAt'])) {
        $freed = imzPdfPurgePhotos($no);
        $meta['photosDeletedAt'] = date('c');
        $meta['photosFreedBytes'] = $freed;
        imzPdfSaveMeta($no, $meta);
        imzLog('admin.log', "PDF album $no tersimpan; foto dihapus (" . round($freed / 1048576, 1) . ' MB)');
        $res['photosDeleted'] = true;
        $res['freedBytes'] = $freed;
    }
    return [200, $res];
}

/** Hapus foto asli, cache foto cetak, dan foto sampul asli pembeli. Render sampul majalah (Full HD) tetap untuk pratinjau admin. */
function imzPdfPurgePhotos(string $no): int {
    $base = __DIR__ . '/../storage/imazine/orders/' . $no;
    $freed = 0;
    $rm = function (string $p) use (&$freed): void { if (is_file($p)) { $freed += (int) filesize($p); @unlink($p); } };
    foreach (['photos', 'cetak'] as $sub) {
        if (!is_dir("$base/$sub")) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$base/$sub", FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : $rm($f->getPathname());
        @rmdir("$base/$sub");
    }
    foreach (glob("$base/cover/*") ?: [] as $f) {
        if (basename($f) !== 'render.jpg') $rm($f);
    }
    return $freed;
}

/** Foto pesanan ini sudah dihapus karena PDF-nya tersimpan? */
function imzPdfPhotosGone(string $no): bool {
    $m = imzPdfMeta($no);
    return $m !== null && !empty($m['photosDeletedAt']);
}

function imzPdfServe(string $no, string $kind, bool $download): void {
    $p = imzPdfPath($no, $kind);
    if (!in_array($kind, IMZ_PDF_KINDS, true) || !is_file($p)) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('PDF belum ada.'); }
    @set_time_limit(0);
    header('Content-Type: application/pdf');
    header('Content-Length: ' . filesize($p));
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $no . '-' . $kind . '.pdf"');
    readfile($p);
    exit;
}
