<?php

namespace HappyBoard\ConvoPlus\XF\Pub\Controller;

use HappyBoard\ConvoPlus\ControllerPlugin\CrossQuotePlugin;
use HappyBoard\ConvoPlus\Repository\MessageHighlight;
use HappyBoard\ConvoPlus\Repository\MessageReply;
use XF\ControllerPlugin\BookmarkPlugin;
use XF\Entity\ConversationMaster;
use XF\Entity\ConversationRecipient;
use XF\Mvc\Entity\AbstractCollection;
use XF\Mvc\ParameterBag;
use XF\Finder\ConversationRecipientFinder;
use XF\Repository\AttachmentRepository;
use XF\Repository\EmbedResolverRepository;
use XF\Repository\UnfurlRepository;
use XF\Repository\UserAlertRepository;
use HappyBoard\ConvoPlus\XF\PrunePrivacy;

class ConversationController extends XFCP_ConversationController
{
	/** Max replies listed for one message (oldest first), as for posts. */
	public const HB_REPLIES_LIMIT = 100;

	/** direct-messages/replies/{id}/replies: core names messages "replies" in the URL. */
	public function actionRepliesReplies(ParameterBag $params)
	{
		return $this->rerouteController(self::class, 'messages/replies', $params);
	}

	public function actionMessagesReplies(ParameterBag $params)
	{
		$message = $this->assertViewableMessage($params->message_id);

		/** @var MessageReply $replyRepo */
		$replyRepo = $this->repository('HappyBoard\ConvoPlus:MessageReply');
		$limit = self::HB_REPLIES_LIMIT;
		$replies = $replyRepo->findRepliesToMessage($message)->fetch($limit + 1);

		return $this->view('HappyBoard\ConvoPlus:Conversation\MessageReplies', 'hb_convo_message_replies', [
			'message' => $message,
			'conversation' => $message->Conversation,
			'replies' => $replies->slice(0, $limit),
			'hasMore' => $replies->count() > $limit,
			'limit' => $limit,
		]);
	}

	public function actionMultiQuote(ParameterBag $params)
	{
		$plugin = $this->plugin(CrossQuotePlugin::class);

		return $plugin->isRequested() ? $plugin->actionMultiQuote((int)$params->conversation_id) : parent::actionMultiQuote($params);
	}

	/** direct-messages/{id}/highlights: the page of highlights that starts nearest to a message, or any page. */
	public function actionHighlights(ParameterBag $params)
	{
		$this->assertNotEmbeddedImageRequest();

		$conversation = $this->assertViewableUserConversation($params->conversation_id)->Master;
		/** @var MessageHighlight $highlightRepo */
		$highlightRepo = $this->repository('HappyBoard\ConvoPlus:MessageHighlight');
		if (!$highlightRepo->isEnabled())
		{
			return $this->notFound();
		}

		$perPage = max(1, (int)$this->options()->messagesPerPage);
		$total = $highlightRepo->findHighlights($conversation)->total();
		if (!$total)
		{
			return $this->redirect($this->buildLink('direct-messages', $conversation));
		}

		$from = $this->filter('from', 'uint');
		if ($from)
		{
			$earlier = $highlightRepo->findHighlights($conversation)->where('message_date', '<', $from)->total();
			return $this->redirect($this->buildLink('direct-messages/highlights', $conversation, [
				'page' => intdiv(min($earlier, $total - 1), $perPage) + 1,
			]));
		}

		$page = $this->filterPage($params->page);
		$this->assertValidPage($page, $perPage, $total, 'direct-messages/highlights', $conversation);
		$this->assertCanonicalUrl($this->buildLink('direct-messages/highlights', $conversation, ['page' => $page]));

		$messages = $highlightRepo->findHighlights($conversation)->limitByPage($page, $perPage)->fetch();
		$this->repository(AttachmentRepository::class)->addAttachmentsToContent($messages, 'conversation_message');
		$this->repository(UnfurlRepository::class)->addUnfurlsToContent($messages, false);
		$this->repository(EmbedResolverRepository::class)->addEmbedsToContent($messages);

		return $this->view('HappyBoard\ConvoPlus:Conversation\Highlights', 'hb_convo_highlights', [
			'conversation' => $conversation,
			'messages' => $messages,
			'page' => $page,
			'perPage' => $perPage,
			'total' => $total,
		]);
	}

	public function actionRepliesBookmark(ParameterBag $params)
	{
		return $this->rerouteController(self::class, 'messages/bookmark', $params);
	}

	public function actionMessagesBookmark(ParameterBag $params)
	{
		$message = $this->assertViewableMessage($params->message_id);

		return $this->plugin(BookmarkPlugin::class)->actionBookmark(
			$message,
			$this->buildLink('direct-messages/replies/bookmark', $message)
		);
	}

