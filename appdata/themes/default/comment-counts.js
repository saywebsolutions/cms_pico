/*
 * Comment counts for the posts in a list: one request to Remark42 from the visitor's browser for all items with a
 * data-comments-thread link. The thread URL is the link's origin + pathname, as comments.js gives Remark42.
 * The endpoint and the texts come from the data-endpoint, data-text-one and data-text-other attributes of the
 * <script> element that loads this file.
 */
(function () {
    var script = document.currentScript;
    if (!script) {
        return;
    }
    var endpoint = script.getAttribute('data-endpoint') || '';
    var texts = {
        one: script.getAttribute('data-text-one') || '',
        other: script.getAttribute('data-text-other') || ''
    };
    try {
        var items = document.querySelectorAll('[data-comments-thread]');
        var byThread = Object.create(null);
        var urls = [];
        Array.prototype.forEach.call(items, function (item) {
            var href = item.getAttribute('data-comments-thread');
            var u = new URL(href, location.href);
            var thread = u.origin + u.pathname;
            if (!byThread[thread]) {
                byThread[thread] = [];
                urls.push(thread);
            }
            byThread[thread].push(item);
        });
        if (!endpoint || !urls.length || !window.fetch) {
            return;
        }
        fetch(endpoint, {
            method: 'POST',
            headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(urls)
        }).then(function (r) {
            return r.ok ? r.json() : [];
        }).then(function (counts) {
            if (!Array.isArray(counts)) {
                return;
            }
            counts.forEach(function (entry) {
                var count = entry && Number(entry.count);
                if (!(count >= 1) || !Object.prototype.hasOwnProperty.call(byThread, entry.url)) {
                    return;
                }
                byThread[entry.url].forEach(function (item) {
                    var link = document.createElement('a');
                    link.className = 'comment-count';
                    link.href = item.getAttribute('data-comments-thread') + '#comments';
                    link.textContent = count === 1 ? texts.one : texts.other.replace('%d', String(count));
                    item.appendChild(document.createTextNode(' · '));
                    item.appendChild(link);
                });
            });
        }).catch(function () {});
    } catch (e) {}
})();
