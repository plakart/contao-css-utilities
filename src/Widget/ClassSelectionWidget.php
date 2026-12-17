<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\Widget;

use Contao\DataContainer;
use Contao\StringUtil;
use Contao\System;
use Contao\Widget;
use Plakart\CssUtilitiesBundle\ClassSelection\ClassGroup;
use Plakart\CssUtilitiesBundle\ClassSelection\ClassGroupRepository;
use Plakart\CssUtilitiesBundle\ClassSelection\SelectionNormalizer;
use Plakart\CssUtilitiesBundle\ClassSelection\ThemeResolver;
use Plakart\CssUtilitiesBundle\Target\TargetRegistry;

/**
 * Renders one select per class group that applies to the edited record.
 *
 * The value is a serialized array of group alias => list of CSS classes.
 */
class ClassSelectionWidget extends Widget
{
    public const STYLESHEET = 'bundles/plakartcssutilities/css/backend.css|static';

    public const SCRIPT = 'bundles/plakartcssutilities/js/class-select.js|static';

    protected $blnSubmitInput = true;

    protected $strTemplate = 'be_widget';

    /**
     * @var list<ClassGroup>|null
     */
    private ?array $groups = null;

    /**
     * Groups that apply to the record but are hidden by their theme restriction.
     *
     * @var list<ClassGroup>
     */
    private array $hiddenGroups = [];

    /**
     * @param list<ClassGroup> $groups
     * @param list<ClassGroup> $hidden groups hidden by their theme restriction, their stored selection is kept
     */
    public function setGroups(array $groups, array $hidden = []): void
    {
        $this->groups = $groups;
        $this->hiddenGroups = $hidden;
    }

    public function generate(): string
    {
        $GLOBALS['TL_CSS'][] = self::STYLESHEET;
        $GLOBALS['TL_JAVASCRIPT'][] = self::SCRIPT;

        $selection = SelectionNormalizer::normalize($this->varValue, $this->getGroups());
        $html = [];

        foreach ($this->getGroups() as $group) {
            $html[] = $this->generateGroup($group, $selection[$group->alias] ?? []);
        }

        return \sprintf('<div class="pcu-class-selection" id="ctrl_%s">%s</div>%s', $this->strId, implode('', $html), $this->wizard);
    }

    protected function validator($varInput): string
    {
        $groups = $this->getGroups();

        // $this->varValue still holds the stored value here
        $selection = SelectionNormalizer::normalize($varInput, $groups)
            + SelectionNormalizer::preserve($this->varValue, $this->hiddenGroups, $groups);

        return [] === $selection ? '' : serialize($selection);
    }

    /**
     * @param list<string> $selected
     */
    private function generateGroup(ClassGroup $group, array $selected): string
    {
        $id = $this->strId.'_'.$group->alias;
        $name = $this->strName.'['.$group->alias.']';
        $options = [];

        if (!$group->multiple) {
            $options[] = '<option value="">-</option>';
        }

        foreach ($group->classes as $class => $label) {
            $options[] = \sprintf(
                '<option value="%s"%s>%s</option>',
                StringUtil::specialchars($class),
                \in_array($class, $selected, true) ? ' selected' : '',
                StringUtil::specialchars($label),
            );
        }

        $select = \sprintf(
            '%s<pcu-class-select class="tl_select_wrapper" data-search-placeholder="%s"><select name="%s" id="ctrl_%s" class="%s"%s data-action="focus->contao--scroll-offset#store">%s</select></pcu-class-select>',
            $group->multiple ? \sprintf('<input type="hidden" name="%s" value="">', $name) : '',
            StringUtil::specialchars($GLOBALS['TL_LANG']['MSC']['pcu_search_placeholder'] ?? ''),
            $group->multiple ? $name.'[]' : $name,
            $id,
            $group->multiple ? 'tl_mselect' : 'tl_select',
            $group->multiple ? ' multiple' : '',
            implode('', $options),
        );

        return \sprintf(
            '<div class="pcu-class-selection__group"><label for="ctrl_%s">%s</label>%s</div>',
            $id,
            StringUtil::specialchars($group->title),
            $select,
        );
    }

    /**
     * @return list<ClassGroup>
     */
    private function getGroups(): array
    {
        if (null !== $this->groups) {
            return $this->groups;
        }

        $dc = $this->objDca;

        if (!$dc instanceof DataContainer) {
            return $this->groups = [];
        }

        $container = System::getContainer();
        $target = $container->get(TargetRegistry::class)->forTable($dc->table);

        if (null === $target) {
            return $this->groups = [];
        }

        $record = $dc->getCurrentRecord() ?? [];
        $type = null !== $target->typeField && isset($record[$target->typeField]) ? (string) $record[$target->typeField] : null;
        $theme = $container->get(ThemeResolver::class)->scopeTheme($target->table, $record);
        $repository = $container->get(ClassGroupRepository::class);

        $this->hiddenGroups = $repository->findHiddenFor($target->key, $type, $theme);

        return $this->groups = $repository->findPublishedFor($target->key, $type, $theme);
    }
}
