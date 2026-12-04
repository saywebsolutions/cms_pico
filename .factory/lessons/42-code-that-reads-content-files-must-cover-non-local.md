# Code that reads content files must cover non-local storage and errors

lib/Pico.php reads files differently when FolderInterface::isLocal() is false, and tests/Unit/Pico/*Test.php all mock isLocal()=true, so that path goes untested. Test it with real StorageFolder/StorageFile on mocked Nextcloud nodes, like createStorageFolder() in ContentCacheTest. If a cache or index can't list files, skip it for that run (return null). An empty list would look like a site with no pages.

Seen in: `lib/Pico.php`, `tests/Unit/Pico/ContentCacheTest.php`, `tests/Unit/Pico/DraftsTest.php` (#42)
