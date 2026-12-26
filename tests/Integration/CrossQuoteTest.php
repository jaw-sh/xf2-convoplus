<?php

namespace HappyBoard\ConvoPlus\Tests\Integration;

use HappyBoard\ConvoPlus\Tests\Support\DirectMessageTestCase;
use XF\Mvc\Reply\AbstractReply;
use XF\Mvc\Reply\Error;
use XF\Mvc\Reply\View;

/**
 * Quotes between threads and direct messages: what the window says about each, what may
 * be inserted, and what the inserted tag gives away.
 */
final class CrossQuoteTest extends DirectMessageTestCase
{
	private const FULL = [true];

	private int $openForum;
	private int $closedForum;

	protected function setUp(): void
	{
		parent::setUp();
		$this->openForum = $this->fixture->forum();
		$this->closedForum = $this->fixture->forum();
		$read = ['view' => true, 'viewOthers' => true, 'viewContent' => true];
		$this->allow($this->openForum, $read, $read);
		$this->allow($this->closedForum, [], $read);
		$this->visit($this->bob);
	}

	/** What guests and members may do in a forum. */
	private function allow(int $nodeId, array $guest, array $member): void
	{
		$guestCombination = \XF::repository('XF:User')->getGuestUser()->permission_combination_id;
		$memberCombination = \XF::em()->find('XF:User', $this->bob)->permission_combination_id;
		foreach ([$guestCombination => $guest, $memberCombination => $member] AS $combination => $permissions)
		{
			\XF::db()->insert('xf_permission_cache_content', [
				'permission_combination_id' => $combination, 'content_type' => 'node',
				'content_id' => $nodeId, 'cache_value' => json_encode($permissions),
			], false, 'cache_value = VALUES(cache_value)');
		}
	}

	private function post(int $forumId, string $text, array $values = []): int
	{
		$thread = $this->fixture->thread($forumId);

		return $this->fixture->post($thread['thread_id'], $values + ['message' => $text, 'user_id' => $this->ann, 'username' => 'Ann', 'position' => 1]);
	}

	private function toThread(array $messages, array $input = [], array $posts = []): AbstractReply
	{
		return $this->request('ThreadController', 'MultiQuote', [], $input + [
			'hb_cross' => '1', 'quotes' => json_encode($posts, JSON_FORCE_OBJECT), 'hb_other_quotes' => json_encode($messages, JSON_FORCE_OBJECT),
		]);
	}

	private function toDm(int $conversationId, array $posts, array $input = [], array $messages = []): AbstractReply
	{
		return $this->request('ConversationController', 'MultiQuote', ['conversation_id' => $conversationId], $input + [
			'hb_cross' => '1', 'quotes' => json_encode($messages, JSON_FORCE_OBJECT), 'hb_other_quotes' => json_encode($posts, JSON_FORCE_OBJECT),
		]);
	}

	/** @return string[] */
	private static function quotes(AbstractReply $reply): array
	{
		return $reply instanceof View ? array_column($reply->getJsonParams(), 'quote') : [];
	}

	private function html(AbstractReply $reply): string
	{
		self::assertInstanceOf(View::class, $reply);

		return \XF::app()->templater()->renderTemplate('public:' . $reply->getTemplateName(), $reply->getParams());
	}

	public function testADirectMessageNeedsATickToGetIntoAThread(): void
	{
		$id = $this->send($this->dm, $this->ann, 'the secret plan');
		$key = "convMessage-$id-0";

		$window = $this->toThread([$id => self::FULL]);
		self::assertSame([$key], array_keys($window->getParam('groups')['convMessage']));
		$html = $this->html($window);
		self::assertStringContainsString((string) \XF::phrase('hb_convo_quotes_dms_to_thread_explain'), $html);
		self::assertMatchesRegularExpression('/<input[^>]*value="' . $key . '"[^>]*>/', $html);
		self::assertDoesNotMatchRegularExpression('/<input[^>]*value="' . $key . '"[^>]*checked/', $html);

		// Not even a changed request inserts it with the ordinary quotes.
		self::assertSame([], self::quotes($this->toThread([$id => self::FULL], ['hb_insert' => 1, 'insert' => [$key]])));
		self::assertCount(1, self::quotes($this->toThread([$id => self::FULL], ['hb_insert' => 1, 'ticked' => [$key]])));
	}

