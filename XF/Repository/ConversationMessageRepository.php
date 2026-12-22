<?php

namespace HappyBoard\ConvoPlus\XF\Repository;

use XF\Entity\ConversationMaster;

class ConversationMessageRepository extends XFCP_ConversationMessageRepository
{
    /**
     * Messages can share a date. Break ties by ID, so that pages never repeat or skip a
     * message and the last message matches rebuildConversationMessageStats(). InnoDB
     * already stores the date index in this order, so it costs no sort.
     */
    public function findMessagesForConversationView(ConversationMaster $conversation)
    {
        return parent::findMessagesForConversationView($conversation)->order('message_id');
    }
}
