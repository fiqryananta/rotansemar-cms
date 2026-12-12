{{--
    Loading bar tipis di atas halaman, muncul saat halaman dimuat atau saat
    pengguna pindah halaman. Warnanya marun primary (#7f2b23).

    Aplikasi ini multi-halaman (setiap navigasi memuat ulang dokumen), jadi bar
    ditampilkan dua kali: sekali di halaman lama saat link/form diklik, dan lagi
    di halaman baru selama asetnya dimuat. Gayanya ditulis inline (bukan di
    app.css) supaya bar sudah terlihat pada paint pertama, sebelum stylesheet
    hasil build selesai dimuat.
--}}
<div id="loading-bar" aria-hidden="true"></div>

<style>
    #loading-bar {
        position: fixed;
        top: 0;
        left: 0;
        z-index: 99999;
        width: 100%;
        height: 3px;
        transform: scaleX(0);
        transform-origin: left center;
        background: linear-gradient(90deg, #a34a3f 0%, #7f2b23 100%);
        box-shadow: 0 0 10px rgba(127, 43, 35, 0.55);
        opacity: 0;
        pointer-events: none;
        transition:
            transform 0.25s ease-out,
            opacity 0.35s ease-out;
    }

    #loading-bar.is-active {
        opacity: 1;
    }
</style>

<script>
    (function () {
        var bar = document.getElementById('loading-bar');
        if (!bar) return;

        var timer = null;
        var watchdog = null;
        var active = false;
        var progress = 0;

        function render() {
            bar.style.transform = 'scaleX(' + progress + ')';
        }

        function start() {
            if (active) return;

            clearInterval(timer);
            clearTimeout(watchdog);
            active = true;
            progress = 0.08;
            render();
            bar.classList.add('is-active');

            // Naik cepat lalu melambat dan berhenti di 90% -- sisanya baru
            // dituntaskan saat halaman benar-benar selesai dimuat.
            timer = setInterval(function () {
                if (progress < 0.9) {
                    progress += (0.9 - progress) * 0.08;
                    render();
                }
            }, 120);

            // Pengaman: sebagian navigasi tidak memuat ulang dokumen (mis. unduhan)
            // atau gagal di tengah jalan. Jangan biarkan bar menggantung selamanya.
            watchdog = setTimeout(finish, 15000);
        }

        function finish() {
            if (!active) return;

            clearInterval(timer);
            clearTimeout(watchdog);
            active = false;
            progress = 1;
            render();
            bar.classList.remove('is-active');

            // Setelah memudar, kembalikan ke nol tanpa animasi supaya load
            // berikutnya mulai dari kiri lagi.
            setTimeout(function () {
                bar.style.transition = 'none';
                progress = 0;
                render();
                void bar.offsetWidth;
                bar.style.transition = '';
            }, 400);
        }

        // Muat awal halaman.
        start();
        window.addEventListener('load', finish);

        // Klik link internal: tampilkan bar sebelum browser pindah halaman.
        // Dipasang di window (bukan document) supaya berjalan paling akhir,
        // setelah handler halaman sempat membatalkan navigasi lewat
        // preventDefault -- mis. link yang sebenarnya membuka modal.
        window.addEventListener('click', function (event) {
            if (
                event.defaultPrevented ||
                event.button !== 0 ||
                event.metaKey ||
                event.ctrlKey ||
                event.shiftKey ||
                event.altKey ||
                !(event.target instanceof Element)
            ) {
                return;
            }

            var link = event.target.closest('a');
            if (!link) return;

            var href = link.getAttribute('href');
            if (!href || href.charAt(0) === '#' || link.target === '_blank' || link.hasAttribute('download')) return;
            if (link.origin !== window.location.origin) return;
            if (link.closest('[data-no-loading]')) return;

            start();
        });

        // Submit form. Form yang dicegat dialog konfirmasi sudah ditandai
        // defaultPrevented oleh listener capture di layout. Form unduhan diberi
        // data-no-loading karena tidak memuat ulang halaman.
        window.addEventListener('submit', function (event) {
            if (event.defaultPrevented) return;
            if (!(event.target instanceof HTMLFormElement)) return;
            if (event.target.closest('[data-no-loading]')) return;
            start();
        });

        // Jaring pengaman untuk navigasi yang tidak lewat klik/submit, misalnya
        // form.submit() dari dialog konfirmasi.
        window.addEventListener('beforeunload', start);
    })();
</script>
