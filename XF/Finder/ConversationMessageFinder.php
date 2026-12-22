<?php

namespace HappyBoard\ConvoPlus\XF\Finder;

class ConversationMessageFinder extends XFCP_ConversationMessageFinder
{
    /**
     * Fetch deep pages in two steps: the page's IDs, then the full rows for those IDs.
     *
     * The ID query keeps every condition and order but drops the joins that only load
     * relations, so a conversation page is found from the (conversation_id, message_date)
     * index alone. A single query reads and joins every skipped message first.
     *
     * Explicit arguments use the normal query: when no IDs match, core's fetchDeferred()
     * falls back to this finder's own limit and offset and ignores its arguments.
     */
    public function fetch($limit = null, $offset = null)
    {
        if ($limit === null
            && $offset === null
            && $this->limit
            && $this->offset >= static::SKIP_DEFERRED_FETCH_THRESHOLD)
        {
            return $this->fetchDeferred();
        }

        return parent::fetch($limit, $offset);
    }
}
