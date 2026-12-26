<?php

namespace HappyBoard\ConvoPlus\XF\Entity;

use HappyBoard\ConvoPlus\Repository\MessageHighlight;
use HappyBoard\ConvoPlus\Repository\MessageReply;
use XF\Entity\BookmarkTrait;
use XF\Mvc\Entity\Entity;
use XF\Mvc\Entity\Structure;

class ConversationMessage extends XFCP_ConversationMessage
{
    use BookmarkTrait;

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

    /** Set for a whole page at once by the controller, as message IDs. */
    protected ?int $hbPreviousHighlight = null;
    protected ?int $hbNextHighlight = null;

    public function setHbPreviousHighlight(?int $messageId): void
    {
        $this->hbPreviousHighlight = $messageId;
    }

    public function setHbNextHighlight(?int $messageId): void
    {
        $this->hbNextHighlight = $messageId;
    }

    public function getHbPreviousHighlight(): ?int
    {
        return $this->hbPreviousHighlight;
    }

    public function getHbNextHighlight(): ?int
    {
        return $this->hbNextHighlight;
    }

    /** Whether the message is one of the best liked of its part of the conversation. */
    public function isHbHighlight(): bool
    {
        return $this->HbHighlight && $this->getHbHighlightRepo()->isEnabled();
    }

    protected function getHbHighlightRepo(): MessageHighlight
    {
        return $this->repository('HappyBoard\ConvoPlus:MessageHighlight');
    }

    protected function canBookmarkContent(&$error = null)
    {
        return $this->canView($error);
    }

    protected function _postSave()
    {
        parent::_postSave();

        if ($this->isChanged('message'))
        {
            $this->getHbReplyRepo()->rebuildForMessage($this, $this->isInsert());
        }
        if ($this->isUpdate() && $this->isChanged('reaction_score'))
        {
            $this->getHbHighlightRepo()->flagMessage($this);
        }
    }

    protected function _postDelete()
    {
        parent::_postDelete();

        $this->getHbReplyRepo()->removeForMessage($this->message_id);
        $this->_postDeleteBookmarks();
        $this->getHbHighlightRepo()->removeMessage($this);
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

        $structure->relations['HbHighlight'] = [
            'entity' => 'HappyBoard\ConvoPlus:MessageHighlight',
            'type' => self::TO_ONE,
            'conditions' => 'message_id',
            'primary' => true,
        ];
        $structure->withAliases['full'][] = 'HbHighlight';

        static::addBookmarkableStructureElements($structure);
        // Joined to the page's own query, as on posts, instead of one query per message.
        $structure->withAliases['full'][] = function ()
        {
            $userId = \XF::visitor()->user_id;
            return $userId ? 'Bookmarks|' . $userId : null;
        };

        return $structure;
    }
}
