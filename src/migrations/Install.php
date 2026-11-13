<?php

namespace roogul\gatekeeper\migrations;

use craft\db\Migration;
use craft\db\Table as CraftTable;
use roogul\gatekeeper\db\Table;

class Install extends Migration
{
    public function safeUp(): bool
    {
        // Maintenance state, one row per site.
        $this->createTable(Table::STATE, [
            'id' => $this->primaryKey(),
            'siteId' => $this->integer()->notNull(),
            'enabled' => $this->boolean()->notNull()->defaultValue(false),
            'message' => $this->text(),
            'enabledAt' => $this->dateTime(),
            'enabledById' => $this->integer(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::STATE, ['siteId'], true);
        $this->addForeignKey(null, Table::STATE, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::STATE, ['enabledById'], CraftTable::USERS, ['id'], 'SET NULL');

        // Access links. Only a hash of the token is stored.
        $this->createTable(Table::LINKS, [
            'id' => $this->primaryKey(),
            'label' => $this->string()->notNull(),
            'tokenHash' => $this->char(64)->notNull(),
            'scope' => $this->enum('scope', ['site', 'entry'])->notNull(),
            'siteId' => $this->integer(), // null = every site (site scope only)
            'elementId' => $this->integer(), // entry scope only
            'expiryDate' => $this->dateTime(),
            'maxUses' => $this->integer(),
            'uses' => $this->integer()->notNull()->defaultValue(0),
            'lastUsedAt' => $this->dateTime(),
            'revokedAt' => $this->dateTime(),
            'createdById' => $this->integer(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
        $this->createIndex(null, Table::LINKS, ['tokenHash'], true);
        $this->createIndex(null, Table::LINKS, ['elementId', 'siteId']);
        $this->addForeignKey(null, Table::LINKS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::LINKS, ['elementId'], CraftTable::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::LINKS, ['createdById'], CraftTable::USERS, ['id'], 'SET NULL');

        // Each time a link is opened (redeemed), not every page view.
        $this->createTable(Table::LINK_USES, [
            'id' => $this->primaryKey(),
            'linkId' => $this->integer()->notNull(),
            'ipAddress' => $this->string(45),
            'userAgent' => $this->string(),
            'dateCreated' => $this->dateTime()->notNull(),
        ]);
        $this->createIndex(null, Table::LINK_USES, ['linkId']);
        $this->addForeignKey(null, Table::LINK_USES, ['linkId'], Table::LINKS, ['id'], 'CASCADE');

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::LINK_USES);
        $this->dropTableIfExists(Table::LINKS);
        $this->dropTableIfExists(Table::STATE);

        return true;
    }
}
