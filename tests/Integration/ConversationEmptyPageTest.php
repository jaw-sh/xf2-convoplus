<?php

namespace HappyBoard\ConvoPlus\Tests\Integration;

use HappyBoard\GuestPosts\Tests\Support\IntegrationTestCase;
use XF\Entity\ConversationMaster;
use XF\Http\Request;
use XF\InputFilterer;
use XF\Mvc\ParameterBag;
use XF\Mvc\Reply\AbstractReply;
use XF\Mvc\Reply\Exception as ReplyException;
use XF\Mvc\Reply\Redirect;
use XF\Mvc\Reply\View;
use XF\Repository\ConversationMessageRepository;

/** A DM page without messages leads to the last page that has some; core reads the date of a missing message. */
final class ConversationEmptyPageTest extends IntegrationTestCase
{
    private int $conversationId;
    /** @var int[] */
    private array $messageIds;

    protected function setUp(): void
    {
        parent::setUp();
        \XF::options()->messagesPerPage = 20;
    }

    protected function tearDown(): void
    {
        $this->setHidden(null);
        parent::tearDown();
    }

    private function conversation(int $messages, ?int $replyCount = null): void
    {
        $users = [$this->fixture->user('EmptyA'), $this->fixture->user('EmptyB')];
        $conversation = $this->fixture->conversation($users, ['reply_count' => $replyCount ?? $messages - 1]);
        $this->conversationId = $conversation['conversation_id'];
        $this->messageIds = [$conversation['message_id']];
        for ($i = 1; $i < $messages; $i++)
        {
            $this->messageIds[] = $this->fixture->insert('xf_conversation_message', [
                'conversation_id' => $this->conversationId, 'message_date' => \XF::$time - 86400 + $i,
                'user_id' => $users[$i % 2], 'username' => 'Empty', 'message' => 'm' . $i,
            ]);
        }
        \XF::em()->clearEntityCache();
        \XF::setVisitor(\XF::em()->find('XF:User', $users[0]));
    }

    /** Hides messages as USIPS/NCMEC does: by a condition on the finder of the repository. */
    private function setHidden(?array $hidden): void
    {
        $repositories = new \ReflectionProperty(\XF\Mvc\Entity\Manager::class, 'repositories');
        $cache = $repositories->getValue(\XF::em());
        foreach (array_keys($cache) as $key)
        {
            if ($cache[$key] instanceof ConversationMessageRepository)
            {
                unset($cache[$key]);
            }
        }
        $repositories->setValue(\XF::em(), $cache);
        if ($hidden === null)
        {
            return;
        }

        $real = \XF::repository(ConversationMessageRepository::class);
        $stub = new class (\XF::em(), ConversationMessageRepository::class) extends ConversationMessageRepository
        {
            public ConversationMessageRepository $real;
            public array $hidden;

            public function findMessagesForConversationView(ConversationMaster $conversation)
            {
                $finder = $this->real->findMessagesForConversationView($conversation);
                $finder->whereSql($finder->columnSqlName('message_id') . ' NOT IN (' . implode(',', $this->hidden) . ')');
                return $finder;
            }
        };
        $stub->real = $real;
        $stub->hidden = $hidden;
        $cache = $repositories->getValue(\XF::em());
        foreach ($cache as $key => $repository)
        {
            if ($repository === $real)
            {
                $cache[$key] = $stub;
            }
        }
        $repositories->setValue(\XF::em(), $cache);
        self::assertSame($stub, \XF::repository(ConversationMessageRepository::class));
    }

    /** The page number comes from the route, as in direct-messages/<id>/page-N. */
    private function page(int $page, string $method = 'GET'): AbstractReply
    {
        $conversation = \XF::em()->find('XF:ConversationMaster', $this->conversationId);
        $url = \XF::app()->router('public')->buildLink('direct-messages', $conversation, ['page' => $page]);
        $class = \XF::extendClass('XF\\Pub\\Controller\\ConversationController');
        $request = new Request(new InputFilterer(), [], [], [], [
            'REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost', 'REQUEST_URI' => $url, 'SCRIPT_NAME' => '/index.php',
        ]);
        try
        {
            return (new $class(\XF::app(), $request))->actionView(new ParameterBag([
                'conversation_id' => $this->conversationId, 'page' => $page,
            ]));
        }
        catch (ReplyException $e)
        {
            return $e->getReply();
        }
    }

    private function assertLeadsToPage(int $page, AbstractReply $reply): void
    {
        self::assertInstanceOf(Redirect::class, $reply);
        self::assertSame($page, preg_match('#/page-(\d+)#', $reply->getUrl(), $match) ? (int)$match[1] : 1, $reply->getUrl());
        self::assertInstanceOf(View::class, $this->page($page, 'POST'));
    }

    public function testPageThatOnlyAStaleReplyCountPromises(): void
    {
        $this->conversation(5, 44);
        $this->assertLeadsToPage(1, $this->page(3));
        self::assertSame(4, (int)\XF::db()->fetchOne(
            'SELECT reply_count FROM xf_conversation_master WHERE conversation_id = ?', $this->conversationId
        ));
    }

    public function testPagePastTheEnd(): void
    {
        $this->conversation(25);
        foreach (['GET', 'HEAD'] as $method)
        {
            $this->assertLeadsToPage(2, $this->page(99, $method));
            $this->assertLeadsToPage(2, $this->page(PHP_INT_MAX, $method));
        }
    }

    public function testLastPageWithOnlyHiddenMessages(): void
    {
        $this->conversation(41);
        $this->setHidden([$this->messageIds[40]]);
        $this->assertLeadsToPage(2, $this->page(3));
    }

    public function testConversationWithOnlyHiddenMessagesIsNotFound(): void
    {
        $this->conversation(2);
        $this->setHidden($this->messageIds);
        self::assertSame(404, $this->page(1)->getResponseCode());
    }

    public function testPagesWithMessagesAreShown(): void
    {
        $this->conversation(25);
        self::assertSame(array_slice($this->messageIds, 20), $this->page(2, 'POST')->getParam('messages')->keys());
    }
}
