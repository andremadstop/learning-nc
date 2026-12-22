/**
 * Finding 202: saving one part of the course rules, or flipping a switch that saves at once,
 * reloaded the course with a loading screen. That unmounted the tab and dropped every other
 * unsaved entry on the page (certification, practice exam, Talk token, modes, …).
 *
 * CourseDetail and CourseTabVerwaltung are both the real components here, on a small fake server:
 * the loss only happened in their interplay.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, reactive } from 'vue'

vi.hoisted(() => {
	globalThis.t = (_app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), String(text))
	globalThis.n = (_app, s, p, c) => (c === 1 ? s : p)
})

// `gate` holds back answers of the course request, so tests can order and interrupt them.
const { server } = vi.hoisted(() => ({ server: { courses: {}, tools: {}, gate: null, failLoad: null, failPatch: null } }))

vi.mock('@nextcloud/axios', () => {
	const copy = (value) => JSON.parse(JSON.stringify(value))
	const idIn = (url) => Number(url.match(/courses\/(\d+)\//)?.[1])
	return {
		default: {
			get: vi.fn((url, config) => {
				if (/\/api\/courses\/\d+$/.test(url)) {
					if (server.failLoad) return Promise.reject(server.failLoad)
					const answer = { data: copy(server.courses[Number(url.split('/').pop())]) }
					return server.gate ? server.gate(answer) : Promise.resolve(answer)
				}
				if (url.endsWith('/api/settings/tools')) return Promise.resolve({ data: { enabled_tools: null } })
				if (/\/courses\/\d+\/tools$/.test(url)) return Promise.resolve({ data: { enabled_tools: server.tools[idIn(url)] ?? null } })
				if (url.endsWith('/story/campaigns')) {
					return Promise.resolve({ data: { campaigns: ['phishing_friday', 'der_grosse_ausfall'].map((id) => ({ campaign_id: id, title: id, graph_mode: true })) } })
				}
				return Promise.resolve({ data: {}, config })
			}),
			put: vi.fn((url, body) => {
				const course = server.courses[idIn(url)]
				if (url.endsWith('/mode-config')) {
					course.mode_config = copy(body.modeConfig)
					if ('leitnerSprint' in body) course.leitner_sprint = body.leitnerSprint
					if ('talkRoomToken' in body) course.talk_room_token = body.talkRoomToken
					return Promise.resolve({ data: { mode_config: copy(course.mode_config) } })
				}
				if (url.endsWith('/tools')) {
					server.tools[idIn(url)] = body.enabledTools
					course.enabled_tools = body.enabledTools
					return Promise.resolve({ data: { enabled_tools: body.enabledTools } })
				}
				return Promise.resolve({ data: {} })
			}),
			patch: vi.fn((url, body) => {
				if (server.failPatch) return Promise.reject(server.failPatch)
				const course = server.courses[idIn(url)]
				if (url.endsWith('/maintenance')) course.maintenance_mode = body.enabled
				if (url.endsWith('/exam-date')) course.exam_date = body.examDate
				if (url.endsWith('/campaign-selection')) course.allowed_campaigns = body.campaignIds
				if (url.endsWith('/cert-config')) {
					course.cert_enabled = body.certEnabled
					course.cert_pass_percent = body.certPassPercent
					course.cert_required_pool_ids = body.certRequiredPoolIds
					course.cert_validity_days = body.certValidityDays
					course.exam_questions = body.examQuestions
					return Promise.resolve({ data: { ...body } })
				}
				if (url.endsWith('/practice-exam-config')) {
					course.practice_enabled = body.practiceEnabled
					course.practice_questions = body.practiceQuestions
					return Promise.resolve({ data: { practice_enabled: body.practiceEnabled, practice_questions: body.practiceQuestions } })
				}
				return Promise.resolve({ data: { exam_date: course.exam_date } })
			}),
			post: vi.fn(() => Promise.resolve({ data: {} })),
			delete: vi.fn(() => Promise.resolve({ data: {} })),
		},
	}
})
vi.mock('@nextcloud/router', () => ({
	generateUrl: vi.fn((url, params = {}) => Object.entries(params).reduce((acc, [k, v]) => acc.replace(`{${k}}`, String(v)), url)),
}))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn(), showError: vi.fn() }))
vi.mock('@nextcloud/auth', () => ({ getCurrentUser: vi.fn(() => ({ uid: 'teacher' })) }))

const { stub } = vi.hoisted(() => ({ stub: (name) => ({ default: { name, template: '<div><slot /></div>' } }) }))
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', emits: ['click'], template: '<button @click="$emit(\'click\')"><slot /></button>' } }))
vi.mock('@nextcloud/vue/components/NcCheckboxRadioSwitch', () => ({
	default: {
		name: 'NcCheckboxRadioSwitch',
		props: { modelValue: { type: Boolean, default: false } },
		emits: ['update:modelValue'],
		template: '<label class="nc-switch"><input type="checkbox" :checked="modelValue" @change="$emit(\'update:modelValue\', $event.target.checked)"><slot /></label>',
	},
}))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => stub('NcLoadingIcon'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => stub('NcNoteCard'))
vi.mock('../../src/components/CertLayoutSettings.vue', () => stub('CertLayoutSettings'))
vi.mock('../../src/components/CourseTabTeilnehmer.vue', () => stub('CourseTabTeilnehmer'))
vi.mock('../../src/components/CourseTabWettbewerb.vue', () => stub('CourseTabWettbewerb'))
vi.mock('../../src/components/CourseTabKommunikation.vue', () => stub('CourseTabKommunikation'))
vi.mock('../../src/components/CourseTabLernraum.vue', () => ({
	default: { name: 'CourseTabLernraum', props: { course: { type: Object, default: null } }, template: '<div data-test="lernraum">{{ JSON.stringify(course.enabled_tools) }}</div>' },
}))
vi.mock('../../src/components/ExamReadiness.vue', () => ({
	default: { name: 'ExamReadiness', data: () => ({ mount: (globalThis.__countdowns = (globalThis.__countdowns || 0) + 1) }), template: '<div data-test="countdown">{{ mount }}</div>' },
}))

import CourseDetail from '../../src/components/CourseDetail.vue'

function course(id, overrides = {}) {
	return {
		id,
		title: `Kurs ${id}`,
		status: 'active',
		is_instructor: true,
		mode_config: { abenteuer: true },
		leitner_sprint: false,
		talk_room_token: '',
		exam_date: null,
		maintenance_mode: false,
		allowed_campaigns: null,
		enabled_tools: null,
		cert_enabled: true,
		cert_pass_percent: 80,
		cert_required_pool_ids: [],
		practice_enabled: true,
		practice_questions: 20,
		pools: [{ pool_id: 3, pool_name: 'Netzwerk' }],
		members: [],
		...overrides,
	}
}

async function flush() {
	for (let i = 0; i < 6; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

describe('course rules keep unsaved entries (finding 202)', () => {
	let host, app, props

	const $ = (selector) => {
		const el = host.querySelector(selector)
		expect(el, selector).toBeTruthy()
		return el
	}
	const label = (text) => {
		const el = Array.from(host.querySelectorAll('label')).find((l) => l.textContent.trim() === text)
		expect(el, `label ${text}`).toBeTruthy()
		return el.querySelector('input')
	}
	async function set(input, value) {
		if (input.type === 'checkbox') {
			input.checked = value
		} else {
			input.value = value
			input.dispatchEvent(new Event('input'))
		}
		input.dispatchEvent(new Event('change'))
		await flush()
	}
	async function click(root, text) {
		const button = Array.from($(root).querySelectorAll('button')).find((b) => b.textContent.trim() === text)
		expect(button, `button ${text} in ${root}`).toBeTruthy()
		button.click()
		await flush()
	}
	const megaTab = (text) => click('.mega-tab-selector', text)

	// Every section of the page that has its own save, with an entry nobody saved yet.
	const DRAFTS = {
		modes: { input: () => label('Training'), draft: false },
		tools: { input: () => $('[data-test="tool-list"] input'), draft: false },
		talk: { input: () => $('.talk-token-input'), draft: 'abc123' },
		examDate: { input: () => $('.exam-date-input'), draft: '2027-03-01T10:00' },
		campaigns: { input: () => label('phishing_friday'), draft: true },
		certPassPercent: { input: () => $('#cert-pass-percent'), draft: '50' },
		certPool: { input: () => label('Netzwerk'), draft: true },
		certValidity: { input: () => $('#cert-validity-amount'), draft: '2' },
		examScope: { input: () => $('#exam-scope-questions'), draft: '25' },
		practice: { input: () => $('#practice-questions'), draft: '33' },
	}
	const valueOf = (input) => (input.type === 'checkbox' ? input.checked : input.value)
	async function enterDrafts(except = []) {
		for (const [name, { input, draft }] of Object.entries(DRAFTS)) {
			if (!except.includes(name)) await set(input(), draft)
		}
	}
	function expectDrafts(except = []) {
		for (const [name, { input, draft }] of Object.entries(DRAFTS)) {
			if (!except.includes(name)) expect(valueOf(input()), name).toBe(draft)
		}
	}

	beforeEach(async () => {
		Object.assign(server, { courses: { 5: course(5), 6: course(6, { cert_pass_percent: 70 }) }, tools: {}, gate: null, failLoad: null, failPatch: null })
		host = document.createElement('div')
		document.body.appendChild(host)
		props = reactive({ courseId: 5, userRole: 'instructor' })
		app = createApp({ render: () => h(CourseDetail, { ...props }) })
		app.config.globalProperties.t = globalThis.t
		app.config.globalProperties.n = globalThis.n
		app.config.warnHandler = () => {}
		app.mount(host)
		await flush()
		await megaTab('Verwaltung')
	})

	afterEach(() => {
		app?.unmount()
		host?.remove()
	})

	it.each([
		['LinkedIn', () => $('[data-test="cert-linkedin"] input'), false, (c) => c.mode_config.linkedin],
		['digital credential', () => $('[data-test="cert-credential-download"] input'), false, (c) => c.mode_config.credential_download],
		['Leitner sprint', () => $('[data-test="leitner-sprint"] input'), true, (c) => c.leitner_sprint],
		['maintenance', () => $('.maintenance-config input'), true, (c) => c.maintenance_mode],
	])('the %s switch saves itself and leaves every other entry alone', async (_name, input, value, stored) => {
		await enterDrafts()
		const tab = $('.course-tab-verwaltung')

		await set(input(), value)

		expect(stored(server.courses[5])).toBe(value)
		expect(input().checked).toBe(value)
		expect($('.course-tab-verwaltung')).toBe(tab)
		expectDrafts()
		// nothing but the switch was stored
		expect(server.courses[5].cert_pass_percent).toBe(80)
		expect(server.courses[5].mode_config.training).not.toBe(false)
	})

	it.each([
		['modes', '.mode-config-section', 'Save'],
		['tools', '.tool-config-section', 'Save tools'],
		['Talk token', '.talk-config', 'Save'],
		['exam date', '.exam-date-config', 'Save'],
		['campaigns', '.campaign-config', 'Save'],
		['certification', '.cert-config', 'Speichern'],
		['practice exam', '.practice-config', 'Speichern'],
	])('saving %s keeps the unsaved entries of all other sections', async (_name, root, button) => {
		await enterDrafts()
		await click(root, button)
		// the saved section shows what was saved, all others their entries
		expectDrafts()
	})

	it('a saved section follows the server again, a section with an open entry does not', async () => {
		await enterDrafts(['talk', 'practice'])
		await click('.exam-date-config', 'Save')

		// meanwhile a co-instructor changes three sections
		Object.assign(server.courses[5], { exam_date: '2027-05-05T09:00', talk_room_token: 'other', cert_pass_percent: 90 })
		await set($('.maintenance-config input'), true)

		expect($('.exam-date-input').value).toBe('2027-05-05T09:00')
		expect($('.talk-token-input').value).toBe('other')
		expect($('#cert-pass-percent').value).toBe('50')
	})

	it('undoing an entry while it is being saved counts as a new entry', async () => {
		let release
		const { default: axios } = await import('@nextcloud/axios')
		axios.put.mockImplementationOnce((_url, body) => new Promise((resolve) => {
			release = () => {
				server.courses[5].talk_room_token = body.talkRoomToken
				resolve({ data: {} })
			}
		}))
		await set($('.talk-token-input'), 'abc')
		await click('.talk-config', 'Save')
		$('.talk-token-input').value = ''
		$('.talk-token-input').dispatchEvent(new Event('input'))
		release()
		await flush()
		expect($('.talk-token-input').value).toBe('')
	})

	it('typing goes on while the reload is running', async () => {
		let release
		server.gate = (answer) => new Promise((resolve) => { release = () => resolve(answer) })
		await set($('[data-test="cert-linkedin"] input'), false)
		// typed, the field not left yet: only "input", no "change"
		$('#cert-pass-percent').value = '5'
		$('#cert-pass-percent').dispatchEvent(new Event('input'))
		$('.talk-token-input').value = 'half'
		$('.talk-token-input').dispatchEvent(new Event('input'))

		release()
		await flush()

		expect($('#cert-pass-percent').value).toBe('5')
		expect($('.talk-token-input').value).toBe('half')
	})

	it('a late answer of an earlier reload does not bring back the state before the second save', async () => {
		const waiting = []
		server.gate = (answer) => new Promise((resolve) => waiting.push(() => resolve(answer)))
		await set($('.maintenance-config input'), true)
		await set($('[data-test="leitner-sprint"] input'), true)
		expect(waiting).toHaveLength(2)

		waiting[1]()
		await flush()
		waiting[0]()
		await flush()

		expect($('[data-test="leitner-sprint"] input').checked).toBe(true)
		await megaTab('Lernraum')
		await megaTab('Verwaltung')
		expect($('[data-test="leitner-sprint"] input').checked).toBe(true)
	})

	it('the learning space gets the saved tools without a page reload', async () => {
		await set($('[data-test="tool-list"] input'), false)
		await click('.tool-config-section', 'Save tools')
		const saved = server.tools[5]
		expect(saved.length).toBeGreaterThan(0)

		await megaTab('Lernraum')
		expect($('[data-test="lernraum"]').textContent).toBe(JSON.stringify(saved))
	})

	it('the countdown is loaded again when the exam date changes', async () => {
		await set($('.exam-date-input'), '2027-03-01T10:00')
		await click('.exam-date-config', 'Save')
		const first = $('[data-test="countdown"]').textContent
		await set($('.exam-date-input'), '2027-04-01T10:00')
		await click('.exam-date-config', 'Save')
		expect($('[data-test="countdown"]').textContent).not.toBe(first)
	})

	it('another course starts without the entries of the one before', async () => {
		await enterDrafts()
		props.courseId = 6
		await flush()
		await megaTab('Verwaltung')

		expect($('#cert-pass-percent').value).toBe('70')
		expect($('.talk-token-input').value).toBe('')
		expect(label('Training').checked).toBe(true)
		expect(label('phishing_friday').checked).toBe(false)
	})

	it('a failed reload keeps the page and says what to do', async () => {
		await enterDrafts()
		server.failLoad = Object.assign(new Error('500'), { response: { status: 500 } })
		await set($('.maintenance-config input'), true)

		expectDrafts()
		expect($('[data-test="detail-action-error"]').textContent).toContain('Gespeichert, aber die Kursansicht konnte nicht aktualisiert werden')
	})

	it('losing the course while saving still ends on the notice, not on a form', async () => {
		server.failLoad = Object.assign(new Error('404'), { response: { status: 404 } })
		await set($('.maintenance-config input'), true)
		expect(host.querySelector('.course-tab-verwaltung')).toBeNull()
		expect(host.textContent).toContain('Dieser Kurs ist nicht verfügbar')
	})

	it('losing the instructor role opens the learning space', async () => {
		server.courses[5].is_instructor = false
		await set($('.maintenance-config input'), true)
		expect(host.querySelector('.course-tab-verwaltung')).toBeNull()
		expect($('[data-test="lernraum"]')).toBeTruthy()
	})

	it('a refused maintenance switch goes back to the stored state', async () => {
		server.failPatch = new Error('500')
		await set($('.maintenance-config input'), true)
		expect($('.maintenance-config input').checked).toBe(false)
	})
})
