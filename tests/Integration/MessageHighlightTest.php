<?php

namespace HappyBoard\ConvoPlus\Tests\Integration;

use HappyBoard\ConvoPlus\Cli\Command\BuildMessageHighlights;
use HappyBoard\ConvoPlus\Repository\MessageHighlight;
use HappyBoard\ConvoPlus\Tests\Support\DirectMessageTestCase;
use HappyBoard\ReactPlus\Cron\ThreadHighlight;
use Symfony\Component\Console\Tester\CommandTester;
use XF\Mvc\Reply\Redirect;
use XF\Mvc\Reply\View;

/** Highlights of direct messages: chosen like the ones in threads, shown to participants only. */
final class MessageHighlightTest extends DirectMessageTestCase
{
	private const PER_PAGE = 4;

	private MessageHighlight $repo;
	private int $perPageBefore;

	protected function setUp(): void
	{
		parent::setUp();
		$this->repo = \XF::repository('HappyBoard\ConvoPlus:MessageHighlight');
		$this->perPageBefore = \XF::options()->messagesPerPage;
		\XF::options()->messagesPerPage = self::PER_PAGE;
	}

	protected function tearDown(): void
	{
		if (isset($this->perPageBefore))
		{
			\XF::options()->messagesPerPage = $this->perPageBefore;
		}
		parent::tearDown();
	}

	/** Messages with these scores after the first message, which has none. @return int[] */
	private function fill(array $scores, ?int $userId = null): array
	{
		$ids = [];
		foreach ($scores AS $score)
		{
			$ids[] = $id = $this->send($this->dm, $userId ?? $this->ann, 'text');
			if ($score)
			{
				$this->score($id, $score);
			}
		}

		return $ids;
	}

	/** As the reaction handler does it: through the entity. */
	private function score(int $messageId, int $score): void
	{
		$message = $this->message($messageId);
		$message->reaction_score = $score;
		$message->save();
	}

	/** @return int[] */
	private function chosen(): array
	{
		\XF::triggerRunOnce();
		\XF::$time += 11;
		self::assertTrue($this->repo->run(60));

		return $this->stored();
	}

