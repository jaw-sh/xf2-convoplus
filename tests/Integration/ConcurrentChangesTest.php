<?php

namespace HappyBoard\ConvoPlus\Tests\Integration;

use HappyBoard\Misc\Tests\Support\ConcurrentRequestsTestCase;
use HappyBoard\Misc\Tests\Support\HookedStatement;
use XF\Entity\User;

/**
 * Leaving and pruning direct messages while other requests change the members. Needs MariaDB 11.6
 * or later, HappyBoard/Misc 2.41.0 and, for a disposable database, HB_MISC_INTEGRATION=1 and
 * HB_MISC_TEST_DB=<its name>.
 */
final class ConcurrentChangesTest extends ConcurrentRequestsTestCase
{
	private const ALERT = 'UPDATE xf_user SET alerts_unread = alerts_unread + 1 WHERE user_id = ?';

	private User $ann;
	private User $bob;
	private int $id;
	private $config = null;

	protected function setUp(): void
	{
		parent::setUp();
		$this->ann = $this->user('Ann');
		$this->bob = $this->user('Bob');
		$this->id = $this->conversation($this->ann, [$this->bob])->conversation_id;
		\XF::em()->clearEntityCache();
		self::assertSame(1, $this->unread($this->bob));
	}

	protected function tearDown(): void
	{
		parent::tearDown();
		if ($this->config !== null)
		{
			\XF::app()->registry()->set('hbConvoPruneConfig', $this->config);
			$this->db->delete('xf_hb_convo_prune', 'conversation_id = ?', $this->id);
		}
	}

	private function unread(User $user): int
	{
		return (int) $this->db->fetchOne('SELECT conversations_unread FROM xf_user WHERE user_id = ?', $user->user_id);
	}

	private function leave(User $user, string $state = 'deleted'): void
	{
		$recipient = \XF::em()->find('XF:ConversationRecipient', [$this->id, $user->user_id]);
		$recipient->recipient_state = $state;
		$recipient->save();
		self::assertFalse($this->db->inTransaction());
	}

	private function exists(string $table = 'xf_conversation_master'): bool
	{
		return (bool) $this->db->fetchOne("SELECT 1 FROM $table WHERE conversation_id = ? LIMIT 1", $this->id);
	}

	public function testLeavingWhileAnAlertArrives(): void
	{
		$this->otherRequestBefore('/^UPDATE\s+`xf_user`/', self::ALERT, [$this->bob->user_id]);
		$this->leave($this->bob);
		self::assertSame('waited', $this->otherRequest);
		self::assertSame(0, $this->unread($this->bob));
		self::assertTrue($this->exists());
	}

	public function testComingBackWhileAnAlertArrives(): void
	{
		$this->leave($this->bob);
		\XF::em()->clearEntityCache();
		$this->db->update('xf_conversation_recipient', ['last_read_date' => 0], 'conversation_id = ? AND user_id = ?', [$this->id, $this->bob->user_id]);
		$this->otherRequestBefore('/^UPDATE\s+`xf_user`/', self::ALERT, [$this->bob->user_id]);
		$this->leave($this->bob, 'active');
		self::assertSame('waited', $this->otherRequest);
		self::assertSame(1, $this->unread($this->bob));
	}

	/** Bob had read it in another tab before he left: his other unread messages still count. */
	public function testLeavingCountsFromTheRowsAsTheyAre(): void
	{
		$recipient = \XF::em()->find('XF:ConversationRecipient', [$this->id, $this->bob->user_id]);
		self::assertSame(1, $recipient->ConversationUser->User->conversations_unread);
		$this->other->query('UPDATE xf_conversation_user SET is_unread = 0 WHERE conversation_id = ? AND owner_user_id = ?', [$this->id, $this->bob->user_id]);
		$this->other->query('UPDATE xf_user SET conversations_unread = 3 WHERE user_id = ?', $this->bob->user_id);
		$this->leave($this->bob);
		self::assertSame(3, $this->unread($this->bob));
	}

	public function testTheLastOneToLeaveDeletesIt(): void
	{
		$this->leave($this->bob);
		\XF::em()->clearEntityCache();
		$this->leave($this->ann);
		self::assertFalse($this->exists());
		self::assertFalse($this->exists('xf_conversation_message'));
	}

	private function pend(): void
	{
		$this->config = \XF::app()->registry()->get('hbConvoPruneConfig') ?? [];
		\XF::app()->registry()->set('hbConvoPruneConfig', ['mode' => 'live']);
		$old = \XF::$time - 400 * 86400;
		$pruned = \XF::$time - 100 * 86400;
		$this->db->update('xf_conversation_master', ['start_date' => $old, 'last_message_date' => $old, 'hb_pruned_date' => $pruned], 'conversation_id = ?', $this->id);
		$this->db->insert('xf_hb_convo_prune', ['conversation_id' => $this->id, 'pruned_date' => $pruned, 'purge_after' => $pruned + 1, 'state' => 'pending']);
		\XF::em()->clearEntityCache();
	}

	/** The members' counters are written last, long after the purge began to read. */
	public function testAPurgeSurvivesAnAlertForAMember(): void
	{
		$this->pend();
		$this->otherRequestBefore('/^DELETE\s+FROM `xf_draft`/', self::ALERT, [$this->bob->user_id]);
		$result = \XF::service('HappyBoard\ConvoPlus:Prune\Purger')->purge($this->id);
		self::assertSame('purged', $result['status']);
		self::assertSame('committed', $this->otherRequest, 'A purge must not hold up the members.');
		self::assertFalse($this->exists());
		self::assertSame(0, $this->unread($this->bob));
		self::assertSame(1, (int) $this->db->fetchOne('SELECT alerts_unread FROM xf_user WHERE user_id = ?', $this->bob->user_id));
	}

	public function testARestoreSurvivesAnAlertForAMember(): void
	{
		$this->pend();
		$this->db->update('xf_user', ['conversations_unread' => 0], 'user_id = ?', $this->bob->user_id);
		$this->otherRequestBefore('/^UPDATE\s+`xf_hb_convo_prune`/', self::ALERT, [$this->bob->user_id]);
		self::assertTrue(\XF::repository('HappyBoard\ConvoPlus:Prune')->restore($this->id));
		self::assertSame('committed', $this->otherRequest);
		self::assertSame(1, $this->unread($this->bob));
	}

	public function testTheRecountIsRunAgainAfterADeadlock(): void
	{
		$this->db->update('xf_user', ['conversations_unread' => 9], 'user_id IN (' . $this->db->quote([$this->ann->user_id, $this->bob->user_id]) . ')');
		$bob = \XF::em()->find('XF:User', $this->bob->user_id);
		$left = 2;
		HookedStatement::$before = function (string $query) use (&$left): void
		{
			if ($left && str_contains($query, 'FROM xf_user FORCE INDEX'))
			{
				$left--;
				$this->db->rawQuery('ROLLBACK');
				throw $left ? new \XF\Db\DeadlockException('Deadlock found', 1213) : new \XF\Db\Exception('Commands out of sync', 2014);
			}
		};
		\XF::repository('HappyBoard\ConvoPlus:Prune')->rebuildUnread([$this->bob->user_id, $this->ann->user_id]);
		self::assertSame(0, $left);
		self::assertSame([0, 1], [$this->unread($this->ann), $this->unread($this->bob)]);
		self::assertSame(1, $bob->conversations_unread);
	}
}
