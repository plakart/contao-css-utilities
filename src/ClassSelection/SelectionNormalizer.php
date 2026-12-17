<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\ClassSelection;

use Contao\StringUtil;

/**
 * Reduces a submitted or stored class selection to what the given groups allow.
 */
final class SelectionNormalizer
{
    /**
     * @param mixed            $input  array or serialized array of group alias => class(es)
     * @param list<ClassGroup> $groups groups available for the record
     *
     * @return array<string, list<string>> in group order, without empty groups
     */
    public static function normalize(mixed $input, array $groups): array
    {
        if (\is_string($input)) {
            $input = StringUtil::deserialize($input, true);
        }

        if (!\is_array($input)) {
            return [];
        }

        $selection = [];

        foreach ($groups as $group) {
            $values = $input[$group->alias] ?? [];
            $values = \is_array($values) ? $values : [$values];

            $classes = [];

            foreach ($values as $value) {
                if (\is_string($value) && isset($group->classes[$value]) && !\in_array($value, $classes, true)) {
                    $classes[] = $value;
                }
            }

            if (!$group->multiple) {
                $classes = \array_slice($classes, 0, 1);
            }

            if ([] !== $classes) {
                $selection[$group->alias] = $classes;
            }
        }

        return $selection;
    }

    /**
     * Stored selections of groups that are hidden for the record only because of their
     * theme restriction. They are kept on save so that a record whose theme cannot be
     * resolved (or that moved to another theme) does not lose its classes.
     *
     * @param mixed            $stored  array or serialized array of group alias => class(es)
     * @param list<ClassGroup> $hidden  groups hidden by their theme restriction
     * @param list<ClassGroup> $visible groups available for the record (take precedence)
     *
     * @return array<string, list<string>>
     */
    public static function preserve(mixed $stored, array $hidden, array $visible): array
    {
        if (\is_string($stored)) {
            $stored = StringUtil::deserialize($stored, true);
        }

        if (!\is_array($stored) || [] === $hidden) {
            return [];
        }

        $visibleAliases = array_map(static fn (ClassGroup $group): string => $group->alias, $visible);
        $known = [];

        foreach ($hidden as $group) {
            if (!\in_array($group->alias, $visibleAliases, true)) {
                $known[$group->alias] = [...$known[$group->alias] ?? [], ...array_keys($group->classes)];
            }
        }

        $preserved = [];

        foreach ($known as $alias => $classes) {
            $values = $stored[$alias] ?? [];
            $values = array_values(array_unique(array_filter(
                \is_array($values) ? $values : [$values],
                static fn (mixed $value): bool => \is_string($value) && \in_array($value, $classes, true),
            )));

            if ([] !== $values) {
                $preserved[$alias] = $values;
            }
        }

        return $preserved;
    }

    /**
     * Flattens a normalized selection into a list of classes.
     *
     * @param array<string, list<string>> $selection
     *
     * @return list<string>
     */
    public static function classes(array $selection): array
    {
        return [] === $selection ? [] : array_merge(...array_values($selection));
    }
}
