import { createInertiaApp } from '@inertiajs/vue3';
import { bindThemeToggle, initializeTheme } from './Modules/Theme/theme.js';

if (typeof window !== 'undefined' && typeof document !== 'undefined') {
    initializeTheme();
    bindThemeToggle(document.querySelector('[data-theme-toggle]'));
}

createInertiaApp();
