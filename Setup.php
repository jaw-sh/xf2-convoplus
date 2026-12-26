<?php

namespace HappyBoard\ConvoPlus;

use XF\AddOn\AbstractSetup;
use XF\Db\Schema\Alter;
use XF\Db\Schema\Create;

class Setup extends AbstractSetup
{
    public function install(array $stepParams = [])
    {
        $this->schemaManager()->alterTable('xf_conversation_message', function (Alter $table) {
            $table->addColumn('hb_system_message', 'tinyint')->length(3)->unsigned()->setDefault(0);
        });

        $this->schemaManager()->alterTable('xf_conversation_recipient', function (Alter $table) {
            $table->addColumn('hb_invited_by', 'int')->length(10)->unsigned()->nullable()->setDefault(null);
            $table->addColumn('hb_invited_on', 'int')->length(10)->unsigned()->nullable()->setDefault(null);
            $table->addColumn('hb_kicked_by', 'int')->length(10)->unsigned()->nullable()->setDefault(null);
            $table->addColumn('hb_kicked_on', 'int')->length(10)->unsigned()->nullable()->setDefault(null);
        });

        $this->schemaManager()->alterTable('xf_conversation_user', function (Alter $table) {
            $table->addColumn('hb_sleeping', 'tinyint')->setDefault(0);
        });

        $this->installPruning();
        $this->createMessageReplyTable();
        $this->createHighlightTables();
    }

    public function upgrade(array $stepParams = [])
    {
        if ($this->addOn->version_id < 2) {
            $this->schemaManager()->alterTable('xf_conversation_message', function (Alter $table) {
                $table->addColumn('hb_system_message', 'tinyint')->setDefault(0);
            });

            $this->schemaManager()->alterTable('xf_conversation_user', function (Alter $table) {
                $table->addColumn('hb_sleeping', 'tinyint')->setDefault(0);
            });
        }

        if ($this->addOn->version_id < 10)
        {
            $this->installPruning();
            $this->db()->delete('xf_cron_entry', 'entry_id = ?', 'HBConverastionPrune');
        }

        if ($this->addOn->version_id < 14)
        {
            $this->installPruning();
            $this->convertFutureClocksToExemptions();
        }

        if ($this->addOn->version_id < 16)
        {
            // Existing messages are indexed by xf-hb:build-convo-replies.
            $this->createMessageReplyTable();
        }

        if ($this->addOn->version_id < 20)
        {
            $this->createHighlightTables();
            // Existing messages, in small steps. Where it stops, the cron job goes on.
            $this->app->jobManager()->enqueueUnique('hbConvoHighlights', 'HappyBoard\ConvoPlus:BuildMessageHighlights', [], false);
        }
    }

    /** Two new tables; xf_conversation_message itself is not altered. */
    protected function createHighlightTables()
    {
        $schema = $this->schemaManager();
        if (!$schema->tableExists('xf_hb_convo_message_highlight'))
        {
            $schema->createTable('xf_hb_convo_message_highlight', function (Create $table) {
                $table->addColumn('message_id', 'int')->unsigned();
                $table->addColumn('conversation_id', 'int')->unsigned();
                $table->addColumn('message_date', 'int')->unsigned();
                $table->addPrimaryKey('message_id');
                $table->addKey(['conversation_id', 'message_date', 'message_id'], 'conversation_order');
            });
        }
        if (!$schema->tableExists('xf_hb_convo_highlight_block'))
        {
            $schema->createTable('xf_hb_convo_highlight_block', function (Create $table) {
                $table->addColumn('conversation_id', 'int')->unsigned();
                $table->addColumn('first_date', 'int')->unsigned();
                $table->addColumn('first_message_id', 'int')->unsigned();
                $table->addColumn('last_date', 'int')->unsigned();
                $table->addColumn('last_message_id', 'int')->unsigned();
                $table->addColumn('message_count', 'smallint')->unsigned();
                $table->addColumn('is_due', 'tinyint')->unsigned()->setDefault(1);
                $table->addPrimaryKey(['conversation_id', 'first_date', 'first_message_id']);
                $table->addKey('is_due');
            });
        }
    }

    protected function createMessageReplyTable()
    {
        if ($this->schemaManager()->tableExists('xf_hb_convo_message_reply'))
        {
            return;
        }
        $this->schemaManager()->createTable('xf_hb_convo_message_reply', function (Create $table) {
            $table->addColumn('message_id', 'int')->unsigned();
            $table->addColumn('reply_message_id', 'int')->unsigned();
            $table->addColumn('conversation_id', 'int')->unsigned();
            $table->addPrimaryKey(['message_id', 'reply_message_id']);
            $table->addKey('reply_message_id');
            $table->addKey('conversation_id');
        });
    }

