<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\Tests\EventListener\DataContainer;

use Contao\DataContainer;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Plakart\CssUtilitiesBundle\ClassSelection\ClassGroupRepository;
use Plakart\CssUtilitiesBundle\ClassSelection\ThemeResolver;
use Plakart\CssUtilitiesBundle\EventListener\DataContainer\ClassAttributeListener;
use Plakart\CssUtilitiesBundle\Target\TargetRegistry;
use Plakart\CssUtilitiesBundle\Tests\DatabaseTestTrait;

final class ClassAttributeListenerTest extends TestCase
{
    use DatabaseTestTrait;

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = self::createConnection();

        self::insertGroup($this->connection, ['title' => 'Buttons', 'alias' => 'buttons', 'targets' => ['content', 'page'], 'contentTypes' => ['hyperlink']], [
            'btn-primary' => 'Primary',
            'btn-secondary' => 'Secondary',
        ]);
        self::insertGroup($this->connection, ['title' => 'Width', 'alias' => 'width', 'multiple' => 1, 'targets' => ['content', 'article', 'form_field']], [
            'full--width' => 'Full',
            'boxed narrow' => 'Boxed',
            'retired' => ['label' => 'Retired', 'published' => 0],
        ]);
    }

    public function testMergesSpacingAndSelectionIntoCssId(): void
    {
        $id = $this->insert('tl_content', [
            'type' => 'hyperlink',
            'cssID' => serialize(['hero', 'block mt-2 btn-secondary retired']),
            'utilityMt' => '4',
            'utilityPt' => '0',
            'pcuClasses' => serialize(['buttons' => ['btn-primary'], 'width' => ['full--width', 'boxed narrow']]),
        ]);

        $this->invoke('tl_content', $id);

        self::assertSame(
            serialize(['hero', 'block mt-4 pt-0 btn-primary full--width boxed narrow']),
            $this->fetch('tl_content', $id, 'cssID'),
        );
    }

    public function testDropsGroupsThatNoLongerApply(): void
    {
        $id = $this->insert('tl_content', [
            'type' => 'text',
            'cssID' => serialize(['', 'btn-primary full--width']),
            'pcuClasses' => serialize(['buttons' => ['btn-primary'], 'width' => ['full--width']]),
        ]);

        $this->invoke('tl_content', $id);

        self::assertSame(serialize(['', 'full--width']), $this->fetch('tl_content', $id, 'cssID'));
        self::assertSame(serialize(['width' => ['full--width']]), $this->fetch('tl_content', $id, 'pcuClasses'));
    }

    public function testClearsStoredSelectionWhenNothingApplies(): void
    {
        $id = $this->insert('tl_content', [
            'type' => 'text',
            'cssID' => serialize(['', 'foo btn-primary']),
            'pcuClasses' => serialize(['buttons' => ['btn-primary']]),
        ]);

        $this->invoke('tl_content', $id);

        self::assertSame(serialize(['', 'foo']), $this->fetch('tl_content', $id, 'cssID'));
        self::assertNull($this->fetch('tl_content', $id, 'pcuClasses'));
    }

    public function testHandlesEmptyCssIdColumn(): void
    {
        $id = $this->insert('tl_article', ['cssID' => null, 'utilityMb' => '3', 'pcuClasses' => serialize(['width' => ['full--width']])]);

        $this->invoke('tl_article', $id);

        self::assertSame(serialize(['', 'mb-3 full--width']), $this->fetch('tl_article', $id, 'cssID'));
    }

    public function testReplacesAdditionalAndDeletedSpacingSteps(): void
    {
        $id = $this->insert('tl_content', ['type' => 'text', 'cssID' => serialize(['', 'mt-14 mt-auto pb-99']), 'utilityMt' => '13']);

        $this->invoke('tl_content', $id);

        self::assertSame(serialize(['', 'mt-auto mt-13']), $this->fetch('tl_content', $id, 'cssID'));
    }

    public function testWritesFormFieldClass(): void
    {
        $id = $this->insert('tl_form_field', ['type' => 'text', 'class' => 'custom pb-1', 'utilityPb' => '8', 'pcuClasses' => serialize(['width' => ['boxed narrow']])]);

        $this->invoke('tl_form_field', $id);

        self::assertSame('custom pb-8 boxed narrow', $this->fetch('tl_form_field', $id, 'class'));
    }

    public function testWritesPageCssClassWithoutTouchingSpacingClasses(): void
    {
        $id = $this->insert('tl_page', ['type' => 'regular', 'cssClass' => 'home mt-4 btn-secondary', 'pcuClasses' => serialize(['buttons' => ['btn-primary']])]);

        $this->invoke('tl_page', $id);

        self::assertSame('home mt-4 btn-primary', $this->fetch('tl_page', $id, 'cssClass'));
    }

    public function testSkipsUnchangedRecords(): void
    {
        $id = $this->insert('tl_module', ['type' => 'navigation', 'cssID' => null]);

        $listener = new ClassAttributeListener($this->connection, new TargetRegistry([]), new ClassGroupRepository($this->connection), new ThemeResolver($this->connection));
        $row = $this->connection->fetchAssociative('SELECT * FROM tl_module WHERE id = ?', [$id]);

        self::assertIsArray($row);
        self::assertSame([], $listener->computeUpdates(new TargetRegistry([])->get('module'), $row));
    }

    public function testIgnoresTablesOfMissingBundles(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('fetchAssociative');

        $dc = $this->createStub(DataContainer::class);
        $dc->method('__get')->willReturnMap([['table', 'tl_news'], ['id', 1]]);

        (new ClassAttributeListener($connection, new TargetRegistry([]), new ClassGroupRepository($connection), new ThemeResolver($connection)))($dc);
    }

    public function testUsesTheGroupOfTheRecordsThemeForASharedAlias(): void
    {
        [$themeA, $themeB, $moduleA, $moduleB] = $this->twoThemesWithButtons();

        $this->invoke('tl_module', $moduleA);
        $this->invoke('tl_module', $moduleB);

        self::assertSame(serialize(['', 'a-primary']), $this->fetch('tl_module', $moduleA, 'cssID'));
        self::assertSame(serialize(['', 'b-primary']), $this->fetch('tl_module', $moduleB, 'cssID'));
        self::assertSame(serialize(['site' => ['a-primary']]), $this->fetch('tl_module', $moduleA, 'pcuClasses'));
    }

    public function testKeepsSelectionsOfGroupsHiddenByTheirTheme(): void
    {
        [$themeA] = $this->twoThemesWithButtons();

        // Form fields have no theme; with two themes only unrestricted groups are offered
        self::insertGroup($this->connection, ['title' => 'Form', 'alias' => 'form', 'targets' => ['form_field'], 'themes' => [(string) $themeA]], ['form-a' => 'Form A']);

        $id = $this->insert('tl_form_field', [
            'type' => 'text',
            'class' => 'custom form-a',
            'pcuClasses' => serialize(['form' => ['form-a', 'unknown'], 'width' => ['full--width']]),
        ]);

        $this->invoke('tl_form_field', $id);

        self::assertSame('custom full--width form-a', $this->fetch('tl_form_field', $id, 'class'));
        self::assertSame(serialize(['width' => ['full--width'], 'form' => ['form-a']]), $this->fetch('tl_form_field', $id, 'pcuClasses'));
    }

    /**
     * Two themes, each with a module and its own "site" group.
     *
     * @return array{int, int, int, int}
     */
    private function twoThemesWithButtons(): array
    {
        $themeA = $this->insert('tl_theme', ['name' => 'A']);
        $themeB = $this->insert('tl_theme', ['name' => 'B']);

        self::insertGroup($this->connection, ['title' => 'Site', 'alias' => 'site', 'targets' => ['module'], 'themes' => [(string) $themeA]], ['a-primary' => 'A primary']);
        self::insertGroup($this->connection, ['title' => 'Site', 'alias' => 'site', 'targets' => ['module'], 'themes' => [(string) $themeB]], ['b-primary' => 'B primary']);

        $moduleA = $this->insert('tl_module', ['pid' => $themeA, 'type' => 'navigation', 'pcuClasses' => serialize(['site' => ['a-primary']])]);
        $moduleB = $this->insert('tl_module', ['pid' => $themeB, 'type' => 'navigation', 'pcuClasses' => serialize(['site' => ['a-primary', 'b-primary']])]);

        return [$themeA, $themeB, $moduleA, $moduleB];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(string $table, array $row): int
    {
        $this->connection->insert($table, $row);

        return (int) $this->connection->lastInsertId();
    }

    private function fetch(string $table, int $id, string $column): mixed
    {
        return $this->connection->fetchOne(\sprintf('SELECT %s FROM %s WHERE id = ?', $column, $table), [$id]);
    }

    private function invoke(string $table, int $id): void
    {
        $dc = $this->createStub(DataContainer::class);
        $dc->method('__get')->willReturnMap([['table', $table], ['id', $id]]);

        (new ClassAttributeListener($this->connection, new TargetRegistry([]), new ClassGroupRepository($this->connection), new ThemeResolver($this->connection)))($dc);
    }
}
