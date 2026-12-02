# Phase 3.2 — Mobile Workforce Design

Status: **dokumen desain resmi pelengkap Phase 3; belum diimplementasikan dan belum siap diimplementasikan sebelum keputusan terbuka diselesaikan**. Dokumen ini mencatat keputusan produk yang sudah diberikan serta usulan teknis yang masih memerlukan review. Tidak ada migration, endpoint, role, atau perubahan perilaku yang dibuat oleh dokumen ini.

Dokumen ini melengkapi [arsitektur Phase 3](phase-3-attendance.md), [desain database](../database/phase-3-attendance.md), [API attendance](../api/v1-attendance.md), [desain keamanan](../security/phase-3-attendance.md), dan [decision lock Phase 3](../development/phase-3-final-validation-checklist.md). Jika dokumen lama menyebut pengelolaan HR khusus owner, itu menggambarkan implementasi saat ini; akses HR dalam dokumen ini adalah perluasan yang disetujui secara produk tetapi belum tersedia.

## 1. Tujuan dan batasan

Mendukung karyawan yang bekerja berpindah lokasi, termasuk lokasi yang ditugaskan maupun titik yang dapat ditetapkan sendiri sesuai kebijakan perusahaan. Solusi tetap berada dalam modular monolith Laravel, shared-database/shared-schema, API `/api/v1`, dan online-first.

Tidak termasuk Flutter, web admin/employee dashboard, pelacakan lokasi terus-menerus, offline attendance, payroll, rekap, koreksi absensi, atau mesin approval multi-level Phase 4. Persetujuan titik yang dibahas di sini tidak berarti alur approval umum sudah tersedia.

## 2. Keputusan produk yang sudah diberikan

| Topik | Keputusan |
|---|---|
| Titik tugas | Karyawan dapat mengusulkan titik; owner/HR dapat menyetujui atau menugaskan titik. |
| Mode perusahaan | Perusahaan dapat mengatur penggunaan titik berdasarkan penugasan/persetujuan dan juga penggunaan titik tanpa menunggu ACC. Rincian kombinasi dan aktivasi mode masih perlu ditetapkan. |
| Reschedule | Karyawan dapat menjadwalkan ulang langsung ketika tugas tidak dapat dilakukan pada hari tersebut. |
| Kunjungan | Tidak semua titik wajib dikunjungi sebelum clock-out. Setiap kunjungan yang dilakukan wajib dicatat dengan GPS dan selfie. |
| Clock-out | Dapat dilakukan di titik tugas lain yang ditugaskan dan disetujui, atau di titik yang ditetapkan sendiri ketika mode perusahaan mengizinkan. Clock-out di titik yang ditetapkan sendiri tanpa ACC memerlukan catatan, GPS, dan selfie. |
| HR | Owner dan HR dapat menyetujui titik. HR juga mendapat akses pengelolaan fitur HR yang saat ini khusus owner; mekanisme pemberian dan rincian hak masih perlu dirancang dan disetujui. |
| Karyawan reguler | Aturan lokasi tetap yang ada tidak berubah. Mobile workforce harus diaktifkan secara eksplisit sesuai kebijakan yang akan ditetapkan. |

Catatan wajib di atas berlaku untuk clock-out di titik yang ditetapkan sendiri tanpa ACC. Apakah catatan juga wajib pada kunjungan, titik yang disetujui, atau kondisi lain belum diputuskan.

## 3. Shift Occurrence Phase 3 tetap terkunci

Fitur mobile **tidak** mengubah keputusan occurrence berikut:

1. `attendance_records` tetap menjadi identitas occurrence; maksimum satu record per `(tenant_id, employee_id, work_date)`.
2. `work_date` adalah tanggal lokal saat shift dimulai, diturunkan server dari timezone lokasi pada assignment HR yang efektif. Titik kunjungan atau timezone perangkat tidak mengganti tanggal atau timezone occurrence.
3. Shift overnight tetap menggunakan occurrence dan `work_date` tanggal awal, termasuk clock-out pada hari berikutnya. Split shift dalam satu tanggal kerja dan occurrence tambahan untuk lembur tetap tidak didukung.
4. Server tetap menyelesaikan assignment HR, assignment jadwal, hari/shift, dan kebijakan yang efektif. Karyawan tidak membuat atau memilih occurrence, employee ID, shift, atau `work_date` melalui request.
5. Clock-out tetap menutup occurrence terbuka milik karyawan yang terautentikasi. Kunjungan tidak membuat occurrence, punch slot, clock-in, atau clock-out tambahan.
6. Waktu resmi menggunakan waktu server UTC. Snapshot jadwal, aturan, dan identitas occurrence yang sudah diterima tidak ditulis ulang oleh perubahan titik atau reschedule.

