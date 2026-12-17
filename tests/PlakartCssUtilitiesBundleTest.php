<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plakart\CssUtilitiesBundle\PlakartCssUtilitiesBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class PlakartCssUtilitiesBundleTest extends TestCase
{
    /**
     * @param list<array<string, mixed>>                                  $configs
     * @param list<array{path: string, name: string, theme: string|null}> $expected
     */
    #[DataProvider('presetSourceProvider')]
    public function testPresetSources(array $configs, array $expected): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());

        new PlakartCssUtilitiesBundle()->getContainerExtension()?->load($configs, $container);

        self::assertSame($expected, $container->getParameter('plakart_css_utilities.preset_sources'));
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, list<array{path: string, name: string, theme: string|null}>}>
     */
    public static function presetSourceProvider(): iterable
    {
        yield 'default unscoped file' => [
            [],
            [['path' => '%kernel.project_dir%/files/theme/css-classes.json', 'name' => 'files/theme/css-classes.json', 'theme' => null]],
        ];

        yield 'custom unscoped file' => [
            [['preset_file' => '/abs/classes.json']],
            [['path' => '/abs/classes.json', 'name' => '/abs/classes.json', 'theme' => null]],
        ];

        yield 'theme files replace the default' => [
            [['preset_files' => [['file' => 'files/a/css-classes.json', 'theme' => 'Site A'], ['file' => 'files/b/css-classes.json', 'theme' => 'Site B']]]],
            [
                ['path' => '%kernel.project_dir%/files/a/css-classes.json', 'name' => 'files/a/css-classes.json', 'theme' => 'Site A'],
                ['path' => '%kernel.project_dir%/files/b/css-classes.json', 'name' => 'files/b/css-classes.json', 'theme' => 'Site B'],
            ],
        ];

        yield 'explicit unscoped file and theme files' => [
            [['preset_file' => 'files/theme/css-classes.json', 'preset_files' => [['file' => 'files/a/css-classes.json', 'theme' => 'Site A']]]],
            [
                ['path' => '%kernel.project_dir%/files/theme/css-classes.json', 'name' => 'files/theme/css-classes.json', 'theme' => null],
                ['path' => '%kernel.project_dir%/files/a/css-classes.json', 'name' => 'files/a/css-classes.json', 'theme' => 'Site A'],
            ],
        ];
    }
}
