<?php

namespace HappyBoard\ConvoPlus\Tests\Support;

use HappyBoard\GuestPosts\Tests\Support\IntegrationTestCase;
use XF\Entity\ConversationMessage;
use XF\Http\Request;
use XF\InputFilterer;
use XF\Mvc\Controller;
use XF\Mvc\ParameterBag;
use XF\Mvc\Reply\AbstractReply;
use XF\Mvc\Reply\Exception as ReplyException;

/** A direct message between Ann and Bob, an outsider, and requests as any of them. */
abstract class DirectMessageTestCase extends IntegrationTestCase
{
	protected int $ann;
	protected int $bob;
	protected int $outsider;
	/** @var array{conversation_id: int, message_id: int} */
	protected array $dm;

	protected function setUp(): void
	{
		parent::setUp();
		$this->ann = $this->member('Ann');
		$this->bob = $this->member('Bob');
		$this->outsider = $this->member('Outsider');
		$this->dm = $this->fixture->conversation([$this->ann, $this->bob], ['conversation_open' => 1]);
		$this->visit($this->bob);
	}

	/** A registered member with that group's permissions. */
	protected function member(string $name): int
	{
		$id = $this->fixture->user($name);
		$combination = \XF::db()->fetchOne("SELECT permission_combination_id FROM xf_permission_combination
			WHERE user_id = 0 AND user_group_list = '2'");
		\XF::db()->update('xf_user', ['user_group_id' => 2, 'permission_combination_id' => $combination], 'user_id = ?', $id);

		return $id;
	}

	protected function visit(int $userId): void
	{
		\XF::em()->clearEntityCache();
		\XF::setVisitor($userId ? \XF::em()->find('XF:User', $userId) : \XF::repository('XF:User')->getGuestUser());
	}

	protected function message(int $id): ConversationMessage
	{
		\XF::em()->clearEntityCache();

		return \XF::em()->find('XF:ConversationMessage', $id);
	}

	protected function send(array $dm, int $userId, string $text, ?int $date = null): int
	{
		$message = \XF::em()->create('XF:ConversationMessage');
		$message->bulkSet([
			'conversation_id' => $dm['conversation_id'], 'user_id' => $userId,
			'username' => \XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $userId),
			'message' => $text, 'message_date' => $date ?? \XF::$time,
		]);
		$message->save();

		return $message->message_id;
	}

	protected function leave(array $dm, int $userId, string $state = 'deleted', array $values = []): void
	{
		\XF::em()->clearEntityCache();
		$recipient = \XF::em()->find('XF:ConversationRecipient', [$dm['conversation_id'], $userId]);
		$recipient->bulkSet($values + ['recipient_state' => $state]);
		$recipient->save();
		\XF::em()->clearEntityCache();
	}

	protected function controller(string $name, array $input = [], string $method = 'POST'): Controller
	{
		$class = \XF::extendClass('XF\\Pub\\Controller\\' . $name);

		return new $class(\XF::app(), new Request(new InputFilterer(), $input, [], [], [
			'REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '127.0.0.1',
			'HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php',
		]));
	}

	/** Runs an action and returns its reply, also when the action threw it. */
	protected function request(string $controller, string $action, array $params = [], array $input = [], string $method = 'POST'): AbstractReply
	{
		try
		{
			return $this->controller($controller, $input, $method)->{'action' . $action}(new ParameterBag($params));
		}
		catch (ReplyException $e)
		{
			return $e->getReply();
		}
	}
}
