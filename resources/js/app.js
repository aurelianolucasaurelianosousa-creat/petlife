import { createInertiaApp } from '@inertiajs/vue3';
import { bindThemeToggle, initializeTheme } from './Modules/Theme/theme.js';

initializeTheme();
bindThemeToggle(document.querySelector('[data-theme-toggle]'));
createInertiaApp();
