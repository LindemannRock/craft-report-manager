<?php
/**
 * Report Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\reportmanager\migrations;

use craft\db\Migration;

/**
 * Preserve in-progress scheduled occurrences across worker reservations.
 *
 * @since 5.6.5
 */
class m261210_120000_add_occurrence_checkpoint extends Migration
{
    /** @inheritdoc */
    public function safeUp(): bool
    {
        $this->addColumn('{{%reportmanager_reports}}', 'occurrenceCheckpoint', $this->mediumText()->null());
        return true;
    }

    /** @inheritdoc */
    public function safeDown(): bool
    {
        return false;
    }
}
