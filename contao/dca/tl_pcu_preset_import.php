<?php

declare(strict_types=1);

use Contao\DC_Table;

/*
 * Theme preset files already imported by PresetFileMigration (one row per theme and
 * configured file). Delete a row to import the file into its theme again.
 */
$GLOBALS['TL_DCA']['tl_pcu_preset_import'] = [
    'config' => [
        'dataContainer' => DC_Table::class,
        'closed' => true,
        'notEditable' => true,
        'sql' => [
            'keys' => [
                'id' => 'primary',
                'theme,file' => 'unique',
            ],
        ],
    ],
    'fields' => [
        'id' => [
            'sql' => ['type' => 'integer', 'unsigned' => true, 'autoincrement' => true],
        ],
        'tstamp' => [
            'sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0],
        ],
        'theme' => [
            'sql' => ['type' => 'integer', 'unsigned' => true, 'default' => 0],
        ],
        'file' => [
            'sql' => ['type' => 'string', 'length' => 255, 'default' => ''],
        ],
    ],
];
