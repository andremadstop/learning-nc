/**
 * S20: "What the tutor knows about me" in the personal settings: after the AI consent block and before
 * Calendar Sync, only when there is something to show, and ?section=tutor-profile scrolls to it.
 * (Boilerplate as in personalSettingsAiOff70.test.js; original header follows.)
 * GitHub #70: with the admin's AI off the personal settings still offered speech output,
 * push-to-talk, the voice language and the character picker (all parts of the AI chat), and an
 * "AI consent" section although there is nothing to agree to. A consent still on record must stay
 * revocable whatever the AI switch says.
 *
 * Mounts the real PersonalSettings.vue with stubbed Nextcloud components.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'
import { createPinia, setActivePinia } from 'pinia'

vi.hoisted(() => {
	globalThis.t = (app, text) => text
	globalThis.n = (app, singular, plural, count) => (count === 1 ? singular : plural)
})

const { api } = vi.hoisted(() => ({ api: { personal: {}, telos: {}, virtuprof: {}, consent: {}, tutorState: {}, tutorProfile: {} } }))
vi.mock('@nextcloud/axios', () => ({
	default: {
		get: vi.fn((url) => {
			if (url.endsWith('/api/settings/personal')) {
				return Promise.resolve({ data: api.personal })
			}
			if (url.endsWith('/api/tutor/state')) {
				return Promise.resolve({ data: api.tutorState })
			}
			if (url.endsWith('/api/tutor/profile')) {
				return Promise.resolve({ data: api.tutorProfile })
			}
			if (url.endsWith('/api/virtuprof/state')) {
				return Promise.resolve({ data: api.virtuprof })
			}
			if (url.endsWith('/api/profile/telos/consent')) {
				return Promise.resolve({ data: api.consent })
			}
			if (url.endsWith('/api/profile/telos')) {
				return Promise.resolve({ data: api.telos })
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
	n: (app, singular, plural, count) => (count === 1 ? singular : plural),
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

async function mountSettings(route = null) {
	const pinia = createPinia()
	setActivePinia(pinia)
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp(PersonalSettings, { userRole: 'student' })
	app.use(pinia)
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = globalThis.n
	if (route) app.config.globalProperties.$route = route
	app.config.warnHandler = () => {}
	app.mount(host)
	await settle()
}


function headings() {
	return [...host.querySelectorAll('h3')].map((h) => h.textContent.trim())
}


const PROFILE = {
	preferences: [{ id: 1, course_id: 0, course_name: null, key: 'pace', value: 'slow', status: 'applied', source: 'learner', evidence: [], session_count: 0 }],
	misconceptions: [],
	values: { pace: ['slow', 'normal', 'fast'] },
}
const CONSENT_ON = { valid: true, ai_enabled: true, recipient: { name: 'Gemini' }, ai_consent_version: '3.0', current_version: '3.0' }

beforeEach(() => {
	api.personal = { virtuprof_enabled: 'yes' }
	api.telos = {}
	api.virtuprof = {}
	api.consent = CONSENT_ON
	api.tutorState = { available: true, courses: [] }
	api.tutorProfile = PROFILE
	vi.spyOn(console, 'error').mockImplementation(() => {})
})

const defaultGet = axios.get.getMockImplementation()

afterEach(() => {
	app?.unmount()
	host?.remove()
	vi.restoreAllMocks()
	axios.get.mockImplementation(defaultGet)
})

describe('S20 tutor profile section in the personal settings', () => {
	it('sits after the AI consent block and before Calendar Sync', async () => {
		await mountSettings()
		const names = headings()
		expect(names).toContain('What the tutor knows about me')
		expect(names.indexOf('What the tutor knows about me')).toBe(names.indexOf('KI-Einwilligung') + 1)
		expect(names.indexOf('What the tutor knows about me')).toBe(names.indexOf('Calendar Sync') - 1)
		expect(host.querySelector('#tutor-profile')).not.toBeNull()
		expect(host.textContent).toContain('Pace: Slow')
	})

	it('has neither heading nor divider when the tutor is unavailable and nothing is stored', async () => {
		api.tutorState = { available: false, reason: 'disabled', courses: [] }
		api.tutorProfile = { preferences: [], misconceptions: [], values: {} }
		await mountSettings()
		expect(headings()).not.toContain('What the tutor knows about me')
		expect(host.querySelector('.tutor-profile')).toBeNull()
	})

	it('keeps the section for stored data when the AI is off', async () => {
		api.tutorState = { available: false, reason: 'disabled', courses: [] }
		await mountSettings()
		expect(headings()).toContain('What the tutor knows about me')
	})

	it('?section=tutor-profile scrolls to the heading once it exists', async () => {
		const scrolled = []
		const original = Element.prototype.scrollIntoView
		Element.prototype.scrollIntoView = function scroll() { scrolled.push(this.id) }
		try {
			await mountSettings({ query: { section: 'tutor-profile' } })
			expect(scrolled).toContain('tutor-profile')
		} finally {
			Element.prototype.scrollIntoView = original
		}
	})
})
