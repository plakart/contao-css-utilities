<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\EventListener\DataContainer;

use Contao\CoreBundle\DataContainer\PaletteManipulator;
use Contao\CoreBundle\DataContainer\RecordLabel;
use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Contao\CoreBundle\Slug\Slug;
use Contao\DataContainer;
use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use Plakart\CssUtilitiesBundle\ClassSelection\ClassGroupRepository;
use Plakart\CssUtilitiesBundle\ClassSelection\ThemeResolver;
use Plakart\CssUtilitiesBundle\Target\TargetRegistry;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * DCA callbacks of tl_pcu_class_group: target and type options, type fields, alias, themes.
 */
class ClassGroupListener
{
    /**
     * Type restriction field per target key.
     */
    public const TYPE_FIELDS = [
        'content' => 'contentTypes',
        'module' => 'moduleTypes',
        'form_field' => 'formFieldTypes',
    ];

    public function __construct(
        private readonly TargetRegistry $targets,
        private readonly Connection $connection,
        private readonly Slug $slug,
        private readonly RequestStack $requestStack,
        private readonly ThemeResolver $themeResolver,
    ) {
    }

    /**
     * @return array<string, string>
     */
    #[AsCallback('tl_pcu_class_group', 'fields.targets.options')]
    public function targetOptions(): array
    {
        $options = [];

        foreach (array_keys($this->targets->all()) as $key) {
            $options[$key] = $GLOBALS['TL_LANG']['tl_pcu_class_group']['targetOptions'][$key] ?? $key;
        }

        return $options;
    }

    /**
     * @return array<string, array<string, string>>
     */
    #[AsCallback('tl_pcu_class_group', 'fields.contentTypes.options')]
    public function contentTypeOptions(): array
    {
        return self::groupedTypeOptions($GLOBALS['TL_CTE'] ?? [], $GLOBALS['TL_LANG']['CTE'] ?? []);
    }

    /**
     * @return array<string, array<string, string>>
     */
    #[AsCallback('tl_pcu_class_group', 'fields.moduleTypes.options')]
    public function moduleTypeOptions(): array
    {
        return self::groupedTypeOptions($GLOBALS['FE_MOD'] ?? [], $GLOBALS['TL_LANG']['FMD'] ?? []);
    }

    /**
     * @return array<string, string>
     */
    #[AsCallback('tl_pcu_class_group', 'fields.formFieldTypes.options')]
    public function formFieldTypeOptions(): array
    {
        $options = [];

        foreach (array_keys($GLOBALS['TL_FFL'] ?? []) as $type) {
            $options[$type] = self::label($GLOBALS['TL_LANG']['FFL'] ?? [], $type);
        }

        return $options;
    }

    /**
     * Shows the type restriction fields of the checked targets.
     */
    #[AsCallback('tl_pcu_class_group', 'config.onload')]
    public function addTypeFields(?DataContainer $dc = null): void
    {
        if (null === $dc || !$dc->id) {
            return;
        }

        $targets = $this->connection->fetchOne('SELECT targets FROM tl_pcu_class_group WHERE id = ?', [(int) $dc->id]);
        $targets = StringUtil::deserialize(\is_string($targets) ? $targets : null, true);

        $fields = [];

        foreach (self::TYPE_FIELDS as $key => $field) {
            if (\in_array($key, $targets, true) && $this->targets->has($key)) {
                $fields[] = $field;
            }
        }

        if ([] === $fields) {
            return;
        }

        PaletteManipulator::create()
            ->addField($fields, 'targets', PaletteManipulator::POSITION_AFTER)
            ->applyToPalette('default', 'tl_pcu_class_group')
        ;
    }

    /**
     * Generates the alias from the title if empty and validates it. The alias must be
     * unique among groups whose theme restrictions overlap.
     */
    #[AsCallback('tl_pcu_class_group', 'fields.alias.save')]
    public function saveAlias(mixed $value, DataContainer $dc): string
    {
        $value = trim((string) $value);
        $themes = $this->submittedThemes($dc);

        if ('' !== $value) {
            if (!self::isValidAlias($value)) {
                throw new \RuntimeException($GLOBALS['TL_LANG']['tl_pcu_class_group']['invalidAlias'] ?? 'Invalid alias.');
            }

            if ($this->isAliasTaken($value, $themes, (int) $dc->id)) {
                throw new \RuntimeException(\sprintf($GLOBALS['TL_LANG']['tl_pcu_class_group']['aliasTaken'] ?? 'The alias "%s" is already used.', $value));
            }

            return $value;
        }

        // activeRecord holds the values submitted in this request (title is saved before alias)
        $title = trim((string) ($dc->activeRecord->title ?? $dc->getCurrentRecord()['title'] ?? ''));

        return $this->slug->generate(
            '' !== $title ? $title : 'group',
            ['validChars' => '0-9a-z', 'delimiter' => '-', 'locale' => 'de'],
            fn (string $alias): bool => $this->isAliasTaken($alias, $themes, (int) $dc->id),
            'group-',
        );
    }

