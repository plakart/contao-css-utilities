<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\Migration;

use Contao\CoreBundle\Migration\AbstractMigration;
use Contao\CoreBundle\Migration\MigrationResult;
use Doctrine\DBAL\Connection;
use Plakart\CssUtilitiesBundle\Preset\PresetImporter;
use Plakart\CssUtilitiesBundle\Preset\PresetSource;
use Plakart\CssUtilitiesBundle\Preset\PresetSources;

/**
 * Imports the configured preset files.
 *
 * - The unscoped file ("preset_file", default files/theme/css-classes.json) is imported
 *   once, as long as neither class groups nor additional spacing steps exist yet.
 * - A theme file ("preset_files") is imported into its theme once the theme exists and
 *   the file has not been imported into it yet (tracked in tl_pcu_preset_import).
 *
 * Contao runs migrations until none is pending, so shouldRun() must become false after
 * run(): invalid or empty files never run (the back-end import shows the error), and a
 * theme file is marked as imported even if nothing in it was new.
 */
class PresetFileMigration extends AbstractMigration
{
    private const TABLES = ['tl_pcu_class_group', 'tl_pcu_class', 'tl_pcu_spacing'];

    private const SCOPED_TABLES = ['tl_pcu_preset_import', 'tl_theme'];

    public function __construct(
        private readonly Connection $connection,
        private readonly PresetImporter $importer,
        private readonly PresetSources $sources,
    ) {
    }

    public function getName(): string
    {
        return 'CSS utilities: import CSS class preset files';
    }

    public function shouldRun(): bool
    {
        foreach ($this->sources->all() as $source) {
            if (null !== $this->dueTheme($source)) {
                return true;
            }
        }

        return false;
    }

    public function run(): MigrationResult
    {
        $messages = [];

        // Unscoped first: it only runs while the tables are empty
        $sources = $this->sources->all();
        usort($sources, static fn (PresetSource $a, PresetSource $b): int => $a->isScoped() <=> $b->isScoped());

        foreach ($sources as $source) {
            $theme = $this->dueTheme($source);
            $preset = null === $theme ? null : $source->load();

            if (null === $theme || null === $preset) {
                continue;
            }

            $created = $this->importer->apply($preset, theme: 0 === $theme ? null : $theme);

            if (0 !== $theme) {
                $this->connection->insert('tl_pcu_preset_import', ['tstamp' => time(), 'theme' => $theme, 'file' => $source->name]);
            }

            $messages[] = \sprintf(
                'Imported %d CSS class groups, %d classes and %d additional spacing steps from %s%s.',
                $created['groups'],
                $created['classes'],
                $created['spacing'],
                $source->path,
                0 === $theme ? '' : \sprintf(' into theme "%s"', $source->theme),
            );
        }

        return $this->createResult(true, implode("\n", $messages));
    }

    /**
     * The theme ID the source is due for (0 = unscoped), or null if it should not run.
     */
    private function dueTheme(PresetSource $source): ?int
    {
        if (!is_file($source->path)) {
            return null;
        }

        $schema = $this->connection->createSchemaManager();

        if (!$schema->tablesExist(self::TABLES)) {
            return null;
        }

        if (!$source->isScoped()) {
            if ((int) $this->connection->fetchOne('SELECT (SELECT COUNT(*) FROM tl_pcu_class_group) + (SELECT COUNT(*) FROM tl_pcu_spacing)') > 0) {
                return null;
            }

            return ($source->load()?->isEmpty() ?? true) ? null : 0;
        }

        if (!$schema->tablesExist(self::SCOPED_TABLES)) {
            return null;
        }

        $theme = $this->connection->fetchOne('SELECT id FROM tl_theme WHERE name = ? ORDER BY id', [$source->theme]);

        if (false === $theme) {
            return null;
        }

        $imported = $this->connection->fetchOne(
            'SELECT id FROM tl_pcu_preset_import WHERE theme = ? AND file = ?',
            [(int) $theme, $source->name],
        );

        if (false !== $imported || ($source->load()?->isEmpty() ?? true)) {
            return null;
        }

        return (int) $theme;
    }
}
