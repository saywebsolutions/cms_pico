/*
 * Colour scheme of the default theme, before the stylesheet: applies the visitor's stored choice (see
 * theme-toggle.js) so the page never flashes in the other scheme. Loaded without defer in <head>.
 */
try {
    const theme = localStorage.getItem('theme');
    if (theme === 'light' || theme === 'dark') {
        document.documentElement.setAttribute('data-theme', theme);
    }
} catch (e) {}