    /**
     * Validates the alias against the new theme restriction when the alias itself is not
     * part of the submit (e.g. "edit multiple" with only this field); otherwise the alias
     * callback validates both, independent of the field order.
     */
    #[AsCallback('tl_pcu_class_group', 'fields.themes.save')]
    public function saveThemes(mixed $value, DataContainer $dc): mixed
    {
        if (null !== $this->submittedValue($dc, 'alias')) {
            return $value;
        }

        $alias = (string) ($dc->getCurrentRecord()['alias'] ?? '');

        if ('' !== $alias && $this->isAliasTaken($alias, ClassGroupRepository::normalizeThemes($value), (int) $dc->id)) {
            throw new \RuntimeException(\sprintf($GLOBALS['TL_LANG']['tl_pcu_class_group']['aliasTaken'] ?? 'The alias "%s" is already used.', $alias));
        }

        return $value;
    }

    /**
     * Whether another group with this alias is visible in one of the themes ([] = all themes).
     *
     * @param list<int> $themes
     */
    public function isAliasTaken(string $alias, array $themes, int $id): bool
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT themes FROM tl_pcu_class_group WHERE alias = ? AND id != ?',
            [$alias, $id],
        );

        foreach ($rows as $row) {
            if (ClassGroupRepository::themesOverlap($themes, ClassGroupRepository::themesFromRow($row))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Shows the themes of restricted groups in the list.
     *
     * Contao 6 treats strings returned by label callbacks as plain text, so the HTML is
     * wrapped in a RecordLabel there (the class does not exist in 5.7).
     *
     * @param array<string, mixed> $row
     */
    #[AsCallback('tl_pcu_class_group', 'list.label.label_callback')]
    public function listLabel(array $row): object|string
    {
        $html = self::listLabelHtml($row, $this->themeResolver->themeNames());

        return class_exists(RecordLabel::class) ? RecordLabel::fromHtml($html) : $html;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $themeNames
     */
    public static function listLabelHtml(array $row, array $themeNames): string
    {
        $html = \sprintf(
            '%s <span class="tl_gray">[%s]</span>',
            StringUtil::specialchars((string) ($row['title'] ?? '')),
            StringUtil::specialchars((string) ($row['alias'] ?? '')),
        );

        $themes = ClassGroupRepository::themesFromRow($row);

        if ([] === $themes) {
            return $html;
        }

        $themes = array_map(static fn (int $id): string => $themeNames[$id] ?? '#'.$id, $themes);

        return $html.\sprintf(' <span class="tl_gray">– %s</span>', StringUtil::specialchars(implode(', ', $themes)));
    }

    /**
     * The theme restriction as submitted in this request, or as stored if the field is
     * not part of the submit.
     *
     * @return list<int>
     */
    private function submittedThemes(DataContainer $dc): array
    {
        $value = $this->submittedValue($dc, 'themes');

        if (null !== $value) {
            return ClassGroupRepository::normalizeThemes(\is_array($value) ? $value : []);
        }

        return ClassGroupRepository::themesFromRow($dc->getCurrentRecord() ?? []);
    }

    /**
     * The raw POST value of a field of this record (also in "edit multiple", where the
     * fields are suffixed with the record ID), or null if it was not submitted.
     */
    private function submittedValue(DataContainer $dc, string $field): mixed
    {
        $post = $this->requestStack->getCurrentRequest()?->request;

        if (null === $post) {
            return null;
        }

        foreach ([$field, $field.'_'.$dc->id] as $name) {
            if ($post->has($name)) {
                return $post->all()[$name];
            }
        }

        return null;
    }

    public static function isValidAlias(string $alias): bool
    {
        return 1 === preg_match('/^[a-z0-9_-]+$/', $alias);
    }

    /**
     * Builds select options grouped like the core type selects.
     *
     * @param array<string, mixed> $registry e.g. $GLOBALS['TL_CTE'] (group => [type => class])
     * @param array<string, mixed> $labels   e.g. $GLOBALS['TL_LANG']['CTE']
     *
     * @return array<string, array<string, string>>
     */
    public static function groupedTypeOptions(array $registry, array $labels): array
    {
        $options = [];

        foreach ($registry as $group => $types) {
            if (!\is_array($types) || [] === $types) {
                continue;
            }

            $groupLabel = self::label($labels, (string) $group);

            foreach (array_keys($types) as $type) {
                $options[$groupLabel][(string) $type] = self::label($labels, (string) $type);
            }
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $labels
     */
    private static function label(array $labels, string $key): string
    {
        $label = $labels[$key] ?? null;

        if (\is_array($label)) {
            $label = $label[0] ?? null;
        }

        return \is_string($label) && '' !== $label ? $label : $key;
    }
}
