<?php

namespace HappyBoard\ConvoPlus\XF\Entity;

use XF\Mvc\Entity\Entity;
use XF\Mvc\Entity\Structure;

class ConversationRecipient extends XFCP_ConversationRecipient
{
	protected function _saveToSource()
	{
		if ($this->isUpdate() && $this->isStateChanged('recipient_state', 'active') && $this->db()->inTransaction())
		{
			$this->lockHbRows();
		}

		return parent::_saveToSource();
	}

	/**
	 * Leaving, being kicked and coming back change the member's own rows after reading others.
	 * MariaDB refuses that with error 1020 when one of them changed in between (a new alert is
	 * enough), so they are locked before the first plain read, in the order of a reply
	 * (HappyBoard/Misc, Service\Conversation\ReplierService). Keep plain reads out of here.
	 */
	protected function lockHbRows(): void
	{
		$db = $this->db();
		$ids = [$this->conversation_id, $this->user_id];

		// Also makes two last members leave one after the other: the second one deletes the message.
		$db->fetchOne('SELECT conversation_id FROM xf_conversation_master WHERE conversation_id = ? FOR UPDATE', $this->conversation_id);
		$db->fetchOne('SELECT user_id FROM xf_conversation_recipient WHERE conversation_id = ? AND user_id = ? FOR UPDATE', $ids);
		// Without a row this would lock the space where another member's row may have to go.
		$unread = $this->getExistingValue('recipient_state') === 'active'
			? $db->fetchOne('SELECT is_unread FROM xf_conversation_user WHERE conversation_id = ? AND owner_user_id = ? FOR UPDATE', $ids)
			: false;
		$count = $db->fetchOne('SELECT conversations_unread FROM xf_user WHERE user_id = ? FOR UPDATE', $this->user_id);

		// Core works out the new counter from what is loaded, which may be older than the locks.
		$list = $this->em()->findCached('XF:ConversationUser', $ids);
		if ($list && $unread !== false)
		{
			$list->setAsSaved('is_unread', $unread);
		}
		$user = $this->em()->findCached('XF:User', $this->user_id);
		if ($user && $count !== false)
		{
			$user->setAsSaved('conversations_unread', $count);
		}
	}

	public function canKick(&$error = null)
	{
		$visitor = \XF::visitor();

        if (!$visitor->user_id)
        {
            $error = \XF::phraseDeferred('you_must_be_logged_in');
            return false;
        }

        // Get conversation - either from relation or Master
        $conversation = $this->Conversation ?: $this->Master;
        if (!$conversation)
        {
            $error = \XF::phraseDeferred('requested_conversation_not_found');
            return false;
        }

        // Check if visitor has permission to kick in this conversation
        if (!$conversation->canKickRecipients())
        {
            $error = \XF::phraseDeferred('you_do_not_have_permission_to_kick_users');
            return false;
        }

        // Can't kick staff members
        $user = $this->User;
        if (!$user)
        {
            $error = \XF::phraseDeferred('requested_user_not_found');
            return false;
        }

        if ($user->is_staff)
        {
            $error = \XF::phraseDeferred('you_cannot_kick_staff_members');
            return false;
        }

        // Can't kick yourself
        if ($this->user_id == $visitor->user_id)
        {
            $error = \XF::phraseDeferred('you_cannot_kick_yourself');
            return false;
        }

        // Can't kick the conversation owner
        if ($conversation->user_id == $this->user_id)
        {
            $error = \XF::phraseDeferred('you_cannot_kick_the_conversation_owner');
            return false;
        }

        // Can't kick if recipient is already deleted/kicked
        if ($this->recipient_state !== 'active')
        {
            $error = \XF::phraseDeferred('this_user_is_not_an_active_participant');
            return false;
        }
        return true;
	}

    public static function getStructure(Structure $structure)
    {
        $structure = parent::getStructure($structure);

        $structure->columns['hb_invited_by'] = ['type' => self::UINT, 'required' => false];
        $structure->columns['hb_invited_on'] = ['type' => self::UINT, 'required' => false];
        $structure->columns['hb_kicked_by'] = ['type' => self::UINT, 'required' => false];
        $structure->columns['hb_kicked_on'] = ['type' => self::UINT, 'required' => false];

        $structure->relations['InvitedBy'] = [
            'entity' => 'XF:User',
            'type' => self::TO_ONE,
            'conditions' => [
                ['user_id', '=', '$hb_invited_by']
            ],
            'primary' => true,
        ];
        $structure->relations['KickedBy'] = [
            'entity' => 'XF:User',
            'type' => self::TO_ONE,
            'conditions' => [
                ['user_id', '=', '$hb_kicked_by']
            ],
            'primary' => true,
        ];
        return $structure;
    }
}
