# Front-matter meta values are already purified HTML

Pico::parseFileMeta() in lib/Pico.php runs every string meta value through HTMLPurifier (purifyFileMeta), so '&' is already '&amp;' and '<script>' is gone. For output that isn't HTML (XML, JSON, plain text), first turn the value back into text, as FeedBuilder::toText does with html_entity_decode(strip_tags(...)). Otherwise it gets escaped twice. Tests should expect the purified text.

Seen in: `lib/Pico.php`, `lib/Pico/FeedBuilder.php` (#22)