	/** Conversation pages and new-message responses end here, so check their messages for replies together. */
	public function view($viewClass = '', $templateName = '', array $params = [])
	{
		$conversation = $params['conversation'] ?? null;
		$messages = $params['messages'] ?? null;
		if ($conversation instanceof ConversationMaster && $messages instanceof AbstractCollection && $messages->count())
		{
			/** @var MessageReply $replyRepo */
			$replyRepo = $this->repository('HappyBoard\ConvoPlus:MessageReply');
			$withReplies = $replyRepo->getMessagesWithReplies($conversation, $messages->keys());
			foreach ($messages AS $messageId => $message)
			{
				$message->setHbHasReplies(isset($withReplies[$messageId]));
			}

			/** @var MessageHighlight $highlightRepo */
			$highlightRepo = $this->repository('HappyBoard\ConvoPlus:MessageHighlight');
			if ($viewClass === 'XF:Conversation\View' && $highlightRepo->isEnabled())
			{
				$params['hbHighlights'] = $highlightRepo->prepareNavigation($conversation, $messages);
			}
		}

		return parent::view($viewClass, $templateName, $params);
	}

	protected function assertViewableUserConversation($conversationId, array $extraWith = [])
	{
		if (PrunePrivacy::pendingUserConversation((int)$conversationId, \XF::visitor()->user_id))
		{
			throw $this->exception($this->error(\XF::phrase('hb_prune_conversation_gone', [
				'id' => $conversationId,
			]), 410));
		}
		$conversation = parent::assertViewableUserConversation($conversationId, $extraWith);
		if ($conversation->Master->isAutoPruned())
		{
			throw $this->exception($this->error(\XF::phrase('hb_prune_conversation_gone', ['id' => $conversationId]), 410));
		}
		return $conversation;
	}

	protected function assertViewableMessage($messageId, array $extraWith = [])
	{
		$conversationId = PrunePrivacy::pendingMessageConversation((int)$messageId);
		if ($conversationId)
		{
			if (!PrunePrivacy::mayKnowOf($conversationId, \XF::visitor()->user_id))
			{
				// No message has ID 0, so this is the answer for a message that does not exist.
				return parent::assertViewableMessage(0, $extraWith);
			}
			throw $this->exception($this->error(\XF::phrase('hb_prune_conversation_gone', [
				'id' => $conversationId,
			]), 410));
		}
		return parent::assertViewableMessage($messageId, $extraWith);
	}

	public function actionView(ParameterBag $params)
	{
		$conversationId = intval($params->conversation_id);
		if (!$conversationId)
		{
			return $this->notFound();
		}

		$page = $this->filterPage($params->page);
		$perPage = max(1, (int)$this->options()->messagesPerPage);

		$userConv = $this->assertViewableUserConversation($conversationId);
		$conversation = $userConv->Master;
		if (!$conversation || !$conversation->exists())
		{
			return $this->notFound();
		}

		$visitor = \XF::visitor();
		$recipient = $conversation->Recipients[$visitor->user_id] ?? null;
		if ($recipient && $recipient->recipient_state === 'deleted_ignored' &&
			isset($recipient->hb_kicked_by) && $recipient->hb_kicked_by)
		{
			return $this->noPermission(\XF::phrase('hb_cannot_view_kicked_conversation'));
		}

		// Validate conversation has proper message metadata before proceeding
		if (!$conversation->FirstMessage || !$conversation->LastMessage)
		{
			/** @var \HappyBoard\ConvoPlus\XF\Repository\Conversation $conversationRepo */
			$conversationRepo = $this->repository('XF:Conversation');
			$conversationRepo->rebuildConversationMessageStats($conversation);
			
			// Reload to get updated data
			$conversation = $this->em()->find('XF:ConversationMaster', $conversationId);
			$userConv->hydrateRelation('Master', $conversation);
			
			if (!$conversation || !$conversation->FirstMessage)
			{
				return $this->notFound();
			}
		}

		// Always validate page has messages to prevent core errors
		if (!$this->doesConversationPageHaveMessages($conversation, $page, $perPage))
		{
			/** @var \HappyBoard\ConvoPlus\XF\Repository\Conversation $conversationRepo */
			$conversationRepo = $this->repository('XF:Conversation');
			$conversationRepo->rebuildConversationMessageStats($conversation);

			// The stats include messages that add-ons hide, so count what this page can show.
			$visible = $this->getConversationMessageRepo()->findMessagesForConversationView($conversation)->total();
			if (!$visible)
			{
				return $this->notFound(\XF::phrase('requested_direct_message_not_found'));
			}
			$lastPage = (int)ceil($visible / $perPage);

			$linkParams = $lastPage > 1 ? ['page' => $lastPage] : [];
			return $this->redirect($this->buildLink('direct-messages', $conversation, $linkParams));
		}

		return parent::actionView($params);
	}

