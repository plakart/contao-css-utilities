<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\Tests\EventListener\DataContainer;

use Contao\CoreBundle\Slug\Slug;
use Contao\DataContainer;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Plakart\CssUtilitiesBundle\ClassSelection\ThemeResolver;
use Plakart\CssUtilitiesBundle\EventListener\DataContainer\ClassGroupListener;
use Plakart\CssUtilitiesBundle\Target\TargetRegistry;
use Plakart\CssUtilitiesBundle\Tests\DatabaseTestTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ClassGroupListenerTest extends TestCase
{
    use DatabaseTestTrait;

    protected function tearDown(): void
    {
        unset($GLOBALS['TL_LANG'], $GLOBALS['TL_CTE'], $GLOBALS['TL_FFL']);

        parent::tearDown();
    }

    public function testTargetOptionsContainOnlyInstalledTargets(): void
    {
        $GLOBALS['TL_LANG']['tl_pcu_class_group']['targetOptions'] = ['content' => 'Content elements'];

        $listener = new ClassGroupListener(
            new TargetRegistry([]),
            $this->createStub(Connection::class),
            $this->createStub(Slug::class),
            new RequestStack(),
            $this->createStub(ThemeResolver::class),
        );

        self::assertSame(
            ['content' => 'Content elements', 'article' => 'article', 'form_field' => 'form_field', 'module' => 'module', 'page' => 'page'],
            $listener->targetOptions(),
        );
    }

    public function testGroupedTypeOptions(): void
    {
        $registry = [
            'texts' => ['headline' => 'A', 'text' => 'B'],
            'links' => ['hyperlink' => 'C'],
            'empty' => [],
        ];

        $labels = [
            'texts' => 'Text elements',
            'headline' => ['Headline', 'Description'],
            'hyperlink' => ['Hyperlink'],
        ];

        self::assertSame(
            [
                'Text elements' => ['headline' => 'Headline', 'text' => 'text'],
                'links' => ['hyperlink' => 'Hyperlink'],
            ],
            ClassGroupListener::groupedTypeOptions($registry, $labels),
        );
    }

    public function testFormFieldTypeOptions(): void
    {
        $GLOBALS['TL_FFL'] = ['text' => 'A', 'submit' => 'B'];
        $GLOBALS['TL_LANG']['FFL']['text'] = ['Text field', ''];

        $listener = new ClassGroupListener(
            new TargetRegistry([]),
            $this->createStub(Connection::class),
            $this->createStub(Slug::class),
            new RequestStack(),
            $this->createStub(ThemeResolver::class),
        );

        self::assertSame(['text' => 'Text field', 'submit' => 'submit'], $listener->formFieldTypeOptions());
    }

    public function testAliasValidation(): void
    {
        self::assertTrue(ClassGroupListener::isValidAlias('buttons'));
        self::assertTrue(ClassGroupListener::isValidAlias('article-width_2'));
        self::assertFalse(ClassGroupListener::isValidAlias('Buttons'));
        self::assertFalse(ClassGroupListener::isValidAlias('foo bar'));
        self::assertFalse(ClassGroupListener::isValidAlias(''));
    }

    public function testAliasIsUniquePerThemeScope(): void
    {
        $connection = self::createConnection();
        self::insertGroup($connection, ['alias' => 'buttons', 'themes' => ['1']]);
        self::insertGroup($connection, ['alias' => 'width']);

        $listener = $this->createListener($connection);

        self::assertFalse($listener->isAliasTaken('buttons', [2], 0));
        self::assertTrue($listener->isAliasTaken('buttons', [1, 2], 0));
        self::assertTrue($listener->isAliasTaken('buttons', [], 0), 'unrestricted overlaps every theme');
        self::assertTrue($listener->isAliasTaken('width', [3], 0));
        self::assertFalse($listener->isAliasTaken('buttons', [1], 1), 'the group itself does not count');
        self::assertFalse($listener->isAliasTaken('other', [], 0));
    }

    public function testSaveAliasUsesTheSubmittedThemes(): void
    {
        $connection = self::createConnection();
        self::insertGroup($connection, ['alias' => 'buttons', 'themes' => ['1']]);
        $id = self::insertGroup($connection, ['alias' => 'new']);

        $GLOBALS['TL_LANG']['tl_pcu_class_group']['aliasTaken'] = 'Taken: %s';

        // Stored record is unrestricted, but theme 2 is submitted in the same request
        $listener = $this->createListener($connection, new Request(request: ['alias' => 'buttons', 'themes' => ['2']]));
        self::assertSame('buttons', $listener->saveAlias('buttons', $this->createDc($id, ['alias' => 'new', 'themes' => null])));

        $listener = $this->createListener($connection, new Request(request: ['alias' => 'buttons', 'themes' => '']));
        $this->expectExceptionMessage('Taken: buttons');
        $listener->saveAlias('buttons', $this->createDc($id, ['alias' => 'new', 'themes' => null]));
    }

    public function testSaveThemesValidatesTheStoredAliasInEditMultiple(): void
    {
        $connection = self::createConnection();
        self::insertGroup($connection, ['alias' => 'buttons', 'themes' => ['1']]);
        $id = self::insertGroup($connection, ['alias' => 'buttons', 'themes' => ['2']]);

        $GLOBALS['TL_LANG']['tl_pcu_class_group']['aliasTaken'] = 'Taken: %s';
        $dc = $this->createDc($id, ['alias' => 'buttons', 'themes' => serialize(['2'])]);

        // Alias submitted too: the alias callback validates
        $listener = $this->createListener($connection, new Request(request: ['alias_'.$id => 'buttons', 'themes_'.$id => ['1']]));
        self::assertSame(['1'], $listener->saveThemes(['1'], $dc));

        $listener = $this->createListener($connection, new Request(request: ['themes_'.$id => ['3']]));
        self::assertSame(['3'], $listener->saveThemes(['3'], $dc));

        $listener = $this->createListener($connection, new Request(request: ['themes_'.$id => '']));
        $this->expectExceptionMessage('Taken: buttons');
        $listener->saveThemes('', $dc);
    }

    public function testListLabelShowsThemes(): void
    {
        self::assertSame(
            'A &amp; B <span class="tl_gray">[ab]</span>',
            ClassGroupListener::listLabelHtml(['title' => 'A & B', 'alias' => 'ab', 'themes' => null], [1 => 'Site A']),
        );
        self::assertSame(
            'A <span class="tl_gray">[a]</span> <span class="tl_gray">– Site A, #7</span>',
            ClassGroupListener::listLabelHtml(['title' => 'A', 'alias' => 'a', 'themes' => serialize(['7', '1'])], [1 => 'Site A']),
        );
    }

    private function createListener(Connection $connection, ?Request $request = null): ClassGroupListener
    {
        $requestStack = new RequestStack();

        if (null !== $request) {
            $requestStack->push($request);
        }

        return new ClassGroupListener(
            new TargetRegistry([]),
            $connection,
            $this->createStub(Slug::class),
            $requestStack,
            $this->createStub(ThemeResolver::class),
        );
    }

    /**
     * @param array<string, mixed> $record
     */
    private function createDc(int $id, array $record): DataContainer
    {
        $dc = $this->createStub(DataContainer::class);
        $dc->method('__get')->willReturnMap([['table', 'tl_pcu_class_group'], ['id', $id]]);
        $dc->method('getCurrentRecord')->willReturn($record);

        return $dc;
    }
}
