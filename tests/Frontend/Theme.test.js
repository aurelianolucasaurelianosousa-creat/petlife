import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { bindThemeToggle, initializeTheme } from '../../resources/js/Modules/Theme/theme.js';

const { createInertiaApp } = vi.hoisted(() => ({
    createInertiaApp: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    createInertiaApp,
}));

describe('global theme preference', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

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

    it('does not access browser globals while initializing during SSR', async () => {
        vi.resetModules();
        vi.stubGlobal('window', undefined);
        vi.stubGlobal('document', undefined);

        await expect(import('../../resources/js/app.js')).resolves.toBeDefined();

        expect(createInertiaApp).toHaveBeenCalledOnce();

        const theme = await import('../../resources/js/Modules/Theme/theme.js');

        expect(() => theme.initializeTheme()).not.toThrow();
        expect(() => theme.toggleTheme()).not.toThrow();
        expect(() => theme.bindThemeToggle(null)).not.toThrow();
    });

    it('applies the saved theme and binds the toggle before starting Inertia in the browser', async () => {
        vi.resetModules();
        window.localStorage.setItem('petlife-theme', 'dark');

        const button = document.createElement('button');
        const icon = document.createElement('span');
        icon.dataset.themeIcon = '';
        button.append(icon);
        button.dataset.themeToggle = '';
        document.body.append(button);

        createInertiaApp.mockImplementation(() => {
            expect(document.documentElement.classList.contains('dark')).toBe(true);
            expect(button.getAttribute('aria-pressed')).toBe('true');
        });

        await import('../../resources/js/app.js');

        expect(createInertiaApp).toHaveBeenCalledOnce();

        button.click();

        expect(window.localStorage.getItem('petlife-theme')).toBe('light');
        expect(document.documentElement.classList.contains('dark')).toBe(false);
    });
});