	protected function doesConversationPageHaveMessages(\XF\Entity\ConversationMaster $conversation, int $page, int $perPage): bool
	{
		if ($page > intdiv(PHP_INT_MAX, $perPage))
		{
			return false; // the offset would overflow
		}

		// The finder core shows the page with, so messages hidden by other add-ons do not count.
		$messageFinder = $this->getConversationMessageRepo()->findMessagesForConversationView($conversation);
		$messageFinder->limit(1, ($page - 1) * $perPage);

		// Only the ID and no joins, so the index answers this without reading every skipped message.
		return (bool)$messageFinder->fetchRaw(['forDeferred' => true]);
	}

	/**
	 * Override parent to fix bug where $messages->last() returns false on empty collection.
	 * Also rebuilds conversation stats if metadata is stale.
	 */
	public function actionAddReply(ParameterBag $params)
	{
		$this->assertPostOnly();

		$conversationId = intval($params->conversation_id);
		if (!$conversationId)
		{
			return $this->notFound();
		}

		$userConv = $this->assertViewableUserConversation($conversationId);
		$conversation = $userConv->Master;

		if (!$conversation || !$conversation->exists())
		{
			return $this->notFound();
		}

		// Rebuild stats if conversation metadata is stale to prevent errors
		if (!$conversation->FirstMessage || !$conversation->LastMessage)
		{
			/** @var \HappyBoard\ConvoPlus\XF\Repository\Conversation $conversationRepo */
			$conversationRepo = $this->repository('XF:Conversation');
			$conversationRepo->rebuildConversationMessageStats($conversation);

			// Re-fetch to get updated data
			$conversation = $this->em()->find('XF:ConversationMaster', $conversationId, ['FirstMessage', 'LastMessage']);
			$userConv->hydrateRelation('Master', $conversation);

			if (!$conversation || !$conversation->FirstMessage)
			{
				return $this->notFound();
			}
		}

		if (!$conversation->canReply())
		{
			return $this->noPermission();
		}

		$replier = $this->setupConversationReply($conversation, $userConv);
		if (!$replier->validate($errors))
		{
			return $this->error($errors);
		}
		$this->assertNotFlooding('conversation_message');
		$message = $replier->save();

		$this->afterConversationReply($replier);

		if ($this->filter('_xfWithData', 'bool') && $this->request->exists('last_date') && $message->canView())
		{
			$convMessageRepo = $this->getConversationMessageRepo();

			$limit = 3;
			$lastDate = $this->filter('last_date', 'uint');

			$messageList = $convMessageRepo->findNewestMessagesInConversation($conversation, $lastDate)->limit($limit + 1);
			$messages = $messageList->fetch();

			// We fetched one more post than needed, if more than $limit posts were returned,
			// we can show the 'there are more posts' notice
			if ($messages->count() > $limit)
			{
				$firstUnshownMessage = $messages->first();
				$messages = $messages->pop();
			}
			else
			{
				$firstUnshownMessage = null;
			}

			// Put the posts into oldest-first order
			$messages = $messages->reverse(true);

			/** @var AttachmentRepository $attachmentRepo */
			$attachmentRepo = $this->repository(AttachmentRepository::class);
			$attachmentRepo->addAttachmentsToContent($messages, 'conversation_message');

			$viewParams = [
				'conversation' => $conversation,
				'messages' => $messages,
				'firstUnshownMessage' => $firstUnshownMessage,
			];
			$view = $this->view('XF:Conversation\NewMessages', 'conversation_reply_new_messages', $viewParams);

			// Fix: Check if messages collection is not empty before accessing last()
			// This can happen if last_date is stale or there's a timing issue
			$lastMessage = $messages->last();
			if ($lastMessage)
			{
				$view->setJsonParam('lastDate', $lastMessage->message_date);
			}
			else
			{
				// Fallback to the newly created message's date
				$view->setJsonParam('lastDate', $message->message_date);
			}

			return $view;
		}
		else
		{
			return $this->redirect($this->buildLink('direct-messages/replies', $message));
		}
	}

