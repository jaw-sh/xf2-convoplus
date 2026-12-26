<?php

namespace HappyBoard\ConvoPlus\Repository;

use XF\Entity\ConversationMaster;
use XF\Entity\ConversationMessage;
use XF\Mvc\Entity\AbstractCollection;
use XF\Mvc\Entity\Finder;
use XF\Mvc\Entity\Repository;
use XF\Repository\ConversationMessageRepository;

/**
 * Highlights of direct messages: HappyBoard/ReactPlus's automatic thread highlights
 * for conversations, chosen in the same way. Of every five pages, the five messages
 * with the highest reaction score, and none without a positive one.
 *
 * Messages have no position, so xf_hb_convo_highlight_block remembers where each block
 * of five pages begins and ends. A changed score marks its block, and only that block
 * is chosen again: at most a hundred messages, however long the conversation is. New
 * messages are added to the last block and to new ones after it.
 *
 * run() does both in small steps, for the cron job, the job after the upgrade and the
 * command. What is left to do is in the tables, so it can stop anywhere and go on later.
 *
 * What is chosen is the same for everybody. Whatever shows a highlight goes through
 * the conversation view's finder, so it never leads to a message hidden there.
 */
class MessageHighlight extends Repository
{
	/** Pages per block, and highlights per full block, as in ReactPlus's ThreadHighlight. */
	protected const GROUP = 5;

	/** Messages added to a conversation's blocks in one step. */
	protected const EXTEND_LIMIT = 5000;

	/** Seconds until a message is counted: an older one may still be waiting for its commit. */
	protected const SETTLE = 10;

	/** Neighbours looked at in one go; more only if a member cannot see any of them. */
	protected const NEIGHBOURS = 25;

	/** ReactPlus has the look, the phrases and the reactions' scores. */
	public function isEnabled(): bool
	{
		return \XF::isAddOnActive('HappyBoard/ReactPlus');
	}

	/**
	 * Has the message's block chosen again. Waits for the end of the request: by then the
	 * score is committed, and the reaction's transaction locks nothing here.
	 */
	public function flagMessage(ConversationMessage $message): void
	{
		$place = [$message->conversation_id, $message->message_date, $message->message_id];
		\XF::runOnce('hbConvoHighlight' . $message->message_id, fn () => $this->flagBlock(...$place));
	}