Lokasi HR pada occurrence tetap menjadi sumber timezone dan konteks jadwal; **lokasi fisik bukti mobile dapat berbeda**. Clock-out di lokasi lain merupakan perubahan perilaku geofence yang disengaja dan dibatasi pada mode mobile yang diaktifkan, bukan perubahan identitas occurrence. Untuk lokasi tetap, clock-in/out tetap mengikuti perilaku Phase 3 yang ada.

## 4. Konsep domain

Nama entitas berikut bersifat konseptual, bukan nama tabel final:

- **Kebijakan mobile tenant:** menentukan mode yang tersedia dan siapa yang dapat menggunakannya. Default dan cakupan aktivasi memerlukan persetujuan; perilaku existing harus tetap aman dan kompatibel.
- **Titik tugas:** lokasi yang memiliki asal-usul, koordinat, radius, dan status sesuai mode. Titik yang disetujui dan titik yang dapat digunakan tanpa ACC harus dapat dibedakan; titik tanpa ACC tidak boleh diberi label sudah disetujui.
- **Penugasan mobile:** hubungan titik, karyawan, dan waktu tugas. Ini terpisah dari `employee_assignments` HR agar reschedule atau beberapa titik tidak mengubah departemen, jabatan, atasan, atau lokasi HR penentu occurrence.
- **Usulan dan keputusan:** riwayat pembuatan/usulan, persetujuan atau penolakan oleh aktor yang berwenang, serta perubahan tanggal. Penggunaan tanpa ACC harus menyimpan asal-usul dan tidak menyamar sebagai persetujuan owner/HR.
- **Kunjungan:** bukti kunjungan aktual yang terkait dengan karyawan dan occurrence yang relevan, memuat waktu server, validasi GPS dan selfie privat. Jumlah dan pengulangan kunjungan yang diperbolehkan belum diputuskan.
- **Bukti lokasi punch:** snapshot lokasi dan aturan yang digunakan untuk masing-masing clock-in dan clock-out mobile, agar satu occurrence dapat memiliki lokasi bukti berbeda tanpa mengubah snapshot occurrence.

```mermaid
flowchart LR
    HR[Owner / HR] --> P[Kebijakan dan penugasan mobile]
    E[Karyawan terhubung] --> S[Usulan titik / reschedule]
    S --> P
    P --> V{Mode yang berlaku}
    V -->|Memerlukan ACC| A[Persetujuan owner / HR]
    V -->|Tanpa ACC diizinkan| U[Titik tanpa ACC]
    A --> C[Clock-in pada occurrence server]
    U --> C
    C --> VIS[Catat setiap kunjungan: GPS + selfie]
    VIS --> O[Clock-out: GPS + selfie]
    C --> O
    O --> R[Occurrence yang sama]
```

Alur tanpa ACC hanya boleh digunakan ketika kebijakan tenant mengizinkannya dan karyawan berhak memakai mode tersebut. Diagram tidak menentukan apakah karyawan wajib mengunjungi titik tertentu sebelum clock-out.

## 5. Validasi dan alur operasi yang diusulkan

1. **Identitas:** gunakan Sanctum, akun aktif, email terverifikasi, membership tenant aktif, dan employee-user link aktif. Tenant dan identitas karyawan ditentukan server; ID titik atau penugasan yang diberikan klien hanyalah referensi yang harus diotorisasi.
2. **Titik dan tanggal:** owner/HR dapat menugaskan titik; karyawan dapat mengusulkan titik dan reschedule langsung. Server memvalidasi mode tenant, kepemilikan, status, dan keberlakuan titik/penugasan. Kondisi persetujuan dan jangka waktu yang tepat adalah keputusan terbuka di bagian 10.
3. **Clock-in:** server menyelesaikan occurrence Phase 3 dari assignment HR dan jadwal. Dalam mode mobile yang berlaku, server mengevaluasi titik yang diizinkan berdasarkan kebijakan dan penugasan/bukti mobile; GPS, akurasi, freshness, selfie, dan jendela clock-in tetap divalidasi server.
4. **Kunjungan:** setiap kunjungan aktual dikirim online dengan GPS dan selfie; server memvalidasi tenant, karyawan, mode, titik, dan keadaan occurrence. Tidak semua titik harus dikunjungi. Waktu kunjungan resmi adalah waktu server.
5. **Clock-out:** server menemukan occurrence terbuka yang sama dan mengevaluasi titik yang diizinkan saat clock-out. Lokasi dapat berbeda dari clock-in dalam mode mobile; titik tanpa ACC yang ditetapkan sendiri memerlukan catatan. Aturan kegagalan jika tidak ada titik yang berlaku saat occurrence masih terbuka belum diputuskan.
6. **Histori:** catat identitas aktor, asal titik, mode, keputusan terkait, reschedule, waktu server, dan snapshot bukti yang dibutuhkan. Perubahan berikutnya tidak mengubah bukti atau status persetujuan historis.

