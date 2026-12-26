<?php

namespace HappyBoard\ConvoPlus\Job;

use HappyBoard\ConvoPlus\Repository\MessageHighlight;
use XF\Job\AbstractJob;

/** The first choice of highlights after the upgrade. Its progress is in the tables, not in here. */
class BuildMessageHighlights extends AbstractJob
{
	protected $defaultData = [];

	public function run($maxRunTime)
	{
		/** @var MessageHighlight $repo */
		$repo = $this->app->repository('HappyBoard\ConvoPlus:MessageHighlight');
		if (!$repo->isEnabled() || $repo->run($maxRunTime ? min($maxRunTime, 2) : 2))
		{
			return $this->complete();
		}

		$result = $this->resume();
		$result->continueDate = \XF::$time + 5;

		return $result;
	}

	public function getStatusMessage()
	{
		return '';
	}

	public function canCancel()
	{
		return false;
	}

	public function canTriggerByChoice()
	{
		return false;
	}
}
