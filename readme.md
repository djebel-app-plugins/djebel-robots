# Djebel Robots

Serve `robots.txt` as plain text at the root of a Djebel site. Every crawler is let in unless the settings refuse it by name, and other plugins can add lines, such as the address of a sitemap. The plugin writes nothing.

## Install

Place `djebel-robots` under `.ht_djebel/app/plugins/` in a site that loads non-public plugins, and route requests for `/robots.txt` to Djebel. A `robots.txt` file in the web root is sent by the web server before Djebel runs, so the plugin never sees those requests while the file is there.

With no settings, `/robots.txt` lets every crawler in:

```
User-agent: *
Allow: /
```

## Refuse a crawler

```ini
[plugins]
djebel-robots.refused_crawlers = GPTBot, CCBot
```

- Separate the names with commas, spaces, `|` or `;`, or give them as an ini list: `djebel-robots.refused_crawlers[] = GPTBot`.
- Each name gets a group of its own that refuses the whole site, before the group for everyone else.
- A name is a crawler's product token: letters, digits, `-`, `_` and `.`. Anything else, `*` included, is dropped and logged as a warning, since it would become a line of its own in the file.
- robots.txt is a request, not a lock: a crawler that ignores it reads the site anyway.

## Add lines

A plugin adds lines from its ordinary `app.core.init` callback. For example, a sitemap plugin announces its address:

```php
public function init($ctx = [])
{
    Dj_App_Hooks::addFilter('app.plugin.robots.lines', [$this, 'addSitemapLine']);
}

public function addSitemapLine($lines, $ctx = [])
{
    $lines[] = '';
    $lines[] = 'Sitemap: https://example.com/sitemap.xml';

    return $lines;
}
```

- `app.plugin.robots.request` fires only for `/robots.txt` at the site root, before initialization.
- `app.plugin.robots.refused_crawlers` receives the names from the settings as a list. A listener that returns no list leaves the settings' names, and a name that is not a plain token is dropped after it.
- `app.plugin.robots.lines` receives the lines, with `$ctx['refused_crawlers']`. A line that is not text or holds a line break is dropped, and a listener that returns no list leaves the plugin's own lines.
- `app.plugin.robots.content` receives the whole text, with `$ctx['lines']`. A listener that returns no text leaves the plugin's own.

## HTTP behavior

The plugin matches the address within the site after plugins load, and serves the rules after default-priority `app.core.init` listeners. GET and HEAD use the standard Djebel response hooks. Other methods get a 405 with `Allow: GET, HEAD`. An address such as `/docs/robots.txt` is left alone.

On a site with Djebel Lang, `/robots.txt` stays at the root, where crawlers read it. That needs a Djebel Lang with the `app.plugins.lang.should_redirect` filter: an older one redirects it to the default language.

Check that `/robots.txt` returns 200 and `text/plain` without a redirect. From the framework checkout, run `php tools/testing/run.php /path/to/djebel-robots`.
