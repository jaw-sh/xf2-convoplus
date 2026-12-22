<?php

namespace HappyBoard\ConvoPlus\Tests\Integration;

use HappyBoard\GuestPosts\Tests\Support\IntegrationTestCase;
use XF\Http\Request;
use XF\InputFilterer;
use XF\Mvc\Entity\AbstractCollection;
use XF\Mvc\Entity\Finder;
use XF\Mvc\ParameterBag;
use XF\Mvc\Reply\View;

/** Deep DM pages must hold exactly the messages that one ordered query returns. */
final class ConversationPagingTest extends IntegrationTestCase
{
    private const MESSAGES = 645;
    private const PER_PAGE = 20;

    private int $conversationId;
    private int $userId;
    /** @var int[] every message ID, in (message_date, message_id) order */
    private array $ordered;

    protected function setUp(): void
    {
        parent::setUp();

        $users = [$this->fixture->user('PagingA'), $this->fixture->user('PagingB')];
        $conversation = $this->fixture->conversation($users, [
            'conversation_open' => 1, 'reply_count' => self::MESSAGES - 1,
        ]);
        $this->userId = $users[0];
        $this->conversationId = $conversation['conversation_id'];

        // Runs of seven share a date, so ties cross page boundaries. The runs are inserted
        // out of date order, so ID order alone would give the wrong pages.
        $start = \XF::$time - 30 * 86400;
        $expected = [[\XF::$time - 40 * 86400, $conversation['message_id']]];
        for ($i = 1; $i < self::MESSAGES; $i++)
        {
            $run = intdiv($i, 7);
            $date = $start + ($run ^ 1);
            $expected[] = [$date, $this->fixture->insert('xf_conversation_message', [
                'conversation_id' => $this->conversationId, 'message_date' => $date,
                'user_id' => $users[$i % 2], 'username' => 'Paging', 'message' => 'm' . $i,
            ])];
        }
        sort($expected);
        $this->ordered = array_column($expected, 1);
        [$lastDate, $lastId] = end($expected);
        \XF::db()->update('xf_conversation_master', [
            'last_message_id' => $lastId, 'last_message_date' => $lastDate,
        ], 'conversation_id = ?', $this->conversationId);

        \XF::em()->clearEntityCache();
        \XF::setVisitor(\XF::em()->find('XF:User', $this->userId));
    }

    private function finder(): Finder
    {
        return \XF::repository('XF:ConversationMessage')->findMessagesForConversationView(
            \XF::em()->find('XF:ConversationMaster', $this->conversationId)
        );
    }

    /** @return string[] the queries that ran */
    private function logQueries(callable $callback): array
    {
        $db = \XF::db();
        $before = count($db->getQueryLog());
        $db->logQueries(true);
        try
        {
            $callback();
            return array_column(array_slice($db->getQueryLog(), $before), 'query');
        }
        finally
        {
            $db->logQueries(false);
        }
    }

    /** @return array{0: AbstractCollection, 1: string[]} the messages, and the queries that ran */
    private function fetchPage(Finder $finder, int $page): array
    {
        $queries = $this->logQueries(function () use ($finder, $page, &$messages): void
        {
            $messages = $finder->limitByPage($page, self::PER_PAGE)->fetch();
        });
        return [$messages, $queries];
    }

    public function testEveryPageMatchesTheOrderedList(): void
    {
        $lastPage = (int)ceil(self::MESSAGES / self::PER_PAGE);
        for ($page = 1; $page <= $lastPage; $page++)
        {
            \XF::em()->clearEntityCache();
            [$messages, $queries] = $this->fetchPage($this->finder(), $page);
            self::assertSame(
                array_slice($this->ordered, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
                $messages->keys(),
                "Page $page"
            );
            self::assertCount($page > 25 ? 2 : 1, $queries, "Page $page");
        }
    }

    public function testDeepPagesFindIdsWithoutJoinsAndStillLoadRelations(): void
    {
        [$messages, $queries] = $this->fetchPage($this->finder(), 30);
        self::assertStringNotContainsString('JOIN', $queries[0]);
        self::assertStringNotContainsString('LIMIT', $queries[1]);

        $lazy = $this->logQueries(function () use ($messages): void
        {
            foreach ($messages as $message)
            {
                self::assertNotNull($message->User->Profile);
                $message->Reactions[$this->userId];
            }
        });
        self::assertSame([], $lazy);
    }

    public function testFiltersAddedByOtherAddOnsApplyToDeepPages(): void
    {
        // The same call that USIPS/NCMEC makes after its parent returns the finder.
        $hidden = [$this->ordered[3], $this->ordered[600], $this->ordered[601]];
        $finder = $this->finder();
        $finder->whereSql($finder->columnSqlName('message_id') . ' NOT IN (' . implode(',', $hidden) . ')');

        [$messages] = $this->fetchPage($finder, 31);
        $visible = array_values(array_diff($this->ordered, $hidden));
        self::assertSame(array_slice($visible, 600, self::PER_PAGE), $messages->keys());
    }

    public function testAPageBeyondTheEndIsEmpty(): void
    {
        [$messages] = $this->fetchPage($this->finder(), 100);
        self::assertSame([], $messages->keys());
    }

    public function testExplicitFetchArgumentsKeepCoreBehaviour(): void
    {
        self::assertSame(array_slice($this->ordered, 610, 5), $this->finder()->fetch(5, 610)->keys());
        self::assertSame([], $this->finder()->fetch(5, 5000)->keys());
    }

    public function testTheControllerShowsTheLastPage(): void
    {
        $lastPage = (int)ceil(self::MESSAGES / self::PER_PAGE);
        $class = \XF::extendClass('XF\\Pub\\Controller\\ConversationController');
        $request = new Request(new InputFilterer(), ['page' => $lastPage], [], [], [
            'REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php',
        ]);
        $reply = (new $class(\XF::app(), $request))->actionView(new ParameterBag([
            'conversation_id' => $this->conversationId, 'page' => $lastPage,
        ]));

        self::assertInstanceOf(View::class, $reply);
        self::assertSame(
            array_slice($this->ordered, ($lastPage - 1) * self::PER_PAGE),
            $reply->getParam('messages')->keys()
        );
        self::assertSame(end($this->ordered), $reply->getParam('lastMessage')->message_id);
    }
}
