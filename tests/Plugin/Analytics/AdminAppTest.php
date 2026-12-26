<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Analytics;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;

/** The Traffic page, the dashboard widget, the page panel and the CSV export with seeded data. */
final class AdminAppTest extends TestCase
{
    use BootsAnalytics;

    /** Seed as anonymous visitors, then reboot signed in. */
    private function seeded(?int $role = Role::EDITOR, array $options = []): App
    {
        $app = $this->boot($options);
        $this->visit($app, '/', ['Referer' => 'https://www.google.cz/']);
        $this->visit($app, '/about', ['Referer' => 'http://example.org/']);
        $this->visit($app, '/about?utm_source=news&utm_campaign=%3D1%2B2', ['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1'], '198.51.100.9');
        $this->visit($app, '/blog', ['Referer' => 'https://evil.example/=cmd()'], '192.0.2.1');
        $this->flush();
        return $this->reboot($role);
    }

    public function testTrafficPageRendersWithKpisTablesAndFilterLinks(): void
    {
        $app  = $this->seeded();
        $res  = $this->visit($app, '/admin/analytics?period=7d');
        $html = (string) $res->getBody();

        self::assertSame(200, $res->getStatusCode(), $html);
        self::assertStringContainsString('<h1>Traffic</h1>', $html);
        self::assertStringContainsString('data-nav="plugin-analytics"', $html);
        self::assertMatchesRegularExpression('#Visitors</span><strong>3</strong>#', $html);
        self::assertMatchesRegularExpression('#Page views</span><strong>4</strong>#', $html);
        self::assertStringContainsString('class="s0-chart an-chart"', $html);
        // Page titles from the content, an edit link, a filter link per row.
        self::assertStringContainsString('About <span class="an-path">/about</span>', $html);
        self::assertStringContainsString('/admin/pages/about/edit', $html);
        self::assertStringContainsString('/admin/pages/~/edit', $html);
        self::assertStringContainsString('href="/admin/analytics?period=7d&amp;page=%2Fabout"', $html);
        self::assertStringContainsString('google.cz', $html);
        self::assertStringContainsString('Search', $html);          // channel label
        self::assertStringContainsString('Mobile', $html);
        self::assertStringContainsString('3 now', $html);
        // No beacon in server mode ⇒ no engagement KPI.
        self::assertStringNotContainsString('Time on page', $html);
    }

    public function testChartMetricSwitch(): void
    {
        $app  = $this->seeded();
        $html = (string) $this->visit($app, '/admin/analytics?period=7d&page=%2Fabout')->getBody();
        // Pills keep the period and the filters; the default metric adds nothing to the URL.
        self::assertStringContainsString('href="/admin/analytics?period=7d&amp;page=%2Fabout" aria-current="true" class="active">Visitors</a>', $html);
        self::assertStringContainsString('href="/admin/analytics?period=7d&amp;page=%2Fabout&amp;metric=bounce" >Bounce rate</a>', $html);

        // 3 visits, 2 of them one page long.
        $html = (string) $this->visit($app, '/admin/analytics?period=7d&metric=bounce')->getBody();
        self::assertStringContainsString('aria-label="Bounce rate"', $html);
        self::assertStringContainsString('bounce rate 67 % (3 visits)', $html);
        self::assertStringContainsString('<i class="an-key"></i>Bounce rate</span>', $html);
        // The chosen metric survives a period switch and a filter.
        self::assertStringContainsString('href="/admin/analytics?period=30d&amp;metric=bounce"', $html);
        self::assertStringContainsString('<input type="hidden" name="metric" value="bounce">', $html);
        self::assertStringContainsString('period=7d&amp;metric=bounce&amp;page=%2Fabout', $html);

        $html = (string) $this->visit($app, '/admin/analytics?period=7d&metric=per_visit')->getBody();
        self::assertStringContainsString('1.3 views per visit (3 visits)', $html);
        // Unknown metric ⇒ visitors.
        $html = (string) $this->visit($app, '/admin/analytics?period=7d&metric=nope')->getBody();
        self::assertStringContainsString('<i class="an-key"></i>Visitors</span>', $html);
    }

