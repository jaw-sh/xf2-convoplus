<?php

namespace HappyBoard\ConvoPlus\Tests\Integration;

use HappyBoard\ConvoPlus\Tests\Support\DirectMessageTestCase;
use XF\Mvc\Reply\View;

/** Bookmarks of direct messages: who may make them, and that they never outlive the right to read. */
final class MessageBookmarkTest extends DirectMessageTestCase
{
	private function bookmark(int $messageId, string $note = '', string $labels = '')
	{
		\XF::em()->clearEntityCache();

		return $this->request('ConversationController', 'MessagesBookmark', ['message_id' => $messageId], [
			'message' => $note, 'labels' => $labels,
		]);
	}

	/** What the visitor's own page of bookmarks shows, as rendered text. */
	private function listed(string $label = ''): string
	{
		\XF::em()->clearEntityCache();
		$html = '';
		foreach (['Bookmarks', 'BookmarksPopup'] AS $action)
		{
			$view = $this->request('AccountController', $action, [], ['label' => $label], 'GET');
			self::assertInstanceOf(View::class, $view);
			foreach ($view->getParam('bookmarks') AS $bookmark)
			{
				$html .= \XF::app()->templater()->renderMacro('public:bookmark_macros', 'row', [
					'bookmark' => $bookmark, 'content' => $bookmark->Content,
				]);
			}
		}

		return $html;
	}

	private function stored(int $messageId): int
	{
		return (int) \XF::db()->fetchOne("SELECT COUNT(*) FROM xf_bookmark_item
			WHERE content_type = 'conversation_message' AND content_id = ?", $messageId);
	}

	public function testABookmarkIsListedWithItsNoteAndLabel(): void
	{
		$id = $this->send($this->dm, $this->ann, 'the text of the message');
		self::assertSame(200, $this->bookmark($id, 'my own note', 'recipes')->getResponseCode());

		$html = $this->listed('recipes');
		self::assertStringContainsString('my own note', $html);
		self::assertStringContainsString('recipes', $html);
		self::assertStringContainsString('direct-messages/replies/' . $id . '/', $html);
		self::assertSame('', $this->listed('another'));
	}

	public function testWithoutANoteTheTextIsShownButNeverTheTitle(): void
	{
		$id = $this->send($this->dm, $this->ann, 'the text of the message');
		$this->bookmark($id);

		$html = $this->listed();
		self::assertStringContainsString('the text of the message', $html);
		self::assertStringNotContainsString('PRIVATE TITLE', $html);
	}

	public function testABookmarkCanBeEditedAndDeleted(): void
	{
		$id = $this->dm['message_id'];
		$this->bookmark($id, 'first', 'one');
		$this->bookmark($id, 'second', 'two');
		self::assertSame(1, $this->stored($id));
		self::assertStringContainsString('second', $this->listed('two'));

		$this->request('ConversationController', 'MessagesBookmark', ['message_id' => $id], ['delete' => '1']);
		self::assertSame(0, $this->stored($id));
	}

	public function testOutsidersAndGuestsCannotBookmark(): void
	{
		foreach ([$this->outsider, 0] AS $userId)
		{
			$this->visit($userId);
			$reply = $this->bookmark($this->dm['message_id'], 'x');
			self::assertSame(403, $reply->getResponseCode());
			self::assertFalse($this->message($this->dm['message_id'])->canBookmark());
		}
		self::assertSame(0, $this->stored($this->dm['message_id']));
	}

	/** @dataProvider departures */
	public function testABookmarkIsUnreadableAtOnceAfterLeaving(string $state, bool $kicked): void
	{
		$id = $this->send($this->dm, $this->ann, 'the text of the message');
		$this->bookmark($id);
		self::assertNotSame('', $this->listed());

		$this->leave($this->dm, $this->bob, $state, $kicked ? ['hb_kicked_by' => $this->ann, 'hb_kicked_on' => \XF::$time] : []);
		$this->visit($this->bob);

		self::assertSame('', $this->listed());
		self::assertSame(403, $this->request('ConversationController', 'MessagesBookmark', ['message_id' => $id], [], 'GET')->getResponseCode());
	}

	public static function departures(): array
	{
		return ['left' => ['deleted', false], 'left for good' => ['deleted_ignored', false], 'kicked' => ['deleted_ignored', true]];
	}

	public function testAPrunedConversationHidesItsBookmarksAndARestoredOneShowsThem(): void
	{
		$id = $this->send($this->dm, $this->ann, 'the text of the message');
		$this->bookmark($id);

		\XF::db()->update('xf_conversation_master', ['hb_pruned_date' => \XF::$time], 'conversation_id = ?', $this->dm['conversation_id']);
		$this->visit($this->bob);
		self::assertSame('', $this->listed());

		\XF::db()->update('xf_conversation_master', ['hb_pruned_date' => 0], 'conversation_id = ?', $this->dm['conversation_id']);
		$this->visit($this->bob);
		self::assertStringContainsString('the text of the message', $this->listed());
	}

	public function testDeletingTheMessageOrTheConversationRemovesBookmarksAndLabels(): void
	{
		$first = $this->dm['message_id'];
		$second = $this->send($this->dm, $this->ann, 'second');
		$this->bookmark($first, '', 'one');
		$this->bookmark($second, '', 'two');
		$this->visit($this->ann);
		$this->bookmark($first);
		self::assertSame(2, $this->stored($first));

		$this->message($second)->delete();
		self::assertSame(0, $this->stored($second));
		self::assertSame(2, $this->stored($first));

		\XF::em()->clearEntityCache();
		self::assertTrue(\XF::em()->find('XF:ConversationMaster', $this->dm['conversation_id'])->delete());
		self::assertSame(0, $this->stored($first));
		self::assertSame(0, (int) \XF::db()->fetchOne('SELECT COUNT(*) FROM xf_bookmark_label WHERE user_id = ?', $this->bob));
	}

	public function testAPageOfMessagesNeedsNoExtraQueries(): void
	{
		for ($i = 0; $i < 5; $i++)
		{
			$ids[] = $this->send($this->dm, $this->ann, "message $i");
		}
		$this->bookmark($ids[1]);
		$this->visit($this->bob);
		$db = \XF::db();
		$conversation = \XF::em()->find('XF:ConversationMaster', $this->dm['conversation_id']);
		$conversation->Users[$this->bob];
		$messages = \XF::repository('XF:ConversationMessage')->findMessagesForConversationView($conversation)->fetch();

		$before = $db->getQueryCount();
		foreach ($messages AS $id => $message)
		{
			self::assertTrue($message->canBookmark());
			self::assertSame($id === $ids[1], $message->isBookmarked());
		}
		self::assertSame($before, $db->getQueryCount());
	}
}
