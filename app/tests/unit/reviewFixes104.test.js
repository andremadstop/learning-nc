/**
 * GitHub #104 review fixes outside App and the wizard: the chat history can be deleted in the
 * settings (the assistant's window may be switched off), the replay button works on Nextcloud's
 * own settings page, entry points that hand work to the assistant disappear without it, and a
 * chat refused because the admin switched the assistant off closes it instead of "try again".
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn(), showInfo: vi.fn(), showWarning: vi.fn() }))

globalThis.t = (app, text) => text

import axios from '@nextcloud/axios'
import PersonalSettings from '../../src/components/PersonalSettings.vue'
import TrainingMode from '../../src/components/TrainingMode.vue'
import DuelMode from '../../src/components/DuelMode.vue'
import { useVirtuProfStore } from '../../src/stores/virtuProfStore.js'

describe('PersonalSettings: chat history and replay (GitHub #104)', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	it('deletes the chat history and says so', async () => {
		axios.delete.mockResolvedValueOnce({ data: { ok: true } })
		setActivePinia(createPinia())
		const ctx = { chatDeleting: false, chatDeleteResult: '', chatDeleteConfirm: true }
		ctx.closeChatDeleteConfirm = () => { ctx.chatDeleteConfirm = false }
		await PersonalSettings.methods.deleteChatHistory.call(ctx)
		expect(axios.delete).toHaveBeenCalledWith('/apps/learning/api/virtu-prof/chat-history')
		// the docked assistant on the same page is told to drop its copy
		expect(useVirtuProfStore().chatHistoryCleared).toBe(1)
		expect(ctx.chatDeleteResult).toBe('Chatverlauf gelöscht.')
		expect(ctx.chatDeleteConfirm).toBe(false)
		expect(ctx.chatDeleting).toBe(false)
	})

	it('says so when the deletion failed, and keeps the confirmation open', async () => {
		axios.delete.mockRejectedValueOnce(new Error('500'))
		const ctx = { chatDeleting: false, chatDeleteResult: '', chatDeleteConfirm: true }
		await PersonalSettings.methods.deleteChatHistory.call(ctx)
		expect(ctx.chatDeleteResult).toMatch(/konnte nicht gelöscht werden/)
		expect(ctx.chatDeleteConfirm).toBe(true)
	})

	it('inside the app the replay button asks the app', () => {
		const ctx = { canRestartOnboarding: true, $emit: vi.fn() }
		PersonalSettings.methods.restartOnboarding.call(ctx)
		expect(ctx.$emit).toHaveBeenCalledWith('restart-onboarding')
	})

	it('on Nextcloud\'s settings page it opens the app with the replay', () => {
		const assign = vi.fn()
		const original = window.location
		Object.defineProperty(window, 'location', { configurable: true, value: { ...original, assign } })
		try {
			const ctx = { canRestartOnboarding: false, $emit: vi.fn() }
			PersonalSettings.methods.restartOnboarding.call(ctx)
			expect(ctx.$emit).not.toHaveBeenCalled()
			expect(assign).toHaveBeenCalledWith('/apps/learning/?intro=replay')
		} finally {
			Object.defineProperty(window, 'location', { configurable: true, value: original })
		}
	})
})

describe('entry points that need the assistant (GitHub #104)', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
	})

	it('"Explain via VirtuProf" shows only while the assistant is on the page', () => {
		const store = useVirtuProfStore()
		expect(TrainingMode.computed.virtuProfDockVisible.call({})).toBe(true)
		store.setAvailability({ dockVisible: false, assistantAvailable: true })
		expect(TrainingMode.computed.virtuProfDockVisible.call({})).toBe(false)
	})

	it('a direct duel challenge is offered only while the admin offers the assistant', () => {
		const store = useVirtuProfStore()
		expect(DuelMode.computed.directChallengeAvailable.call({})).toBe(true)
		store.setAvailability({ dockVisible: false, assistantAvailable: false })
		expect(DuelMode.computed.directChallengeAvailable.call({})).toBe(false)
	})
})
