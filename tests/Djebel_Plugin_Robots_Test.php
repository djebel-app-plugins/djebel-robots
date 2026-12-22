<?php

use PHPUnit\Framework\TestCase;

class Djebel_Plugin_Robots_Test extends TestCase
{
    private $old_options = [];
    private $rel_url = '';
    private $request_count = 0;

    /** Start every test with no settings, keeping the previous options for teardown. */
    protected function setUp(): void
    {
        parent::setUp();
        $options_obj = Dj_App_Options::getInstance();
        $this->old_options = $options_obj->getAll();
        $options_obj->setData([]);
    }

    /** Restore the site's previous options. */
    protected function tearDown(): void
    {
        $options_obj = Dj_App_Options::getInstance();
        $options_obj->setData($this->old_options);
        parent::tearDown();
    }

    /**
     * Only robots.txt at the root skips the language redirect, tells listeners about the request
     * and serves the rules.
     */
    public function testOnlyRootAddressRegistersAfterDefaultInit()
    {
        try {
            $plugin_obj = Djebel_Plugin_Robots::getInstance();
            $saved_actions = Dj_App_Hooks::getActions();
            $saved_filters = Dj_App_Hooks::getFilters();
            Dj_App_Hooks::setActions();
            Dj_App_Hooks::setFilters();
            Dj_App_Hooks::addFilter('app.core.request.relative_web_path', [$this, 'filterRelUrl']);
            Dj_App_Hooks::addAction('app.plugin.robots.request', [$this, 'countRequest']);

            $other_urls = [ '/docs/robots.txt', '/robots.txt.bak', '/', ];

            foreach ($other_urls as $rel_url) {
                $this->rel_url = $rel_url;
                $plugin_obj->registerRoute();
                $is_registered = Dj_App_Hooks::hasAction('app.core.init');
                $this->assertFalse($is_registered, $rel_url);
                $should_redirect = Dj_App_Hooks::applyFilter('app.plugins.lang.should_redirect', true);
                $this->assertTrue($should_redirect);
            }

            $this->assertSame(0, $this->request_count);

            $robots_urls = [ 'robots.txt', '/robots.txt', ];
            $action_params = [ 'hook_name' => 'app.core.init', ];

            foreach ($robots_urls as $rel_url) {
                $this->rel_url = $rel_url;
                Dj_App_Hooks::addAction('app.plugin.robots.request', [$this, 'countRequest']);
                $plugin_obj->registerRoute();
                $actions = Dj_App_Hooks::getActions($action_params);
                $this->assertCount(1, $actions);
                $priority = array_key_first($actions);
                $this->assertGreaterThan(Dj_App_Hooks::DEFAULT_PRIORITY, $priority);
                $this->assertContains([$plugin_obj, 'serve'], $actions[$priority]);
                $should_redirect = Dj_App_Hooks::applyFilter('app.plugins.lang.should_redirect', true);
                $this->assertFalse($should_redirect);
                Dj_App_Hooks::setActions();
            }

            $this->assertSame(2, $this->request_count);
        } finally {
            Dj_App_Hooks::setActions($saved_actions);
            Dj_App_Hooks::setFilters($saved_filters);
        }
    }

    /**
     * Count the requests listeners were told about.
     * @param array $ctx
     * @return void
     */
    public function countRequest($ctx = [])
    {
        $this->request_count++;
    }

    /**
     * Supply the address within the site for this request.
     * @param string $rel_url
     * @return string
     */
    public function filterRelUrl($rel_url)
    {
        return $this->rel_url;
    }

    /** With no settings every crawler is let in. */
    public function testEveryCrawlerIsLetInByDefault()
    {
        $plugin_obj = Djebel_Plugin_Robots::getInstance();
        $content = $plugin_obj->getContent();
        $this->assertSame("User-agent: *\nAllow: /\n", $content);
    }

    /**
     * Each refused crawler gets a group of its own, before the group for everyone else, whether the
     * setting is one line of names or an ini list; a name given twice is refused once.
     */
    public function testRefusedCrawlersGetAGroupEach()
    {
        $plugin_obj = Djebel_Plugin_Robots::getInstance();
        $options_obj = Dj_App_Options::getInstance();
        $expected = "User-agent: GPTBot\nDisallow: /\n\nUser-agent: CCBot\nDisallow: /\n\nUser-agent: *\nAllow: /\n";

        $setting_forms = [
            'one_line' => 'GPTBot, CCBot',
            'ini_list' => [ 'GPTBot', 'CCBot', 'GPTBot', ],
        ];

        foreach ($setting_forms as $form_name => $refused_crawlers) {
            $settings = [ 'refused_crawlers' => $refused_crawlers, ];
            $options = [ 'plugins' => [ 'djebel_robots' => $settings, ], ];
            $options_obj->setData($options);
            $content = $plugin_obj->getContent();
            $this->assertSame($expected, $content, $form_name);
        }
    }

