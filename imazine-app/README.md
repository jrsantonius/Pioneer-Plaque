# Aplikasi Imazine (Android dan iOS)

Aplikasi ini adalah cangkang [Capacitor](https://capacitorjs.com) yang membuka
`https://theinnovatorsstudio.id/imazine` di dalam aplikasi. Isinya selalu sama dengan website, jadi
setiap deploy website langsung terlihat di aplikasi tanpa kirim update ke Play Store atau App Store.

Update lewat toko aplikasi hanya perlu kalau yang berubah bagian bawaan aplikasi: ikon, nama, splash
screen, izin (kamera/galeri), plugin baru, atau versi Capacitor.

## Isi folder

| Path | Isi |
|---|---|
| `capacitor.config.json` | ID aplikasi `id.theinnovatorsstudio.imazine`, nama `Imazine`, URL yang dimuat, domain yang boleh dibuka di dalam aplikasi (Mayar) |
| `www/index.html` | Halaman "Tidak ada koneksi internet" yang muncul kalau website gagal dimuat |
| `assets/` | Sumber ikon dan splash (wordmark imazine putih di atas hitam). Dibuat ulang dengan `npm run assets` |
| `android/` | Proyek Android Studio |
| `ios/` | Proyek Xcode (Swift Package Manager, tanpa CocoaPods) |

Link di luar daftar `allowNavigation` (misalnya WhatsApp, Instagram) dibuka di browser HP, bukan di
dalam aplikasi. Kalau Mayar memakai domain lain saat pembayaran, tambahkan domainnya ke daftar itu lalu
jalankan `npx cap sync`.

Website bisa mengenali pengunjung dari aplikasi lewat user agent yang berisi `ImazineApp/1.0`.

## Yang perlu dipasang di Mac

- **Xcode** (App Store) untuk iOS
- **Android Studio** untuk Android (sudah termasuk Java dan Android SDK)
- Node.js (sudah ada)

## Perintah

```bash
npm install          # sekali, setelah clone
npx cap sync         # setelah mengubah capacitor.config.json atau www/
npm run assets       # setelah mengganti gambar di assets/
npm run android      # buka di Android Studio, lalu Run / Build > Generate Signed Bundle
npm run ios          # buka di Xcode, lalu Run / Product > Archive
```

## Terbit di toko aplikasi

- **Google Play**: akun developer USD 25 sekali bayar. Akun pribadi yang baru wajib uji tertutup
  dengan minimal 12 penguji selama 14 hari sebelum bisa terbit ke publik. Simpan file keystore
  untuk tanda tangan aplikasi di tempat aman; tanpa file itu aplikasi tidak bisa di-update.
- **App Store**: Apple Developer Program USD 99 per tahun. Apple bisa menolak aplikasi yang hanya
  berisi website (pedoman 4.2), jadi siapkan fitur bawaan HP seperti notifikasi status pesanan.
- Pembayaran album lewat Mayar boleh dipakai di kedua toko karena album cetak termasuk barang fisik.
