# Switching published themes/plugins folders while requests are served

In lib/Service/ThemesService.php and lib/Service/PluginsService.php, page requests read the THEMES/PLUGINS etag from app config and then open that folder, and these two steps are not atomic. Never delete the previously published folder when the etag switches. Keep it and remove old folders only when the next publish starts (removeOldThemesFolders/removeOldPluginsFolders). Change both services together, because the sandbox has no Nextcloud to reproduce the race.

Seen in: `lib/Service/ThemesService.php`, `lib/Service/PluginsService.php` (#36)