    /**
     * A name that is not a plain token is dropped and the log says which, since "*" would refuse
     * everyone and "Sitemap:..." would add a line nobody wrote; the plain names stay.
     */
    public function testNameThatIsNotATokenIsDroppedAndLogged()
    {
        $old_log_file = '';
        $log_file = '';

        try {
            $old_log_file = Dj_App_Log::file();
            $log_file = tempnam(sys_get_temp_dir(), 'djebel_robots_test_');
            $this->assertNotFalse($log_file, 'Failed to make the temp log file');
            $set_log_file = Dj_App_Log::file($log_file);
            $this->assertSame($log_file, $set_log_file);

            $settings = [ 'refused_crawlers' => 'GPTBot, *, Sitemap:https://evil.example/x.xml', ];
            $options = [ 'plugins' => [ 'djebel_robots' => $settings, ], ];
            $options_obj = Dj_App_Options::getInstance();
            $options_obj->setData($options);

            $plugin_obj = Djebel_Plugin_Robots::getInstance();
            $refused_crawlers = $plugin_obj->getRefusedCrawlers();
            $this->assertSame([ 'GPTBot', ], $refused_crawlers);

            $read_res_obj = Dj_App_File_Util::read($log_file);
            $this->assertTrue($read_res_obj->isSuccess());
            $this->assertStringContainsString('Sitemap:https://evil.example/x.xml', $read_res_obj->output);
        } finally {
            if (!empty($old_log_file)) {
                $restored_log_file = Dj_App_Log::file($old_log_file);
                $this->assertSame($old_log_file, $restored_log_file);
            }

            if (!empty($log_file)) {
                $delete_res_obj = Dj_App_File_Util::delete($log_file);
                $this->assertTrue($delete_res_obj->isSuccess());
            }
        }
    }

    /** A listener adds lines, such as the sitemap's; a line that is not text or holds a line break is dropped. */
    public function testLinesListenerAddsLines()
    {
        try {
            $plugin_obj = Djebel_Plugin_Robots::getInstance();
            Dj_App_Hooks::addFilter('app.plugin.robots.lines', [$this, 'addSitemapLines']);
            $content = $plugin_obj->getContent();
            $this->assertSame("User-agent: *\nAllow: /\n\nSitemap: https://example.com/sitemap.xml\n", $content);
        } finally {
            $is_removed = Dj_App_Hooks::removeFilter('app.plugin.robots.lines', [$this, 'addSitemapLines']);
            $this->assertTrue($is_removed);
        }
    }

    /**
     * Add the sitemap's line, plus two lines that must not reach the file.
     * @param array $lines
     * @param array $ctx
     * @return array
     */
    public function addSitemapLines($lines, $ctx = [])
    {
        $lines[] = '';
        $lines[] = 'Sitemap: https://example.com/sitemap.xml';
        $lines[] = "Sitemap: https://example.com/a.xml\nDisallow: /";
        $lines[] = [ 'not text', ];

        return $lines;
    }

    /** Listeners that return nothing, or the wrong kind of value, leave the plugin's own rules. */
    public function testBrokenListenersLeaveTheOwnRules()
    {
        try {
            $settings = [ 'refused_crawlers' => 'GPTBot', ];
            $options = [ 'plugins' => [ 'djebel_robots' => $settings, ], ];
            $options_obj = Dj_App_Options::getInstance();
            $options_obj->setData($options);

            Dj_App_Hooks::addFilter('app.plugin.robots.refused_crawlers', [$this, 'returnNothing']);
            Dj_App_Hooks::addFilter('app.plugin.robots.lines', [$this, 'returnText']);
            Dj_App_Hooks::addFilter('app.plugin.robots.content', [$this, 'returnList']);

            $plugin_obj = Djebel_Plugin_Robots::getInstance();
            $content = $plugin_obj->getContent();
            $this->assertSame("User-agent: GPTBot\nDisallow: /\n\nUser-agent: *\nAllow: /\n", $content);
        } finally {
            $is_crawlers_removed = Dj_App_Hooks::removeFilter('app.plugin.robots.refused_crawlers', [$this, 'returnNothing']);
            $is_lines_removed = Dj_App_Hooks::removeFilter('app.plugin.robots.lines', [$this, 'returnText']);
            $is_content_removed = Dj_App_Hooks::removeFilter('app.plugin.robots.content', [$this, 'returnList']);
            $this->assertTrue($is_crawlers_removed);
            $this->assertTrue($is_lines_removed);
            $this->assertTrue($is_content_removed);
        }
    }

    /**
     * A listener that forgets its return.
     * @param mixed $value
     * @param array $ctx
     * @return void
     */
    public function returnNothing($value, $ctx = [])
    {
    }

    /**
     * A listener that hands back text where a list belongs.
     * @param mixed $value
     * @param array $ctx
     * @return string
     */
    public function returnText($value, $ctx = [])
    {
        return 'User-agent: *';
    }

    /**
     * A listener that hands back a list where text belongs.
     * @param mixed $value
     * @param array $ctx
     * @return array
     */
    public function returnList($value, $ctx = [])
    {
        return [ 'User-agent: *', ];
    }
}
