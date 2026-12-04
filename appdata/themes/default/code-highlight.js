/*
 * Code highlighting of the default theme: highlights the code blocks of a page that carry one of the labels
 * below with highlight.min.js (loaded with defer right before this file). Never guesses a language; a block
 * stays as it is on any failure.
 */
(function () {
    // label => language; '' means the block stays as it is. A block without one of these labels stays as it is.
    var LABELS = {
        bash: 'bash', sh: 'bash', shell: 'bash', php: 'php', sql: 'sql', javascript: 'javascript',
        js: 'javascript', yaml: 'yaml', yml: 'yaml', apache: 'apache', nginx: 'nginx', ini: 'ini',
        dockerfile: 'dockerfile', xml: 'xml', html: 'xml',
        text: '', plaintext: '', console: ''
    };
    function highlight(hljs, code) {
        var html = code.innerHTML;
        try {
            if (code.children.length) {
                return;
            }
            var language = '';
            var classes = code.className.split(/\s+/);
            for (var i = 0; i < classes.length; i++) {
                var label = /^language-(.+)$/.exec(classes[i]);
                if (label && Object.prototype.hasOwnProperty.call(LABELS, label[1])) {
                    language = LABELS[label[1]];
                    break;
                }
            }
            if (language === '') {
                return;
            }
            var text = code.textContent;
            var result = hljs.highlight(text, {language: language, ignoreIllegals: true});
            code.innerHTML = result.value;
            if (code.textContent !== text) {
                throw new Error('highlighting changed the text');
            }
        } catch (e) {
            code.innerHTML = html;
        }
    }
    function run() {
        try {
            var hljs = window.hljs;
            if (!hljs || !hljs.highlight) {
                return;
            }
            var blocks = document.querySelectorAll('main pre > code');
            for (var i = 0; i < blocks.length; i++) {
                highlight(hljs, blocks[i]);
            }
        } catch (e) {}
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', run);
    } else {
        run();
    }
})();
