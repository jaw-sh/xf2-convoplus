<?php

namespace HappyBoard\ConvoPlus\Tests\Unit;

use HappyBoard\ConvoPlus\Repository\MessageReply;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

if (!class_exists(\XF\Mvc\Entity\Repository::class))
{
    class_alias(QuotedMessageIdsBaseRepository::class, \XF\Mvc\Entity\Repository::class);
}

final class QuotedMessageIdsTest extends TestCase
{
    public static function messages(): array
    {
        return [
            'a DM quote' => ['[QUOTE="Ann, convMessage: 12, member: 3"]hi[/QUOTE] yes', [12]],
            'several, once each' => ['[quote="A, convMessage: 5"]a[/quote][QUOTE="B, convMessage: 6"]b[/QUOTE][QUOTE="A, convMessage: 5"]c[/QUOTE]', [5, 6]],
            'a bracket in the name' => ['[QUOTE="a]b, convMessage: 7, member: 1"]x[/QUOTE]', [7]],
            'a post quote' => ['[QUOTE="Ann, post: 12, member: 3"]hi[/QUOTE]', []],
            'a post embed' => ['[EMBED content="post-12"]https://example.com/[/EMBED]', []],
            'plain text' => ['convMessage: 9 [QUOTE]convMessage: 9[/QUOTE] [QUOTE="Ann"]convMessage: 9[/QUOTE]', []],
        ];
    }

    #[DataProvider('messages')]
    public function testOnlyDirectMessageQuotesCount(string $message, array $expected): void
    {
        self::assertSame($expected, MessageReply::extractQuotedMessageIds($message));
    }
}

/** Stands in for XF's repository base class, which unit tests do not load. */
class QuotedMessageIdsBaseRepository
{
}
