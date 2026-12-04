/*
 * Search of the default theme: loads the website's search.json (every listed post with its plain text) once,
 * when the visitor first types or arrives with ?q=, and searches it in the browser; no request carries the
 * query. Results are built with DOM methods and textContent only; nothing the visitor typed and no post text
 * is ever inserted as HTML, and the query never goes into a regular expression.
 *
 * Matching ignores case and a query word also finds longer words that start with it. Posts with more of the
 * query words come first; among equals a match in the title ranks above one in the tags or description,
 * then newer posts first (search.json lists them newest first).
 */
(function () {
    'use strict';

    var DELAY = 300;
    var MIN_LENGTH = 2;
    var MAX_RESULTS = 50;
    var MAX_TERMS = 8;
    var MAX_QUERY_LENGTH = 100;
    var SNIPPET_LENGTH = 160;
    // a word, as search.json's text is split into words
    var WORD = /[\p{L}\p{N}]+/gu;

    var form = document.getElementById('search-form');
    var input = document.getElementById('search-input');
    var results = document.getElementById('search-results');
    if (!form || !input || !results || !window.fetch) {
        return;
    }

    var endpoint = form.getAttribute('data-endpoint') || '';
    var noResultsText = form.getAttribute('data-no-results') || '';
    var errorText = form.getAttribute('data-error') || '';
    var timer = null;
    // the prepared posts once search.json is loaded, and the pending request while it loads
    var posts = null;
    var loading = null;

    function clear() {
        while (results.firstChild) {
            results.removeChild(results.firstChild);
        }
    }

    function message(text) {
        clear();
        var p = document.createElement('p');
        p.textContent = text;
        results.appendChild(p);
    }

    function str(value) {
        return (typeof value === 'string') ? value : '';
    }

    // the lowercased words of a text, with their positions in it
    function words(text) {
        var list = [];
        var match;
        WORD.lastIndex = 0;
        while ((match = WORD.exec(text)) !== null) {
            list.push({ word: match[0].toLowerCase(), index: match.index });
        }
        return list;
    }

    function startsWith(word, term) {
        return word.lastIndexOf(term, 0) === 0;
    }

    function isTerm(word, terms) {
        word = word.toLowerCase();
        for (var i = 0; i < terms.length; i++) {
            if (startsWith(word, terms[i])) {
                return true;
            }
        }
        return false;
    }

    // the distinct, lowercased words of a query that are long enough, at most MAX_TERMS
    function getTerms(query) {
        var terms = [];
        var list = words(Array.from(query).slice(0, MAX_QUERY_LENGTH).join(''));
        for (var i = 0; i < list.length && terms.length < MAX_TERMS; i++) {
            if (Array.from(list[i].word).length >= MIN_LENGTH && terms.indexOf(list[i].word) === -1) {
                terms.push(list[i].word);
            }
        }
        return terms;
    }

    function prepare(data) {
        var list = (data && Array.isArray(data.posts)) ? data.posts : [];
        return list.map(function (post, order) {
            var title = str(post.title);
            var description = str(post.description);
            var tags = Array.isArray(post.tags) ? post.tags.map(str) : [];
            var text = str(post.text);
            return {
                order: order,
                title: title,
                url: str(post.url),
                date: str(post.date),
                dateFormatted: str(post.date_formatted),
                description: description,
                text: text,
                titleWords: words(title),
                metaWords: words(description + ' ' + tags.join(' ')),
                textWords: words(text)
            };
        });
    }

    // the query words that start one of the words
    function matchTerms(terms, list) {
        return terms.filter(function (term) {
            for (var i = 0; i < list.length; i++) {
                if (startsWith(list[i].word, term)) {
                    return true;
                }
            }
            return false;
        });
    }

    // the query words found in the body text and the position of the first match
    function matchText(terms, list) {
        var matched = [];
        var first = null;
        for (var i = 0; i < list.length && matched.length < terms.length; i++) {
            for (var j = 0; j < terms.length; j++) {
                if (startsWith(list[i].word, terms[j])) {
                    if (first === null) {
                        first = list[i].index;
                    }
                    if (matched.indexOf(terms[j]) === -1) {
                        matched.push(terms[j]);
                    }
                }
            }
        }
        return { terms: matched, first: first };
    }

    // moves a position off the second half of a surrogate pair
    function boundary(text, index) {
        var code = text.charCodeAt(index);
        return (code >= 0xDC00 && code <= 0xDFFF) ? index + 1 : index;
    }

    // about SNIPPET_LENGTH characters of a text around a position, cut at words, '…' where text is left out
    function snippet(text, offset) {
        var length = text.length;
        if (length <= SNIPPET_LENGTH) {
            return text;
        }

        var start = Math.max(0, Math.min(offset - Math.floor(SNIPPET_LENGTH / 3), length - SNIPPET_LENGTH));
        if (start > 0 && text.charAt(start - 1) !== ' ') {
            // start at the beginning of a word
            var space = text.indexOf(' ', start);
            if (space !== -1 && space < offset) {
                start = space + 1;
            }
        }
        start = boundary(text, start);

        var end = Math.min(length, start + SNIPPET_LENGTH);
        if (end < length) {
            // end at the end of a word
            var last = text.lastIndexOf(' ', end - 1);
            if (last > start && last > offset) {
                end = last;
            }
        }
        end = boundary(text, end);

        return (start > 0 ? '…' : '') + text.slice(start, end).trim() + (end < length ? '…' : '');
    }

    function search(terms) {
        var found = [];
        posts.forEach(function (post) {
            var titleTerms = matchTerms(terms, post.titleWords);
            var metaTerms = matchTerms(terms, post.metaWords);
            var text = matchText(terms, post.textWords);
            var count = terms.filter(function (term) {
                return titleTerms.indexOf(term) !== -1 || metaTerms.indexOf(term) !== -1 || text.terms.indexOf(term) !== -1;
            }).length;
            if (!count) {
                return;
            }

            var excerpt;
            if (text.first !== null) {
                excerpt = snippet(post.text, text.first);
            } else if (post.description !== '') {
                excerpt = post.description;
            } else {
                excerpt = snippet(post.text, 0);
            }

            found.push({ post: post, count: count, titleCount: titleTerms.length, metaCount: metaTerms.length, snippet: excerpt });
        });

        found.sort(function (a, b) {
            return (b.count - a.count) || (b.titleCount - a.titleCount) || (b.metaCount - a.metaCount)
                || (a.post.order - b.post.order);
        });
        return found.slice(0, MAX_RESULTS);
    }

    // appends text to an element, the words that start with a query word in <mark> elements
    function appendMarked(parent, text, terms) {
        text = String(text || '');
        var last = 0;
        var match;
        WORD.lastIndex = 0;
        while ((match = WORD.exec(text)) !== null) {
            if (!isTerm(match[0], terms)) {
                continue;
            }
            if (match.index > last) {
                parent.appendChild(document.createTextNode(text.slice(last, match.index)));
            }
            var mark = document.createElement('mark');
            mark.textContent = match[0];
            parent.appendChild(mark);
            last = match.index + match[0].length;
        }
        if (last < text.length) {
            parent.appendChild(document.createTextNode(text.slice(last)));
        }
    }

    function safeUrl(url) {
        url = String(url || '');
        return (/^(https?:\/\/|\/(?!\/))/i).test(url) ? url : '#';
    }

    function render(list, terms) {
        if (!list.length) {
            message(noResultsText);
            return;
        }

        var fragment = document.createDocumentFragment();
        list.forEach(function (result) {
            var post = result.post;
            var article = document.createElement('article');
            article.className = 'post';

            var h2 = document.createElement('h2');
            var link = document.createElement('a');
            link.setAttribute('href', safeUrl(post.url));
            appendMarked(link, post.title, terms);
            h2.appendChild(link);
            article.appendChild(h2);

            var date = document.createElement('p');
            date.className = 'date';
            var time = document.createElement('time');
            if (post.date) {
                time.setAttribute('datetime', post.date);
            }
            time.textContent = post.dateFormatted || post.date;
            date.appendChild(time);
            article.appendChild(date);

            if (result.snippet) {
                var excerpt = document.createElement('p');
                excerpt.className = 'excerpt';
                appendMarked(excerpt, result.snippet, terms);
                article.appendChild(excerpt);
            }

            fragment.appendChild(article);
        });

        clear();
        results.appendChild(fragment);
    }

    // loads search.json once; after a failure the next search tries again
    function load() {
        if (!loading) {
            loading = fetch(endpoint, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('HTTP ' + response.status);
                    }
                    return response.json();
                })
                .then(function (data) {
                    posts = prepare(data);
                })
                .catch(function (error) {
                    loading = null;
                    throw error;
                });
        }
        return loading;
    }

    // shows the results for what the box holds now
    function show() {
        var query = input.value.trim();
        if (Array.from(query).length < MIN_LENGTH) {
            clear();
            return;
        }

        if (posts === null) {
            load().then(show, function () {
                if (Array.from(input.value.trim()).length >= MIN_LENGTH) {
                    message(errorText);
                }
            });
            return;
        }

        var terms = getTerms(query);
        render(terms.length ? search(terms) : [], terms);
    }

    function updateAddress(query) {
        try {
            var address = new URL(window.location.href);
            if (query) {
                address.searchParams.set('q', query);
            } else {
                address.searchParams.delete('q');
            }
            history.replaceState(null, '', address);
        } catch (e) {}
    }

    input.addEventListener('input', function () {
        var query = input.value.trim();
        updateAddress(query);
        // the first keystroke starts loading search.json while the visitor goes on typing
        load().catch(function () {});
        clearTimeout(timer);
        if (Array.from(query).length < MIN_LENGTH) {
            show();
            return;
        }
        timer = setTimeout(show, DELAY);
    });

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearTimeout(timer);
        show();
    });

    form.hidden = false;

    var initial = (new URLSearchParams(window.location.search).get('q') || '').trim();
    if (initial) {
        input.value = initial;
        show();
    } else {
        input.focus();
    }
})();
