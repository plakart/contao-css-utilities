<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\ClassSelection;

/**
 * A published class group with its published classes.
 */
final readonly class ClassGroup
{
    /**
     * @param array<string, list<string>> $targets target key => allowed types ([] = all types)
     * @param array<string, string>       $classes CSS class => label, in sorting order
     * @param list<int>                   $themes  theme IDs the group is restricted to ([] = all themes)
     */
    public function __construct(
        public int $id,
        public string $alias,
        public string $title,
        public bool $multiple,
        public array $targets,
        public array $classes,
        public array $themes = [],
    ) {
    }

    /**
     * Whether the group is offered in the theme (null = unknown theme: only unrestricted groups).
     */
    public function isVisibleIn(?int $theme): bool
    {
        return [] === $this->themes || (null !== $theme && \in_array($theme, $this->themes, true));
    }

    public function appliesTo(string $targetKey, ?string $type): bool
    {
        if (!isset($this->targets[$targetKey])) {
            return false;
        }

        $types = $this->targets[$targetKey];

        return [] === $types || (null !== $type && \in_array($type, $types, true));
    }
}
