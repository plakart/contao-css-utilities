<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

class PlakartCssUtilitiesBundle extends AbstractBundle
{
    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    public const DEFAULT_PRESET_FILE = 'files/theme/css-classes.json';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('preset_file')
                    ->info(\sprintf('CSS class preset (JSON) imported on install, for all themes; relative paths are resolved against the project directory. Defaults to "%s" unless "preset_files" is configured.', self::DEFAULT_PRESET_FILE))
                    ->defaultNull()
                ->end()
                ->arrayNode('preset_files')
                    ->info('CSS class presets imported into a theme (matched by its name) once the theme exists.')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('file')->isRequired()->cannotBeEmpty()->end()
                            ->scalarNode('theme')->isRequired()->cannotBeEmpty()->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        /** @var list<array{file: string, theme: string}> $presetFiles */
        $presetFiles = $config['preset_files'] ?? [];
        $presetFile = $config['preset_file'] ?? ([] === $presetFiles ? self::DEFAULT_PRESET_FILE : null);
        $sources = [];

        if (null !== $presetFile && '' !== $presetFile) {
            $sources[] = self::source((string) $presetFile, null);
        }

        foreach ($presetFiles as $entry) {
            $sources[] = self::source((string) $entry['file'], (string) $entry['theme']);
        }

        $container->parameters()->set('plakart_css_utilities.preset_sources', $sources);
        $container->import('../config/services.yaml');
    }

    /**
     * @return array{path: string, name: string, theme: string|null}
     */
    private static function source(string $file, ?string $theme): array
    {
        return [
            'path' => Path::isAbsolute($file) ? $file : '%kernel.project_dir%/'.$file,
            'name' => $file,
            'theme' => $theme,
        ];
    }
}
