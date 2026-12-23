/**
 * GitHub #58 (and the #36 follow-up on the same page):
 *  - With the virtual assistant switched off, its section kept showing speech output, push-to-talk,
 *    bot sounds, voice language and the character picker, which then do nothing. The switch itself
 *    sat in the general list above the section.
 *  - Notifications (ReminderService), the FSRS statistics and the calm display are not VirtuProf
 *    settings: they must stay visible with the assistant off.
 *  - With gamification off (admin switch, gamification_enabled in /settings/personal) the page
 *    still showed level, XP, streak and badges and the daily-challenge switch.
 *  - The learning profile was described as "only VirtuProf" / "instructors see only aggregated
 *    patterns", while course/public profiles appear in the class register and the instructors see
 *    each person's exam target with its date.
 *
 * Mounts the real PersonalSettings.vue with stubbed Nextcloud components.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'

vi.hoisted(() => {
	globalThis.t = (app, text) => text
	globalThis.n = (app, singular, plural, count) => (count === 1 ? singular : plural)
})

const { api } = vi.hoisted(() => ({ api: { personal: {}, telos: {} } }))
vi.mock('@nextcloud/axios', () => ({
	default: {
		get: vi.fn((url) => {
			if (url.endsWith('/api/settings/personal')) {
				return Promise.resolve(api.personal).then(data => ({ data }))
			}
			if (url.endsWith('/api/profile/telos')) {
				return Promise.resolve(api.telos).then(data => ({ data }))
			}
			if (url.endsWith('/api/v1/user/state')) {
				return Promise.resolve({ data: { xp: { level: 7, total_xp: 4321 }, streak: { current_streak: 3 }, badges: [] } })
			}
			return Promise.resolve({ data: {} })
		}),
		post: vi.fn(() => Promise.resolve({ data: {} })),
		put: vi.fn(() => Promise.resolve({ data: {} })),
		delete: vi.fn(() => Promise.resolve({ data: {} })),
	},
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
vi.mock('@nextcloud/l10n', () => ({
	t: (app, text) => text,
	translate: (app, text) => text,
	translatePlural: (app, singular, plural, count) => (count === 1 ? singular : plural),
	getLanguage: () => 'de',
	getCanonicalLocale: () => 'de-DE',
	isRTL: () => false,
}))
const { stub } = vi.hoisted(() => ({
	stub: (name, template, extra = {}) => ({ default: { name, template, ...extra } }),
}))
vi.mock('@nextcloud/vue/components/NcButton', () => stub('NcButton', '<button type="button"><slot /></button>'))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => stub('NcLoadingIcon', '<span />'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => stub('NcNoteCard', '<div><slot /></div>'))
vi.mock('@nextcloud/vue/components/NcSelect', () => stub('NcSelect', '<input class="select-stub" :id="inputId" />', { props: ['inputId'] }))
vi.mock('@nextcloud/vue/components/NcCheckboxRadioSwitch', () => stub('NcCheckboxRadioSwitch',
	'<span class="switch-stub"><input type="checkbox" :checked="modelValue"><span class="switch-stub__label"><slot /></span></span>',
	{ props: ['modelValue', 'type', 'description', 'disabled'], emits: ['update:modelValue'] }))
vi.mock('../../src/components/PrivacyInfo.vue', () => stub('PrivacyInfo', '<div />'))
vi.mock('../../src/components/SkinOptionPreview.vue', () => stub('SkinOptionPreview', '<span />'))

import axios from '@nextcloud/axios'
import PersonalSettings from '../../src/components/PersonalSettings.vue'

let host, app

async function settle() {
	for (let i = 0; i < 8; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

async function mountSettings(router) {
	const pinia = createPinia()
	setActivePinia(pinia)
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp(PersonalSettings, { userRole: 'student' })
	app.use(pinia)
	if (router) app.use(router)
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = globalThis.n
	app.config.warnHandler = () => {}
	app.mount(host)
	await settle()
}

function switchNames() {
	return [...host.querySelectorAll('.switch-stub__label')].map((el) => el.textContent.trim())
}

function statLabels() {
	return [...host.querySelectorAll('.profile-stat-label')].map((el) => el.textContent.trim())
}

beforeEach(() => {
	api.personal = {}
	api.telos = {}
	vi.spyOn(console, 'error').mockImplementation(() => {})
})

afterEach(() => {
	app?.unmount()
	host?.remove()
	vi.restoreAllMocks()
})

describe('#58 VirtuProf section', () => {
	it('with the assistant off shows none of its settings, but keeps the general ones', async () => {
		api.personal = { virtuprof_enabled: 'no' }
		await mountSettings()
		const names = switchNames()
		expect(names).toContain('Virtual assistant')
		expect(names).not.toContain('Speech output')
		expect(names).not.toContain('Voice input (push-to-talk)')
		expect(names).not.toContain('Bot sounds')
		expect(host.querySelector('#virtuprof-voice-lang')).toBeNull()
		expect(host.querySelector('#virtuprof-skin')).toBeNull()
		expect(names).toContain('Notifications enabled')
		expect(names).toContain('Extended learning statistics')
		expect(names).toContain('Ruhige Darstellung (keine Avatar-Animationen)')
	})

	it('with the assistant on shows its settings', async () => {
		api.personal = { virtuprof_enabled: 'yes' }
		await mountSettings()
		const names = switchNames()
		expect(names).toContain('Speech output')
		expect(names).toContain('Bot sounds')
		expect(host.querySelector('#virtuprof-voice-lang')).not.toBeNull()
		expect(host.querySelector('#virtuprof-skin')).not.toBeNull()
	})

	it('puts the "Virtual assistant" switch inside the VirtuProf section, after its heading', async () => {
		await mountSettings()
		const heading = [...host.querySelectorAll('h3')].find((h) => h.textContent.includes('VirtuProf Settings'))
		const assistant = [...host.querySelectorAll('.switch-stub')].find((el) => el.textContent.includes('Virtual assistant'))
		expect(heading).toBeTruthy()
		expect(heading.compareDocumentPosition(assistant) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
		const notifications = [...host.querySelectorAll('.switch-stub')].find((el) => el.textContent.includes('Notifications enabled'))
		expect(heading.compareDocumentPosition(notifications) & Node.DOCUMENT_POSITION_PRECEDING).toBeTruthy()
	})

	it('a save with the assistant off still sends the hidden VirtuProf values unchanged', async () => {
		api.personal = { virtuprof_enabled: 'no' }
		await mountSettings()
		const save = [...host.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Einstellungen speichern')
		save.click()
		await settle()
		const prefs = axios.put.mock.calls.find(([url]) => url.endsWith('/api/virtuprof/preferences'))
		expect(prefs).toBeTruthy()
		expect(prefs[1]).toHaveProperty('ttsEnabled')
		expect(prefs[1]).toHaveProperty('skin')
	})
})

describe('#58/#36 gamification off on the personal settings page', () => {
	it('hides level, XP, streak, badges and the daily challenge', async () => {
		api.personal = { gamification_enabled: false }
		await mountSettings()
		const labels = statLabels()
		expect(labels).not.toContain('XP')
		expect(labels).not.toContain('Level')
		expect(labels).not.toContain('Streak')
		expect(labels).not.toContain('Badges')
		expect(labels).toContain('Mastered')
		expect(labels).toContain('Accuracy')
		expect(switchNames()).not.toContain('Daily Challenge enabled')
	})

	it('keeps them with gamification on (IT courses look as before)', async () => {
		api.personal = { gamification_enabled: true }
		await mountSettings()
		expect(statLabels()).toEqual(expect.arrayContaining(['Level', 'XP', 'Streak', 'Badges', 'Mastered', 'Accuracy']))
		expect(switchNames()).toContain('Daily Challenge enabled')
	})
})

describe('#58 learning profile texts', () => {
	it('does not claim the profile is VirtuProf-only or that instructors see only aggregates', async () => {
		await mountSettings()
		const text = host.textContent
		expect(text).not.toContain('lets instructors see only aggregated class-level patterns')
		expect(text).not.toContain('You + VirtuProf')
		expect(text).toContain('Klassenbuch')
		expect(text).toContain('Prüfungsziel mit Datum')
	})

	it('the private hint says the learner is then not in the class register', async () => {
		api.telos = { visibility: 'private' }
		await mountSettings()
		expect(host.querySelector('.field-hint').textContent).toContain('nicht im Klassenbuch')
	})

	it('the public hint does not promise server-wide visibility that does not exist', async () => {
		api.telos = { visibility: 'public' }
		await mountSettings()
		const hint = host.querySelector('.field-hint').textContent
		expect(hint).not.toContain('All users of this server')
		expect(hint).toContain('nur innerhalb deiner Kurse')
	})
})

describe('learning profile disclosure', () => {
	const editor = () => host.querySelector('details.profile-editor')
	const summary = () => editor().querySelector('summary')
	const save = () => [...editor().querySelectorAll('button')].find(b => b.textContent.trim() === 'Save learning profile')

	async function settingsRouter(path) {
		const router = createRouter({
			history: createMemoryHistory(),
			routes: [{ path: '/settings', component: PersonalSettings }],
		})
		await router.push(path)
		return router
	}

	it('keeps a query jump open and focused when the profile arrives later', async () => {
		const pending = Promise.withResolvers()
		api.telos = pending.promise
		await mountSettings(await settingsRouter('/settings?section=learning-profile'))
		const heading = host.querySelector('#learning-profile')
		expect(document.activeElement).toBe(heading)
		expect(editor().open).toBe(true)
		expect(summary().textContent).toContain('Loading...')
		pending.resolve({ telos: { role: 'Support' } })
		await settle()
		expect(document.activeElement).toBe(heading)
		expect(editor().open).toBe(true)
		expect(editor().querySelector('#telos-role').value).toBe('Support')
		expect(summary().textContent).toContain('Angaben vorhanden')
	})

	it('honours a hash while settings are loading and a later query on the same page', async () => {
		const pending = Promise.withResolvers()
		api.personal = pending.promise
		const router = await settingsRouter('/settings')
		await mountSettings(router)
		await router.push('/settings#learning-profile')
		expect(editor()).toBeNull()
		pending.resolve({ virtuprof_available: false, gamification_enabled: false })
		await settle()
		const heading = host.querySelector('#learning-profile')
		expect(editor().open).toBe(true)
		expect(document.activeElement).toBe(heading)
		expect(host.querySelector('.skin-picker-hint')).toBeNull()
		expect(statLabels()).not.toContain('XP')
		summary().click()
		summary().focus()
		await router.push('/settings?section=other')
		await nextTick()
		expect(editor().open).toBe(false)
		expect(document.activeElement).toBe(summary())
		await router.push('/settings?section=learning-profile')
		await settle()
		expect(editor().open).toBe(true)
		expect(document.activeElement).toBe(heading)
	})

	it('opens on a standalone hash change and retains the draft and the original POST body', async () => {
		api.telos = { telos: { hours_per_week: 0, learning_style: 'solo', experience_level: 'beginner' } }
		await mountSettings()
		expect(editor().open).toBe(false)
		expect(summary().textContent).toContain('Noch keine Angaben')
		for (const heading of ['KI-Einwilligung', 'Calendar Sync']) {
			expect([...host.querySelectorAll('h3')].find(h => h.textContent === heading).closest('details')).toBeNull()
		}
		const url = window.location.href
		try {
			window.history.replaceState(null, '', '#learning-profile')
			window.dispatchEvent(new Event('hashchange'))
			await nextTick()
			expect(editor().open).toBe(true)
			expect(document.activeElement).toBe(host.querySelector('#learning-profile'))
		} finally {
			window.history.replaceState(null, '', url)
		}
		const bio = editor().querySelector('#telos-bio')
		bio.value = 'Support'
		bio.dispatchEvent(new Event('input'))
		summary().click()
		await nextTick()
		expect(editor().open).toBe(false)
		expect(summary().textContent).toContain('Noch nicht gespeichert')
		expect(axios.post).not.toHaveBeenCalled()
		summary().click()
		expect(editor().querySelector('#telos-bio').value).toBe('Support')
		axios.post.mockRejectedValueOnce(new Error('offline'))
		save().click()
		summary().click()
		await settle()
		expect(axios.post.mock.calls).toEqual([['/apps/learning/api/profile/telos', {
			telos: {
				role: '', experience_level: 'beginner', strengths: [], weaknesses: [], target_cert: '',
				target_date: '', hours_per_week: 0, learning_style: 'solo', motivation: '', notes: '',
			},
			bio: 'Support', help_offer: [], help_wanted: [], visibility: 'private',
		}]])
		expect(editor().open).toBe(false)
		const error = host.querySelector('[role="alert"]')
		expect(error.textContent).toContain('Failed to save learning profile')
		expect(error.closest('details')).toBeNull()
		expect(editor().querySelector('#telos-bio').value).toBe('Support')
	})

	it('exposes a failed profile load without claiming the profile is empty', async () => {
		const pending = Promise.withResolvers()
		api.telos = pending.promise
		await mountSettings()
		pending.reject(new Error('offline'))
		await settle()
		expect(editor().open).toBe(false)
		expect(summary().textContent).not.toContain('Noch keine Angaben')
		const error = host.querySelector('[role="alert"]')
		expect(error.textContent).toContain('Failed to load learning profile')
		expect(error.closest('details')).toBeNull()
	})

	it('a saved profile no longer counts as a draft, even when reading it back fails', async () => {
		await mountSettings()
		const role = editor().querySelector('#telos-role')
		role.value = 'Support'
		role.dispatchEvent(new Event('input'))
		await nextTick()
		expect(summary().textContent).toContain('Noch nicht gespeichert')
		api.telos = Promise.reject(new Error('offline'))
		api.telos.catch(() => {})
		save().click()
		await settle()
		expect(axios.post).toHaveBeenCalledTimes(1)
		expect(summary().textContent).not.toContain('Noch nicht gespeichert')
	})
})
