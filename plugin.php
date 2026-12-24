<?php
/*
dj_plugin_name: Djebel Robots
dj_plugin_uri: https://djebel.com/plugins/djebel-robots
dj_description: Serve robots.txt at the root of the site. Every crawler is let in unless the settings refuse it by name.
dj_version: 1.0.0
dj_load_priority: 20
dj_tags: robots, crawlers, seo
dj_stable_version: 1.0.0
dj_min_php_ver: 7.4
dj_min_dj_app_ver: 1.0.0
dj_tested_with_dj_app_ver: 1.0.0
dj_author_name: Svetoslav Marinov (Slavi)
dj_company_name: Orbisius
dj_author_uri: https://orbisius.com
dj_text_domain: djebel-plugin-robots
dj_license: gpl2
*/

$obj = Djebel_Plugin_Robots::getInstance();
Dj_App_Hooks::addAction('app.core.plugins.loaded', [$obj, 'registerRoute']);

class Djebel_Plugin_Robots
{
    /**
     * Claims the request only for robots.txt at the site root, so /docs/robots.txt stays an ordinary page.
     * @param array $ctx
     * @return void
     */
    public function registerRoute($ctx = [])
    {
        $req_obj = Dj_App_Request::getInstance();
        $rel_url = $req_obj->getRelWebPath();
        $rel_url = Dj_App_String_Util::trim($rel_url, '/');

        if ($rel_url != 'robots.txt') {
            return;
        }

        Dj_App_Hooks::addFilter('app.plugins.lang.should_redirect', [$this, 'skipLanguageRedirect']);
        Dj_App_Hooks::doAction('app.plugin.robots.request');

        // After the default priority, so a plugin that adds its lines from its own init is included
        Dj_App_Hooks::addAction('app.core.init', [$this, 'serve'], 30);
    }

    /**
     * Keep robots.txt at the site root whatever the default language: crawlers read it only there.
     * @return bool
     */
    public function skipLanguageRedirect()
    {
        return false;
    }

    /**
     * Send the rules through the normal response and cache hooks.
     * @param array $ctx
     * @return void
     */
    public function serve($ctx = [])
    {
        $req_obj = Dj_App_Request::getInstance();
        $req_obj->setHeader('Content-Type', 'text/plain; charset=UTF-8');

        if ($req_obj->isGet() || $req_obj->isHead()) {
            $content = $this->getContent();
        } else {
            $req_obj->setResponseCode(405);
            $req_obj->setHeader('Allow', 'GET, HEAD');
            $content = "Method not allowed.\n";
        }

        // Let the cache inspect the full response, including on a HEAD request.
        $req_obj->setContent($content);
        $req_obj->outputContent();
        Dj_App::exit();
    }

    /**
     * The whole robots.txt. A listener that returns no text leaves the plugin's own rules, so a
     * broken listener never refuses or lets in crawlers nobody chose.
     * @return string
     */
    public function getContent()
    {
        $lines = $this->getLines();
        $own_content = implode("\n", $lines) . "\n";
        $ctx = [ 'lines' => $lines, ];
        $content = Dj_App_Hooks::applyFilter('app.plugin.robots.content', $own_content, $ctx);

        if (empty($content) || !is_string($content)) {
            return $own_content;
        }

        $content = Dj_App_String_Util::normalizeNewLines($content);
        $content = rtrim($content) . "\n";

        return $content;
    }

    /**
     * The rules, one line each: a group that refuses each crawler the settings name, then the group
     * that lets every other crawler in. Other plugins add lines here, such as a Sitemap line.
     * @return array
     */
    public function getLines()
    {
        $lines = [];
        $refused_crawlers = $this->getRefusedCrawlers();

        foreach ($refused_crawlers as $crawler) {
            $lines[] = 'User-agent: ' . $crawler;
            $lines[] = 'Disallow: /';
            $lines[] = '';
        }

        $lines[] = 'User-agent: *';
        $lines[] = 'Allow: /';

        $ctx = [ 'refused_crawlers' => $refused_crawlers, ];
        $filtered_lines = Dj_App_Hooks::applyFilter('app.plugin.robots.lines', $lines, $ctx);

        if (!is_array($filtered_lines)) {
            return $lines;
        }

        $clean_lines = [];

        // A line break inside a line would add rules nobody wrote
        foreach ($filtered_lines as $line) {
            if (!is_string($line) || (strpbrk($line, "\r\n") !== false)) {
                continue;
            }

            $clean_lines[] = $line;
        }

        return $clean_lines;
    }

    /**
     * The crawlers the settings refuse by name, such as GPTBot, as a list or one line of names. A
     * name that is not a plain token is dropped and logged, since it would become a line of its own.
     * @return array
     */
    public function getRefusedCrawlers()
    {
        $options_obj = Dj_App_Options::getInstance();
        $setting = $options_obj->get('plugins.djebel-robots.refused_crawlers');
        $setting_crawlers = Dj_App_String_Util::splitOnSeparators($setting);
        $crawlers = Dj_App_Hooks::applyFilter('app.plugin.robots.refused_crawlers', $setting_crawlers);

        // A broken listener never lets in a crawler the settings refuse
        if (!is_array($crawlers)) {
            $crawlers = $setting_crawlers;
        }

        $clean_crawlers = [];

        foreach ($crawlers as $crawler) {
            // A product token: "GPTBot", "Google-Extended", never "*" or "Sitemap:https://x"
            if (is_string($crawler) && preg_match('/^[\w\-\.]+$/', $crawler)) {
                $clean_crawlers[] = $crawler;
            } else {
                $crawler_text = Dj_App_String_Util::export($crawler);
                Dj_App_Log::warn("robots.txt: dropped a refused crawler that is not a plain name: $crawler_text", __METHOD__);
            }
        }

        return $clean_crawlers;
    }

    /**
     * @return static
     */
    public static function getInstance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new static();
        }

        return $instance;
    }
}