    public function testFilteredReport(): void
    {
        $app  = $this->seeded();
        $html = (string) $this->visit($app, '/admin/analytics?period=7d&source=google.cz')->getBody();
        self::assertStringContainsString('Filtered by', $html);
        self::assertMatchesRegularExpression('#Visitors</span><strong>1</strong>#', $html);
        self::assertMatchesRegularExpression('#Page views</span><strong>2</strong>#', $html);   // the visit went on to /about
        self::assertStringNotContainsString('evil.example', $html);
        // Removing the filter keeps the period.
        self::assertStringContainsString('href="/admin/analytics?period=7d" title="Remove this filter"', $html);
    }

    public function testCzechLabels(): void
    {
        $app = $this->seeded();
        $this->site->configure(['admin_locale' => 'cs']);
        $app = $this->reboot(Role::EDITOR);
        $html = (string) $this->visit($app, '/admin/analytics')->getBody();
        self::assertStringContainsString('<h1>Návštěvnost</h1>', $html);
        self::assertStringContainsString('Nejčtenější stránky', $html);
        self::assertStringContainsString('<strong>1,3</strong>', $html);
        self::assertStringContainsString(" – " . date("j.\u{A0}n.\u{A0}Y"), $html, 'the period');
    }

    /** Days under the chart: Mar 5 in an English admin, 5. 3. in a Czech one. */
    public function testChartDaysFollowTheAdminLanguage(): void
    {
        $app   = $this->seeded();
        $first = strtotime('-6 days');
        $html  = (string) $this->visit($app, '/admin/analytics?period=7d')->getBody();
        self::assertStringContainsString('>' . date('M j', $first) . '</span>', $html);
        self::assertStringNotContainsString('>' . date('j. n.', $first) . '</span>', $html);

        $this->site->configure(['admin_locale' => 'cs']);
        $html = (string) $this->visit($this->reboot(Role::EDITOR), '/admin/analytics?period=7d')->getBody();
        self::assertStringContainsString('>' . date('j. n.', $first) . '</span>', $html);
    }

    public function testCsvExportIsDefused(): void
    {
        $app = $this->seeded();
        $res = $this->visit($app, '/admin/analytics/export?period=7d&what=tables');
        $csv = (string) $res->getBody();
        self::assertSame('text/csv; charset=utf-8', $res->getHeaderLine('Content-Type'));
        self::assertStringContainsString("utm_campaign,'=1+2,1,1,1,1", $csv);
        self::assertStringContainsString('page,/about,2,2,2,', $csv);

        $daily = (string) $this->visit($app, '/admin/analytics/export?period=7d')->getBody();
        self::assertStringStartsWith("day,visitors,visits,pageviews,bounces,engaged_ms_avg\n", $daily);
        self::assertSame(8, substr_count($daily, "\n"));
        self::assertStringContainsString(date('Y-m-d') . ',3,3,4,2,', $daily);
    }

    public function testDashboardWidgetAndPagePanel(): void
    {
        $app  = $this->seeded();
        $html = (string) $this->visit($app, '/admin')->getBody()
            . $this->visit($app, '/admin/dashboard/box/analytics/traffic')->getBody();
        self::assertStringContainsString('id="widget-analytics-traffic"', $html);
        self::assertStringContainsString('<span class="an-widget-big">3</span> visitors today', $html);
        self::assertStringContainsString('<li><span>/about</span><span class="muted">2</span></li>', $html);
        self::assertStringContainsString('href="/admin/analytics?period=7d"', $html);

        $edit = (string) $this->visit($app, '/admin/pages/about/edit')->getBody();
        self::assertStringContainsString('Traffic (30 days)', $edit);
        self::assertStringContainsString('<strong>2</strong> views', $edit);
        self::assertStringContainsString('page=%2Fabout', $edit);
    }

    public function testRolesAndBadges(): void
    {
        $app = $this->seeded(Role::AUTHOR);
        self::assertSame(403, $this->visit($app, '/admin/analytics')->getStatusCode());

        $app = $this->seeded(Role::EDITOR, ['badges' => true]);
        $tree = (string) $this->visit($app, '/admin/pages')->getBody();
        self::assertStringContainsString('👁 2', $tree);
    }

    public function testSettingsPage(): void
    {
        $app  = $this->seeded(Role::ADMIN);
        $html = (string) $this->visit($app, '/admin/analytics/settings')->getBody();
        self::assertStringContainsString('Server only (recommended)', $html);
        self::assertStringContainsString('name="settings[excludePaths]"', $html);
    }
}
