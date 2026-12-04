# New public endpoints must be page-cacheable (no query string)

PageCacheService::getKey() in lib/Service/PageCacheService.php refuses to cache any request whose URI contains '?', any logged-in viewer and any non-public site. On the live site with about 150 posts, an uncached render takes 3 to 4+ seconds because Pico loads every page. Design new anonymous endpoints (feeds, JSON) so their output never depends on the query string and the cache can serve them. Do the per-query work in the browser instead, as appdata/themes/default/search.js does.

Seen in: `lib/Service/PageCacheService.php`, `appdata/themes/default/search.js` (#40)
