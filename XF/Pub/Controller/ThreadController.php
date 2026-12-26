<?php

namespace HappyBoard\ConvoPlus\XF\Pub\Controller;

use HappyBoard\ConvoPlus\ControllerPlugin\CrossQuotePlugin;

class ThreadController extends XFCP_ThreadController
{
	public function actionMultiQuote()
	{
		$plugin = $this->plugin(CrossQuotePlugin::class);

		return $plugin->isRequested() ? $plugin->actionMultiQuote(null) : parent::actionMultiQuote();
	}
}
