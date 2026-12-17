<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\Controller\Backend;

use Contao\CoreBundle\Controller\Backend\AbstractBackendController;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\Message;
use Plakart\CssUtilitiesBundle\ClassSelection\ThemeResolver;
use Plakart\CssUtilitiesBundle\Preset\ImportPlan;
use Plakart\CssUtilitiesBundle\Preset\InvalidPresetException;
use Plakart\CssUtilitiesBundle\Preset\PresetImporter;
use Plakart\CssUtilitiesBundle\Preset\PresetSerializer;
use Plakart\CssUtilitiesBundle\Preset\PresetSources;
use Plakart\CssUtilitiesBundle\Widget\ClassSelectionWidget;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Three steps: choose a file -> preview with selection -> import.
 *
 * The preset JSON travels in a hidden field between preview and import and is
 * validated again, so no session state is needed.
 */
#[Route('%contao.backend.route_prefix%/pcu-css-classes/import', name: self::ROUTE, defaults: ['_scope' => 'backend'], methods: ['GET', 'POST'])]
class ImportController extends AbstractBackendController
{
    public const ROUTE = 'plakart_css_utilities_import';

    private const MAX_SIZE = 1024 * 1024;

    public function __construct(
        private readonly PresetImporter $importer,
        private readonly PresetSources $sources,
        private readonly ThemeResolver $themes,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $this->denyAccessUnlessGranted(ContaoCorePermissions::USER_CAN_ACCESS_MODULE, 'pcu_css_classes');

        $step = $request->request->getString('step');

        try {
            if ('preview' === $step) {
                return $this->preview(...$this->readSource($request));
            }

            if ('apply' === $step) {
                return $this->apply($request);
            }
        } catch (InvalidPresetException $e) {
            return $this->renderUpload($e->getMessage());
        }

        return $this->renderUpload();
    }

    private function preview(string $json, ?int $theme): Response
    {
        $plan = $this->importer->plan(PresetSerializer::fromJson($json), $theme);

        $GLOBALS['TL_CSS'][] = ClassSelectionWidget::STYLESHEET;

        return $this->render('@Contao/backend/pcu_css_classes/import_preview.html.twig', [
            'headline' => $this->lang('pcu_import_headline'),
            'title' => $this->lang('pcu_import_headline'),
            'plan' => $plan,
            'json' => base64_encode($json),
            'theme' => $theme,
            'theme_name' => null === $theme ? null : ($this->themes->themeNames()[$theme] ?? null),
            'has_themes' => [] !== $this->themes->themeNames(),
        ]);
    }

    private function apply(Request $request): Response
    {
        $json = base64_decode($request->request->getString('json'), true);

        if (false === $json) {
            throw new InvalidPresetException($this->lang('pcu_import_invalid'));
        }

        $preset = PresetSerializer::fromJson($json);
        $theme = $this->theme($request);
        $result = $this->importer->apply(
            $preset,
            self::selection($this->importer->plan($preset, $theme), $request),
            self::updates($request),
            self::steps($request, 'spacing'),
            $theme,
        );

        Message::addConfirmation(\sprintf(
            $this->lang('pcu_import_done'),
            $result['groups'],
            $result['classes'],
            $result['spacing'],
            $result['updatedGroups'],
            $result['updatedClasses'],
            $result['updatedSpacing'],
        ));

        return new RedirectResponse($this->generateUrl('contao_backend', ['do' => 'pcu_css_classes']), Response::HTTP_SEE_OTHER);
    }

    /**
     * @return array<string, list<string>>
     */
    private static function selection(ImportPlan $plan, Request $request): array
    {
        $groups = array_map(strval(...), $request->request->all('groups'));
        $classes = $request->request->all('classes');
        $selection = [];

        foreach ($plan->groups as $item) {
            $group = $item['group'];
            $selected = \is_array($classes[$group->alias] ?? null) ? array_values(array_map(strval(...), $classes[$group->alias])) : [];

            if ($item['conflict'] ?? false) {
                continue;
            }

            // New groups need their own checkbox, existing ones only receive new classes
            if ($item['isNew'] ? \in_array($group->alias, $groups, true) : [] !== $selected) {
                $selection[$group->alias] = $selected;
            }
        }

        return $selection;
    }

    /**
     * @return array{groups: list<string>, classes: array<string, list<string>>, spacing: list<int>}
     */
    private static function updates(Request $request): array
    {
        $classes = [];

        foreach ($request->request->all('updateClasses') as $alias => $values) {
            if (\is_array($values)) {
                $classes[(string) $alias] = array_values(array_map(strval(...), $values));
            }
        }

        return [
            'groups' => array_values(array_map(strval(...), $request->request->all('updateGroups'))),
            'classes' => $classes,
            'spacing' => self::steps($request, 'updateSpacing'),
        ];
    }

    /**
     * @return list<int>
     */
    private static function steps(Request $request, string $key): array
    {
        return array_values(array_map(intval(...), $request->request->all($key)));
    }

    /**
     * The submitted target theme, if it exists.
     */
    private function theme(Request $request): ?int
    {
        $theme = $request->request->getInt('theme');

        return isset($this->themes->themeNames()[$theme]) ? $theme : null;
    }

    /**
     * @return array{0: string, 1: int|null} JSON and target theme
     */
    private function readSource(Request $request): array
    {
        $source = $request->request->getString('source');

        if (str_starts_with($source, 'file-')) {
            $file = $this->sources->get((int) substr($source, 5));
            $json = null !== $file && is_file($file->path) ? file_get_contents($file->path) : false;

            if (null === $file || false === $json) {
                throw new InvalidPresetException(\sprintf($this->lang('pcu_import_no_file'), $file->path ?? $source));
            }

            if (!$file->isScoped()) {
                return [$json, $this->theme($request)];
            }

            $theme = $this->themes->findThemeIdByName((string) $file->theme);

            if (null === $theme) {
                throw new InvalidPresetException(\sprintf($this->lang('pcu_import_unknown_theme'), $file->theme, $file->name));
            }

            return [$json, $theme];
        }

        $file = $request->files->get('preset');

        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw new InvalidPresetException($this->lang('pcu_import_no_upload'));
        }

        if ($file->getSize() > self::MAX_SIZE) {
            throw new InvalidPresetException($this->lang('pcu_import_too_large'));
        }

        return [(string) file_get_contents($file->getPathname()), $this->theme($request)];
    }

    private function renderUpload(?string $error = null): Response
    {
        $GLOBALS['TL_CSS'][] = ClassSelectionWidget::STYLESHEET;

        $files = [];

        foreach ($this->sources->existing() as $index => $source) {
            $files[] = ['index' => $index, 'path' => $source->path, 'theme' => $source->theme];
        }

        return $this->render('@Contao/backend/pcu_css_classes/import.html.twig', [
            'headline' => $this->lang('pcu_import_headline'),
            'title' => $this->lang('pcu_import_headline'),
            'import_error' => $error,
            'preset_files' => $files,
            'themes' => $this->themes->themeNames(),
        ]);
    }

    private function lang(string $key): string
    {
        return $this->translator->trans('MSC.'.$key, [], 'contao_default');
    }
}
