<?php

namespace HappyBoard\ConvoPlus\Tests\Integration;

use HappyBoard\ConvoPlus\Tests\Support\DirectMessageTestCase;
use XF\Entity\ConversationMessage;
use XF\Mvc\ParameterBag;
use XF\Mvc\Reply\AbstractReply;
use XF\Mvc\Reply\Error;
use XF\Mvc\Reply\Exception as ReplyException;

/**
 * A pruned conversation tells the people who took part that it is gone, with its number.
 * To anybody else its messages, attachments and number are the same as ones that never existed.
 */
final class PrunedConversationPrivacyTest extends DirectMessageTestCase
{
	private int $messageId;
	private int $attachmentId;
	private int $missingId;

	protected function setUp(): void
	{
		parent::setUp();
		$this->messageId = $this->send($this->dm, $this->ann, 'the text');
		$this->attachmentId = $this->fixture->attachment('conversation_message', $this->messageId)['attachment_id'];
		$this->missingId = 4000000000;
	}

	private function prune(): void
	{
		$this->fixture->pendingConversation($this->dm);
		\XF::em()->clearEntityCache();
	}

	/** Everything of a reply that reaches the browser, in a form that can be compared. */
	private static function answer(AbstractReply $reply): array
	{
		return [
			'class' => get_class($reply),
			'status' => $reply->getResponseCode(),
			'type' => $reply->getResponseType(),
			'errors' => $reply instanceof Error ? array_map('strval', (array) $reply->getErrors()) : null,
			'json' => $reply instanceof Error ? $reply->getJsonParams() : null,
			'content' => $reply->getContentKey(),
			'page' => $reply->getPageParams(),
		];
	}

	/** Every action on a single message, so that a new one is covered as well. */
	public static function messageActions(): array
	{
		$actions = [];
		foreach (get_class_methods(\XF::extendClass('XF\\Pub\\Controller\\ConversationController')) AS $method)
		{
			if (preg_match('/^actionMessages(\w*)$/', $method, $match))
			{
				$actions[$match[1] ?: 'open'] = ['Messages' . $match[1]];
			}
		}

		return $actions;
	}

	/** @dataProvider messageActions */
	public function testAPrunedMessageDoesNotExistForOutsidersAndGuests(string $action): void
	{
		$this->prune();
		foreach ([$this->outsider, 0] AS $userId)
		{
			foreach (['GET', 'POST'] AS $method)
			{
				$this->visit($userId);
				$missing = $this->request('ConversationController', $action, ['message_id' => $this->missingId], [], $method);
				$pruned = $this->request('ConversationController', $action, ['message_id' => $this->messageId], [], $method);
				self::assertContains($missing->getResponseCode(), [404, 405], "$action $method");
				self::assertSame(self::answer($missing), self::answer($pruned), "$action $method");
			}
		}
	}

	/** @dataProvider messageActions */
	public function testThoseWhoTookPartAreToldThatItIsGone(string $action): void
	{
		$this->prune();
		$this->visit($this->bob);
		$reply = $this->request('ConversationController', $action, ['message_id' => $this->messageId]);
		self::assertSame(410, $reply->getResponseCode());
		self::assertStringContainsString((string) $this->dm['conversation_id'], implode(' ', (array) $reply->getErrors()));
	}

	/** They know the conversation, and saw its number while they were in it. */
	public function testMembersWhoLeftOrWereKickedAreToldToo(): void
	{
		foreach ([['deleted', []], ['deleted_ignored', ['last_read_date' => 5]], ['deleted_ignored', ['hb_kicked_by' => $this->ann]]] AS [$state, $values])
		{
			$dm = $this->fixture->conversation([$this->ann, $this->bob]);
			$this->leave($dm, $this->bob, $state, $values);
			$this->fixture->pendingConversation($dm);
			$this->visit($this->bob);
			self::assertSame(410, $this->request('ConversationController', 'Messages', ['message_id' => $dm['message_id']])->getResponseCode());
		}
	}

	/** Core stores an invitation by somebody the member ignores, but never shows it. */
	public function testAMemberWhoNeverSawTheirInvitationIsAnOutsider(): void
	{
		\XF::db()->insert('xf_conversation_recipient', [
			'conversation_id' => $this->dm['conversation_id'], 'user_id' => $this->outsider,
			'recipient_state' => 'deleted_ignored', 'last_read_date' => 0,
		]);
		$this->prune();
		$this->visit($this->outsider);
		self::assertSame(404, $this->request('ConversationController', 'Messages', ['message_id' => $this->messageId])->getResponseCode());
	}

