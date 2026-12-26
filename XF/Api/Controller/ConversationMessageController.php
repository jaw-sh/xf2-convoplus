<?php

namespace HappyBoard\ConvoPlus\XF\Api\Controller;

use HappyBoard\ConvoPlus\XF\PrunePrivacy;

class ConversationMessageController extends XFCP_ConversationMessageController
{
    protected function assertViewableMessage($id, $with = 'api')
    {
        // A super API key skips the core permission check; pruning is unconditional.
        $conversationId = PrunePrivacy::pendingMessageConversation((int)$id);
        if ($conversationId)
        {
            if (\XF::isApiCheckingPermissions() && !PrunePrivacy::mayKnowOf($conversationId, \XF::visitor()->user_id))
            {
                return parent::assertViewableMessage(0, $with);
            }
            throw $this->exception($this->error(\XF::phrase('hb_prune_conversation_gone', [
                'id' => $conversationId,
            ]), 410));
        }
        $message = parent::assertViewableMessage($id, $with);
        if ($message->Conversation && $message->Conversation->isAutoPruned())
        {
            throw $this->exception($this->error(\XF::phrase('hb_prune_conversation_gone', ['id' => $message->conversation_id]), 410));
        }
        return $message;
    }
}
