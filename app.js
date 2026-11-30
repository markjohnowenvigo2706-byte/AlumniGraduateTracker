document.querySelectorAll('[data-tab]').forEach((tab) => {
    tab.addEventListener('click', () => {
        document.querySelectorAll('[data-tab]').forEach((item) => item.classList.remove('active'));
        document.querySelectorAll('[data-panel]').forEach((panel) => panel.classList.add('hidden'));
        tab.classList.add('active');
        document.querySelector(`[data-panel="${tab.dataset.tab}"]`)?.classList.remove('hidden');
    });
});

const themeToggle = document.querySelector('[data-theme-toggle]');

function updateThemeControl(theme) {
    if (!themeToggle) return;
    const isDark = theme === 'dark';
    themeToggle.setAttribute('aria-label', isDark ? 'Switch to light mode' : 'Switch to dark mode');
    themeToggle.setAttribute('title', isDark ? 'Switch to light mode' : 'Switch to dark mode');
    themeToggle.dataset.theme = theme;
}

updateThemeControl(document.documentElement.dataset.theme || 'light');

themeToggle?.addEventListener('click', () => {
    const nextTheme = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = nextTheme;
    try {
        localStorage.setItem('alumni-theme', nextTheme);
    } catch (error) {
        // The theme still works for this page if browser storage is unavailable.
    }
    updateThemeControl(nextTheme);
});
