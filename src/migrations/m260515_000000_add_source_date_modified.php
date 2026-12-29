<?php

namespace Noo\CraftBlurhash\migrations;

use craft\db\Migration;

class m260515_000000_add_source_date_modified extends Migration
{
    public function safeUp(): bool
    {
        $table = '{{%blurhash}}';

        if ($this->db->getTableSchema($table)?->getColumn('sourceDateModified') === null) {
            $this->addColumn($table, 'sourceDateModified', $this->dateTime()->null()->after('hasTransparency'));
        }

        // Preserve when the placeholder was computed. The UTC migration compares
        // that timestamp with the asset to detect replacements made on 1.0.0.
        $this->update($table, [
            'sourceDateModified' => new \yii\db\Expression('[[dateUpdated]]'),
        ], ['sourceDateModified' => null], [], false);

        return true;
    }

    public function safeDown(): bool
    {
        $table = '{{%blurhash}}';

        if ($this->db->getTableSchema($table)?->getColumn('sourceDateModified') !== null) {
            $this->dropColumn($table, 'sourceDateModified');
        }

        return true;
    }
}
