const storageKey = 'petlife-theme';
let currentTheme = 'light';

function isBrowser() {
    return typeof window !== 'undefined' && typeof document !== 'undefined';
}

function applyTheme(theme) {
    currentTheme = theme;

    if (!isBrowser()) {
        return;
    }

    document.documentElement.classList.toggle('dark', theme === 'dark');
    document.documentElement.style.colorScheme = theme;
}

function renderToggle(button) {
    const icon = button.querySelector('[data-theme-icon]');

    if (!icon) {
        throw new Error('The theme toggle requires an icon element.');
    }

    const isDark = currentTheme === 'dark';
    button.setAttribute('aria-pressed', String(isDark));
    button.setAttribute('aria-label', `Ativar tema ${isDark ? 'claro' : 'escuro'}`);
    icon.textContent = isDark ? '☀️' : '🌙';
}

export function initializeTheme() {
    if (!isBrowser()) {
        return;
    }

    const storedTheme = window.localStorage.getItem(storageKey);

    applyTheme(storedTheme === 'dark' ? 'dark' : 'light');
}

export function toggleTheme() {
    if (!isBrowser()) {
        return;
    }

    const theme = currentTheme === 'dark' ? 'light' : 'dark';

    applyTheme(theme);
    window.localStorage.setItem(storageKey, theme);
}

export function bindThemeToggle(button) {
    if (!isBrowser() || !button) {
        return;
    }

    renderToggle(button);
    button.addEventListener('click', () => {
        toggleTheme();
        renderToggle(button);
    });
}
