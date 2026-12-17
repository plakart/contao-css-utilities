<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\ClassSelection;

use Doctrine\DBAL\Connection;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Finds the theme of a record: record -> page -> page layout (inherited) -> theme.
 *
 * The page layout is inherited like in PageModel::loadDetails() (identical in Contao
 * 5.7 and 6.0), but resolved with DBAL to avoid model registry side effects in DCA
 * callbacks. Decorate findTheme() to support other parent tables.
 */
class ThemeResolver implements ResetInterface
{
    private const MAX_DEPTH = 32;

    /**
     * @var array<int, string>|null theme ID => name
     */
    private ?array $themes = null;

    /**
     * @var array<int, int|null> page ID => theme ID
     */
    private array $pageThemes = [];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * The theme whose class groups are offered for the record: the resolved theme, or
     * the only theme of the installation if none can be resolved, otherwise null
     * (only unrestricted groups).
     *
     * @param array<string, mixed> $row
     */
    public function scopeTheme(string $table, array $row): ?int
    {
        $theme = $this->findTheme($table, $row);

        if (null !== $theme) {
            return $theme;
        }

        $themes = $this->themeNames();

        return 1 === \count($themes) ? array_key_first($themes) : null;
    }

    /**
     * The theme the record belongs to, or null if it cannot be determined.
     *
     * @param array<string, mixed> $row
     */
    public function findTheme(string $table, array $row): ?int
    {
        return match ($table) {
            'tl_page' => isset($row['id']) ? $this->themeOfPage((int) $row['id']) : null,
            'tl_article' => isset($row['pid']) ? $this->themeOfPage((int) $row['pid']) : null,
            'tl_content' => $this->themeOfContent($row, 0),
            'tl_module' => (int) ($row['pid'] ?? 0) > 0 ? (int) $row['pid'] : null,
            'tl_news' => $this->themeOfJumpTo('tl_news_archive', (int) ($row['pid'] ?? 0)),
            'tl_calendar_events' => $this->themeOfJumpTo('tl_calendar', (int) ($row['pid'] ?? 0)),
            default => null,
        };
    }

    /**
     * @return array<int, string> theme ID => name, ordered by ID
     */
    public function themeNames(): array
    {
        if (null === $this->themes) {
            $this->themes = [];

            foreach ($this->connection->fetchAllAssociative('SELECT id, name FROM tl_theme ORDER BY id') as $row) {
                $this->themes[(int) $row['id']] = (string) $row['name'];
            }
        }

        return $this->themes;
    }

    /**
     * The ID of the theme with this name (the lowest ID if names repeat).
     */
    public function findThemeIdByName(string $name): ?int
    {
        $id = array_search($name, $this->themeNames(), true);

        return false === $id ? null : $id;
    }

    public function themeOfPage(int $pageId): ?int
    {
        if ($pageId < 1) {
            return null;
        }

        if (!\array_key_exists($pageId, $this->pageThemes)) {
            $layout = $this->layoutOfPage($pageId);

            $this->pageThemes[$pageId] = null === $layout ? null : $this->themeOfLayout($layout);
        }

        return $this->pageThemes[$pageId];
    }

    public function reset(): void
    {
        $this->themes = null;
        $this->pageThemes = [];
    }

    /**
     * Same inheritance as PageModel::loadDetails(): the page's own layout if
     * "includeLayout" is set, otherwise subpageLayout ?: layout of the first parent
     * up to the root page with "includeLayout".
     */
    private function layoutOfPage(int $pageId): ?int
    {
        $id = $pageId;

        for ($depth = 0; $id > 0 && $depth < self::MAX_DEPTH; ++$depth) {
            $page = $this->connection->fetchAssociative(
                'SELECT pid, type, includeLayout, layout, subpageLayout FROM tl_page WHERE id = ?',
                [$id],
            );

            if (false === $page) {
                return null;
            }

            if ($page['includeLayout']) {
                $layout = $id === $pageId ? (int) $page['layout'] : ((int) $page['subpageLayout'] ?: (int) $page['layout']);

                if ($layout > 0) {
                    return $layout;
                }
            }

            if ('root' === $page['type']) {
                return null;
            }

            $id = (int) $page['pid'];
        }

        return null;
    }

    private function themeOfLayout(int $layoutId): ?int
    {
        $theme = $this->connection->fetchOne('SELECT pid FROM tl_layout WHERE id = ?', [$layoutId]);

        return false === $theme || (int) $theme < 1 ? null : (int) $theme;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function themeOfContent(array $row, int $depth): ?int
    {
        $pid = (int) ($row['pid'] ?? 0);

        if ($pid < 1 || $depth >= self::MAX_DEPTH) {
            return null;
        }

        switch ((string) ($row['ptable'] ?? '') ?: 'tl_article') {
            case 'tl_article':
                $page = $this->connection->fetchOne('SELECT pid FROM tl_article WHERE id = ?', [$pid]);

                return false === $page ? null : $this->themeOfPage((int) $page);

            case 'tl_content':
                $parent = $this->connection->fetchAssociative('SELECT pid, ptable FROM tl_content WHERE id = ?', [$pid]);

                return false === $parent ? null : $this->themeOfContent($parent, $depth + 1);

            case 'tl_news':
                $archive = $this->connection->fetchOne('SELECT pid FROM tl_news WHERE id = ?', [$pid]);

                return false === $archive ? null : $this->themeOfJumpTo('tl_news_archive', (int) $archive);

            case 'tl_calendar_events':
                $calendar = $this->connection->fetchOne('SELECT pid FROM tl_calendar_events WHERE id = ?', [$pid]);

                return false === $calendar ? null : $this->themeOfJumpTo('tl_calendar', (int) $calendar);
        }

        return null;
    }

    /**
     * Theme of the reader page ("jumpTo") of a news archive or calendar.
     */
    private function themeOfJumpTo(string $table, int $id): ?int
    {
        if ($id < 1) {
            return null;
        }

        $page = $this->connection->fetchOne(\sprintf('SELECT jumpTo FROM %s WHERE id = ?', $table), [$id]);

        return false === $page ? null : $this->themeOfPage((int) $page);
    }
}
