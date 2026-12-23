<?php

namespace HappyBoard\ConvoPlus\Repository;

use XF\Entity\ConversationMaster;
use XF\Entity\ConversationMessage;
use XF\Mvc\Entity\Finder;
use XF\Mvc\Entity\Repository;
use XF\Repository\ConversationMessageRepository;

/**
 * Which direct messages quote which, for "View replies".
 *
 * Separate from HappyBoard/Misc's post replies on purpose: its own table, only
 * [QUOTE="..., convMessage: N"] references, and only inside one conversation, so a
 * post can never show a DM, a DM can never show a post, and quoting a message from
 * another conversation reveals nothing to either side.
 */
class MessageReply extends Repository
{
    /** @return int[] message IDs quoted by the BB code */
    public static function extractQuotedMessageIds(string $message): array
    {
        preg_match_all('/\[QUOTE=(?:"[^"]*?|[^\]"]*?)\bconvMessage:\s*(\d+)/i', $message, $matches);

        return array_values(array_unique(array_map('intval', $matches[1])));
    }

    /**
     * Re-indexes what one saved message quotes. Runs in the transaction that
     * saves the message, so it writes only the differences: deleting by
     * reply_message_id when there is nothing to delete locks the gap where other
     * new messages have to insert their rows, and two such edits deadlock.
     */
    public function rebuildForMessage(ConversationMessage $message, bool $isNew = false): void
    {
        $db = $this->db();
        $rows = $this->getReplyRows([[
            'message_id' => $message->message_id,
            'conversation_id' => $message->conversation_id,
            'message' => $message->message,
        ]]);

        if (!$isNew)
        {
            $rows = array_column($rows, null, 'message_id');
            $indexedIds = $db->fetchAllColumn('SELECT message_id FROM xf_hb_convo_message_reply
                WHERE reply_message_id = ? ORDER BY message_id', $message->message_id);
            foreach ($indexedIds AS $id)
            {
                if (!isset($rows[$id]))
                {
                    // The full primary key locks the row and no gap.
                    $db->delete('xf_hb_convo_message_reply', 'message_id = ? AND reply_message_id = ?', [$id, $message->message_id]);
                }
                unset($rows[$id]);
            }
        }

        $this->insertReplyRows($rows);
    }

    /**
     * Adds index rows for messages. Rows that already exist are left alone.
     *
     * @param array<array{message_id: int, conversation_id: int, message: string}> $messages
     * @return int the number of references found
     */
    public function indexMessages(array $messages): int
    {
        $rows = $this->getReplyRows($messages);
        $this->insertReplyRows($rows);

        return count($rows);
    }

    protected function insertReplyRows(array $rows): void
    {
        if ($rows)
        {
            // In primary key order, so that writers of several rows lock them in the same order.
            usort($rows, fn (array $a, array $b): int => [$a['message_id'], $a['reply_message_id']] <=> [$b['message_id'], $b['reply_message_id']]);
            $this->db()->insertBulk('xf_hb_convo_message_reply', $rows, false, 'conversation_id = VALUES(conversation_id)');
        }
    }

    /**
     * @param array<array{message_id: int, conversation_id: int, message: string}> $messages
     * @return array<array{message_id: int, reply_message_id: int, conversation_id: int}>
     */
    protected function getReplyRows(array $messages): array
    {
        $quotedIds = [];
        foreach ($messages AS $key => $message)
        {
            $ids = array_diff(self::extractQuotedMessageIds($message['message']), [(int)$message['message_id']]);
            if ($ids)
            {
                $quotedIds[$key] = $ids;
            }
        }
        if (!$quotedIds)
        {
            return [];
        }

        $db = $this->db();
        $conversationIds = $db->fetchPairs('SELECT message_id, conversation_id FROM xf_conversation_message
            WHERE message_id IN (' . $db->quote(array_unique(array_merge(...$quotedIds))) . ')');

        $rows = [];
        foreach ($quotedIds AS $key => $ids)
        {
            $message = $messages[$key];
            foreach ($ids AS $id)
            {
                if ((int)($conversationIds[$id] ?? 0) === (int)$message['conversation_id'])
                {
                    $rows[] = [
                        'message_id' => $id,
                        'reply_message_id' => (int)$message['message_id'],
                        'conversation_id' => (int)$message['conversation_id'],
                    ];
                }
            }
        }

        return $rows;
    }

    public function removeForMessage(int $messageId): void
    {
        $this->db()->delete('xf_hb_convo_message_reply', 'message_id = ? OR reply_message_id = ?', [$messageId, $messageId]);
    }

    public function removeForConversation(int $conversationId): void
    {
        $this->db()->delete('xf_hb_convo_message_reply', 'conversation_id = ?', $conversationId);
    }

    /**
     * Which of these messages have a reply that the conversation view would show.
     *
     * @param int[] $messageIds messages of this conversation
     * @return array<int, true> keyed by message ID
     */
    public function getMessagesWithReplies(ConversationMaster $conversation, array $messageIds): array
    {
        if (!$messageIds)
        {
            return [];
        }

        $db = $this->db();
        $rows = $db->fetchAll('SELECT message_id, reply_message_id FROM xf_hb_convo_message_reply
            WHERE conversation_id = ? AND message_id IN (' . $db->quote($messageIds) . ')', $conversation->conversation_id);
        if (!$rows)
        {
            return [];
        }

        $visible = array_flip(array_column(
            $this->findVisible($conversation, array_column($rows, 'reply_message_id'))->fetchColumns('message_id'),
            'message_id'
        ));

        $withReplies = [];
        foreach ($rows AS $row)
        {
            if (isset($visible[$row['reply_message_id']]))
            {
                $withReplies[(int)$row['message_id']] = true;
            }
        }

        return $withReplies;
    }

    /** Replies to a message, oldest first. */
    public function findRepliesToMessage(ConversationMessage $message): Finder
    {
        return $this->findVisible($message->Conversation, $this->db()->fetchAllColumn(
            'SELECT reply_message_id FROM xf_hb_convo_message_reply WHERE message_id = ? AND conversation_id = ?',
            [$message->message_id, $message->conversation_id]
        ));
    }

    /**
     * Starts from the conversation view's own finder, so messages that other add-ons
     * hide there (USIPS/NCMEC) are hidden here too, and so is the fact they exist.
     */
    protected function findVisible(ConversationMaster $conversation, array $messageIds): Finder
    {
        return $this->repository(ConversationMessageRepository::class)
            ->findMessagesForConversationView($conversation)
            ->where('message_id', array_values(array_unique(array_map('intval', $messageIds))));
    }
}
