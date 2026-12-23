<?php

namespace HappyBoard\ConvoPlus\Tests\Integration;

use HappyBoard\ConvoPlus\Cli\Command\BuildMessageReplies;
use HappyBoard\GuestPosts\Tests\Support\IntegrationTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use XF\Entity\ConversationMessage;
use XF\Http\Request;
use XF\InputFilterer;
use XF\Mvc\Controller;
use XF\Mvc\ParameterBag;
use XF\Mvc\Reply\Exception as ReplyException;
use XF\Mvc\Reply\View;

/** "View replies" on direct messages: indexing, privacy, and separation from posts. */
final class MessageRepliesTest extends IntegrationTestCase
{
    private int $ann;
    private int $bob;
    private array $dm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ann = $this->fixture->user('Ann');
        $this->bob = $this->fixture->user('Bob');
        $this->dm = $this->fixture->conversation([$this->ann, $this->bob], ['conversation_open' => 1]);
        $this->visit($this->bob);
    }

    private function visit(int $userId): void
    {
        \XF::em()->clearEntityCache();
        \XF::setVisitor(\XF::em()->find('XF:User', $userId));
    }

    private function message(int $id): ConversationMessage
    {
        \XF::em()->clearEntityCache();
        return \XF::em()->find('XF:ConversationMessage', $id);
    }

    /** Saves a message through the entity, as every write path in core does. */
    private function send(array $dm, string $text): int
    {
        $message = \XF::em()->create('XF:ConversationMessage');
        $message->bulkSet([
            'conversation_id' => $dm['conversation_id'], 'user_id' => $this->bob, 'username' => 'Bob',
            'message' => $text, 'message_date' => \XF::$time,
        ]);
        $message->save();
        return $message->message_id;
    }

    private static function quote(int $id, string $key = 'convMessage'): string
    {
        return '[QUOTE="Ann, ' . $key . ': ' . $id . ', member: 1"]quoted[/QUOTE]the answer';
    }

    private function rows(): array
    {
        return \XF::db()->fetchPairs('SELECT reply_message_id, message_id FROM xf_hb_convo_message_reply
            WHERE conversation_id = ? ORDER BY reply_message_id', $this->dm['conversation_id']);
    }

    private function controller(array $input = []): Controller
    {
        $class = \XF::extendClass('XF\\Pub\\Controller\\ConversationController');
        // POST skips core's redirect to the canonical URL.
        return new $class(\XF::app(), new Request(new InputFilterer(), $input, [], [], [
            'REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php',
        ]));
    }

    private function replies(int $messageId): View
    {
        return $this->controller()->actionMessagesReplies(new ParameterBag(['message_id' => $messageId]));
    }

    public function testAReplyIsListedOnTheMessageItQuotes(): void
    {
        $first = $this->dm['message_id'];
        $reply = $this->send($this->dm, self::quote($first));

        self::assertTrue($this->message($first)->hasHbReplies());
        self::assertFalse($this->message($reply)->hasHbReplies());
        self::assertSame([$reply], $this->replies($first)->getParam('replies')->keys());
        self::assertSame([], $this->replies($reply)->getParam('replies')->keys());
    }

    public function testEditingAQuoteUpdatesTheIndex(): void
    {
        $first = $this->dm['message_id'];
        $second = $this->send($this->dm, 'no quote');
        $reply = $this->send($this->dm, self::quote($first));

        $message = $this->message($reply);
        $message->message = self::quote($second);
        $message->save();
        self::assertSame([$reply => $second], $this->rows());

        $message->message = 'nothing quoted';
        $message->save();
        self::assertSame([], $this->rows());
        self::assertFalse($this->message($second)->hasHbReplies());
    }

    /** Otherwise two members editing messages at the same time deadlock, and one edit fails. */
    public function testAnEditDoesNotLockOutOtherMessages(): void
    {
        $first = $this->dm['message_id'];
        $class = get_class(\XF::db());
        $other = new $class(\XF::app()->config('db'), true);
        $other->query('SET SESSION innodb_lock_wait_timeout = 1');

        try
        {
            foreach (['no quote' => [], self::quote($first) => [$first]] AS $text => $quoted)
            {
                $id = $this->send($this->dm, $text);
                $message = $this->message($id);
                $message->message = $text . ', edited';
                $message->save();
                self::assertSame($quoted, array_values(array_intersect_key($this->rows(), [$id => true])));

                // Still in the transaction of the edit: the next message can be indexed.
                $other->beginTransaction();
                $other->insert('xf_hb_convo_message_reply', [
                    'message_id' => $first, 'reply_message_id' => $id + 1, 'conversation_id' => $this->dm['conversation_id'],
                ]);
                $other->rollback();
            }
        }
        finally
        {
            $other->rollbackAll();
            $other->closeConnection();
        }
    }

    public function testQuotingAnotherConversationRevealsNothing(): void
    {
        $other = $this->fixture->conversation([$this->bob], ['conversation_open' => 1]);
        $this->send($other, self::quote($this->dm['message_id']));

        self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_hb_convo_message_reply
            WHERE conversation_id IN (?, ?)', [$this->dm['conversation_id'], $other['conversation_id']]));
        self::assertFalse($this->message($this->dm['message_id'])->hasHbReplies());
    }

    public function testPostsAndDirectMessagesNeverMix(): void
    {
        $id = $this->dm['message_id'];
        $postReplies = \XF::db()->fetchAll('SELECT * FROM xf_hb_post_reply ORDER BY post_id, reply_post_id');

        // A DM that quotes a post with this message's ID, then one that quotes the message.
        $this->send($this->dm, self::quote($id, 'post'));
        self::assertSame([], $this->rows());
        $this->send($this->dm, self::quote($id));
        self::assertCount(1, $this->rows());

        self::assertSame($postReplies, \XF::db()->fetchAll('SELECT * FROM xf_hb_post_reply ORDER BY post_id, reply_post_id'));
        self::assertSame([], \XF::repository('HappyBoard\Misc:PostReply')->extractReferencedPostIds(self::quote($id)));
    }

    public function testOnlyParticipantsCanListReplies(): void
    {
        $this->send($this->dm, self::quote($this->dm['message_id']));
        $this->visit($this->fixture->user('Outsider'));

        try
        {
            $this->replies($this->dm['message_id']);
            self::fail('An outsider saw the replies.');
        }
        catch (ReplyException $e)
        {
            self::assertSame(403, $e->getReply()->getResponseCode());
        }
    }

    public function testAPageChecksItsMessagesTogetherAndShowsTheLink(): void
    {
        $first = $this->dm['message_id'];
        $reply = $this->send($this->dm, self::quote($first));
        \XF::em()->clearEntityCache();

        $view = $this->controller()->actionView(new ParameterBag(['conversation_id' => $this->dm['conversation_id']]));
        self::assertInstanceOf(View::class, $view);
        $messages = $view->getParam('messages');

        // Nothing left to look up: the answers survive the index being emptied.
        \XF::db()->delete('xf_hb_convo_message_reply', 'conversation_id = ?', $this->dm['conversation_id']);
        self::assertTrue($messages[$first]->hasHbReplies());
        self::assertFalse($messages[$reply]->hasHbReplies());

        $render = fn (int $id): string => \XF::app()->templater()->renderMacro('public:conversation_message_macros', 'message', [
            'message' => $messages[$id], 'conversation' => $view->getParam('conversation'),
        ]);
        self::assertStringContainsString("direct-messages/replies/{$first}/replies", $render($first));
        self::assertStringNotContainsString('actionBar-action--replies', $render($reply));
    }

    public function testTheListIsCappedAndRenders(): void
    {
        $first = $this->dm['message_id'];
        $class = \XF::extendClass('XF\\Pub\\Controller\\ConversationController');
        $ids = [];
        for ($i = 0; $i <= $class::HB_REPLIES_LIMIT; $i++)
        {
            $ids[] = $this->fixture->insert('xf_conversation_message', [
                'conversation_id' => $this->dm['conversation_id'], 'message_date' => \XF::$time + $i,
                'user_id' => $this->bob, 'username' => 'Bob', 'message' => self::quote($first),
            ]);
        }
        $this->build();

        $view = $this->replies($first);
        self::assertSame(array_slice($ids, 0, $class::HB_REPLIES_LIMIT), $view->getParam('replies')->keys());
        self::assertTrue($view->getParam('hasMore'));

        $html = \XF::app()->templater()->renderTemplate('public:' . $view->getTemplateName(), $view->getParams());
        self::assertStringContainsString("direct-messages/replies/{$ids[0]}/", $html);
        self::assertStringContainsString('the answer', $html);
        self::assertStringNotContainsString('hb_convo_', $html, 'Every phrase exists.');
    }

    private function build(): string
    {
        $tester = new CommandTester(new BuildMessageReplies());
        self::assertSame(0, $tester->execute(['--batch-size' => 7]));
        return $tester->getDisplay();
    }

    public function testBuildingTheIndexMatchesLiveIndexingAndCanRunAgain(): void
    {
        $second = $this->send($this->dm, self::quote($this->dm['message_id']));
        $this->send($this->dm, self::quote($this->dm['message_id']) . self::quote($second));
        $live = \XF::db()->fetchAll('SELECT * FROM xf_hb_convo_message_reply ORDER BY message_id, reply_message_id');
        self::assertGreaterThanOrEqual(3, count($live));

        \XF::db()->query('DELETE FROM xf_hb_convo_message_reply');
        $this->build();
        $this->build();
        self::assertSame($live, \XF::db()->fetchAll('SELECT * FROM xf_hb_convo_message_reply ORDER BY message_id, reply_message_id'));
    }

    public function testDeletingRemovesTheIndex(): void
    {
        $first = $this->dm['message_id'];
        $second = $this->send($this->dm, self::quote($first));
        $third = $this->send($this->dm, self::quote($first));

        $this->message($second)->delete();
        self::assertSame([$third => $first], $this->rows());

        \XF::em()->clearEntityCache();
        \XF::em()->find('XF:ConversationMaster', $this->dm['conversation_id'])->delete();
        self::assertSame([], $this->rows());
    }
}
