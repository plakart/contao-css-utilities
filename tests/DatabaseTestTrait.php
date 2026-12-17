<?php

declare(strict_types=1);

namespace Plakart\CssUtilitiesBundle\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;

/**
 * In-memory SQLite database with the bundle tables.
 */
trait DatabaseTestTrait
{
    private static function createConnection(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $schema = new Schema();

        $group = $schema->createTable('tl_pcu_class_group');
        $group->addColumn('id', 'integer', ['autoincrement' => true]);
        $group->addColumn('tstamp', 'integer', ['default' => 0]);
        $group->addColumn('title', 'string', ['length' => 255, 'default' => '']);
        $group->addColumn('alias', 'string', ['length' => 64, 'default' => '']);
        $group->addColumn('multiple', 'boolean', ['default' => false]);
        $group->addColumn('targets', 'blob', ['notnull' => false]);
        $group->addColumn('contentTypes', 'blob', ['notnull' => false]);
        $group->addColumn('moduleTypes', 'blob', ['notnull' => false]);
        $group->addColumn('formFieldTypes', 'blob', ['notnull' => false]);
        $group->addColumn('themes', 'blob', ['notnull' => false]);
        $group->addColumn('published', 'boolean', ['default' => true]);
        $group->setPrimaryKey(['id']);

        $class = $schema->createTable('tl_pcu_class');
        $class->addColumn('id', 'integer', ['autoincrement' => true]);
        $class->addColumn('pid', 'integer', ['default' => 0]);
        $class->addColumn('tstamp', 'integer', ['default' => 0]);
        $class->addColumn('sorting', 'integer', ['default' => 0]);
        $class->addColumn('label', 'string', ['length' => 255, 'default' => '']);
        $class->addColumn('cssClass', 'string', ['length' => 255, 'default' => '']);
        $class->addColumn('published', 'boolean', ['default' => true]);
        $class->setPrimaryKey(['id']);

        $spacing = $schema->createTable('tl_pcu_spacing');
        $spacing->addColumn('id', 'integer', ['autoincrement' => true]);
        $spacing->addColumn('tstamp', 'integer', ['default' => 0]);
        $spacing->addColumn('step', 'integer', ['default' => 0]);
        $spacing->addColumn('label', 'string', ['length' => 255, 'default' => '']);
        $spacing->setPrimaryKey(['id']);
        $spacing->addUniqueIndex(['step']);

        $import = $schema->createTable('tl_pcu_preset_import');
        $import->addColumn('id', 'integer', ['autoincrement' => true]);
        $import->addColumn('tstamp', 'integer', ['default' => 0]);
        $import->addColumn('theme', 'integer', ['default' => 0]);
        $import->addColumn('file', 'string', ['length' => 255, 'default' => '']);
        $import->setPrimaryKey(['id']);

        $theme = $schema->createTable('tl_theme');
        $theme->addColumn('id', 'integer', ['autoincrement' => true]);
        $theme->addColumn('name', 'string', ['length' => 128, 'default' => '']);
        $theme->setPrimaryKey(['id']);

        $layout = $schema->createTable('tl_layout');
        $layout->addColumn('id', 'integer', ['autoincrement' => true]);
        $layout->addColumn('pid', 'integer', ['default' => 0]);
        $layout->setPrimaryKey(['id']);

        foreach (['tl_news_archive', 'tl_calendar'] as $name) {
            $table = $schema->createTable($name);
            $table->addColumn('id', 'integer', ['autoincrement' => true]);
            $table->addColumn('jumpTo', 'integer', ['default' => 0]);
            $table->setPrimaryKey(['id']);
        }

        foreach (['tl_content' => 'cssID', 'tl_article' => 'cssID', 'tl_form_field' => 'class', 'tl_module' => 'cssID', 'tl_page' => 'cssClass', 'tl_news' => 'cssClass', 'tl_calendar_events' => 'cssClass'] as $name => $column) {
            $table = $schema->createTable($name);
            $table->addColumn('id', 'integer', ['autoincrement' => true]);
            $table->addColumn('pid', 'integer', ['default' => 0]);
            $table->addColumn('ptable', 'string', ['length' => 64, 'default' => '']);
            $table->addColumn('type', 'string', ['length' => 64, 'default' => '']);
            $table->addColumn($column, 'text', ['notnull' => false]);
            $table->addColumn('pcuClasses', 'blob', ['notnull' => false]);

            foreach (['utilityMt', 'utilityMb', 'utilityPt', 'utilityPb'] as $field) {
                $table->addColumn($field, 'string', ['length' => 8, 'default' => '']);
            }

            if ('tl_page' === $name) {
                $table->addColumn('includeLayout', 'boolean', ['default' => false]);
                $table->addColumn('layout', 'integer', ['default' => 0]);
                $table->addColumn('subpageLayout', 'integer', ['default' => 0]);
            }

            $table->setPrimaryKey(['id']);
        }

        foreach ($schema->toSql($connection->getDatabasePlatform()) as $sql) {
            $connection->executeStatement($sql);
        }

        return $connection;
    }

    /**
     * @param array<string, mixed>                       $group
     * @param array<string, string|array<string, mixed>> $classes cssClass => label, or a full row
     */
    private static function insertGroup(Connection $connection, array $group, array $classes = []): int
    {
        foreach (['targets', 'contentTypes', 'moduleTypes', 'formFieldTypes', 'themes'] as $field) {
            if (isset($group[$field]) && \is_array($group[$field])) {
                $group[$field] = serialize($group[$field]);
            }
        }

        $connection->insert('tl_pcu_class_group', $group + ['title' => 'Group', 'alias' => 'group', 'published' => 1]);
        $id = (int) $connection->lastInsertId();
        $sorting = 0;

        foreach ($classes as $cssClass => $class) {
            $row = \is_array($class) ? $class : ['label' => $class];
            $sorting += 128;

            $connection->insert('tl_pcu_class', $row + ['pid' => $id, 'cssClass' => $cssClass, 'sorting' => $sorting, 'published' => 1]);
        }

        return $id;
    }
}
