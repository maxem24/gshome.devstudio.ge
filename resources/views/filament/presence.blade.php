{{--
    Активность сотрудников (решение 15.12.2026): раз в минуту — «я здесь, смотрю эту страницу».
    Неактивен — вкладка скрыта или 5 минут ни мыши, ни клавиатуры. Только адрес и заголовок страницы.
--}}
<script>
    (() => {
        if (window.__gshomePresence) return;
        window.__gshomePresence = true;

        const tab = sessionStorage.getItem('gshome-tab') || Math.random().toString(36).slice(2, 12);
        sessionStorage.setItem('gshome-tab', tab);
        const idleAfter = 5 * 60 * 1000;
        let lastInput = Date.now();
        ['mousemove', 'keydown', 'scroll', 'click', 'touchstart'].forEach((e) =>
            window.addEventListener(e, () => (lastInput = Date.now()), { passive: true })
        );

        const beat = () => {
            const idle = document.visibilityState !== 'visible' || Date.now() - lastInput > idleAfter;
            fetch(@js (route('presence.beat')), {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': @js (csrf_token()),
                },
                body: JSON.stringify({
                    tab,
                    path: location.pathname + location.search,
                    title: document.title,
                    idle,
                }),
            }).catch(() => {});
        };

        beat();
        setInterval(beat, 60 * 1000);
        document.addEventListener('visibilitychange', beat);
        // Переход внутри панели (wire:navigate) — новая страница без перезагрузки.
        document.addEventListener('livewire:navigated', beat);
    })();
</script>