	public function testTheQuoteInAThreadLeadsNowhereAndAlertsNobody(): void
	{
		$third = $this->member('Third');
		$id = $this->send($this->dm, $this->ann, "the plan [ATTACH=full]12345[/ATTACH] for [USER=$third]@Third[/USER] [QUOTE=\"X, convMessage: 77\"]older[/QUOTE]");
		$reply = $this->toThread([$id => self::FULL], ['hb_insert' => 1, 'ticked' => ["convMessage-$id-0"]]);
		[$quote] = self::quotes($reply);
		$name = \XF::em()->find('XF:User', $this->ann)->username;

		self::assertStringStartsWith("[QUOTE=\"$name, member: $this->ann\"]", $quote);
		$all = $quote . $reply->getJsonParams()[0]['quoteHtml'] . \XF::app()->bbCode()->render($quote, 'html', 'post', null);
		foreach (['convMessage', 'goto', '12345', 'PRIVATE TITLE', 'older', "$id"] AS $secret)
		{
			self::assertStringNotContainsString($secret, $all, $secret);
		}
		self::assertStringContainsString('the plan', $quote);

		$thread = $this->fixture->thread($this->openForum);
		\XF::em()->clearEntityCache();
		$post = \XF::em()->create('XF:Post');
		$post->thread_id = $thread['thread_id'];
		$preparer = \XF::service('XF:Post\Preparer', $post);
		$preparer->setMessage($quote . 'my answer');
		self::assertSame([], $preparer->getQuotedUserIds());
		self::assertSame([], $preparer->getMentionedUserIds(false));
		self::assertStringNotContainsString('convMessage', $post->message);
	}

	public function testNobodyCanInsertWhatTheyCannotRead(): void
	{
		$id = $this->send($this->dm, $this->ann, 'the secret plan');
		$post = $this->post($this->closedForum, 'the hidden post');
		$this->allow($this->closedForum, [], []);
		$insertMessage = fn (): AbstractReply => $this->toThread([$id => self::FULL], ['hb_insert' => 1, 'ticked' => ["convMessage-$id-0"]]);
		$insertPost = fn (): AbstractReply => $this->toDm($this->dm['conversation_id'], [$post => self::FULL], ['hb_insert' => 1, 'ticked' => ["post-$post-0"]]);

		self::assertCount(1, self::quotes($insertMessage()));
		self::assertInstanceOf(Error::class, $insertPost());

		// The window was open while Bob was removed.
		$this->leave($this->dm, $this->bob, 'deleted_ignored', ['hb_kicked_by' => $this->ann]);
		foreach ([$this->bob, $this->outsider, 0] AS $userId)
		{
			$this->visit($userId);
			self::assertInstanceOf(Error::class, $insertMessage());
			self::assertInstanceOf(Error::class, $this->toThread([$id => self::FULL]));
		}

		\XF::db()->update('xf_conversation_master', ['hb_pruned_date' => \XF::$time], 'conversation_id = ?', $this->dm['conversation_id']);
		$this->visit($this->ann);
		self::assertInstanceOf(Error::class, $insertMessage());
	}

	public function testDeletedPostsCannotBeInserted(): void
	{
		$post = $this->post($this->openForum, 'gone', ['message_state' => 'deleted']);
		self::assertInstanceOf(Error::class, $this->toDm($this->dm['conversation_id'], [$post => self::FULL]));
	}

	public function testAPublicPostIsReadyForADirectMessageAndKeepsItsSource(): void
	{
		$post = $this->post($this->openForum, 'the open post');
		$window = $this->toDm($this->dm['conversation_id'], [$post => self::FULL]);
		self::assertFalse($window->getParam('groups')['post']["post-$post-0"]['foreign']);
		self::assertMatchesRegularExpression("/<input[^>]*value=\"post-$post-0\"[^>]*checked/", $this->html($window));

		[$quote] = self::quotes($this->toDm($this->dm['conversation_id'], [$post => self::FULL], ['hb_insert' => 1, 'ticked' => ["post-$post-0"]]));
		self::assertStringContainsString("post: $post, member: $this->ann", $quote);

		// The author of the post is not told about the private message.
		$message = \XF::em()->create('XF:ConversationMessage');
		$message->conversation_id = $this->dm['conversation_id'];
		$manager = \XF::service('XF:Conversation\MessageManager', $message);
		$manager->setMessage($quote);
		self::assertSame([], $manager->getQuotedUserIds());
	}

	public function testARestrictedPostIsMarkedAndNeedsATick(): void
	{
		$post = $this->post($this->closedForum, 'for members');
		$window = $this->toDm($this->dm['conversation_id'], [$post => self::FULL]);
		self::assertTrue($window->getParam('groups')['post']["post-$post-0"]['foreign']);
		$html = $this->html($window);
		self::assertStringContainsString((string) \XF::phrase('hb_convo_quote_restricted'), $html);
		self::assertDoesNotMatchRegularExpression("/<input[^>]*value=\"post-$post-0\"[^>]*checked/", $html);
		self::assertSame([], self::quotes($this->toDm($this->dm['conversation_id'], [$post => self::FULL], ['hb_insert' => 1, 'insert' => ["post-$post-0"]])));
	}

