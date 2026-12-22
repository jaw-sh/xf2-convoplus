<?php

namespace HappyBoard\ConvoPlus\Cli\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class BuildMessageReplies extends Command
{
    protected function configure()
    {
        $this->setName('xf-hb:build-convo-replies')
            ->setDescription('Index which existing direct messages quote which, for "View replies". Safe to rerun.')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Messages per batch', 1000);
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        $db = \XF::db();
        /** @var \HappyBoard\ConvoPlus\Repository\MessageReply $replyRepo */
        $replyRepo = \XF::repository('HappyBoard\ConvoPlus:MessageReply');
        $batchSize = max(1, (int)$input->getOption('batch-size'));
        $lastId = $scanned = $found = 0;

        while ($messages = $db->fetchAll('SELECT message_id, conversation_id, message FROM xf_conversation_message
            WHERE message_id > ? ORDER BY message_id LIMIT ' . $batchSize, $lastId))
        {
            $found += $replyRepo->indexMessages($messages);
            $scanned += count($messages);
            $lastId = (int)end($messages)['message_id'];
            if ($output->isVerbose())
            {
                $output->writeln("Up to message {$lastId}: {$found} replies");
            }
        }

        $output->writeln("Scanned {$scanned} messages, indexed {$found} replies.");
        return 0;
    }
}