Geofence dihitung server dari koordinat dan radius yang berlaku untuk titik yang dapat digunakan; jangan menerima jarak atau hasil geofence dari klien. Pada titik yang dipilih sendiri tanpa ACC, hasil di dalam radius hanya menunjukkan kesesuaian dengan titik pilihan tersebut, **bukan** bukti bahwa lokasi itu benar-benar lokasi tugas atau karyawan hadir secara fisik. GPS dapat dipalsukan dan selfie tidak membuktikan liveness atau identitas.

## 6. Otorisasi dan tenant

Implementasi saat ini hanya memberikan akses pengelolaan HR kepada owner. Keputusan produk untuk memberikan HR akses ke fitur HR existing adalah **perubahan otorisasi yang disengaja**, bukan kemampuan yang sudah tersedia. Sebelum implementasi harus ada matriks endpoint dan data yang eksplisit, termasuk akses dokumen privat dan data sensitif, mekanisme pemberian/pencabutan role atau permission, audit, serta kompatibilitas membership dan employee-user link yang ada.

- Owner/HR yang berwenang dapat mengelola atau memutuskan titik dalam tenant yang dipilih; tidak ada akses lintas tenant secara implisit.
- Employee hanya dapat mengusulkan, melakukan reschedule, mencatat kunjungan, dan melakukan punch untuk dirinya sesuai kebijakan tenant.
- Hak HR tidak dengan sendirinya mengizinkan punch atas nama karyawan, akses super-admin, penggantian kepemilikan tenant, atau akses ke fitur masa depan yang belum diotorisasi.
- Terapkan policy/permission eksplisit, validasi membership dan link aktif saat transaksi, query tenant-scoped, dan composite tenant-aware foreign keys untuk hubungan antar-entitas.
- Lindungi unduhan selfie dengan otorisasi dan audit akses; tidak ada URL publik permanen. Jangan mencatat token, isi selfie, atau koordinat presisi yang tidak diperlukan di log.

Apakah seorang HR juga dapat melakukan self-service sebagai karyawan dalam tenant yang sama, dan bagaimana merepresentasikan hak tersebut tanpa melemahkan aturan link/role existing, masih memerlukan keputusan desain.

## 7. Data, transaksi, dan kompatibilitas

Rancangan data final belum diputuskan. Kandidat data baru mencakup kebijakan mobile, titik/asal-usul, penugasan dan revisi tanggal, keputusan, kunjungan, serta snapshot bukti lokasi per event. Setiap record bisnis tenant-owned menggunakan UUID, `tenant_id`, hubungan tenant-aware, indeks yang diperlukan, dan histori yang tidak mengubah bukti yang sudah diterima.

- Gunakan migration baru yang additive dan reversible dengan guard terhadap kehilangan histori; jangan mengedit migration Phase 1/2 atau migration Phase 3 yang sudah dibagikan.
- Pertahankan unique occurrence, foreign key dan punch-slot constraints existing. Jangan mengganti lokasi HR pada occurrence dengan lokasi kunjungan atau membuat occurrence untuk kunjungan.
- Identitas, kebijakan, penugasan, status occurrence, dan persetujuan yang relevan harus diperiksa ulang dalam transaksi dengan urutan lock yang konsisten dan current reads MySQL `REPEATABLE-READ`. Tentukan hasil serialisasi reschedule/revokasi versus punch/kunjungan sebelum implementasi.
- Gunakan idempotency untuk retry perintah yang menciptakan bukti agar retry yang sama tidak menggandakan kunjungan, event, atau foto; reuse key dengan payload berbeda harus konflik.
- Database dan filesystem tidak atomik. Reuse prinsip intent persisten dan recovery selfie single-host Phase 3, termasuk lock dan pemantauan scheduler. Jika foto kunjungan menggunakan metadata selain `attendance_photos`, reconciler harus diperluas secara aman untuk memeriksa **semua** referensi foto yang telah committed sebelum menghapus file; jangan menggunakan reconciler existing tanpa perubahan untuk metadata baru.
- Simpan selfie privat dan snapshot bukti yang diperlukan; validasi MIME/konten, ukuran, decoding, re-encoding, freshness, dan akurasi. Kegagalan storage atau transaksi tidak boleh menghasilkan kunjungan/punch sukses tanpa bukti yang valid; kegagalan cleanup harus terdeteksi dan dapat dipulihkan.
- API existing dan perilaku lokasi tetap dipertahankan. Bentuk endpoint/payload mobile, termasuk cara memilih titik tanpa melanggar larangan `work_location_id` pada clock request existing, adalah usulan terpisah yang harus direview; dokumen ini tidak mendaftarkan endpoint atau mengubah OpenAPI.

