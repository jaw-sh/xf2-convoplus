((window, document) =>
{
	'use strict'

	/**
	 * Insert quotes collected in threads into direct messages, and the other way round.
	 *
	 * Core keeps the two kinds in separate lists, and this does not change that. It also
	 * notes when each quote was added. The other kind is only offered for half an hour, so
	 * that a private message from earlier does not turn up while writing in a thread.
	 */
	const MAX_AGE = 30 * 60 * 1000
	const TIMES = 'hbMultiQuoteTimes'
	const LISTS = {
		multiQuoteThread: { kind: 'post', other: 'multiQuoteConversation' },
		multiQuoteConversation: { kind: 'convMessage', other: 'multiQuoteThread' },
	}

	const getTimes = list => XF.LocalStorage.getJson(TIMES)[list] || {}

	/** Notes the time of a new quote, and forgets quotes that are gone. */
	const updateTimes = (list, addedId) =>
	{
		const stored = XF.LocalStorage.getJson(list)
		const all = XF.LocalStorage.getJson(TIMES)
		const times = {}

		Object.keys(stored).forEach(id =>
		{
			const time = String(id) === String(addedId) ? Date.now() : (all[list] || {})[id]
			if (time)
			{
				times[id] = time
			}
		})

		all[list] = times
		XF.LocalStorage.setJson(TIMES, all, true)
	}

	const getRecent = list =>
	{
		const stored = XF.LocalStorage.getJson(list)
		const times = getTimes(list)
		const recent = {}

		Object.keys(stored).forEach(id =>
		{
			const age = Date.now() - times[id]
			if (age >= 0 && age < MAX_AGE)
			{
				recent[id] = stored[id]
			}
		})

		return recent
	}

	XF.Element.extend('multi-quote', {
		__backup: {
			init: 'hbConvoInit',
			buttonClick: 'hbConvoButtonClick',
			quoteMessages: 'hbConvoQuoteMessages',
			removeMessage: 'hbConvoRemoveMessage',
			addToMultiQuote: 'hbConvoAdd',
			removeFromMultiQuote: 'hbConvoRemove',
			updateButtonState: 'hbConvoUpdateButton',
		},

		hbLists: null,

		init ()
		{
			this.hbLists = LISTS[this.options.storageKey] || null
			this.hbConvoInit()

			if (this.hbLists)
			{
				this.updateButtonState()
				XF.CrossTab.on('mqChange', data =>
				{
					if (data.storageKey === this.hbLists.other)
					{
						this.updateButtonState()
					}
				})
			}
		},

		updateButtonState ()
		{
			this.hbConvoUpdateButton()
			if (this.hbLists && !XF.isEmptyObject(getRecent(this.hbLists.other)))
			{
				this.target.classList.remove('is-hidden')
			}
		},

		addToMultiQuote (messageId)
		{
			this.hbConvoAdd(messageId)
			if (this.hbLists)
			{
				updateTimes(this.options.storageKey, messageId)
			}
		},

		removeFromMultiQuote (messageId)
		{
			this.hbConvoRemove(messageId)
			if (this.hbLists)
			{
				updateTimes(this.options.storageKey)
			}
		},

		hbGetData ()
		{
			return {
				hb_cross: 1,
				quotes: JSON.stringify(XF.LocalStorage.getJson(this.options.storageKey)),
				hb_other_quotes: JSON.stringify(getRecent(this.hbLists.other)),
			}
		},

		buttonClick (e)
		{
			if (!this.hbLists)
			{
				return this.hbConvoButtonClick(e)
			}

			e.preventDefault()
			XF.ajax('post', this.options.href, this.hbGetData(), this.loadOverlay.bind(this))
		},

		/** In our window an item's name is <kind>-<message>-<number>; core's lists have no kind. */
		removeMessage (e)
		{
			if (!this.hbLists)
			{
				return this.hbConvoRemoveMessage(e)
			}

			e.preventDefault()

			const item = e.target.closest('[data-id]')
			this.hbForget(item.dataset.id)
			item.remove()

			const overlay = this.mqOverlay.getOverlay()
			const next = overlay.querySelector('.js-removeMessage')
			if (next)
			{
				next.focus()
			}
			else
			{
				this.mqOverlay.hide()
			}
		},

		hbForget (key)
		{
			const [kind, messageId, number] = key.split('-')
			if (kind === this.hbLists.kind)
			{
				if (this.mqStorage[messageId])
				{
					this.removeFromMultiQuote(`${ messageId }-${ number }`)
				}
				return
			}

			const list = this.hbLists.other
			const stored = XF.LocalStorage.getJson(list)
			if (!stored[messageId])
			{
				return
			}

			// as core does it, the numbers of the other parts stay
			delete stored[messageId][number]
			if (!this.getQuoteStoreCount(stored[messageId]))
			{
				delete stored[messageId]
			}
			XF.LocalStorage.setJson(list, stored, true)
			updateTimes(list)
			this.updateButtonState()
			XF.CrossTab.trigger('mqChange', {
				storageKey: list,
				action: stored[messageId] ? 'refresh' : 'removed',
				messageId,
			})
		},

		quoteMessages (e)
		{
			if (!this.hbLists)
			{
				return this.hbConvoQuoteMessages(e)
			}

			e.preventDefault()
			if (this.quoting)
			{
				return
			}

			const overlay = this.mqOverlay.getOverlay()
			const own = Array.from(overlay.querySelectorAll('.nestable-item'), item => item.dataset.id)
			const ticked = Array.from(overlay.querySelectorAll('.js-hbCrossTick:checked'), tick => tick.value)
			if (!own.length && !ticked.length)
			{
				overlay.querySelector('.js-hbCrossTick').focus()
				return
			}

			// our window shows quotes from another direct message too: unless ticked, they stay
			const kept = Array.from(overlay.querySelectorAll('.js-hbCrossTick:not(:checked)'), tick => tick.value)

			this.quoting = true
			this.mqOverlay.hide()

			XF.ajax('post', this.options.href, {
				...this.hbGetData(),
				hb_insert: 1,
				insert: own,
				ticked,
			}, data =>
			{
				// core empties its list afterwards, so that is done here instead
				this.mqStorage = {}
				this.insertMessages(data)
				this.refreshMqData()

				const { kind } = this.hbLists
				Object.keys(this.mqStorage).forEach(messageId =>
				{
					if (!kept.some(key => key.startsWith(`${ kind }-${ messageId }-`)))
					{
						this.removeFromMultiQuote(messageId)
					}
				})
				ticked.forEach(key => this.hbForget(key))
			}).finally(() =>
			{
				this.quoting = false
			})
		},
	})
})(window, document)
