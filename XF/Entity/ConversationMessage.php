<?php

namespace HappyBoard\ConvoPlus\XF\Entity;

use HappyBoard\ConvoPlus\Repository\MessageReply;
use XF\Mvc\Entity\Entity;
use XF\Mvc\Entity\Structure;

class ConversationMessage extends XFCP_ConversationMessage
{
    /** Set for a whole page at once by the controller; null when nobody asked yet. */
    protected ?bool $hbHasReplies = null;

    public function setHbHasReplies(bool $hasReplies): void
    {
        $this->hbHasReplies = $hasReplies;
    }

    /** Whether a message in this conversation quotes this one and can be seen here. */
    public function hasHbReplies(): bool
    {
        if ($this->hbHasReplies === null)
        {
            $this->hbHasReplies = $this->Conversation
                && $this->getHbReplyRepo()->getMessagesWithReplies($this->Conversation, [$this->message_id]);
        }

        return $this->hbHasReplies;
    }

    protected function getHbReplyRepo(): MessageReply
    {
        return $this->repository('HappyBoard\ConvoPlus:MessageReply');
    }

    protected function _postSave()
    {
        parent::_postSave();

        if ($this->isChanged('message'))
        {
            $this->getHbReplyRepo()->rebuildForMessage($this, $this->isInsert());
        }
    }

    protected function _postDelete()
    {
        parent::_postDelete();

        $this->getHbReplyRepo()->removeForMessage($this->message_id);
    }

    public function canEdit(&$error = null)
    {
        if ($this->Conversation && $this->Conversation->isAutoPruned())
        {
            $error = \XF::phraseDeferred('hb_prune_conversation_gone', ['id' => $this->conversation_id]);
            return false;
        }
        return parent::canEdit($error);
    }

    public function canReact(&$error = null)
    {
        if ($this->Conversation && $this->Conversation->isAutoPruned())
        {
            return false;
        }
        return parent::canReact($error);
    }

    public static function getStructure(Structure $structure)
    {
        $structure = parent::getStructure($structure);

        $structure->columns['hb_system_message'] = ['type' => Entity::UINT, 'default' => 0];

        return $structure;
    }
}
