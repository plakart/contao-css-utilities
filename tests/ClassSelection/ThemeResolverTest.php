<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\Tests\ClassSelection;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Plakart\CssUtilitiesBundle\ClassSelection\ThemeResolver;
use Plakart\CssUtilitiesBundle\Tests\DatabaseTestTrait;

final class ThemeResolverTest extends TestCase
{
    use DatabaseTestTrait;

    private Connection $connection;

    private int $themeA;

    private int $themeB;

    private int $layoutA;

    private int $layoutB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = self::createConnection();
        $this->themeA = $this->insert('tl_theme', ['name' => 'Site A']);
        $this->themeB = $this->insert('tl_theme', ['name' => 'Site B']);
        $this->layoutA = $this->insert('tl_layout', ['pid' => $this->themeA]);
        $this->layoutB = $this->insert('tl_layout', ['pid' => $this->themeB]);
    }

    public function testPageLayoutIsInheritedLikeLoadDetails(): void
    {
        $root = $this->page(0, 'root', ['includeLayout' => 1, 'layout' => $this->layoutA]);
        $inherit = $this->page($root, 'regular');
        $own = $this->page($root, 'regular', ['includeLayout' => 1, 'layout' => $this->layoutB]);
        $belowOwn = $this->page($own, 'regular');
        $subpage = $this->page($root, 'regular', ['includeLayout' => 1, 'layout' => $this->layoutA, 'subpageLayout' => $this->layoutB]);
        $belowSubpage = $this->page($subpage, 'regular');
        $flagOff = $this->page($root, 'regular', ['includeLayout' => 0, 'layout' => $this->layoutB]);

        $resolver = new ThemeResolver($this->connection);

        self::assertSame($this->themeA, $resolver->themeOfPage($root));
        self::assertSame($this->themeA, $resolver->themeOfPage($inherit));
        self::assertSame($this->themeB, $resolver->themeOfPage($own));
        self::assertSame($this->themeB, $resolver->themeOfPage($belowOwn));
        self::assertSame($this->themeA, $resolver->themeOfPage($subpage), 'the page itself uses "layout", not "subpageLayout"');
        self::assertSame($this->themeB, $resolver->themeOfPage($belowSubpage));
        self::assertSame($this->themeA, $resolver->themeOfPage($flagOff), 'layout without includeLayout is ignored');
    }

    public function testPageWithoutLayoutHasNoTheme(): void
    {
        $root = $this->page(0, 'root');
        $page = $this->page($root, 'regular');
        $deletedLayout = $this->page($root, 'regular', ['includeLayout' => 1, 'layout' => 999]);

        $resolver = new ThemeResolver($this->connection);

        self::assertNull($resolver->themeOfPage($page));
        self::assertNull($resolver->themeOfPage($deletedLayout));
        self::assertNull($resolver->themeOfPage(0));
    }

    public function testResolvesTargetTables(): void
    {
        $rootA = $this->page(0, 'root', ['includeLayout' => 1, 'layout' => $this->layoutA]);
        $rootB = $this->page(0, 'root', ['includeLayout' => 1, 'layout' => $this->layoutB]);
        $pageB = $this->page($rootB, 'regular');

        $article = $this->insert('tl_article', ['pid' => $pageB]);
        $element = $this->insert('tl_content', ['pid' => $article, 'ptable' => 'tl_article']);
        $nested = $this->insert('tl_content', ['pid' => $element, 'ptable' => 'tl_content']);

        $archive = $this->insert('tl_news_archive', ['jumpTo' => $rootA]);
        $news = $this->insert('tl_news', ['pid' => $archive]);
        $calendar = $this->insert('tl_calendar', ['jumpTo' => $pageB]);
        $event = $this->insert('tl_calendar_events', ['pid' => $calendar]);

        $resolver = new ThemeResolver($this->connection);

        self::assertSame($this->themeB, $resolver->findTheme('tl_page', ['id' => $pageB]));
        self::assertSame($this->themeB, $resolver->findTheme('tl_article', ['id' => $article, 'pid' => $pageB]));
        self::assertSame($this->themeB, $resolver->findTheme('tl_content', ['pid' => $article, 'ptable' => 'tl_article']));
        self::assertSame($this->themeB, $resolver->findTheme('tl_content', ['pid' => $article, 'ptable' => '']), 'empty ptable = tl_article');
        self::assertSame($this->themeB, $resolver->findTheme('tl_content', ['pid' => $nested, 'ptable' => 'tl_content']));
        self::assertSame($this->themeA, $resolver->findTheme('tl_content', ['pid' => $news, 'ptable' => 'tl_news']));
        self::assertSame($this->themeB, $resolver->findTheme('tl_content', ['pid' => $event, 'ptable' => 'tl_calendar_events']));
        self::assertSame($this->themeA, $resolver->findTheme('tl_news', ['pid' => $archive]));
        self::assertSame($this->themeB, $resolver->findTheme('tl_calendar_events', ['pid' => $calendar]));
        self::assertSame($this->themeB, $resolver->findTheme('tl_module', ['pid' => $this->themeB]));

        self::assertNull($resolver->findTheme('tl_form_field', ['pid' => 1]));
        self::assertNull($resolver->findTheme('tl_content', ['pid' => 1, 'ptable' => 'tl_faq']));
        self::assertNull($resolver->findTheme('tl_content', ['pid' => 999, 'ptable' => 'tl_article']));
        self::assertNull($resolver->findTheme('tl_content', []));
        self::assertNull($resolver->findTheme('tl_news', ['pid' => $this->insert('tl_news_archive', ['jumpTo' => 0])]));
    }

    public function testScopeThemeFallsBackToTheOnlyTheme(): void
    {
        $connection = self::createConnection();
        $resolver = new ThemeResolver($connection);

        self::assertNull($resolver->scopeTheme('tl_form_field', ['pid' => 1]), 'no theme at all');

        $connection->insert('tl_theme', ['name' => 'Only']);
        $only = (int) $connection->lastInsertId();
        $resolver->reset();

        self::assertSame($only, $resolver->scopeTheme('tl_form_field', ['pid' => 1]));

        $connection->insert('tl_theme', ['name' => 'Second']);
        $resolver->reset();

        self::assertNull($resolver->scopeTheme('tl_form_field', ['pid' => 1]), 'several themes: no guess');
    }

    public function testScopeThemePrefersTheResolvedTheme(): void
    {
        self::assertSame($this->themeB, new ThemeResolver($this->connection)->scopeTheme('tl_module', ['pid' => $this->themeB]));
    }

    public function testFindsThemeIdByName(): void
    {
        $this->insert('tl_theme', ['name' => 'Site A']);

        $resolver = new ThemeResolver($this->connection);

        self::assertSame($this->themeA, $resolver->findThemeIdByName('Site A'), 'lowest ID wins');
        self::assertSame($this->themeB, $resolver->findThemeIdByName('Site B'));
        self::assertNull($resolver->findThemeIdByName('site b'));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function page(int $pid, string $type, array $values = []): int
    {
        return $this->insert('tl_page', ['pid' => $pid, 'type' => $type, ...$values]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function insert(string $table, array $values): int
    {
        $this->connection->insert($table, $values);

        return (int) $this->connection->lastInsertId();
    }
}
