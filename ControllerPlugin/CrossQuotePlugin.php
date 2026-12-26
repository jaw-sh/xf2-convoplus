<?php

namespace HappyBoard\ConvoPlus\ControllerPlugin;

use XF\ControllerPlugin\AbstractPlugin;
use XF\ControllerPlugin\QuotePlugin;
use XF\Entity\ConversationMessage;
use XF\Entity\Post;
use XF\Finder\ConversationMessageFinder;
use XF\Finder\PostFinder;
use XF\Mvc\Entity\Entity;
use XF\Mvc\Reply\AbstractReply;
use XF\Repository\UserRepository;

use function in_array, is_string, strlen;

/**
 * "Insert quotes" with quotes collected in threads and in direct messages.
 *
 * The danger is a private message in a public thread. So a quote is "foreign" when
 * inserting it shows it to people who could not read it where it was collected: a
 * direct message in a thread or in another conversation, and a post that guests
 * cannot read in a conversation. The window lists those apart and says so, nothing
 * is ticked, and the server inserts them only when they were sent as ticked.
 *
 * A direct message that leaves its conversation is quoted without a source. The tag
 * then holds the author's name and member ID, and nothing that leads to the message
 * or the conversation: no link, no ID, and nobody is alerted.
 *
 * Whatever the browser sends, every item is loaded and checked for this visitor, both
 * for the window and again for the insert.
 */
class CrossQuotePlugin extends AbstractPlugin
{
	/** Messages looked at in one request, for each kind. */
	protected const LIMIT = 200;

	/** The kinds, by the name that a quote tag has for them. */
	protected const KINDS = [
		'post' => ['context' => 'post', 'date' => 'post_date'],
		'convMessage' => ['context' => 'conversation_message', 'date' => 'message_date'],
	];

	/** Sent by js/hb/convoplus/cross-quote.js. Without it, core's window works as always. */
	public function isRequested(): bool
	{
		return $this->filter('hb_cross', 'bool');
	}

	/** @param int|null $conversationId where the quotes go: null for a thread, 0 for a new conversation */
	public function actionMultiQuote(?int $conversationId): AbstractReply
	{
		$this->controller->assertPostOnly();

		$ownKind = $conversationId === null ? 'post' : 'convMessage';
		$otherKind = $conversationId === null ? 'convMessage' : 'post';
		$items = $this->getItems($ownKind, $this->filter('quotes', 'json-array'), $conversationId)
			+ $this->getItems($otherKind, $this->filter('hb_other_quotes', 'json-array'), $conversationId);
		if (!$items)
		{
			return $this->error(\XF::phrase('no_messages_selected'));
		}

		if ($this->filter('hb_insert', 'bool'))
		{
			return $this->insert($items, $this->filter('insert', 'array-str'), $this->filter('ticked', 'array-str'), $conversationId);
		}

		$groups = ['own' => [], 'post' => [], 'convMessage' => []];
		foreach ($items AS $key => $item)
		{
			$groups[$item['kind'] === $ownKind && !$item['foreign'] ? 'own' : $item['kind']][$key] = $item;
		}

		return $this->view('HappyBoard\ConvoPlus:CrossQuote', 'hb_convo_cross_quote', [
			'groups' => $groups,
			'toThread' => $conversationId === null,
		]);
	}

	/**
	 * What the browser has stored of one kind and the visitor may read.
	 *
	 * @return array<string, array{kind: string, content: Entity, quote: string|true, foreign: bool}> keyed by <kind>-<id>-<number>
	 */
	protected function getItems(string $kind, array $stored, ?int $conversationId): array
	{
		$stored = array_slice(array_filter($stored, 'is_int', ARRAY_FILTER_USE_KEY), 0, self::LIMIT, true);
		$quotes = $this->plugin(QuotePlugin::class)->prepareQuotes($stored);
		if (!$quotes)
		{
			return [];
		}

		$finder = $kind === 'post'
			? $this->finder(PostFinder::class)->with(['User', 'Thread', 'Thread.Forum'])
			: $this->finder(ConversationMessageFinder::class)->with(['User', 'Conversation', 'Conversation.Users|' . \XF::visitor()->user_id]);
		$contents = $finder->whereIds(array_keys($quotes))->fetch()->filterViewable();

		$items = [];
		foreach ($quotes AS $id => $parts)
		{
			$content = $contents[$id] ?? null;
			if (!$content)
			{
				continue;
			}
			foreach ($parts AS $number => $quote)
			{
				$items["$kind-$id-$number"] = [
					'kind' => $kind,
					'content' => $content,
					'quote' => $quote,
					'context' => self::KINDS[$kind]['context'],
					'date' => $content->get(self::KINDS[$kind]['date']),
					'foreign' => $this->isForeign($content, $conversationId),
				];
			}
		}

		return $items;
	}