	public function testAnAttachmentOfAPrunedMessageDoesNotExistForOutsiders(): void
	{
		$this->prune();
		foreach ([$this->outsider, 0] AS $userId)
		{
			$this->visit($userId);
			self::assertSame(
				self::answer($this->request('AttachmentController', 'Index', ['attachment_id' => $this->missingId], [], 'GET')),
				self::answer($this->request('AttachmentController', 'Index', ['attachment_id' => $this->attachmentId], [], 'GET'))
			);
		}
		$this->visit($this->bob);
		self::assertSame(410, $this->request('AttachmentController', 'Index', ['attachment_id' => $this->attachmentId], [], 'GET')->getResponseCode());
	}

	public function testTheConversationsOwnAddressSaysNothingToOutsiders(): void
	{
		$this->prune();
		$this->visit($this->outsider);
		foreach (['View', 'Highlights', 'Unread', 'Latest', 'Reply', 'Invite', 'Leave'] AS $action)
		{
			self::assertSame(
				self::answer($this->request('ConversationController', $action, ['conversation_id' => $this->missingId], [], 'GET')),
				self::answer($this->request('ConversationController', $action, ['conversation_id' => $this->dm['conversation_id']], [], 'GET')),
				$action
			);
		}
	}

	/** Other code prints the reason that canView() and canEdit() give. */
	public function testTheEntitiesGiveOutsidersNoReason(): void
	{
		$this->prune();
		foreach ([$this->outsider, 0] AS $userId)
		{
			$this->visit($userId);
			$message = \XF::em()->find(ConversationMessage::class, $this->messageId);
			$attachment = \XF::em()->find('XF:Attachment', $this->attachmentId);
			foreach ([[$message, 'canView'], [$message, 'canEdit'], [$message->Conversation, 'canView'], [$attachment, 'canView']] AS $check)
			{
				$error = null;
				self::assertFalse($check[0]->{$check[1]}($error));
				self::assertStringNotContainsString((string) $this->dm['conversation_id'], (string) $error);
			}
		}
		$this->visit($this->bob);
		self::assertFalse(\XF::em()->find(ConversationMessage::class, $this->messageId)->canView($error));
		self::assertStringContainsString((string) $this->dm['conversation_id'], (string) $error);
	}

	/** @return array{status: int, errors: array} */
	private function api(string $controller, string $action, array $params, array $input = []): array
	{
		$class = \XF::extendClass('XF\\Api\\Controller\\' . $controller);
		$request = new \XF\Http\Request(new \XF\InputFilterer(), $input, [], [], [
			'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/api/', 'SCRIPT_NAME' => '/index.php',
		]);
		\XF::em()->clearEntityCache();
		try
		{
			$object = new $class(\XF::app(), $request);
			$reply = $action === 'preDispatch'
				? (function () use ($params) { $this->preDispatchController('PostNewKey', new ParameterBag($params)); return null; })->call($object)
				: $object->{'action' . $action}(new ParameterBag($params));
		}
		catch (ReplyException $e)
		{
			$reply = $e->getReply();
		}

		return ['status' => $reply ? $reply->getResponseCode() : 0, 'errors' => $reply instanceof Error ? array_map('strval', (array) $reply->getErrors()) : []];
	}

	public function testTheApiDoesNotTellOutsidersEither(): void
	{
		$this->prune();
		$key = \XF::em()->create('XF:ApiKey');
		$key->bulkSet(['allow_all_scopes' => true]);
		$before = [\XF::apiKey(), \XF::isApiBypassingPermissions()];
		\XF::setApiKey($key);
		\XF::setApiBypassPermissions(false);
		try
		{
			$calls = [
				['ConversationMessageController', 'Get', 'message_id', $this->messageId],
				['AttachmentController', 'Get', 'attachment_id', $this->attachmentId],
				['AttachmentController', 'GetData', 'attachment_id', $this->attachmentId],
				['ConversationController', 'Get', 'conversation_id', $this->dm['conversation_id']],
			];
			$contexts = [['message_id' => $this->messageId], ['conversation_id' => $this->dm['conversation_id']]];

			foreach ([$this->outsider, 0] AS $userId)
			{
				$this->visit($userId);
				foreach ($calls AS [$controller, $action, $name, $id])
				{
					$missing = $this->api($controller, $action, [$name => $this->missingId]);
					self::assertSame(404, $missing['status']);
					self::assertSame($missing, $this->api($controller, $action, [$name => $id]), "$controller $action");
				}
				foreach ($contexts AS $context)
				{
					self::assertSame(0, $this->api('AttachmentsController', 'preDispatch', [], ['type' => 'conversation_message', 'context' => $context])['status']);
				}
			}

			$this->visit($this->bob);
			foreach ($calls AS [$controller, $action, $name, $id])
			{
				self::assertSame(410, $this->api($controller, $action, [$name => $id])['status'], "$controller $action");
			}
			foreach ($contexts AS $context)
			{
				self::assertSame(410, $this->api('AttachmentsController', 'preDispatch', [], ['type' => 'conversation_message', 'context' => $context])['status']);
			}
		}
		finally
		{
			\XF::setApiKey($before[0]);
			\XF::setApiBypassPermissions($before[1]);
		}
	}
}
