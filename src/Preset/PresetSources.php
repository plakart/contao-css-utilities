<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\Preset;

/**
 * The configured preset files: "preset_file" (unscoped) and "preset_files" (per theme).
 */
class PresetSources
{
    /**
     * @var list<PresetSource>
     */
    private readonly array $sources;

    /**
     * @param list<array{path: string, name: string, theme: string|null}> $presetSources
     */
    public function __construct(array $presetSources)
    {
        $this->sources = array_map(
            static fn (array $source): PresetSource => new PresetSource($source['path'], $source['name'], $source['theme']),
            $presetSources,
        );
    }

    /**
     * @return list<PresetSource>
     */
    public function all(): array
    {
        return $this->sources;
    }

    /**
     * Sources whose file exists, keyed by their configuration index.
     *
     * @return array<int, PresetSource>
     */
    public function existing(): array
    {
        return array_filter($this->sources, static fn (PresetSource $source): bool => is_file($source->path));
    }

    public function get(int $index): ?PresetSource
    {
        return $this->sources[$index] ?? null;
    }
}
