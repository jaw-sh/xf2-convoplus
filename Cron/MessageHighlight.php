<?php

namespace HappyBoard\ConvoPlus\Cron;

use HappyBoard\ConvoPlus\Repository\MessageHighlight as HighlightRepository;

class MessageHighlight
{
	public static function run()
	{
		/** @var HighlightRepository $repo */
		$repo = \XF::repository('HappyBoard\ConvoPlus:MessageHighlight');
		if ($repo->isEnabled())
		{
			$repo->run(5);
		}
	}
}