	public function testAMessageOfAnotherConversationIsForeignToo(): void
	{
		$other = $this->fixture->conversation([$this->bob, $this->outsider], ['conversation_open' => 1]);
		$own = $this->send($this->dm, $this->ann, 'said here');
		$foreign = $this->send($other, $this->outsider, 'said there');
		$stored = [$own => self::FULL, $foreign => self::FULL];

		$groups = $this->toDm($this->dm['conversation_id'], [], [], $stored)->getParam('groups');
		self::assertSame(["convMessage-$own-0"], array_keys($groups['own']));
		self::assertSame(["convMessage-$foreign-0"], array_keys($groups['convMessage']));

		$keys = ["convMessage-$own-0", "convMessage-$foreign-0"];
		self::assertCount(1, self::quotes($this->toDm($this->dm['conversation_id'], [], ['hb_insert' => 1, 'insert' => $keys], $stored)));
		$quotes = self::quotes($this->toDm($this->dm['conversation_id'], [], ['hb_insert' => 1, 'insert' => [$keys[0]], 'ticked' => [$keys[1]]], $stored));
		self::assertStringContainsString("convMessage: $own", $quotes[0]);
		self::assertStringNotContainsString('convMessage', $quotes[1]);

		// A new conversation: every message comes from somewhere else.
		self::assertSame([], $this->toDm(0, [], [], $stored)->getParam('groups')['own']);
	}

	public function testAPseudonymStaysAPseudonym(): void
	{
		$post = $this->post($this->openForum, 'whispered', ['user_id' => 0, 'username' => 'Quiet Fox']);
		if (\XF::db()->getSchemaManager()->tableExists('xf_hb_pseudonym_post'))
		{
			$columns = \XF::db()->fetchAllKeyed('SHOW COLUMNS FROM xf_hb_pseudonym_post', 'Field');
			$row = ['post_id' => $post, 'real_user_id' => $this->bob];
			foreach ($columns AS $name => $column)
			{
				if (!isset($row[$name]) && $column['Null'] === 'NO' && $column['Default'] === null)
				{
					$row[$name] = preg_match('/int/', $column['Type']) ? 1 : 'x';
				}
			}
			\XF::db()->insert('xf_hb_pseudonym_post', $row);
		}

		foreach ([$this->bob, $this->ann] AS $userId)
		{
			$this->visit($userId);
			$html = $this->html($this->toDm($this->dm['conversation_id'], [$post => self::FULL]));
			[$quote] = self::quotes($this->toDm($this->dm['conversation_id'], [$post => self::FULL], ['hb_insert' => 1, 'ticked' => ["post-$post-0"]]));
			self::assertStringStartsWith("[QUOTE=\"Quiet Fox, post: $post\"]", $quote);
			$window = substr($html, strpos($html, 'js-hbCrossItem'));
			self::assertStringNotContainsString(\XF::em()->find('XF:User', $this->bob)->username, $window);
			self::assertStringNotContainsString('data-user-id="' . $this->bob . '"', $window);
		}
	}

	public function testPartsAndOrderAreKeptAndNonsenseIsIgnored(): void
	{
		$first = $this->post($this->openForum, 'one');
		$second = $this->post($this->openForum, 'two');
		$stored = [$first => ['<b>part a</b>', 'part b'], $second => self::FULL, 'x' => [true], 999999999 => self::FULL];

		$quotes = self::quotes($this->toThread([], [
			'hb_insert' => 1, 'insert' => ["post-$second-0", "post-$first-1", "post-$first-0", 'post-1-0', 'nonsense', '-'],
		], $stored));
		self::assertCount(3, $quotes);
		self::assertStringContainsString('two', $quotes[0]);
		self::assertStringContainsString('part b', $quotes[1]);
		self::assertStringContainsString('[B]part a[/B]', $quotes[2]);
	}

	public function testWithoutTheScriptCoreAnswersAsBefore(): void
	{
		$post = $this->post($this->openForum, 'one');
		$view = $this->request('ThreadController', 'MultiQuote', [], ['quotes' => json_encode([$post => self::FULL], JSON_FORCE_OBJECT)]);
		self::assertSame('thread_multi_quote', $view->getTemplateName());
		$view = $this->request('ConversationController', 'MultiQuote', [], ['quotes' => json_encode([$this->dm['message_id'] => self::FULL], JSON_FORCE_OBJECT)]);
		self::assertSame('conversation_multi_quote', $view->getTemplateName());
	}
}
