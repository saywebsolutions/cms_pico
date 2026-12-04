/*
 * Configuration of the comments (Remark42) of a post, from the data-host and data-site-id attributes of
 * #remark42. Loaded with defer right before Remark42's embed.js (also defer), so it runs first.
 */
(function () {
    var element = document.getElementById('remark42');
    if (!element) {
        return;
    }
    window.remark_config = {
        host: element.getAttribute('data-host') || '',
        site_id: element.getAttribute('data-site-id') || '',
        url: window.location.origin + window.location.pathname,
        theme: document.documentElement.getAttribute('data-theme')
            || (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'),
        locale: 'sv-SE'
    };
})();