	public function actionKick(ParameterBag $params)
	{
		$userConv = $this->assertViewableUserConversation($params->conversation_id);
		$conversation = $userConv->Master;

		// Get the recipient to kick
		$recipientUserId = $this->filter('user_id', 'uint');
		if (!$recipientUserId)
		{
			return $this->notFound();
		}

		/** @var ConversationRecipient $recipient */
		$recipient = $this->em()->find('XF:ConversationRecipient', [
			'conversation_id' => $conversation->conversation_id,
			'user_id' => $recipientUserId
		], ['User']);

		if (!$recipient)
		{
			return $this->notFound();
		}

		// Hydrate the conversation relation since we already have it
		$recipient->hydrateRelation('Conversation', $conversation);

		// Check if the current user can kick this recipient
		if (!$recipient->canKick($error))
		{
			return $this->noPermission($error);
		}

		if ($this->isPost())
		{
			// Perform the kick
			$visitor = \XF::visitor();
			$recipient->bulkSet([
				'recipient_state' => 'deleted_ignored',
				'hb_kicked_by' => $visitor->user_id,
				'hb_kicked_on' => \XF::$time
			]);
			$recipient->save();

            // Send notification to the kicked user
            $alertRepo = $this->repository('XF:UserAlert');
            $alertRepo->alert(
                $recipient->User,
                $visitor->user_id,
                $visitor->username,
                'user',
                $visitor->user_id,
                'conversation_kicked',
                ['conversation_title' => $conversation->title, 'conversation_id' => $conversation->conversation_id]
            );

			return $this->redirect($this->buildLink('direct-messages', $conversation));
		}
		else
		{
			// Show confirmation page
			$viewParams = [
				'conversation' => $conversation,
				'recipient' => $recipient,
				'user' => $recipient->User,

                'confirmUrl' => $this->buildLink('direct-messages/kick', $conversation, ['user_id' => $recipient->user_id]),
                'contentUrl' => $this->buildLink('conversations', $conversation),
                'contentTitle' => $conversation->title,
                'userName' => $recipient->User->username,
                'userUrl' => $this->buildLink('members', $recipient->User),
			];
			return $this->view('HappyBoard\ConvoPlus:Conversation\Kick', 'hb_convo_kick_confirm', $viewParams);
		}
	}

	public function actionRejoin(ParameterBag $params)
	{
		$visitor = \XF::visitor();
		//$conversation = $this->assertViewableConversation($params->conversation_id);

		/** @var ConversationUserFinder $finder */
		$finder = $this->finder(ConversationRecipientFinder::class);
		$finder->forUser($visitor, true);
		$finder->where('conversation_id', $params->conversation_id);
		$finder->with('Conversation');

		/** @var ConversationUser $conversation */
		$recipient = $finder->fetchOne();
		if (!$recipient || !$recipient->Conversation)
		{
			throw $this->exception($this->notFound(\XF::phrase('requested_direct_message_not_found')));
		}

			$conversation = $recipient->Conversation;
			if ($conversation->isAutoPruned())
			{
				return $this->error(\XF::phrase('hb_prune_conversation_gone', ['id' => $conversation->conversation_id]), 410);
			}

		// Check if the current user was kicked from this conversation
		if ($recipient && isset($recipient->hb_kicked_by) && $recipient->hb_kicked_by) {
			return $this->noPermission(\XF::phrase('hb_cannot_rejoin_kicked_conversation'));
		}

		// Check if user was previously a recipient
		$recipient = $this->em()->findOne('XF:ConversationRecipient', [
			'conversation_id' => $conversation->conversation_id,
			'user_id' => $visitor->user_id
		]);
		
		if (!$recipient || $recipient->recipient_state !== 'deleted_ignored') {
			return $this->noPermission();
		}

		// Rejoining changes membership, so require an explicit POST (CSRF-checked by core).
		if (!$this->isPost())
		{
			$viewParams = [
				'conversation' => $conversation,
				'recipient' => $recipient,
			];
			return $this->view('HappyBoard\ConvoPlus:Conversation\Rejoin', 'hb_convo_rejoin_confirm', $viewParams);
		}

		// Rejoin the conversation by setting recipient state to active
		$recipient->recipient_state = 'active';
		$recipient->save();
		
		return $this->redirect($this->buildLink('conversations', $conversation));
	}

	public function actionSleep(ParameterBag $params)
	{
		$userConv = $this->assertViewableUserConversation($params->conversation_id);

		$wasSleeping = $userConv->hb_sleeping;

		$redirect = $this->getDynamicRedirect(null, false);

		if ($this->isPost())
		{
			if (!$wasSleeping)
			{
				$userConv->hb_sleeping = true;
				$message = \XF::phrase('hb_direct_message_sleeping');
			}
			else
			{
				$userConv->hb_sleeping = false;
				$message = \XF::phrase('hb_direct_message_awake');
			}

			$userConv->save();

			$reply = $this->redirect($redirect, $message);
			$reply->setJsonParam('switchKey', $userConv->hb_sleeping ? 'wake' : 'sleep');
			return $reply;
		}
		else
		{
			$viewParams = [
				'userConv' => $userConv,
				'conversation' => $userConv->Master,
				'redirect' => $redirect,
				'isSleeping' => $wasSleeping,
			];
			return $this->view('XF:Conversation\Sleep', 'hb_conversation_sleep', $viewParams);
		}
	}
}
