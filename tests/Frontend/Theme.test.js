import { beforeEach, describe, expect, it } from 'vitest';
import { bindThemeToggle, initializeTheme } from '../../resources/js/Modules/Theme/theme.js';

describe('global theme preference', () => {
    beforeEach(() => {
        window.localStorage.clear();
        document.documentElement.className = '';
        document.documentElement.style.colorScheme = '';
        document.body.innerHTML = '';
        initializeTheme();
    });

    function createToggle() {
        const button = document.createElement('button');
        const icon = document.createElement('span');
        icon.dataset.themeIcon = '';
        button.append(icon);
        document.body.append(button);
        bindThemeToggle(button);

        return button;
    }

    it('toggles between light and dark and persists the selection', () => {
        const button = createToggle();

        expect(button.getAttribute('aria-pressed')).toBe('false');
        button.click();

        expect(button.getAttribute('aria-pressed')).toBe('true');
        expect(button.getAttribute('aria-label')).toBe('Ativar tema claro');
        expect(window.localStorage.getItem('petlife-theme')).toBe('dark');
        expect(document.documentElement.classList.contains('dark')).toBe(true);
        expect(document.documentElement.style.colorScheme).toBe('dark');

        button.click();

        expect(button.getAttribute('aria-pressed')).toBe('false');
        expect(window.localStorage.getItem('petlife-theme')).toBe('light');
        expect(document.documentElement.classList.contains('dark')).toBe(false);
    });

    it('restores a saved preference globally after initialization', () => {
        window.localStorage.setItem('petlife-theme', 'dark');
        initializeTheme();
        const button = createToggle();

        expect(button.getAttribute('aria-pressed')).toBe('true');
        expect(button.getAttribute('aria-label')).toBe('Ativar tema claro');
        expect(document.documentElement.classList.contains('dark')).toBe(true);
        expect(document.documentElement.style.colorScheme).toBe('dark');
    });
});