	/** @return int[] */
	private function stored(): array
	{
		return array_map('intval', \XF::db()->fetchAllColumn('SELECT message_id FROM xf_hb_convo_message_highlight
			WHERE conversation_id = ? ORDER BY message_date, message_id', $this->dm['conversation_id']));
	}

	private function page(int $page = 1): View
	{
		$this->visit(\XF::visitor()->user_id);
		$view = $this->request('ConversationController', 'View', ['conversation_id' => $this->dm['conversation_id'], 'page' => $page]);
		self::assertInstanceOf(View::class, $view);

		return $view;
	}

	public function testAReactionIsEnoughToBecomeAHighlight(): void
	{
		$id = $this->send($this->dm, $this->ann, 'text');
		self::assertSame([], $this->chosen());

		\XF::repository('XF:Reaction')->insertReaction(1, 'conversation_message', $id, \XF::em()->find('XF:User', $this->bob), false);
		self::assertSame([$id], $this->chosen());
	}

	/** The same scores in a thread and in a conversation give the same places. */
	public function testTheChoiceEqualsTheOneInThreads(): void
	{
		mt_srand(7);
		$scores = array_map(fn (): int => max(-1, mt_rand(-3, 6)), range(1, 57));

		$thread = $this->fixture->thread($this->fixture->forum());
		$posts = [$thread['post_id']];
		foreach ($scores AS $i => $score)
		{
			$posts[] = $this->fixture->post($thread['thread_id'], ['position' => $i + 1, 'reaction_score' => $score]);
		}
		\XF::db()->update('xf_thread', ['reply_count' => 57, 'last_post_id' => end($posts)], 'thread_id = ?', $thread['thread_id']);
		\XF::em()->clearEntityCache();
		ThreadHighlight::highlightThread(\XF::em()->find('XF:Thread', $thread['thread_id']), true);
		$expected = array_map('intval', \XF::db()->fetchAllColumn('SELECT position FROM xf_hb_post_highlight
			WHERE thread_id = ? ORDER BY position', $thread['thread_id']));

		$messages = array_merge([$this->dm['message_id']], $this->fill($scores));
		$actual = array_keys(array_intersect($messages, $this->chosen()));

		self::assertGreaterThan(9, count($expected));
		self::assertSame($expected, $actual);
	}

	/** Goes on where it stopped, but always ends up with what a fresh start gives. */
	public function testGoingOnEqualsStartingOver(): void
	{
		mt_srand(11);
		$ids = [];
		for ($round = 0; $round < 12; $round++)
		{
			\XF::$time += 60;
			$ids = array_merge($ids, $this->fill(array_map(fn (): int => mt_rand(0, 2), range(1, mt_rand(1, 9)))));
			$this->score($ids[array_rand($ids)], mt_rand(-1, 5));
			$goingOn = $this->chosen();
			$this->repo->removeConversation($this->dm['conversation_id']);
			self::assertSame($this->chosen(), $goingOn, "round $round");
		}
		self::assertGreaterThan(1, count($this->blocks()));
	}

	private function blocks(string $where = '1=1'): array
	{
		return \XF::db()->fetchAll("SELECT * FROM xf_hb_convo_highlight_block
			WHERE conversation_id = ? AND $where ORDER BY first_date, first_message_id", $this->dm['conversation_id']);
	}

	public function testAReactionMarksItsOwnBlockOnly(): void
	{
		$ids = $this->fill(array_fill(0, 69, 0));
		self::assertSame([], $this->chosen());
		self::assertSame([20, 20, 20, 10], array_map('intval', array_column($this->blocks(), 'message_count')));
		self::assertSame([], $this->blocks('is_due = 1'));

		// Messages 21 to 40 of the conversation; the first message is not in $ids.
		foreach ([$ids[19], $ids[38]] AS $id)
		{
			$this->score($id, 3);
			\XF::triggerRunOnce();
			self::assertSame([$ids[19]], array_map('intval', array_column($this->blocks('is_due = 1'), 'first_message_id')));
			self::assertContains($id, $this->chosen());
		}
	}

	/** A run that is out of time leaves the rest for the next one, and loses nothing. */
	public function testItCanStopAnywhere(): void
	{
		$this->fill(array_map(fn (int $i): int => $i % 3, range(1, 90)));
		$expected = $this->chosen();
		$this->repo->removeConversation($this->dm['conversation_id']);

		self::assertFalse($this->repo->run(0));
		self::assertNotSame($expected, $this->stored());
		$runs = 0;
		while (!$this->repo->run(0.0005))
		{
			self::assertLessThan(500, ++$runs);
		}
		self::assertSame($expected, $this->stored());

		$this->repo->removeConversation($this->dm['conversation_id']);
		$job = new \HappyBoard\ConvoPlus\Job\BuildMessageHighlights(\XF::app(), 0, []);
		self::assertSame(\XF\Job\JobResult::RESULT_COMPLETED, $job->run(8)->result);
		self::assertSame($expected, $this->stored());
	}

	public function testADeletedMessageMovesNoOtherBlock(): void
	{
		$ids = $this->fill(array_fill(0, 45, 1));
		$before = $this->chosen();
		$gone = $before[0];
		$this->message($gone)->delete();
		self::assertNotContains($gone, $this->stored(), 'gone at once, not only after the next run');

		$after = $this->chosen();
		self::assertCount(count($before), $after);
		self::assertSame(array_slice($before, 5), array_slice($after, 5));
	}

	public function testAPrunedConversationIsLeftAloneUntilItIsRestored(): void
	{
		$ids = $this->fill([1]);
		$prune = fn (int $date) => \XF::db()->update('xf_conversation_master', ['hb_pruned_date' => $date], 'conversation_id = ?', $this->dm['conversation_id']);
		$prune(\XF::$time);
		self::assertSame([], $this->chosen());
		$prune(0);
		self::assertSame($ids, $this->chosen());
	}

	public function testAGroupEarnsMoreHighlightsAsItFills(): void
	{
		$ids = $this->fill([3, 2]);
		self::assertSame([$ids[0]], $this->chosen());

		\XF::$time += 60;
		$this->fill([0, 0, 0]);
		self::assertSame($ids, $this->chosen());
	}

	public function testALostReactionAndADeletedMessageLoseTheHighlight(): void
	{
		$ids = $this->fill([1, 1, 0, 0, 0, 0]);
		self::assertSame([$ids[0], $ids[1]], $this->chosen());

		$this->score($ids[0], 0);
		self::assertSame([$ids[1]], $this->chosen());
		$this->message($ids[1])->delete();
		self::assertSame([], $this->chosen());
	}

	public function testArrowsLeadToTheNearestHighlights(): void
	{
		// With the first message, pages of four: [0 a . .] [. . . .] [b . c .]
		$ids = $this->fill([1, 0, 0, 0, 0, 0, 0, 1, 0, 1, 0]);
		[$a, $b, $c] = [$ids[0], $ids[7], $ids[9]];
		self::assertSame([$a, $b, $c], $this->chosen());

		self::assertSame(['before' => null, 'after' => $b, 'first' => $a, 'last' => $a], $this->page(1)->getParam('hbHighlights'));
		self::assertSame(['before' => $a, 'after' => $b, 'first' => null, 'last' => null], $this->page(2)->getParam('hbHighlights'));
		$last = $this->page(3);
		self::assertSame(['before' => $a, 'after' => null, 'first' => $b, 'last' => $c], $last->getParam('hbHighlights'));

		$messages = $last->getParam('messages');
		self::assertSame([$a, $c], [$messages[$b]->getHbPreviousHighlight(), $messages[$b]->getHbNextHighlight()]);
		self::assertSame([$b, null], [$messages[$c]->getHbPreviousHighlight(), $messages[$c]->getHbNextHighlight()]);
	}

	public function testArrowsPassOverIgnoredMembers(): void
	{
		$ids = array_merge($this->fill([1, 0, 0]), $this->fill([1], $this->outsider), $this->fill([0, 0, 0, 1]));
		self::assertCount(3, $this->chosen());
		\XF::db()->update('xf_user_profile', ['ignored' => json_encode([$this->outsider => 'x'])], 'user_id = ?', $this->bob);

		self::assertSame($ids[7], $this->page(1)->getParam('hbHighlights')['after']);
		\XF::db()->update('xf_user_profile', ['ignored' => '[]'], 'user_id = ?', $this->bob);
		self::assertSame($ids[3], $this->page(1)->getParam('hbHighlights')['after']);
	}

	/** More hidden highlights in a row than one query looks at. */
	public function testArrowsReachPastALongRunOfIgnoredMessages(): void
	{
		$first = $this->fill([1, 0, 0]);
		$hidden = $this->fill(array_fill(0, 60, 1), $this->outsider);
		$last = $this->fill([0, 1]);
		foreach (array_merge($hidden, [$first[0], $last[1]]) AS $id)
		{
			\XF::db()->insert('xf_hb_convo_message_highlight', [
				'message_id' => $id, 'conversation_id' => $this->dm['conversation_id'], 'message_date' => \XF::$time,
			]);
		}
		\XF::db()->update('xf_user_profile', ['ignored' => json_encode([$this->outsider => 'x'])], 'user_id = ?', $this->bob);

		self::assertSame($last[1], $this->page(1)->getParam('hbHighlights')['after']);
		self::assertSame($first[0], $this->page(16)->getParam('hbHighlights')['before']);
	}

	public function testMessagesHiddenFromTheConversationAreNotShownOrLinked(): void
	{
		if (!\XF::isAddOnActive('USIPS/NCMEC') || !\XF::app() instanceof \XF\Pub\App)
		{
			self::markTestSkipped('Needs USIPS/NCMEC and HB_TEST_APP=pub.');
		}
		$ids = $this->fill([1, 0, 0, 0, 1, 0, 0, 0, 1]);
		self::assertSame([$ids[0], $ids[4], $ids[8]], $this->chosen());
		$listed = fn (): array => $this->request('ConversationController', 'Highlights', [
			'conversation_id' => $this->dm['conversation_id'], 'page' => 1,
		])->getParam('messages')->keys();
		self::assertSame([$ids[0], $ids[4], $ids[8]], $listed());

		\XF::db()->insert('xf_usips_ncmec_incident_content', [
			'incident_id' => 1, 'content_type' => 'conversation_message', 'content_id' => $ids[4],
			'user_id' => $this->ann, 'username' => 'Ann',
		]);
		\USIPS\NCMEC\Listener::clearCache();
		try
		{
			self::assertSame([$ids[0], $ids[8]], $listed());
			self::assertSame($ids[8], $this->page(1)->getParam('hbHighlights')['after']);
		}
		finally
		{
			\USIPS\NCMEC\Listener::clearCache();
		}
	}

	public function testOnlyParticipantsSeeTheListOfHighlights(): void
	{
		$ids = $this->fill([1, 0, 0, 0, 0, 2]);
		$this->chosen();
		$request = fn (array $input = []) => $this->request('ConversationController', 'Highlights',
			['conversation_id' => $this->dm['conversation_id'], 'page' => 1], $input);

		self::assertSame([$ids[0], $ids[5]], $request()->getParam('messages')->keys());
		self::assertInstanceOf(Redirect::class, $request(['from' => \XF::$time]));

		$this->visit($this->outsider);
		self::assertNotInstanceOf(View::class, $request());
		$this->leave($this->dm, $this->bob, 'deleted_ignored', ['hb_kicked_by' => $this->ann]);
		$this->visit($this->bob);
		self::assertNotInstanceOf(View::class, $request());

		\XF::db()->update('xf_conversation_master', ['hb_pruned_date' => \XF::$time], 'conversation_id = ?', $this->dm['conversation_id']);
		$this->visit($this->ann);
		self::assertSame(410, $request()->getResponseCode());
	}

	public function testDeletingTheConversationRemovesEverything(): void
	{
		$this->fill([1, 0, 2]);
		self::assertNotEmpty($this->chosen());
		\XF::em()->clearEntityCache();
		\XF::em()->find('XF:ConversationMaster', $this->dm['conversation_id'])->delete();

		foreach (['xf_hb_convo_message_highlight', 'xf_hb_convo_highlight_block'] AS $table)
		{
			self::assertSame(0, (int) \XF::db()->fetchOne("SELECT COUNT(*) FROM $table WHERE conversation_id = ?", $this->dm['conversation_id']));
		}
	}

	public function testTheCommandFindsOldReactionsAndCanRunAgain(): void
	{
		$ids = $this->fill([0, 0, 0]);
		\XF::repository('XF:Reaction')->insertReaction(1, 'conversation_message', $ids[1], \XF::em()->find('XF:User', $this->bob), false);
		\XF::db()->delete('xf_hb_convo_highlight_block', '1=1');
		\XF::$time += 11;

		foreach ([1, 2] AS $run)
		{
			$tester = new CommandTester(new BuildMessageHighlights());
			self::assertSame(0, $tester->execute([]));
			self::assertSame([$ids[1]], $this->chosen());
		}
	}

	public function testAPageAddsOneQueryOrTwo(): void
	{
		$count = function (): int
		{
			$view = $this->page(1);
			$messages = $view->getParam('messages');
			$conversation = $view->getParam('conversation');
			$before = \XF::db()->getQueryCount();
			$this->repo->prepareNavigation($conversation, $messages);

			return \XF::db()->getQueryCount() - $before;
		};
		$ids = $this->fill(array_fill(0, 11, 0));
		self::assertSame(1, $count());
		$this->score($ids[8], 1);
		$this->chosen();
		self::assertSame(2, $count());
	}

	public function testTheBadgeAndTheLinksAreRendered(): void
	{
		$ids = $this->fill([1, 0, 0, 0, 1]);
		$this->chosen();
		$view = $this->page(1);
		$render = fn (string $template, string $macro, array $params): string => \XF::app()->templater()->renderMacro("public:$template", $macro, $params);
		$conversation = $view->getParam('conversation');
		$message = fn (int $id): string => $render('conversation_message_macros', 'message', [
			'message' => $view->getParam('messages')[$id], 'conversation' => $conversation,
		]);

		self::assertStringContainsString('hbReact-postmarked--auto', $message($ids[0]));
		self::assertStringContainsString('direct-messages/replies/' . $ids[4] . '/', $message($ids[0]));
		self::assertStringNotContainsString('hbReact-', $message($ids[1]));

		$nav = $render('hb_convo_highlight_macros', 'nav', [
			'conversation' => $conversation, 'messages' => $view->getParam('messages'),
			'highlights' => $view->getParam('hbHighlights'), 'top' => true,
		]);
		self::assertStringContainsString('#convMessage-' . $ids[0], $nav);
		self::assertStringContainsString('/highlights/', $nav);
	}
}
