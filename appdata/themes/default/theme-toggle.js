/*
 * The colour scheme button of the default theme: switches between light and dark, stores the choice (read
 * again by theme-init.js) and tells the comments (Remark42) about it.
 */
(function () {
    var root = document.documentElement;
    var button = document.getElementById('theme-toggle');
    if (!button) {
        return;
    }
    function shown() {
        return root.getAttribute('data-theme')
            || (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
    }
    button.addEventListener('click', function () {
        var scheme = shown() === 'dark' ? 'light' : 'dark';
        root.setAttribute('data-theme', scheme);
        try {
            localStorage.setItem('theme', scheme);
        } catch (e) {}
        if (window.REMARK42) {
            window.REMARK42.changeTheme(scheme);
        }
    });
    button.hidden = false;
})();
