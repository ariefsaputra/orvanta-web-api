<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" content="ORVANTA membantu bisnis menata data karyawan, kehadiran, dan proses kerja dalam satu fondasi HRIS.">
        <meta name="theme-color" content="#f7f8f2">
        <title>ORVANTA — Ruang kerja yang lebih tertata</title>
        <style>
            :root {
                color-scheme: light;
                --ink: #1d302d;
                --muted: #64746d;
                --green: #245c4b;
                --lime: #d7ed9f;
                --paper: #f7f8f2;
                --line: #e3e9dc;
            }

            *, *::before, *::after { box-sizing: border-box; }
            html { scroll-behavior: smooth; }
            body { margin: 0; background: var(--paper); color: var(--ink); font-family: "Segoe UI", Arial, sans-serif; -webkit-font-smoothing: antialiased; }
            a { color: inherit; text-decoration: none; }
            a:focus-visible { outline: 3px solid #7ba949; outline-offset: 4px; }
            .container { width: min(1120px, calc(100% - 48px)); margin: 0 auto; }
            .site-header { border-bottom: 1px solid rgba(29, 48, 45, .08); }
            .nav { min-height: 82px; display: flex; align-items: center; justify-content: space-between; gap: 24px; }
            .brand { display: inline-flex; align-items: center; gap: 10px; font-size: 19px; font-weight: 800; letter-spacing: .08em; }
            .brand-mark { width: 32px; height: 32px; display: grid; place-items: center; background: var(--green); color: white; border-radius: 10px; font-size: 17px; letter-spacing: 0; }
            .nav-links { display: flex; align-items: center; gap: 32px; color: #53655d; font-size: 14px; font-weight: 600; }
            .nav-links a:hover, .footer-links a:hover { color: var(--green); }
            .button { display: inline-flex; align-items: center; justify-content: center; gap: 12px; min-height: 52px; padding: 0 22px; border: 1px solid transparent; border-radius: 9px; font-size: 14px; font-weight: 700; transition: background .2s, transform .2s; }
            .button:hover { transform: translateY(-2px); }
            .button-dark { background: var(--green); color: white; }
            .button-dark:hover { background: #193f34; }
            .button-outline { border-color: #ccd8c8; background: transparent; }
            .button-outline:hover { background: #edf2e8; }
            .nav-button { min-height: 42px; padding: 0 18px; }
            .hero { display: grid; grid-template-columns: 1.02fr .98fr; align-items: center; gap: 72px; padding: 100px 0 104px; }
            .eyebrow { display: inline-flex; align-items: center; gap: 9px; color: var(--green); font-size: 11px; font-weight: 800; letter-spacing: .13em; text-transform: uppercase; }
            .eyebrow::before { content: ""; width: 8px; height: 8px; border-radius: 50%; background: #87b75f; }
            h1, h2, h3, p { margin: 0; }
            h1 { max-width: 620px; margin-top: 24px; font-size: clamp(44px, 5.3vw, 68px); font-weight: 700; letter-spacing: -.055em; line-height: 1.09; }
            h1 span { color: #689756; }
            .hero-copy { max-width: 475px; margin-top: 25px; color: var(--muted); font-size: 17px; line-height: 1.75; }
            .hero-actions { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 33px; }
            .hero-note { display: flex; align-items: center; gap: 9px; margin-top: 28px; color: #75857b; font-size: 12px; }
            .hero-note::before { content: ""; width: 20px; height: 1px; background: #a7bba4; }
            .visual { position: relative; min-height: 440px; display: flex; align-items: center; justify-content: center; overflow: hidden; border-radius: 18px; background: #e5eddb; }
            .visual::before, .visual::after { content: ""; position: absolute; border: 1px solid rgba(66, 104, 76, .12); border-radius: 50%; }
            .visual::before { width: 440px; height: 440px; }
            .visual::after { width: 350px; height: 350px; }
            .visual-card { position: relative; z-index: 1; width: min(330px, calc(100% - 70px)); padding: 25px; border: 1px solid rgba(255,255,255,.8); border-radius: 14px; background: #fff; box-shadow: 0 25px 65px rgba(48, 77, 54, .13); transform: rotate(-3deg); }
            .visual-top { display: flex; align-items: center; justify-content: space-between; padding-bottom: 20px; border-bottom: 1px solid #edf0e9; }
            .visual-label { color: #849188; font-size: 10px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; }
            .visual-dot { width: 9px; height: 9px; border-radius: 50%; background: #a9cf79; }
            .visual-heading { margin-top: 22px; font-size: 21px; font-weight: 700; letter-spacing: -.04em; }
            .visual-subtitle { margin-top: 6px; color: #89978e; font-size: 12px; }
            .visual-list { display: grid; gap: 10px; margin-top: 22px; }
            .visual-row { display: flex; align-items: center; gap: 12px; padding: 13px; border: 1px solid #edf1e9; border-radius: 9px; }
            .visual-icon, .feature-icon { display: grid; place-items: center; flex: none; color: var(--green); background: #edf4e5; }
            .visual-icon { width: 37px; height: 37px; border-radius: 9px; }
            .visual-icon svg, .feature-icon svg { width: 20px; height: 20px; fill: none; stroke: currentColor; stroke-width: 1.7; stroke-linecap: round; stroke-linejoin: round; }
            .visual-row strong { display: block; font-size: 12px; }
            .visual-row small { display: block; margin-top: 4px; color: #89978e; font-size: 11px; }
            .visual-tag { position: absolute; z-index: 2; right: 22px; bottom: 42px; padding: 12px 15px; border-radius: 9px; background: var(--green); color: white; box-shadow: 0 12px 30px rgba(36, 92, 75, .2); font-size: 11px; font-weight: 700; }
            .visual-tag span { color: var(--lime); margin-right: 7px; }
            .strip { padding: 26px 0; border-top: 1px solid var(--line); border-bottom: 1px solid var(--line); }
            .strip-inner { display: flex; align-items: center; justify-content: space-between; gap: 25px; }
            .strip-label { max-width: 240px; color: #87958a; font-size: 11px; font-weight: 700; letter-spacing: .09em; line-height: 1.5; text-transform: uppercase; }
            .strip-items { display: flex; flex-wrap: wrap; gap: 36px; color: #5b7060; font-size: 14px; font-weight: 700; }
            .strip-items span::before { content: "+"; margin-right: 9px; color: #8aae78; }
            .section { padding: 112px 0; }
            .section-heading { display: flex; align-items: end; justify-content: space-between; gap: 30px; margin-bottom: 46px; }
            .section-heading h2, .closing h2 { max-width: 600px; margin-top: 17px; font-size: clamp(32px, 3.8vw, 47px); letter-spacing: -.045em; line-height: 1.16; }
            .section-heading p { max-width: 350px; color: var(--muted); font-size: 15px; line-height: 1.75; }
            .features { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; }
            .feature { min-height: 230px; padding: 28px; border: 1px solid var(--line); border-radius: 12px; background: #fff; }
            .feature-icon { width: 46px; height: 46px; border-radius: 11px; }
            .feature h3 { margin-top: 28px; font-size: 17px; letter-spacing: -.02em; }
            .feature p { margin-top: 12px; color: var(--muted); font-size: 14px; line-height: 1.7; }
            .closing { display: flex; justify-content: space-between; align-items: center; gap: 40px; padding: 54px 60px; border-radius: 16px; background: #244e40; color: #fff; }
            .closing .eyebrow { color: #d0e9a1; }
            .closing h2 { max-width: 650px; margin-top: 15px; }
            .closing p { max-width: 560px; margin-top: 15px; color: #c4d6ca; font-size: 15px; line-height: 1.7; }
            .button-light { flex: none; background: var(--lime); color: #244e40; }
            .button-light:hover { background: #e5f4bc; }
            footer { padding: 64px 0 34px; }
            .footer-inner { display: flex; justify-content: space-between; align-items: end; gap: 24px; padding-top: 30px; border-top: 1px solid var(--line); }
            .footer-copy { margin-top: 10px; color: #829087; font-size: 12px; }
            .footer-links { display: flex; gap: 24px; color: #718078; font-size: 12px; font-weight: 600; }
            @media (max-width: 800px) {
                .hero { grid-template-columns: 1fr; gap: 45px; padding: 72px 0; }
                .visual { min-height: 390px; }
                .section { padding: 80px 0; }
                .section-heading { align-items: start; flex-direction: column; }
                .features { grid-template-columns: 1fr; }
                .feature { min-height: 0; }
                .closing { align-items: start; flex-direction: column; padding: 40px; }
            }
            @media (max-width: 560px) {
                .container { width: min(100% - 36px, 1120px); }
                .nav { min-height: 70px; }
                .nav-links { gap: 16px; font-size: 12px; }
                .nav-button { display: none; }
                .hero { padding: 62px 0; }
                h1 { font-size: 43px; }
                .hero-copy { font-size: 15px; }
                .visual { min-height: 350px; }
                .visual-tag { right: 12px; bottom: 24px; }
                .strip-inner, .footer-inner { align-items: start; flex-direction: column; }
                .strip-items { gap: 14px 22px; }
                .section { padding: 68px 0; }
                .closing { padding: 32px 26px; }
            }
            @media (prefers-reduced-motion: reduce) {
                html { scroll-behavior: auto; }
                .button { transition: none; }
                .button:hover { transform: none; }
            }
        </style>
    </head>
    <body>
        <header class="site-header">
            <nav class="container nav" aria-label="Navigasi utama">
                <a class="brand" href="#beranda" aria-label="ORVANTA, kembali ke beranda"><span class="brand-mark" aria-hidden="true">O</span>ORVANTA</a>
                <div class="nav-links">
                    <a href="#fitur">Fitur</a>
                    <a href="#tentang">Tentang</a>
                    <a class="button button-dark nav-button" href="#mulai">Kenali ORVANTA <span aria-hidden="true">↗</span></a>
                </div>
            </nav>
        </header>

        <main id="beranda">
            <section class="container hero" aria-labelledby="hero-title">
                <div>
                    <span class="eyebrow">Fondasi HR untuk bisnis Anda</span>
                    <h1 id="hero-title">Lebih dekat dengan <span>cara kerja yang lebih baik.</span></h1>
                    <p class="hero-copy">Kelola informasi karyawan dan proses HR dengan lebih tertata, agar Anda punya lebih banyak ruang untuk fokus pada orang-orang di balik bisnis Anda.</p>
                    <div class="hero-actions">
                        <a class="button button-dark" href="#fitur">Jelajahi ORVANTA <span aria-hidden="true">↗</span></a>
                        <a class="button button-outline" href="#tentang">Tentang kami <span aria-hidden="true">→</span></a>
                    </div>
                    <p class="hero-note">Dibangun untuk perjalanan bisnis yang terus berkembang</p>
                </div>
                <div class="visual" aria-label="Ilustrasi area kerja ORVANTA">
                    <div class="visual-card">
                        <div class="visual-top"><span class="visual-label">Ruang kerja ORVANTA</span><span class="visual-dot"></span></div>
                        <div class="visual-heading">Semua lebih tertata.</div>
                        <div class="visual-subtitle">Satu fondasi untuk kebutuhan tim Anda.</div>
                        <div class="visual-list">
                            <div class="visual-row">
                                <span class="visual-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3"></circle><path d="M5 20v-1a7 7 0 0 1 14 0v1"></path></svg></span>
                                <div><strong>Data karyawan</strong><small>Informasi dalam satu tempat</small></div>
                            </div>
                            <div class="visual-row">
                                <span class="visual-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8"></circle><path d="M12 8v4l3 2"></path></svg></span>
                                <div><strong>Kehadiran</strong><small>Catat aktivitas kerja tim</small></div>
                            </div>
                            <div class="visual-row">
                                <span class="visual-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="6" width="16" height="14" rx="2"></rect><path d="M8 4v4M16 4v4M4 10h16"></path></svg></span>
                                <div><strong>Jadwal kerja</strong><small>Atur jadwal dengan lebih rapi</small></div>
                            </div>
                        </div>
                    </div>
                    <div class="visual-tag"><span aria-hidden="true">✦</span> Bertumbuh bersama tim</div>
                </div>
            </section>

            <div class="strip">
                <div class="container strip-inner">
                    <p class="strip-label">Satu fondasi untuk kebutuhan HR Anda</p>
                    <div class="strip-items"><span>Data karyawan</span><span>Kehadiran</span><span>Jadwal kerja</span></div>
                </div>
            </div>

            <section class="section container" id="fitur" aria-labelledby="features-title">
                <div class="section-heading">
                    <div><span class="eyebrow">Dibuat untuk tim Anda</span><h2 id="features-title">Hal-hal penting, dalam satu tempat.</h2></div>
                    <p>Mulai dari informasi karyawan hingga aktivitas kerja sehari-hari, ORVANTA membantu membangun proses yang lebih teratur.</p>
                </div>
                <div class="features">
                    <article class="feature">
                        <span class="feature-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3"></circle><path d="M5 20v-1a7 7 0 0 1 14 0v1"></path></svg></span>
                        <h3>Informasi karyawan</h3>
                        <p>Kelola data dan struktur organisasi sebagai fondasi yang rapi untuk tim Anda.</p>
                    </article>
                    <article class="feature">
                        <span class="feature-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8"></circle><path d="M12 8v4l3 2"></path></svg></span>
                        <h3>Kehadiran lebih tertata</h3>
                        <p>Catat kehadiran dan kelola informasi lokasi kerja dalam alur yang terhubung.</p>
                    </article>
                    <article class="feature">
                        <span class="feature-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="6" width="16" height="14" rx="2"></rect><path d="M8 4v4M16 4v4M4 10h16"></path></svg></span>
                        <h3>Jadwal kerja</h3>
                        <p>Atur shift dan jadwal untuk mendukung kebutuhan kerja tim yang berbeda.</p>
                    </article>
                </div>
            </section>

            <section class="container" id="tentang" aria-labelledby="about-title">
                <div class="closing" id="mulai">
                    <div>
                        <span class="eyebrow">Tentang ORVANTA</span>
                        <h2 id="about-title">Bisnis yang bertumbuh dimulai dari tim yang terhubung.</h2>
                        <p>ORVANTA adalah platform HRIS yang sedang dikembangkan untuk membantu bisnis membangun pengelolaan tim yang lebih sederhana dan terstruktur.</p>
                    </div>
                    <a class="button button-light" href="#beranda">Kembali ke atas <span aria-hidden="true">↑</span></a>
                </div>
            </section>
        </main>

        <footer>
            <div class="container footer-inner">
                <div><a class="brand" href="#beranda"><span class="brand-mark" aria-hidden="true">O</span>ORVANTA</a><p class="footer-copy">Ruang kerja yang lebih tertata, untuk tim yang terus bertumbuh.</p></div>
                <div class="footer-links"><a href="#fitur">Fitur</a><a href="#tentang">Tentang</a></div>
            </div>
        </footer>
    </body>
</html>
