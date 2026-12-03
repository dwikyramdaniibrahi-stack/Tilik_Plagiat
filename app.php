<?php
require_once __DIR__ . '/includes/session.php';
requireLogin();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#f5f7fb">
    <meta name="description" content="Tilik membantu mencari kandidat kemiripan makalah dari indeks sumber publik dan meninjau hasilnya.">
    <meta name="csrf-token" content="<?= escapeHtml(csrfToken()) ?>">
    <title>Tilik — Pemeriksa Kemiripan Teks</title>
    <link rel="stylesheet" href="styles.css?v=20261201-clean-search-v1">
    <script src="script.js?v=20261201-clean-search-v1" defer></script>
    <script src="references.js?v=20261201-bounded-search-v1" defer></script>
</head>
<body>
    <header class="site-header">
        <a class="brand" href="#beranda" aria-label="Tilik, kembali ke beranda">
            <span class="brand-mark" aria-hidden="true"><img src="assets/dwiky-logo.png" alt=""></span>
            <span>tilik<span class="brand-period">.</span></span>
        </a>
        <nav class="main-nav" aria-label="Navigasi utama">
            <a href="#cara-kerja">Cara kerja</a>
            <a href="#pemeriksa">Pemeriksa</a>
            <a href="#fitur">Fungsi</a>
        </nav>
        <div class="account-actions">
            <span class="account-name"><?= escapeHtml($_SESSION['display_name'] ?? 'Pengguna') ?></span>
            <?php if (($_SESSION['role'] ?? '') === 'admin'): ?>
                <a class="header-cta" href="admin.php">Admin</a>
            <?php endif; ?>
            <form action="logout.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= escapeHtml(csrfToken()) ?>">
                <button class="header-cta logout-button" type="submit">Keluar <span aria-hidden="true">↗</span></button>
            </form>
        </div>
    </header>

    <main>
        <section class="hero page-width" id="beranda">
            <div class="hero-copy">
                <p class="eyebrow"><span class="eyebrow-dot"></span> RUANG KERJA AKADEMIK</p>
                <h1>Tulis dengan yakin.<br><span>Periksa dengan jernih.</span></h1>
                <p class="hero-description">
                    Telusuri sumber yang mirip dengan naskah, lihat bagian yang cocok,
                    lalu tinjau hasilnya sebelum dikumpulkan.
                </p>
                <a class="button button-primary" href="#pemeriksa">Coba pemeriksa <span aria-hidden="true">↓</span></a>
                <p class="privacy-note"><span aria-hidden="true">⌑</span> Setelah file naskah terbaca, pencarian daring dimulai otomatis. Naskah dikirim ke server Tilik; penyedia pencarian menerima kata kunci dan beberapa frasa pendek, bukan naskah lengkap.</p>
            </div>
            <div class="hero-art" aria-hidden="true">
                <div class="art-orbit orbit-one"></div>
                <div class="art-orbit orbit-two"></div>
                <div class="art-paper paper-back"><span></span><span></span><span></span></div>
                <div class="art-paper paper-front">
                    <span></span><span class="line-highlight"></span><span></span><span></span>
                    <span class="line-highlight short-line"></span><span></span>
                </div>
                <div class="match-bubble"><span class="bubble-check">✓</span> Frasa cocok ditemukan</div>
                <div class="art-spark spark-one">✳</div>
                <div class="art-spark spark-two">✦</div>
            </div>
        </section>

        <section class="checker-section" id="pemeriksa">
            <div class="page-width">
                <div class="section-heading">
                    <div>
                        <p class="eyebrow">PEMERIKSA KEMIRIPAN</p>
                        <h2>Periksa kemiripan naskah</h2>
                    </div>
                </div>

                <div class="text-grid single-document">
                    <article class="text-card">
                        <div class="text-card-heading">
                            <label for="documentText"><span class="step-number">01</span> Makalah yang diperiksa</label>
                            <label class="upload-button" for="fileInput">↑ <span>Unggah jurnal/naskah</span></label>
                            <input id="fileInput" type="file" aria-describedby="uploadHint" hidden>
                        </div>
                        <p class="upload-info" id="uploadHint">PDF hingga 40 halaman, DOCX, TXT, HTML, RTF, MD, CSV, atau foto JPG/PNG/WebP · Maks. 10 MB. Halaman PDF minim teks dicoba dengan OCR; bagian yang mungkin terlewat akan diberi peringatan.</p>
                        <div class="upload-preview" id="filePreview" hidden>
                            <img id="filePreviewImage" alt="" hidden>
                            <div class="upload-file-details">
                                <span class="upload-file-name" id="filePreviewName"></span>
                                <span class="upload-file-size" id="filePreviewSize"></span>
                            </div>
                            <button class="remove-file-button" id="removeFileButton" type="button" aria-label="Hapus file naskah">Hapus file</button>
                        </div>
                        <textarea id="documentText" placeholder="Tempelkan naskah yang ingin diperiksa..." spellcheck="false"></textarea>
                        <p class="upload-status" id="uploadStatus" role="status" aria-live="polite"></p>
                        <div class="text-card-footer">
                            <span id="documentCount">0 kata</span>
                            <span class="input-note">File dibaca di browser; teksnya dikirim untuk pencarian daring</span>
                        </div>
                    </article>
                </div>

                <div class="checker-actions">
                    <p class="helper-text"><span aria-hidden="true">ⓘ</span> Unggah makalah untuk memulai pencarian otomatis, atau tempel teks lalu tekan tombol cari. Tidak perlu teks referensi.</p>
                    <div class="action-buttons">
                        <button class="button button-quiet" id="clearButton" type="button">Bersihkan</button>
                        <button class="button button-primary" id="analyzeButton" type="button">Cari sumber daring <span aria-hidden="true">→</span></button>
                    </div>
                </div>
                <p class="ref-privacy">Semua bagian isi utama dicari bertahap (sekitar 900 unit teks bermakna per bagian) dengan kata kunci dan frasa pendek untuk membantu menemukan salinan. Pencarian dibatasi sekitar dua menit; jika batas tercapai, hasil ditandai parsial dan mungkin belum mencakup seluruh naskah. Tavily dapat memakai kredit bila dikonfigurasi. Sumber: OpenAlex, Crossref, Semantic Scholar, Wikipedia pada bahasa naskah yang terdeteksi dan Inggris, Open Library, Google Books, dan Europe PMC. Jika bahasa tidak terdeteksi dengan yakin, Wikipedia Indonesia dan Inggris digunakan sebagai fallback. Teks artikel Wikipedia yang ditemukan serta teks penuh open-access Europe PMC/PMC dibandingkan bila dapat diambil; sumber lain memakai metadata, abstrak, atau cuplikan. Batas naskah 1.000.000 karakter; ini bukan cakupan seluruh internet.</p>
                <p class="form-message" id="formMessage" role="status" aria-live="polite"></p>

                <section class="global-search-panel ref-section" id="globalSearchPanel" aria-labelledby="globalSearchTitle" tabindex="-1" hidden>
                    <div class="results-heading">
                        <div>
                            <p class="eyebrow">PENELUSURAN SUMBER DARING</p>
                            <h2 id="globalSearchTitle">Hasil pencarian sumber</h2>
                        </div>
                        <div class="summary-downloads" aria-label="Unduh ringkasan analisis">
                            <button class="text-button" id="downloadWordButton" type="button" disabled>Unduh Word <span aria-hidden="true">↓</span></button>
                            <button class="text-button" id="downloadPdfButton" type="button" disabled>Unduh PDF <span aria-hidden="true">↓</span></button>
                        </div>
                    </div>
                    <p class="ref-summary-text" id="globalSearchStatus" role="status" aria-live="polite"></p>
                    <p class="ref-summary-text" id="globalSearchWarnings"></p>
                    <p class="ref-summary-text" id="globalSearchNotice"></p>
                    <div class="search-progress" id="searchProgress" hidden>
                        <progress id="searchProgressBar" max="100" value="0" aria-label="Kemajuan pencarian bagian naskah"></progress>
                        <span id="searchProgressText"></span>
                    </div>
                    <div class="result-grid">
                        <article class="score-card">
                            <p class="result-label">PERKIRAAN KEMIRIPAN PADA SUMBER YANG TERJARING</p>
                            <div class="score-line">
                                <strong id="globalSimilarityValue">0%</strong>
                                <span class="score-status" id="globalSimilarityStatus">Menunggu pencarian</span>
                            </div>
                            <div class="score-track" role="progressbar" aria-label="Perkiraan kemiripan dengan sumber yang ditemukan" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="globalSimilarityProgress">
                                <span id="globalSimilarityBar"></span>
                            </div>
                            <p class="score-caption" id="globalSimilarityCaption"></p>
                        </article>
                        <article class="match-card">
                            <div class="match-card-heading">
                                <div>
                                    <p class="result-label">BAGIAN NASKAH YANG COCOK</p>
                                    <h3 id="globalMatchCount">0 kalimat ditandai</h3>
                                </div>
                            </div>
                            <div class="matched-text" id="globalMatchedText" aria-live="polite"></div>
                        </article>
                    </div>
                    <section class="paper-match-section" aria-labelledby="similarPapersTitle">
                        <div class="results-heading">
                            <div>
                                <p class="eyebrow">PENCARIAN OTOMATIS</p>
                                <h3 id="similarPapersTitle">Makalah dengan isi paling mirip</h3>
                            </div>
                        </div>
                        <p class="ref-summary-text" id="similarPapersStatus" role="status" aria-live="polite">
                            Mencari karya ilmiah dari berbagai bagian naskah; pencarian dibatasi sekitar dua menit. Judul makalah tidak harus sama.
                        </p>
                        <ol class="ref-list" id="similarPaperResults"></ol>
                        <p class="ref-note">
                            Tilik mencoba mengambil teks artikel Wikipedia yang ditemukan dalam bahasa yang terdeteksi dan bahasa Inggris, serta teks penuh artikel open-access Europe PMC/PMC. Deteksi bahasa bersifat perkiraan; jika tidak yakin, pencarian Wikipedia memakai bahasa Indonesia dan Inggris. Jika teks artikel tidak tersedia, perbandingan hanya memakai abstrak/cuplikannya. Skor 100% pada suatu sumber berarti seluruh posisi unit teks isi naskah tercakup oleh frasa identik empat unit berurutan pada teks pembanding sumber itu. Pada bahasa yang memisahkan kata dengan spasi, unit adalah kata; pada beberapa aksara tanpa pemisah kata, unit adalah karakter, sehingga skor bisa kurang akurat. Sumber yang tidak terindeks atau tidak dapat diakses tidak ikut dihitung; ini bukan cakupan seluruh internet atau skor resmi Turnitin.
                        </p>
                    </section>
                    <ol class="ref-list" id="globalSearchResults"></ol>
                    <p class="disclaimer">
                        <strong>Batasan:</strong> Skor menghitung posisi unit teks unik pada isi utama yang tercakup oleh kecocokan empat unit berurutan di teks artikel Wikipedia yang berhasil diambil, teks penuh open-access Europe PMC/PMC, atau—jika teks artikel tidak tersedia—metadata, abstrak, dan cuplikan sumber. Unit berarti kata pada bahasa yang memisahkan kata dengan spasi; untuk beberapa aksara tanpa pemisah kata, unitnya karakter sehingga akurasinya terbatas. Deteksi bahasa Wikipedia bersifat perkiraan; jika tidak yakin, pencarian memakai bahasa Indonesia dan Inggris. Pengambilan artikel Wikipedia dibatasi hingga 500 KB per artikel dan dua kandidat per bahasa pada setiap batch pencarian; teks penuh PMC juga dibatasi dua kandidat per batch. Pencarian berhenti setelah sekitar dua menit, sehingga skor bisa parsial untuk naskah panjang. Posisi yang sama tidak dihitung berulang kali. Semua hasil yang ditemukan ikut dihitung, meski hanya maksimal 35 sumber teratas ditampilkan. Skor 0% berlaku hanya untuk teks pembanding yang berhasil dijaring dan bukan bukti bebas plagiarisme; jika teksnya tidak cukup, skor ditampilkan sebagai “—”. Sumber tak terindeks dan teks lengkap yang tidak dapat diakses tidak ikut dihitung; ini bukan cakupan seluruh internet atau skor resmi Turnitin.
                    </p>
                </section>

                <section class="ref-section" id="referensi-resmi" aria-labelledby="refVerifyTitle">
                    <div class="results-heading">
                        <div>
                            <p class="eyebrow">FITUR TAMBAHAN · OPSIONAL</p>
                            <h2 id="refVerifyTitle">Verifikasi daftar pustaka</h2>
                        </div>
                    </div>
                    <article class="score-card ref-input-card">
                        <label class="ref-label" for="refListText">Daftar pustaka jurnal</label>
                        <p class="upload-info">Tidak diperlukan untuk pencarian kemiripan utama. Jika ingin memeriksa metadata daftar pustaka, tiap entri dicocokkan ke Crossref dan OpenAlex.</p>
                        <textarea id="refListText" placeholder="Ambil dari naskah, atau tempelkan daftar pustaka di sini (satu entri per paragraf)..." spellcheck="false"></textarea>
                        <div class="ref-actions">
                            <button class="button button-quiet" id="refExtractButton" type="button">Ambil dari naskah</button>
                            <button class="button button-primary" id="refVerifyButton" type="button">Verifikasi ke sumber resmi <span aria-hidden="true">→</span></button>
                        </div>
                        <p class="upload-status" id="refStatus" role="status" aria-live="polite"></p>
                        <p class="ref-privacy"><span aria-hidden="true">⌑</span> Untuk fitur ini, hanya judul/DOI daftar pustaka yang dikirim ke Crossref dan OpenAlex; abstrak yang ditemukan dibandingkan dengan makalah di browser.</p>
                    </article>
                    <div class="ref-summary" id="refSummary" hidden></div>
                    <ol class="ref-list" id="refResults"></ol>
                    <p class="disclaimer">
                        <strong>Catatan:</strong> Abstrak resmi hanya mewakili sebagian isi sumber, dan abstrak berbahasa Inggris tidak akan cocok dengan naskah berbahasa Indonesia.
                        Status “Tidak ditemukan” belum berarti referensi palsu: buku, prosiding lokal, dan terbitan baru sering belum terindeks.
                        Gunakan hasil ini sebagai petunjuk tinjauan, bukan vonis plagiarisme.
                    </p>
                </section>
            </div>
        </section>

        <section class="how-section page-width" id="cara-kerja">
            <div class="how-intro">
                <p class="eyebrow">SEDERHANA & TRANSPARAN</p>
                <h2>Bagaimana Tilik bekerja?</h2>
                <p>Gunakan hasil sebagai petunjuk awal untuk meninjau kutipan dan atribusi, bukan sebagai keputusan akhir.</p>
            </div>
            <div class="steps">
                <button class="step-card" type="button" data-step-action="input">
                    <span class="step-icon" aria-hidden="true">01</span>
                    <span class="step-title">Unggah makalah</span>
                    <span class="step-description">Pilih PDF, DOCX, TXT, atau foto. Teks akan dibaca dan diperiksa otomatis.</span>
                    <span class="step-action">Pilih file makalah <span aria-hidden="true">→</span></span>
                </button>
                <button class="step-card" type="button" data-step-action="search">
                    <span class="step-icon" aria-hidden="true">02</span>
                    <span class="step-title">Cari sumber</span>
                    <span class="step-description">Tilik mencari kandidat kemiripan dari indeks sumber yang tersedia.</span>
                    <span class="step-action">Jalankan pencarian ulang <span aria-hidden="true">→</span></span>
                </button>
                <button class="step-card" type="button" data-step-action="results">
                    <span class="step-icon" aria-hidden="true">03</span>
                    <span class="step-title">Tinjau hasil</span>
                    <span class="step-description">Periksa skor indikatif, bagian yang disorot, dan sumber yang ditemukan.</span>
                    <span class="step-action">Buka laporan <span aria-hidden="true">→</span></span>
                </button>
            </div>
        </section>

        <section class="features-section" id="fitur">
            <div class="page-width features-inner">
                <div>
                    <p class="eyebrow">FUNGSI YANG TERSEDIA</p>
                    <h2>Semua yang penting,<br>tanpa yang berlebihan.</h2>
                </div>
                <div class="feature-list">
                    <p><span>✓</span> Sorot bagian makalah yang cocok dengan metadata sumber</p>
                    <p><span>✓</span> Baca jurnal PDF/Word dan OCR tulisan pada foto</p>
                    <p><span>✓</span> Verifikasi daftar pustaka ke Crossref dan OpenAlex, lalu bandingkan abstrak resminya</p>
                    <p><span>✓</span> Cari makalah dengan isi serupa dari indeks karya ilmiah publik</p>
                    <p><span>✓</span> Unduh ringkasan analisis</p>
                    <p><span>✓</span> Akun pribadi untuk mengakses ruang kerja</p>
                </div>
            </div>
        </section>
    </main>

    <footer class="site-footer page-width">
        <a class="brand footer-brand" href="#beranda"><span class="brand-mark" aria-hidden="true"><img src="assets/dwiky-logo.png" alt=""></span><span>tilik<span class="brand-period">.</span></span></a>
        <p>Alat bantu belajar mandiri · Gunakan dengan bertanggung jawab</p>
        <a href="#beranda">Kembali ke atas ↑</a>
    </footer>
</body>
</html>
