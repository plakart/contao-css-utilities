<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\Preset;

use Doctrine\DBAL\Connection;
use Plakart\CssUtilitiesBundle\ClassSelection\ClassGroupRepository;
use Plakart\CssUtilitiesBundle\EventListener\DataContainer\ClassGroupListener;

/**
 * Imports presets: groups are matched by alias, classes by CSS class within their group.
 *
 * New records are created. Existing records are only changed if they are explicitly
 * listed in $updates; alias, CSS class (the matching keys) and themes never change.
 *
 * With a target theme, groups are matched among the groups visible in that theme
 * (restricted to it first, then unrestricted) and new groups are restricted to it.
 * Without one, groups are matched among unrestricted groups; an alias that is only
 * used by theme-restricted groups is a conflict and skipped (a new unrestricted group
 * would share the alias with them).
 *
 * @phpstan-import-type Change from ImportPlan
 *
 * @phpstan-type ExistingClass array{id: int, label: string, published: bool}
 * @phpstan-type ExistingGroup array{id: int, title: string, multiple: bool, targets: array<string, list<string>>, published: bool, classes: array<string, ExistingClass>}
 */
class PresetImporter
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function plan(Preset $preset, ?int $theme = null): ImportPlan
    {
        [$existing, $conflicts] = $this->loadExisting($theme);
        $groups = [];

        foreach ($preset->groups as $group) {
            $existingGroup = $existing[$group->alias] ?? null;
            $classes = [];

            foreach ($group->classes as $class) {
                $existingClass = $existingGroup['classes'][$class->class] ?? null;

                $classes[] = [
                    'class' => $class,
                    'isNew' => null === $existingClass,
                    'changes' => null === $existingClass ? [] : self::classChanges($existingClass, $class),
                ];
            }

            $groups[] = [
                'group' => $group,
                'isNew' => null === $existingGroup,
                'changes' => null === $existingGroup ? [] : self::groupChanges($existingGroup, $group),
                'classes' => $classes,
                'conflict' => isset($conflicts[$group->alias]),
            ];
        }

        $existingSpacing = $this->loadExistingSpacing();
        $spacing = [];

        foreach ($preset->spacing as $step) {
            $label = $existingSpacing[$step->step] ?? null;

            $spacing[] = [
                'step' => $step,
                'isNew' => null === $label,
                'changes' => null === $label || $label === $step->label ? [] : [['field' => 'label', 'old' => $label, 'new' => $step->label]],
            ];
        }

        return new ImportPlan($groups, $spacing, $theme);
    }

    /**
     * @param array<string, list<string>>|null                                                              $selection        group alias => new CSS classes to import; null = everything new
     * @param array{groups?: list<string>, classes?: array<string, list<string>>, spacing?: list<int>}|null $updates          existing groups (aliases), classes (alias => CSS classes) and spacing steps to overwrite with the preset values
     * @param list<int>|null                                                                                $spacingSelection new spacing steps to import; null = all new ones
     * @param int|null                                                                                      $theme            target theme: new groups are restricted to it; null = unrestricted
     *
     * @return array{groups: int, classes: int, spacing: int, updatedGroups: int, updatedClasses: int, updatedSpacing: int}
     */
    public function apply(Preset $preset, ?array $selection = null, ?array $updates = null, ?array $spacingSelection = null, ?int $theme = null): array
    {
        return $this->connection->transactional(function () use ($preset, $selection, $updates, $spacingSelection, $theme): array {
            [$existing, $conflicts] = $this->loadExisting($theme);
            $result = ['groups' => 0, 'classes' => 0, 'spacing' => 0, 'updatedGroups' => 0, 'updatedClasses' => 0, 'updatedSpacing' => 0];

            $this->applySpacing($preset, $spacingSelection, $updates['spacing'] ?? [], $result);

            foreach ($preset->groups as $group) {
                $existingGroup = $existing[$group->alias] ?? null;

                if (isset($conflicts[$group->alias])) {
                    continue;
                }

                if (null !== $existingGroup) {
                    $result['updatedGroups'] += $this->updateGroup($existingGroup, $group, \in_array($group->alias, $updates['groups'] ?? [], true));
                    $result['updatedClasses'] += $this->updateClasses($existingGroup, $group, $updates['classes'][$group->alias] ?? []);
                }

                if (null !== $selection && !\array_key_exists($group->alias, $selection)) {
                    continue;
                }

                $classes = array_values(array_filter(
                    $group->classes,
                    static fn (PresetClass $class): bool => (null === $selection || \in_array($class->class, $selection[$group->alias], true))
                        && !isset($existingGroup['classes'][$class->class]),
                ));

                if (null === $existingGroup) {
                    $groupId = $this->insertGroup($group, $theme);
                    ++$result['groups'];
                } else {
                    $groupId = $existingGroup['id'];
                }

                $result['classes'] += $this->insertClasses($groupId, $classes);
            }

            return $result;
        });
    }

    /**
     * @param list<int>|null     $selection
     * @param list<int>          $updates
     * @param array<string, int> $result
     */
    private function applySpacing(Preset $preset, ?array $selection, array $updates, array &$result): void
    {
        $existing = $this->loadExistingSpacing();

        foreach ($preset->spacing as $step) {
            if (!isset($existing[$step->step])) {
                if (null === $selection || \in_array($step->step, $selection, true)) {
                    $this->connection->insert('tl_pcu_spacing', ['tstamp' => time(), 'step' => $step->step, 'label' => $step->label]);
                    ++$result['spacing'];
                }

                continue;
            }

            if ($existing[$step->step] !== $step->label && \in_array($step->step, $updates, true)) {
                $this->connection->update('tl_pcu_spacing', ['tstamp' => time(), 'label' => $step->label], ['step' => $step->step]);
                ++$result['updatedSpacing'];
            }
        }
    }

    /**
     * @return array<int, string> step => label
     */
    private function loadExistingSpacing(): array
    {
        $steps = [];

        foreach ($this->connection->fetchAllAssociative('SELECT step, label FROM tl_pcu_spacing') as $row) {
            $steps[(int) $row['step']] = (string) $row['label'];
        }

        return $steps;
    }

    /**
     * @param ExistingGroup $existing
     *
     * @return list<Change>
     */
    private static function groupChanges(array $existing, PresetGroup $group): array
    {
        $changes = [];

        if ($existing['title'] !== $group->title) {
            $changes[] = ['field' => 'title', 'old' => $existing['title'], 'new' => $group->title];
        }

        if ($existing['multiple'] !== $group->multiple) {
            $changes[] = ['field' => 'multiple', 'old' => self::bool($existing['multiple']), 'new' => self::bool($group->multiple)];
        }

        $old = self::targetsToString($existing['targets']);
        $new = self::targetsToString($group->targets);

        if ($old !== $new) {
            $changes[] = ['field' => 'targets', 'old' => $old, 'new' => $new];
        }

        if ($existing['published'] !== $group->published) {
            $changes[] = ['field' => 'published', 'old' => self::bool($existing['published']), 'new' => self::bool($group->published)];
        }

        return $changes;
    }

    /**
     * @param ExistingClass $existing
     *
     * @return list<Change>
     */
    private static function classChanges(array $existing, PresetClass $class): array
    {
        $changes = [];

        if ($existing['label'] !== $class->label) {
            $changes[] = ['field' => 'label', 'old' => $existing['label'], 'new' => $class->label];
        }

        if ($existing['published'] !== $class->published) {
            $changes[] = ['field' => 'published', 'old' => self::bool($existing['published']), 'new' => self::bool($class->published)];
        }

        return $changes;
    }

    /**
     * Readable, order-independent form of the targets, e.g. "article; content: hyperlink, text".
     *
     * @param array<string, list<string>> $targets
     */
    private static function targetsToString(array $targets): string
    {
        ksort($targets);
        $parts = [];

        foreach ($targets as $key => $types) {
            sort($types);
            $parts[] = [] === $types ? $key : $key.': '.implode(', ', $types);
        }

        return implode('; ', $parts);
    }

    private static function bool(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }

    /**
     * @param ExistingGroup $existing
     */
    private function updateGroup(array $existing, PresetGroup $group, bool $requested): int
    {
        if (!$requested || [] === self::groupChanges($existing, $group)) {
            return 0;
        }

        $this->connection->update('tl_pcu_class_group', [
            'tstamp' => time(),
            'title' => $group->title,
            'multiple' => (int) $group->multiple,
            'published' => (int) $group->published,
            ...self::targetColumns($group),
        ], ['id' => $existing['id']]);

        return 1;
    }

    /**
     * @param ExistingGroup $existing
     * @param list<string>  $requested CSS classes to update
     */
    private function updateClasses(array $existing, PresetGroup $group, array $requested): int
    {
        $count = 0;

        foreach ($group->classes as $class) {
            $existingClass = $existing['classes'][$class->class] ?? null;

            if (null === $existingClass || !\in_array($class->class, $requested, true) || [] === self::classChanges($existingClass, $class)) {
                continue;
            }

            $this->connection->update('tl_pcu_class', [
                'tstamp' => time(),
                'label' => $class->label,
                'published' => (int) $class->published,
            ], ['id' => $existingClass['id']]);

            ++$count;
        }

        return $count;
    }

    private function insertGroup(PresetGroup $group, ?int $theme): int
    {
        $this->connection->insert('tl_pcu_class_group', [
            'tstamp' => time(),
            'themes' => null === $theme ? null : serialize([(string) $theme]),
            'title' => $group->title,
            'alias' => $group->alias,
            'multiple' => (int) $group->multiple,
            'published' => (int) $group->published,
            ...self::targetColumns($group),
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * @return array<string, string|null>
     */
    private static function targetColumns(PresetGroup $group): array
    {
        $columns = ['targets' => serialize(array_keys($group->targets))];

        foreach (ClassGroupListener::TYPE_FIELDS as $key => $field) {
            $types = $group->targets[$key] ?? [];
            $columns[$field] = [] === $types ? null : serialize($types);
        }

        return $columns;
    }

    /**
     * @param list<PresetClass> $classes
     */
    private function insertClasses(int $groupId, array $classes): int
    {
        $sorting = (int) $this->connection->fetchOne('SELECT MAX(sorting) FROM tl_pcu_class WHERE pid = ?', [$groupId]);

        foreach ($classes as $class) {
            $sorting += 128;

            $this->connection->insert('tl_pcu_class', [
                'pid' => $groupId,
                'tstamp' => time(),
                'sorting' => $sorting,
                'label' => $class->label,
                'cssClass' => $class->class,
                'published' => (int) $class->published,
            ]);
        }

        return \count($classes);
    }

    /**
     * Existing groups by alias in the scope of the target theme, and the aliases that
     * conflict (only used by groups outside the scope that a new group would overlap).
     *
     * @return array{0: array<string, ExistingGroup>, 1: array<string, true>}
     */
    private function loadExisting(?int $theme): array
    {
        $existing = [];
        $priority = [];
        $conflicts = [];
        $aliases = [];

        foreach ($this->connection->fetchAllAssociative('SELECT * FROM tl_pcu_class_group ORDER BY id') as $row) {
            $alias = (string) $row['alias'];
            $themes = ClassGroupRepository::themesFromRow($row);

            // Restricted to the target theme beats unrestricted; other groups are out of scope
            $rank = match (true) {
                null !== $theme && \in_array($theme, $themes, true) => 2,
                [] === $themes => 1,
                default => 0,
            };

            if (0 === $rank) {
                if (null === $theme) {
                    $conflicts[$alias] = true;
                }

                continue;
            }

            if (($priority[$alias] ?? 0) >= $rank) {
                continue;
            }

            $priority[$alias] = $rank;
            $existing[$alias] = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'multiple' => (bool) $row['multiple'],
                'targets' => ClassGroupRepository::targetsFromRow($row),
                'published' => (bool) $row['published'],
                'classes' => [],
            ];
        }

        foreach ($existing as $alias => $group) {
            $aliases[$group['id']] = $alias;
            unset($conflicts[$alias]);
        }

        foreach ($this->connection->fetchAllAssociative('SELECT id, pid, cssClass, label, published FROM tl_pcu_class') as $row) {
            if (isset($aliases[(int) $row['pid']])) {
                $existing[$aliases[(int) $row['pid']]]['classes'][(string) $row['cssClass']] = [
                    'id' => (int) $row['id'],
                    'label' => (string) $row['label'],
                    'published' => (bool) $row['published'],
                ];
            }
        }

        return [$existing, $conflicts];
    }
}