## 8. Operasional dan privasi

Semua request tetap online-first. Tidak ada background tracking; GPS dikirim hanya untuk operasi yang memerlukan bukti. Retensi selfie, koordinat, catatan, dan histori penugasan memerlukan kebijakan privasi/legal yang disetujui. Terapkan rate limiting, batas ukuran upload, storage privat, audit akses, dan pengawasan kegagalan atau antrean recovery.

Recovery selfie existing mensyaratkan satu host dan satu local private root dengan lock yang sama. Multi-host, filesystem jaringan, atau storage yang tidak mengikuti protokol tersebut tidak didukung tanpa desain terpisah. Lakukan deployment yang menghentikan writer lama dan worker recovery sesuai prosedur Phase 3; jangan mengasumsikan atomic commit lintas database dan filesystem.

## 9. Rencana verifikasi sebelum rilis

- **Occurrence:** satu occurrence per work date; overnight tetap pada tanggal awal; titik dan reschedule tidak mengganti HR location/timezone atau menghasilkan occurrence/punch tambahan.
- **Mode dan otorisasi:** titik disetujui dan tanpa ACC sesuai kebijakan tenant; owner/HR/employee hanya menjalankan haknya; tenant lain tidak dapat diakses atau ditautkan; data sensitif dan foto tetap terlindungi.
- **Kunjungan dan clock-out:** setiap kunjungan yang dicatat memerlukan GPS/selfie; clock-out dapat menggunakan titik berbeda sesuai mode; catatan wajib untuk titik yang ditetapkan sendiri tanpa ACC; titik yang tidak dikunjungi tidak otomatis memblokir clock-out.
- **Tanggal dan perubahan:** reschedule langsung, validitas titik, perubahan setelah punch, overnight, perubahan kebijakan/revokasi dan penutupan occurrence diuji setelah aturan terbuka disetujui.
- **GPS/selfie:** koordinat, radius, akurasi, freshness, MIME palsu, gambar rusak, ukuran, akses privat, dan audit; jangan menyatakan bahwa ini mencegah GPS spoofing atau membuktikan liveness.
- **Failure dan concurrency:** retry identik/berbeda, request paralel nyata, reschedule/revokasi versus punch, rollback setelah penulisan file, kegagalan cleanup dan pemulihan tanpa menghapus foto committed. Jalankan pada MySQL disposable dengan `REPEATABLE-READ`, selain feature/regression SQLite.
- **Migrasi dan kontrak:** fresh migration, constraint tenant-aware, rollback guard, reapply, regresi Phase 1–3, serta kesesuaian OpenAPI dengan route yang benar-benar didaftarkan. Tidak menggunakan database persisten untuk destructive tests.

## 10. Keputusan terbuka sebelum implementasi

1. Cakupan aktivasi masing-masing mode per tenant/karyawan, default yang kompatibel, dan apakah kedua mode dapat digunakan bersamaan.
2. Bentuk dan masa berlaku penugasan, batas reschedule langsung, apakah persetujuan titik/tanggal sebelumnya tetap berlaku, dan apakah perubahan tanggal melewati batas tertentu memerlukan tindakan owner/HR.
3. Batas titik yang dibuat sendiri: siapa yang dapat membuatnya, radius, masa berlaku, kemungkinan penggunaan ulang, dan kontrol penyalahgunaan. Nilai-nilai tersebut belum disetujui.
4. Perilaku saat titik ditolak, dinonaktifkan, dicabut, atau tidak lagi berlaku ketika occurrence terbuka; cara menutup shift tanpa melemahkan keamanan atau mengubah bukti historis.
5. Apakah kunjungan hanya dapat dicatat saat occurrence `clocked_in`, apakah titik yang sama dapat dicatat berulang, serta isi dan batas catatan yang wajib.
6. Matriks hak HR seluruh endpoint HR existing, termasuk dokumen dan informasi sensitif, cara provision/revoke HR, dan hubungan HR dengan employee self-service.
7. Representasi event dan foto kunjungan, aturan idempotency, bentuk endpoint/payload, retensi, serta akses audit. Desain final harus mempertahankan kontrak existing.

**Gate:** keputusan produk di atas tidak menyetujui implementasi otomatis. Selesaikan pertanyaan terbuka, review perubahan otorisasi dan kompatibilitas occurrence, lalu minta persetujuan developer sebelum tahap implementasi.
