<?php

namespace HappyBoard\ConvoPlus\Bookmark;

use XF\Bookmark\AbstractHandler;
use XF\Entity\ConversationMessage;

/**
 * Bookmarks of single direct messages.
 *
 * Every list of bookmarks drops what ConversationMessage::canView() refuses, so a
 * member who left or was kicked, and anybody whose conversation was pruned, sees
 * neither the text nor who wrote it. The bookmark itself is kept while the message
 * exists: a member who is invited again finds it as it was. The title names the
 * author only, never the conversation.
 *
 * @extends AbstractHandler<ConversationMessage>
 */
class ConversationMessageHandler extends AbstractHandler
{
	public function getEntityWith()
	{
		return ['User', 'Conversation', 'Conversation.Users|' . \XF::visitor()->user_id];
	}
}