    /**
     * Before exemptions existed, staff protected a restored DM by pushing
     * hb_prune_clock into the future (2026-11-05, conversation 112040). Restore
     * and activity only ever stamp the current time, so any future clock is a
     * manual stopgap: convert it to a permanent exemption with an audit row.
     */
    protected function convertFutureClocksToExemptions()
    {
        $db = $this->db();
        $ids = $db->fetchAllColumn('SELECT conversation_id FROM xf_conversation_master
            WHERE hb_prune_clock > ? AND hb_prune_exempt_until = 0', \XF::$time);
        foreach ($ids AS $id)
        {
            $db->update('xf_conversation_master', [
                'hb_prune_exempt_until' => \HappyBoard\ConvoPlus\Repository\Prune::PERMANENT_EXEMPTION,
                'hb_prune_clock' => \XF::$time,
            ], 'conversation_id = ?', $id);
            (new \HappyBoard\Misc\AutoPrune\Audit($this->app))->log('conversation', (int)$id, 'exempt', ['exempt' => true]);
        }
    }

    public function uninstall(array $stepParams = [])
    {
        $schema = $this->schemaManager();
        if ($schema->columnExists('xf_conversation_master', 'hb_pruned_date') && $schema->tableExists('xf_hb_convo_prune'))
        {
            $result = (new \HappyBoard\Misc\AutoPrune\Lock($this->db()))->run('hbConvoPrune', function () {
                $ids = $this->db()->fetchAllColumn("SELECT p.conversation_id FROM xf_hb_convo_prune p
                    INNER JOIN xf_conversation_master c ON (c.conversation_id = p.conversation_id)
                    WHERE p.state IN ('pending', 'held') AND p.pruned_date > 0 AND p.pruned_date = c.hb_pruned_date");
                $repo = $this->app->repository('HappyBoard\ConvoPlus:Prune');
                foreach ($ids AS $id)
                {
                    if (!$repo->restore((int)$id))
                    {
                        throw new \RuntimeException('Could not restore an owned pending conversation before uninstall.');
                    }
                }
                return true;
            });
            if ($result !== true)
            {
                throw new \RuntimeException('Conversation auto-prune is busy. Retry uninstall.');
            }
        }
        $schema->dropTable('xf_hb_convo_message_reply');
        $schema->dropTable('xf_hb_convo_message_highlight');
        $schema->dropTable('xf_hb_convo_highlight_block');
        $this->schemaManager()->alterTable('xf_conversation_message', function (Alter $table) {
            $table->dropColumns([
                'hb_system_message',
            ]);
        });

        $this->schemaManager()->alterTable('xf_conversation_recipient', function (Alter $table) {
            $table->dropColumns([
                'hb_invited_by',
                'hb_invited_on',
                'hb_kicked_by',
                'hb_kicked_on',
            ]);
        });

        $this->schemaManager()->alterTable('xf_conversation_user', function (Alter $table) {
            $table->dropColumns(['hb_sleeping']);
        });

        if ($schema->columnExists('xf_conversation_master', 'hb_pruned_date'))
        {
            $schema->alterTable('xf_conversation_master', function (Alter $table) {
                $table->dropColumns(['hb_pruned_date', 'hb_prune_clock', 'hb_prune_exempt_until']);
            });
        }
        // Tombstones and the shared audit log survive uninstall.
    }

    protected function installPruning()
    {
        $schema = $this->schemaManager();
        $schema->alterTable('xf_conversation_master', function (Alter $table) use ($schema) {
            if (!$schema->columnExists('xf_conversation_master', 'hb_pruned_date'))
            {
                $table->addColumn('hb_pruned_date', 'int')->unsigned()->setDefault(0);
            }
            if (!$schema->columnExists('xf_conversation_master', 'hb_prune_clock'))
            {
                $table->addColumn('hb_prune_clock', 'int')->unsigned()->setDefault(0);
            }
            if (!$schema->columnExists('xf_conversation_master', 'hb_prune_exempt_until'))
            {
                $table->addColumn('hb_prune_exempt_until', 'int')->unsigned()->setDefault(0);
            }
            if (!$this->db()->fetchRow("SHOW INDEX FROM xf_conversation_master WHERE Key_name = 'hb_prune_selection'"))
            {
                $table->addKey(['hb_pruned_date', 'last_message_date'], 'hb_prune_selection');
            }
        });
        if (!$schema->tableExists('xf_hb_convo_prune'))
        {
            $schema->createTable('xf_hb_convo_prune', function (Create $table) {
            $table->addColumn('conversation_id', 'int')->unsigned();
            $table->addColumn('pruned_date', 'int')->unsigned()->setDefault(0);
            $table->addColumn('purge_after', 'int')->unsigned()->setDefault(0);
            $table->addColumn('state', 'enum')->values(['pending', 'held', 'restored', 'cancelled', 'purged'])->setDefault('pending');
            $table->addColumn('hold_reason', 'varbinary', 255)->setDefault('');
            $table->addColumn('resolved_date', 'int')->unsigned()->setDefault(0);
            $table->addColumn('resolved_user_id', 'int')->unsigned()->setDefault(0);
            $table->addColumn('purge_attempts', 'tinyint')->unsigned()->setDefault(0);
            $table->addPrimaryKey('conversation_id');
            $table->addKey(['state', 'purge_after']);
            });
        }
        if (!$this->app->registry()->get('hbConvoPruneConfig'))
        {
            $this->app->registry()->set('hbConvoPruneConfig', (new \HappyBoard\Misc\AutoPrune\Policy($this->app))->conversationConfig());
        }
        // Reinstall recreates the clock column; retained restores preserve their original immunity date.
        $this->db()->query("UPDATE xf_conversation_master c
            INNER JOIN xf_hb_convo_prune p ON (p.conversation_id = c.conversation_id)
            SET c.hb_prune_clock = GREATEST(c.hb_prune_clock, p.resolved_date)
            WHERE p.state = 'restored'");
    }
}
