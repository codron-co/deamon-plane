{{--
    Appearance before the first paint. Same rules as the CMS admin (admin/partials/theme-boot): localStorage "theme" is
    light | dark | semi-dark | system and an empty key means semi-dark. A signed-in user's saved choice wins and is
    written to that key, so public/js/deamon/ui-shell.js runs unchanged.

    $themeSidebar: does the screen have the menu. Screens without it (sign-in, customer pages) draw semi-dark as light.
--}}
<script>
    (() => {
        const saved = @json($themeSaved ?? null);
        let theme = saved;
        try {
            if (saved) {
                localStorage.setItem('theme', saved);
            } else {
                theme = localStorage.getItem('theme');
            }
        } catch (error) {
            // Storage is off: the saved or default appearance.
        }
        theme = ['light', 'dark', 'semi-dark', 'system'].includes(theme) ? theme : 'semi-dark';
        const dark = theme === 'dark' || (theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
        const root = document.documentElement;
        root.classList.toggle('dark', dark);
        root.classList.toggle('light', !dark);
@if ($themeSidebar ?? false)
        root.classList.toggle('semi-dark', theme === 'semi-dark');
@endif
        root.style.colorScheme = dark ? 'dark' : 'light';
        root.dataset.theme = theme;
    })();
</script>
