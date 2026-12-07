/**
 * "Back to the tutor": the button shows only while the tutor sent the learner elsewhere.
 * Same harness as AppTutorTab.test.js (real App.vue, children stubbed).
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'

vi.hoisted(() => {
	globalThis.t = (_app, text) => String(text)
	globalThis.n = (_app, s, p, c) => (c === 1 ? s : p)
})

const { api } = vi.hoisted(() => ({ api: { tutor: { available: true, courses: [] } } }))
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
vi.mock('@nextcloud/vue/components/NcButton', async () => {
	const { defineComponent, h: hh } = await import('vue')
	return {
		default: defineComponent({
			name: 'NcButton',
			setup(_p, { slots, attrs }) {
				return () => hh('button', attrs, slots.default?.())
			},
		}),
	}
})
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
let host, app, router

async function settle() {
	for (let i = 0; i < 6; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

async function mountApp() {
	const { default: App } = await import('../../src/App.vue')
	router = createRouter({
		history: createMemoryHistory(),
		routes: ['dashboard', 'courses', 'pools', 'tools', 'skill-map', 'settings', 'virtuprof', 'tutor']
			.map((name) => ({ path: '/' + name, name, component: Shell }))
			.concat([{ path: '/', name: 'home', component: Shell }, { path: '/courses/:id/:tab?', name: 'course-tab', component: Shell }]),
	})
	router.push('/skill-map')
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
	app.mount(host)
	await settle()
}

const backBtn = () => [...host.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Back to the tutor')

afterEach(async () => {
	const { clearTutorReturn } = await import('../../src/utils/tutorReturn.js')
	clearTutorReturn()
	app?.unmount()
	host?.remove()
	vi.restoreAllMocks()
})

describe('App.vue: back to the tutor', () => {
	it('shows no button without a tutor return', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		await mountApp()
		expect(backBtn()).toBeUndefined()
	})

	it('shows the button away from the tutor and a click goes to the tutor', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		await mountApp()
		const { setTutorReturn } = await import('../../src/utils/tutorReturn.js')
		setTutorReturn(9)
		await settle()
		expect(backBtn()).toBeTruthy()
		backBtn().click()
		await settle()
		expect(router.currentRoute.value.name).toBe('tutor')
		expect(backBtn()).toBeUndefined()
	})
})
