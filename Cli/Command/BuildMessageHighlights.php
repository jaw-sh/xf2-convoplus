<?php

namespace HappyBoard\ConvoPlus\Cli\Command;

use HappyBoard\ConvoPlus\Repository\MessageHighlight;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class BuildMessageHighlights extends Command
{
	protected function configure()
	{
		$this->setName('xf-hb:build-convo-highlights')
			->setDescription('Choose highlights for all direct messages that have none yet. Can be stopped and rerun on a live site.')
			->addOption('reset', null, InputOption::VALUE_NONE, 'Start over, for example after changing the number of messages per page.');
	}

	protected function execute(InputInterface $input, OutputInterface $output)
	{
		$db = \XF::db();
		/** @var MessageHighlight $repo */
		$repo = \XF::repository('HappyBoard\ConvoPlus:MessageHighlight');
		if ($input->getOption('reset'))
		{
			$repo->reset();
		}

		do
		{
			$done = $repo->run(5);
			if (!$done)
			{
				usleep(200000); // also while the cron job has the lock
			}
			if ($output->isVerbose())
			{
				$output->writeln($db->fetchOne('SELECT COUNT(*) FROM xf_hb_convo_highlight_block WHERE is_due = 0') . ' blocks');
			}
		}
		while (!$done);

		$output->writeln($db->fetchOne('SELECT COUNT(*) FROM xf_hb_convo_highlight_block') . ' blocks, '
			. $db->fetchOne('SELECT COUNT(*) FROM xf_hb_convo_message_highlight') . ' highlights.');

		return 0;
	}
}
