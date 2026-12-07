/**
 * The Tutor tab follows GET /api/tutor/state read by App.vue itself, not the VirtuProf dock:
 * with the dock off (virtuprof_enabled = no) an available tutor still shows its tab.
 * Same harness as AppGamificationFlag.test.js: the real App.vue, children stubbed.
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'

vi.hoisted(() => {
	globalThis.t = (_app, text) => String(text)
	globalThis.n = (_app, s, p, c) => (c === 1 ? s : p)
})

const { api } = vi.hoisted(() => ({ api: { tutor: {} } }))
vi.mock('@nextcloud/axios', () => ({
	default: {
		get: vi.fn((url) => {
			if (url.endsWith('/api/role')) {
				return Promise.resolve({ data: { role: 'student', group: 'learning-instructors' } })
			}
			if (url.endsWith('/api/settings/personal')) {
				return Promise.resolve({ data: { onboarding_acknowledged: 'yes', virtuprof_enabled: 'no' } })
			}
			if (url.endsWith('/api/tutor/state')) {
				return Promise.resolve({ data: api.tutor })
			}
			return Promise.resolve({ data: {} })
		}),
		post: vi.fn(() => Promise.resolve({ data: {} })),
		put: vi.fn(() => Promise.resolve({ data: {} })),
		delete: vi.fn(() => Promise.resolve({ data: {} })),
	},
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))

const { plain } = vi.hoisted(() => ({
	plain: (name) => ({ default: { name, template: '<div><slot /></div>' } }),
}))
vi.mock('@nextcloud/vue/components/NcAppContent', () => plain('NcAppContent'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => plain('NcNoteCard'))
vi.mock('@nextcloud/vue/components/NcButton', () => plain('NcButton'))
for (const name of ['PersonalSettings', 'PoolList', 'TrainingMode', 'QuestionList', 'LeitnerMode', 'ExamMode',
	'AnalyticsDashboard', 'CourseList', 'CourseDetail', 'StudentDetail', 'InstructorDashboard', 'SmartQueue',
	'AdminSettings', 'GameshowMode', 'DuelMode', 'ArenaSelector', 'AbenteuerMode', 'SubnetCalculator', 'DnsResolver',
	'FirewallBuilder', 'PortScanner', 'RoutingTable', 'NatTable', 'WiresharkLite', 'AuthFlowSimulator',
	'OnboardingIntro', 'OnboardingRedesign', 'SkillMap', 'StudentDashboard', 'TeamLeadDashboard',
]) {
	vi.doMock(`../../src/components/${name}.vue`, () => plain(name))
}
vi.doMock('../../src/components/VirtuProf.vue', () => ({ __esModule: true, ...plain('VirtuProf') }))

const Shell = { render: () => h('div') }
let host, app

async function settle() {
	for (let i = 0; i < 6; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

async function mountApp() {
	const { default: App } = await import('../../src/App.vue')
	const router = createRouter({
		history: createMemoryHistory(),
		routes: ['dashboard', 'courses', 'pools', 'tools', 'skill-map', 'settings', 'virtuprof']
			.map((name) => ({ path: '/' + name, name, component: Shell }))
			.concat([{ path: '/', name: 'home', component: Shell }, { path: '/courses/:id/:tab?', name: 'course-tab', component: Shell }]),
	})
	router.push('/dashboard')
	await router.isReady()
	const pinia = createPinia()
	setActivePinia(pinia)
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp(App)
	app.use(pinia)
	app.use(router)
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = globalThis.n
	app.config.warnHandler = () => {}
	const vm = app.mount(host)
	await settle()
	return vm
}

const tutorTab = () => [...host.querySelectorAll('.main-nav-btn')].find((b) => b.textContent.trim() === 'Tutor')

afterEach(() => {
	app?.unmount()
	host?.remove()
	vi.restoreAllMocks()
})

describe('App.vue: the Tutor tab does not wait for the VirtuProf dock', () => {
	it('shows the tab with the dock off when the state says available', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.tutor = { available: true }
		const vm = await mountApp()
		expect(vm.showVirtuProfDock).toBe(false)
		expect(tutorTab()).toBeTruthy()
	})

	it('keeps the tab for consent_required (the learner can resolve it)', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.tutor = { available: false, reason: 'consent_required' }
		await mountApp()
		expect(tutorTab()).toBeTruthy()
	})

	it('hides the tab when the tutor is disabled', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.tutor = { available: false, reason: 'disabled' }
		await mountApp()
		expect(tutorTab()).toBeFalsy()
	})

	it('hides the tab when the AI is unavailable', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.tutor = { available: false, reason: 'ai_unavailable' }
		await mountApp()
		expect(tutorTab()).toBeFalsy()
	})

	it('reacts to a later change: dock reports AI on, state now available', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.tutor = { available: false, reason: 'disabled' }
		const vm = await mountApp()
		expect(tutorTab()).toBeFalsy()
		api.tutor = { available: true }
		vm.handleVirtuProfAiChange(true)
		await settle()
		expect(tutorTab()).toBeTruthy()
	})
})
