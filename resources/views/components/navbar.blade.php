@props(['title' => 'Dashboard Monitoring', 'subtitle' => 'RT 01 · 2 node ESP32 diagonal · konsensus jika selisih waktu < 1,5 detik'])

<header class="h-20 bg-[#F3F5F1] px-8 flex items-center justify-between border-b border-brand-border shrink-0">
    <div>
        <h1 class="text-2xl font-bold text-brand-text leading-tight">{{ $title }}</h1>
        <p class="text-xs text-brand-muted mt-0.5">{{ $subtitle }}</p>
    </div>

    <div class="flex items-center gap-4">
        <!-- Live Clock Indicator -->
        <div class="flex items-center gap-2 px-3 py-1.5 rounded-full bg-white border border-brand-border text-xs font-mono font-medium text-brand-text">
            <span id="liveConnectionDot" class="w-2 h-2 rounded-full bg-amber-500"></span>
            <span id="liveConnectionLabel">MENYAMBUNG</span>
            <span class="text-brand-muted" id="realtimeClock">--:--:--</span>
        </div>

        <!-- Tombol Uji Sirine -->
        <button id="btnUjiSirine" onclick="handleUjiSirineClick()" class="px-4 py-2 rounded-xl bg-brand-text hover:bg-black text-white text-xs font-semibold tracking-wide transition flex items-center gap-2 shadow-sm">
            <svg id="iconUjiSirine" class="w-3.5 h-3.5 text-yellow-400" fill="currentColor" viewBox="0 0 20 20"><path d="M10 2a6 6 0 00-6 6v3.586l-.707.707A1 1 0 004 14h12a1 1 0 00.707-1.707L16 11.586V8a6 6 0 00-6-6zM10 18a3 3 0 01-3-3h6a3 3 0 01-3 3z"/></svg>
            <span id="btnUjiSirineText">Uji Sirine</span>
        </button>
    </div>
</header>

<script>
    function updateClock() {
        const el = document.getElementById('realtimeClock');
        if (el) {
            el.textContent = new Date().toLocaleTimeString('id-ID', {
                hour12: false,
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit'
            });
        }
    }
    updateClock();
    setInterval(updateClock, 1000);

    // ═══ Logika Tombol Uji Sirine (60 Detik) ═══
    let ujiSirineTimer = null;
    let ujiSirineRemaining = 0;
    let isUjiSirineLoading = false;

    function renderUjiSirineActive(seconds) {
        const btn = document.getElementById('btnUjiSirine');
        const icon = document.getElementById('iconUjiSirine');
        const text = document.getElementById('btnUjiSirineText');
        if (!btn || !text) return;

        btn.className = 'px-4 py-2 rounded-xl bg-blue-600 hover:bg-red-600 text-white text-xs font-bold tracking-wide transition flex items-center gap-2 shadow-md animate-pulse';
        if (icon) {
            icon.outerHTML = '<span id="iconUjiSirine" class="w-2.5 h-2.5 rounded-full bg-white animate-ping"></span>';
        }
        text.textContent = `Sirine Aktif (${seconds}s)`;
    }

    function renderUjiSirineInactive() {
        if (ujiSirineTimer) {
            clearInterval(ujiSirineTimer);
            ujiSirineTimer = null;
        }
        ujiSirineRemaining = 0;
        const btn = document.getElementById('btnUjiSirine');
        const icon = document.getElementById('iconUjiSirine');
        const text = document.getElementById('btnUjiSirineText');
        if (!btn || !text) return;

        btn.className = 'px-4 py-2 rounded-xl bg-brand-text hover:bg-black text-white text-xs font-semibold tracking-wide transition flex items-center gap-2 shadow-sm';
        if (icon) {
            icon.outerHTML = '<svg id="iconUjiSirine" class="w-3.5 h-3.5 text-yellow-400" fill="currentColor" viewBox="0 0 20 20"><path d="M10 2a6 6 0 00-6 6v3.586l-.707.707A1 1 0 004 14h12a1 1 0 00.707-1.707L16 11.586V8a6 6 0 00-6-6zM10 18a3 3 0 01-3-3h6a3 3 0 01-3 3z"/></svg>';
        }
        text.textContent = 'Uji Sirine';
    }

    function startLocalCountdown(seconds) {
        if (ujiSirineTimer) clearInterval(ujiSirineTimer);
        ujiSirineRemaining = seconds;
        renderUjiSirineActive(ujiSirineRemaining);

        ujiSirineTimer = setInterval(() => {
            ujiSirineRemaining--;
            if (ujiSirineRemaining <= 0) {
                renderUjiSirineInactive();
            } else {
                renderUjiSirineActive(ujiSirineRemaining);
            }
        }, 1000);
    }

    window.syncUjiSirineState = function(isActive, remaining) {
        if (isActive && remaining > 0) {
            if (!ujiSirineTimer || Math.abs(ujiSirineRemaining - remaining) > 2) {
                startLocalCountdown(remaining);
            }
        } else if (!isActive && ujiSirineTimer) {
            renderUjiSirineInactive();
        }
    };

    async function handleUjiSirineClick() {
        if (isUjiSirineLoading) return;
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;

        if (ujiSirineRemaining > 0) {
            if (confirm('Uji sirine sedang aktif. Apakah Anda ingin menghentikannya sekarang?')) {
                isUjiSirineLoading = true;
                try {
                    const resp = await fetch('{{ route("dashboard.uji-sirine.stop") }}', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken
                        }
                    });
                    if (resp.ok) {
                        renderUjiSirineInactive();
                    }
                } catch (e) {
                    console.error('Stop uji sirine error:', e);
                } finally {
                    isUjiSirineLoading = false;
                }
            }
            return;
        }

        isUjiSirineLoading = true;
        const text = document.getElementById('btnUjiSirineText');
        if (text) text.textContent = 'Mengaktifkan...';

        try {
            const resp = await fetch('{{ route("dashboard.uji-sirine") }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                }
            });
            const data = await resp.json();
            if (resp.ok && data.success) {
                startLocalCountdown(60);
            } else {
                alert(data.message || 'Gagal mengaktifkan mode uji sirine.');
                renderUjiSirineInactive();
            }
        } catch (e) {
            console.error('Uji sirine trigger error:', e);
            renderUjiSirineInactive();
        } finally {
            isUjiSirineLoading = false;
        }
    }
</script>