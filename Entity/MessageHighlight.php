<?php

namespace HappyBoard\ConvoPlus\Entity;

use XF\Mvc\Entity\Entity;
use XF\Mvc\Entity\Structure;

/**
 * COLUMNS
 * @property int $message_id
 * @property int $conversation_id
 * @property int $message_date
 */
class MessageHighlight extends Entity
{
	public static function getStructure(Structure $structure)
	{
		$structure->table = 'xf_hb_convo_message_highlight';
		$structure->shortName = 'HappyBoard\ConvoPlus:MessageHighlight';
		$structure->primaryKey = 'message_id';
		$structure->columns = [
			'message_id' => ['type' => self::UINT, 'required' => true],
			'conversation_id' => ['type' => self::UINT, 'required' => true],
			'message_date' => ['type' => self::UINT, 'required' => true],
		];

		return $structure;
	}
}
