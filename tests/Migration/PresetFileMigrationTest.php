<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\Tests\Migration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Plakart\CssUtilitiesBundle\Migration\PresetFileMigration;
use Plakart\CssUtilitiesBundle\Preset\PresetImporter;
use Plakart\CssUtilitiesBundle\Preset\PresetSerializer;
use Plakart\CssUtilitiesBundle\Preset\PresetSources;
use Plakart\CssUtilitiesBundle\Tests\DatabaseTestTrait;

final class PresetFileMigrationTest extends TestCase
{
    use DatabaseTestTrait;

    private Connection $connection;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = self::createConnection();
        $this->file = sys_get_temp_dir().'/pcu-preset-'.bin2hex(random_bytes(4)).'.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }

        parent::tearDown();
    }

    public function testImportsPresetOnce(): void
    {
        copy(__DIR__.'/../Fixtures/preset.json', $this->file);

        $migration = $this->createMigration();

        self::assertTrue($migration->shouldRun());

        $result = $migration->run();

        self::assertTrue($result->isSuccessful());
        self::assertStringContainsString('Imported 2 CSS class groups, 3 classes and 0 additional spacing steps', $result->getMessage());
        self::assertFalse($migration->shouldRun());
    }

    public function testDoesNotRunWithoutFile(): void
    {
        self::assertFalse($this->createMigration()->shouldRun());
    }

    public function testDoesNotRunWithoutTables(): void
    {
        copy(__DIR__.'/../Fixtures/preset.json', $this->file);

        $this->connection->executeStatement('DROP TABLE tl_pcu_class_group');

        self::assertFalse($this->createMigration()->shouldRun());
    }

    public function testDoesNotRunIfGroupsExist(): void
    {
        copy(__DIR__.'/../Fixtures/preset.json', $this->file);

        self::insertGroup($this->connection, ['alias' => 'mine']);

        self::assertFalse($this->createMigration()->shouldRun());
    }

    public function testDoesNotRunWithInvalidFile(): void
    {
        file_put_contents($this->file, '{"format":"other"}');

        self::assertFalse($this->createMigration()->shouldRun());
    }

    public function testDoesNotRunWithEmptyPreset(): void
    {
        file_put_contents($this->file, '{"format":"plakart-css-classes","version":1,"groups":[]}');

        self::assertFalse($this->createMigration()->shouldRun());
    }

    public function testImportsThemeFileOnceTheThemeExists(): void
    {
        copy(__DIR__.'/../Fixtures/preset.json', $this->file);

        $migration = $this->createScopedMigration();

        self::assertFalse($migration->shouldRun(), 'theme does not exist yet');

        $this->connection->insert('tl_theme', ['name' => 'Site A']);
        $theme = (int) $this->connection->lastInsertId();

        self::assertTrue($migration->shouldRun());

        $result = $migration->run();

        self::assertTrue($result->isSuccessful());
        self::assertStringContainsString('Imported 2 CSS class groups, 3 classes and 0 additional spacing steps', $result->getMessage());
        self::assertStringContainsString('into theme "Site A"', $result->getMessage());
        self::assertFalse($migration->shouldRun());
        self::assertSame([serialize([(string) $theme])], array_unique($this->connection->fetchFirstColumn('SELECT themes FROM tl_pcu_class_group')));
    }

    public function testThemeFileRunsEvenIfGroupsExistAndStopsAfterRun(): void
    {
        copy(__DIR__.'/../Fixtures/preset.json', $this->file);

        $this->connection->insert('tl_theme', ['name' => 'Site A']);

        // Everything already exists unrestricted: nothing is new, the file is still marked
        new PresetImporter($this->connection)->apply(PresetSerializer::fromJson((string) file_get_contents($this->file)));

        $migration = $this->createScopedMigration();

        self::assertTrue($migration->shouldRun());
        self::assertStringContainsString('Imported 0 CSS class groups, 0 classes', $migration->run()->getMessage());
        self::assertFalse($migration->shouldRun());
    }

    public function testThemeFilesOfSeveralThemesShareAliases(): void
    {
        copy(__DIR__.'/../Fixtures/preset.json', $this->file);

        $this->connection->insert('tl_theme', ['name' => 'Site A']);
        $this->connection->insert('tl_theme', ['name' => 'Site B']);

        $migration = new PresetFileMigration($this->connection, new PresetImporter($this->connection), new PresetSources([
            ['path' => $this->file, 'name' => 'files/theme/css-classes.json', 'theme' => null],
            ['path' => $this->file, 'name' => 'files/a/css-classes.json', 'theme' => 'Site A'],
            ['path' => $this->file, 'name' => 'files/b/css-classes.json', 'theme' => 'Site B'],
        ]));

        self::assertTrue($migration->shouldRun());
        $migration->run();
        self::assertFalse($migration->shouldRun());

        // Unscoped first (empty tables), then both themes: their groups match the unrestricted ones
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_pcu_class_group'));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_pcu_preset_import'));
    }

    public function testRecreatedThemeIsImportedAgain(): void
    {
        copy(__DIR__.'/../Fixtures/preset.json', $this->file);

        $this->connection->insert('tl_theme', ['name' => 'Site A']);
        $migration = $this->createScopedMigration();
        $migration->run();

        $this->connection->executeStatement('DELETE FROM tl_theme');
        self::assertFalse($migration->shouldRun());

        $this->connection->insert('tl_theme', ['name' => 'Site A']);
        self::assertTrue($migration->shouldRun());
    }

    public function testThemeFileDoesNotRunWhenInvalid(): void
    {
        file_put_contents($this->file, '{"format":"other"}');

        $this->connection->insert('tl_theme', ['name' => 'Site A']);

        self::assertFalse($this->createScopedMigration()->shouldRun());
    }

    private function createScopedMigration(): PresetFileMigration
    {
        return new PresetFileMigration($this->connection, new PresetImporter($this->connection), new PresetSources([
            ['path' => $this->file, 'name' => 'files/theme-a/css-classes.json', 'theme' => 'Site A'],
        ]));
    }

    private function createMigration(): PresetFileMigration
    {
        return new PresetFileMigration($this->connection, new PresetImporter($this->connection), new PresetSources([['path' => $this->file, 'name' => 'files/theme/css-classes.json', 'theme' => null]]));
    }
}
