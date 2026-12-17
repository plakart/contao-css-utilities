<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\Preset;

/**
 * A configured preset file, optionally bound to a theme (matched by tl_theme.name).
 */
final readonly class PresetSource
{
    /**
     * @param string      $path  absolute path of the file
     * @param string      $name  path as configured (stable across environments)
     * @param string|null $theme theme name, null = unscoped
     */
    public function __construct(
        public string $path,
        public string $name,
        public ?string $theme = null,
    ) {
    }

    public function isScoped(): bool
    {
        return null !== $this->theme;
    }

    /**
     * The parsed preset, or null if the file is missing or invalid.
     */
    public function load(): ?Preset
    {
        $json = is_file($this->path) ? @file_get_contents($this->path) : false;

        if (false === $json) {
            return null;
        }

        try {
            return PresetSerializer::fromJson($json);
        } catch (InvalidPresetException) {
            return null;
        }
    }
}