	protected function flagBlock(int $conversationId, int $date, int $messageId): void
	{
		$db = $this->db();
		$block = $db->fetchRow('SELECT * FROM xf_hb_convo_highlight_block
			WHERE conversation_id = ? AND first_date <= ? AND (first_date < ? OR first_message_id <= ?)
			ORDER BY first_date DESC, first_message_id DESC
			LIMIT 1', [$conversationId, $date, $date, $messageId]);
		if ($block && !$block['is_due'])
		{
			$this->updateBlock($block, ['is_due' => 1]);
		}
	}

	/** The block keeps its place with one message less, so nothing after it moves. */
	public function removeMessage(ConversationMessage $message): void
	{
		$this->db()->delete('xf_hb_convo_message_highlight', 'message_id = ?', $message->message_id);
		$this->flagMessage($message);
	}

	public function removeConversation(int $conversationId): void
	{
		$this->db()->delete('xf_hb_convo_message_highlight', 'conversation_id = ?', $conversationId);
		$this->db()->delete('xf_hb_convo_highlight_block', 'conversation_id = ?', $conversationId);
	}

	/**
	 * Works until the time is up.
	 *
	 * @return bool whether everything is done
	 */
	public function run(float $maxSeconds): bool
	{
		$db = $this->db();
		if (!$db->fetchOne("SELECT GET_LOCK('hbConvoHighlights', 0)"))
		{
			return false;
		}
		$end = microtime(true) + $maxSeconds;
		try
		{
			// Changed blocks first, so that a long first fill does not hold up what is current.
			if (!$this->rebuildDue($end))
			{
				return false;
			}
			foreach ($this->getGrownConversationIds() AS $id)
			{
				do
				{
					$added = $this->extend($id);
					if (!$this->rebuildDue($end))
					{
						return false;
					}
				}
				while ($added === self::EXTEND_LIMIT);
			}

			return true;
		}
		finally
		{
			$db->fetchOne("SELECT RELEASE_LOCK('hbConvoHighlights')");
		}
	}

	/** Conversations with messages after their last block, the most recent first. @return int[] */
	protected function getGrownConversationIds(): array
	{
		return array_map('intval', $this->db()->fetchAllColumn('SELECT c.conversation_id
			FROM xf_conversation_master AS c
			WHERE c.hb_pruned_date = 0
				AND LEAST(c.last_message_date, ?) > COALESCE((
					SELECT b.last_date FROM xf_hb_convo_highlight_block AS b
					WHERE b.conversation_id = c.conversation_id
					ORDER BY b.first_date DESC, b.first_message_id DESC
					LIMIT 1
				), 0)
			ORDER BY c.last_message_date DESC', \XF::$time - self::SETTLE));
	}

	/** Fills the last block and appends new ones, all due. Reads the date index only. @return int messages added */
	protected function extend(int $conversationId): int
	{
		$db = $this->db();
		$size = self::GROUP * max(1, (int) \XF::options()->messagesPerPage);
		$last = $db->fetchRow('SELECT * FROM xf_hb_convo_highlight_block WHERE conversation_id = ?
			ORDER BY first_date DESC, first_message_id DESC LIMIT 1', $conversationId);
		$after = $last ? [$last['last_date'], $last['last_message_id']] : [0, 0];

		$messages = $db->fetchAll($db->limit('SELECT message_date, message_id FROM xf_conversation_message
			WHERE conversation_id = ?
				AND message_date >= ? AND (message_date > ? OR message_id > ?)
				AND message_date <= ?
			ORDER BY message_date, message_id', self::EXTEND_LIMIT),
			[$conversationId, $after[0], $after[0], $after[1], \XF::$time - self::SETTLE]);
		$added = count($messages);

		$room = $last ? $size - $last['message_count'] : 0;
		if ($room > 0 && $messages)
		{
			$fill = array_splice($messages, 0, $room);
			$end = end($fill);
			$this->updateBlock($last, [
				'last_date' => $end['message_date'], 'last_message_id' => $end['message_id'],
				'message_count' => $last['message_count'] + count($fill), 'is_due' => 1,
			]);
		}

		$blocks = [];
		foreach (array_chunk($messages, $size) AS $chunk)
		{
			$end = end($chunk);
			$blocks[] = [
				'conversation_id' => $conversationId,
				'first_date' => $chunk[0]['message_date'], 'first_message_id' => $chunk[0]['message_id'],
				'last_date' => $end['message_date'], 'last_message_id' => $end['message_id'],
				'message_count' => count($chunk), 'is_due' => 1,
			];
		}
		if ($blocks)
		{
			$db->insertBulk('xf_hb_convo_highlight_block', $blocks);
		}

		return $added;
	}

	/** @return bool whether no block is left */
	protected function rebuildDue(float $end): bool
	{
		while ($blocks = $this->db()->fetchAll('SELECT * FROM xf_hb_convo_highlight_block WHERE is_due = 1 LIMIT 100'))
		{
			foreach ($blocks AS $block)
			{
				if (microtime(true) >= $end)
				{
					return false;
				}
				// Before reading any score: one that changes from here on marks the block again.
				$this->updateBlock($block, ['is_due' => 0]);
				try
				{
					$this->rebuildBlock($block);
				}
				catch (\Throwable $e)
				{
					// One bad block must not stop the others; its next reaction tries again.
					\XF::logException($e, false, 'Direct message highlights: ');
				}
			}
		}

		return true;
	}

	/** By full primary key, which locks this row only. */
	protected function updateBlock(array $block, array $values): void
	{
		$this->db()->update('xf_hb_convo_highlight_block', $values,
			'conversation_id = ? AND first_date = ? AND first_message_id = ?',
			[$block['conversation_id'], $block['first_date'], $block['first_message_id']]);
	}

	protected function rebuildBlock(array $block): void
	{
		$db = $this->db();
		$range = 'conversation_id = ? AND message_date BETWEEN ? AND ?
			AND (message_date > ? OR message_id >= ?) AND (message_date < ? OR message_id <= ?)';
		$params = [
			$block['conversation_id'], $block['first_date'], $block['last_date'],
			$block['first_date'], $block['first_message_id'], $block['last_date'], $block['last_message_id'],
		];

		$messages = $db->fetchAll("SELECT message_id, message_date, reaction_score FROM xf_conversation_message WHERE $range", $params);
		if (!$messages)
		{
			// All deleted since, perhaps with the conversation.
			$db->delete('xf_hb_convo_highlight_block', 'conversation_id = ? AND first_date = ? AND first_message_id = ?',
				[$block['conversation_id'], $block['first_date'], $block['first_message_id']]);
		}

		$rows = [];
		foreach (self::choose($messages, self::GROUP * max(1, (int) \XF::options()->messagesPerPage)) AS $message)
		{
			$rows[$message['message_id']] = [
				'message_id' => $message['message_id'],
				'conversation_id' => $block['conversation_id'],
				'message_date' => $message['message_date'],
			];
		}

		// Writes only the differences.
		foreach ($db->fetchAllColumn("SELECT message_id FROM xf_hb_convo_message_highlight WHERE $range", $params) AS $id)
		{
			if (!isset($rows[$id]))
			{
				$db->delete('xf_hb_convo_message_highlight', 'message_id = ?', $id);
			}
			unset($rows[$id]);
		}
		if ($rows)
		{
			$db->insertBulk('xf_hb_convo_message_highlight', array_values($rows), false, 'message_date = VALUES(message_date)');
		}
	}

	/**
	 * The highlights of one block. A block that is not full gets its share, rounded up.
	 *
	 * @param array<array{message_id: int, reaction_score: int}> $group
	 */
	public static function choose(array $group, int $groupSize): array
	{
		$liked = array_filter($group, fn (array $message): bool => $message['reaction_score'] > 0);
		usort($liked, fn (array $a, array $b): int => [$b['reaction_score'], $a['message_id']] <=> [$a['reaction_score'], $b['message_id']]);

		return array_slice($liked, 0, (int) ceil(self::GROUP * count($group) / $groupSize));
	}

	/** Forgets every choice, for a changed number of messages per page. run() then starts over. */
	public function reset(): void
	{
		$this->db()->emptyTable('xf_hb_convo_highlight_block');
		$this->db()->emptyTable('xf_hb_convo_message_highlight');
	}

	/** Highlights that the visitor sees in the conversation, oldest first. */
	public function findHighlights(ConversationMaster $conversation): Finder
	{
		// The same order as the conversation's, but read from the index of the highlights.
		return $this->findMessages($conversation)
			->with('HbHighlight', true)
			->where('HbHighlight.conversation_id', $conversation->conversation_id)
			->resetOrder()
			->order(['HbHighlight.message_date', 'HbHighlight.message_id']);
	}

	/** The conversation view's own finder, which other add-ons (USIPS/NCMEC) hide messages from. */
	protected function findMessages(ConversationMaster $conversation): Finder
	{
		return $this->repository(ConversationMessageRepository::class)->findMessagesForConversationView($conversation);
	}

	/**
	 * Works out where the arrows of a page lead: past messages of people the visitor
	 * ignores, as in threads.
	 *
	 * Costs one query where the conversation has no highlights outside the page, and
	 * two otherwise. Which messages of the page are highlights came with the page.
	 *
	 * @param AbstractCollection<ConversationMessage> $messages a page, oldest first
	 * @return array{before: ?int, after: ?int, first: ?int, last: ?int}
	 *         message IDs: the nearest on either side of the page, and the first and last on it
	 */
	public function prepareNavigation(ConversationMaster $conversation, AbstractCollection $messages): array
	{
		$ignored = \XF::visitor()->Profile ? array_keys(\XF::visitor()->Profile->ignored ?: []) : [];
		$first = $messages->first();
		$last = $messages->last();

		$onPage = [];
		foreach ($messages AS $id => $message)
		{
			if ($message->HbHighlight && !in_array($message->user_id, $ignored))
			{
				$onPage[] = $id;
			}
		}
		$outside = $this->getNeighbours($conversation, $first, $last, $ignored);

		$previous = $outside['before'];
		foreach ($messages AS $id => $message)
		{
			$message->setHbPreviousHighlight($previous);
			$previous = in_array($id, $onPage) ? $id : $previous;
		}
		$next = $outside['after'];
		foreach ($messages->reverse(true) AS $id => $message)
		{
			$message->setHbNextHighlight($next);
			$next = in_array($id, $onPage) ? $id : $next;
		}

		return $outside + ['first' => $onPage[0] ?? null, 'last' => $onPage ? end($onPage) : null];
	}

	/** @return array{before: ?int, after: ?int} */
	protected function getNeighbours(ConversationMaster $conversation, ConversationMessage $first, ConversationMessage $last, array $ignored): array
	{
		$found = ['before' => null, 'after' => null];
		$open = [
			'before' => [$first->message_date, $first->message_id],
			'after' => [$last->message_date, $last->message_id],
		];

		while ($open)
		{
			$queries = [];
			foreach ($open AS $side => [$date, $id])
			{
				[$sign, $order] = $side === 'before' ? ['<', 'DESC'] : ['>', 'ASC'];
				$queries[] = "(SELECT '$side' AS side, message_id, message_date FROM xf_hb_convo_message_highlight
					WHERE conversation_id = " . (int) $conversation->conversation_id . '
						AND message_date ' . $sign . '= ' . (int) $date . '
						AND (message_date ' . $sign . ' ' . (int) $date . ' OR message_id ' . $sign . ' ' . (int) $id . ")
					ORDER BY message_date $order, message_id $order LIMIT " . self::NEIGHBOURS . ')';
			}
			$candidates = ['before' => [], 'after' => []];
			foreach ($this->db()->fetchAll(implode(' UNION ALL ', $queries)) AS $row)
			{
				$candidates[$row['side']][] = [(int) $row['message_date'], (int) $row['message_id']];
			}

			$ids = array_column(array_merge($candidates['before'], $candidates['after']), 1);
			if (!$ids)
			{
				break;
			}
			$finder = $this->findMessages($conversation)->where('message_id', $ids);
			if ($ignored)
			{
				$finder->where('user_id', '<>', $ignored);
			}
			$visible = array_flip(array_column($finder->fetchColumns('message_id'), 'message_id'));

			foreach (array_keys($open) AS $side)
			{
				sort($candidates[$side]);
				$nearest = $side === 'before' ? array_reverse($candidates[$side]) : $candidates[$side];
				foreach ($nearest AS $place)
				{
					if (isset($visible[$place[1]]))
					{
						$found[$side] = $place[1];
						break;
					}
				}
				if ($found[$side] || count($nearest) < self::NEIGHBOURS)
				{
					unset($open[$side]);
				}
				else
				{
					$open[$side] = end($nearest);
				}
			}
		}

		return $found;
	}
}