	/** Whether people where the quote goes may be unable to read the original. */
	protected function isForeign(Entity $content, ?int $conversationId): bool
	{
		if ($content instanceof ConversationMessage)
		{
			return $content->conversation_id !== $conversationId;
		}

		// Quotes between threads are core's business and stay as they are.
		return $conversationId !== null && !$this->isPublic($content);
	}

	/**
	 * Whether guests can read the post. Who in the conversation can read it is not worked
	 * out: the answer would tell the visitor about other members' permissions.
	 */
	protected function isPublic(Post $post): bool
	{
		$thread = $post->Thread;
		$guest = $this->repository(UserRepository::class)->getGuestUser();
		if ($post->message_state !== 'visible' || $thread->discussion_state !== 'visible')
		{
			return false;
		}
		foreach (['view', 'viewOthers', 'viewContent'] AS $permission)
		{
			if (!$guest->hasNodePermission($thread->node_id, $permission))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @param string[] $order keys to insert, in this order
	 * @param string[] $ticked keys that the member ticked one by one; foreign quotes need it
	 */
	protected function insert(array $items, array $order, array $ticked, ?int $conversationId): AbstractReply
	{
		$output = [];
		foreach (array_unique(array_merge($order, $ticked)) AS $key)
		{
			$item = $items[$key] ?? null;
			if (!$item || ($item['foreign'] && !in_array($key, $ticked, true)))
			{
				continue;
			}
			[$quote, $quoteHtml] = $this->getQuote($item, $conversationId);
			if ($quote !== '')
			{
				$output[] = ['quote' => $quote, 'quoteHtml' => $quoteHtml];
			}
		}

		$view = $this->view('XF:Quote\MultiQuote');
		$view->setJsonParams($output);

		return $view;
	}

	/** @return array{string, string} BB code and the editor's HTML */
	protected function getQuote(array $item, ?int $conversationId): array
	{
		$content = $item['content'];
		$message = is_string($item['quote']) ? $item['quote'] : $content->message;
		if (!$content instanceof ConversationMessage || $content->conversation_id === $conversationId)
		{
			return $this->plugin(QuotePlugin::class)->getQuote($content, $message, $item['context']);
		}

		$inner = $this->app->stringFormatter()->getBbCodeForQuote($message, $item['context']);
		$inner = $this->removeAttachments($inner);
		if (!strlen($inner))
		{
			return ['', ''];
		}
		$quote = $this->wrapWithoutSource($content, $inner);

		return [$quote, $this->app->bbCode()->render($quote, 'editorHtml', 'editor', $content)];
	}

	/** Core's quote tag for a member's words, but with nothing about where they were said. */
	protected function wrapWithoutSource(ConversationMessage $message, string $inner): string
	{
		return '[QUOTE="'
			. ($message->User ? $message->User->username : $message->username)
			. ($message->User ? ", member: $message->user_id" : '')
			. '"]' . "\n" . $inner . "\n" . "[/QUOTE]\n";
	}

	/** Nobody outside the conversation can open its attachments, and the tag holds their IDs. */
	protected function removeAttachments(string $bbCode): string
	{
		$text = '[I]' . \XF::phrase('hb_convo_quote_attachment_left_out')->render('raw') . '[/I]';

		return trim(preg_replace_callback('#\[ATTACH\b[^\]]*\].*?\[/ATTACH\]#si', fn (): string => $text, $bbCode));
	}
}
