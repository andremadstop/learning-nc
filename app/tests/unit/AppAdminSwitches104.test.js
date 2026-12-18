/**
 * GitHub #104: the admin switches the assistant (VirtuProf) and the introduction off for
 * everyone. Both reach the frontend through GET /api/settings/personal next to the user's own
 * choice; App.vue shows the assistant only when both are on, opens no introduction when the
 * admin switched it off, and reopens it from the personal settings on request.
 *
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

const { api } = vi.hoisted(() => ({ api: { personal: {} } }))
vi.mock('@nextcloud/axios', () => ({
	default: {
		get: vi.fn((url) => {
			if (url.endsWith('/api/role')) {
				return Promise.resolve({ data: { role: 'student', group: 'learning-instructors' } })
			}
			if (url.endsWith('/api/settings/personal')) {
				return Promise.resolve({ data: api.personal })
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

async function mountApp(path) {
	const { default: App } = await import('../../src/App.vue')
	const router = createRouter({
		history: createMemoryHistory(),
		routes: ['dashboard', 'courses', 'pools', 'tools', 'skill-map', 'settings', 'virtuprof']
			.map((name) => ({ path: '/' + name, name, component: Shell }))
			.concat([{ path: '/', name: 'home', component: Shell }, { path: '/courses/:id/:tab?', name: 'course-tab', component: Shell }]),
	})
	router.push(path)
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

afterEach(() => {
	app?.unmount()
	host?.remove()
	vi.restoreAllMocks()
	try { window.localStorage.clear() } catch { /* ignore */ }
})

describe('App.vue: the admin switch for the assistant (GitHub #104)', () => {
	it('hides the assistant when the admin switched it off, whatever the user chose', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.personal = { virtuprof_enabled: 'yes', virtuprof_available: false, onboarding_acknowledged: 'yes' }
		const vm = await mountApp('/dashboard')
		expect(vm.virtuProfAvailable).toBe(false)
		expect(vm.showVirtuProfDock).toBe(false)
		expect(host.querySelector('.app-virtuprof-dock')).toBeNull()
	})

	it('shows it when the admin switch is on or missing (instances from before #104)', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.personal = { virtuprof_enabled: 'yes', onboarding_acknowledged: 'yes' }
		const vm = await mountApp('/dashboard')
		expect(vm.virtuProfAvailable).toBe(true)
		expect(vm.showVirtuProfDock).toBe(true)
	})

	it('a bookmark to /virtuprof goes to the start page when the assistant is off', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.personal = { virtuprof_enabled: 'yes', virtuprof_available: false, onboarding_acknowledged: 'yes' }
		const vm = await mountApp('/virtuprof')
		expect(vm.mainView).not.toBe('virtuprof-fullscreen')
		expect(vm.$route.name).toBe('dashboard')
	})
})

describe('App.vue: the admin switch for the introduction (GitHub #104)', () => {
	it('opens no introduction for a new user when the admin switched it off', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.personal = { onboarding_acknowledged: 'no', onboarding_enabled: false }
		const vm = await mountApp('/dashboard')
		expect(vm.showOnboarding).toBe(false)
		expect(vm.showInstructorOnboarding).toBe(false)
	})

	it('still opens it for a new user when the switch is on', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.personal = { onboarding_acknowledged: 'no' }
		const vm = await mountApp('/dashboard')
		expect(vm.showOnboarding).toBe(true)
		expect(vm.onboardingReplay).toBe(false)
	})

	it('reopens the introduction as a replay from the personal settings', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.personal = { onboarding_acknowledged: 'yes' }
		const vm = await mountApp('/settings')
		expect(vm.showOnboarding).toBe(false)
		vm.restartOnboarding()
		expect(vm.showOnboarding).toBe(true)
		expect(vm.onboardingReplay).toBe(true)
		vm.onOnboardingDone()
		expect(vm.showOnboarding).toBe(false)
		expect(vm.onboardingReplay).toBe(false)
	})

	it('does not reopen it when the admin switched the introduction off', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.personal = { onboarding_acknowledged: 'yes', onboarding_enabled: false }
		const vm = await mountApp('/settings')
		vm.restartOnboarding()
		expect(vm.showOnboarding).toBe(false)
	})
})

describe('App.vue: review fixes for GitHub #104', () => {
	it('opens the replay when Nextcloud\'s settings page linked here with ?intro=replay', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.personal = { onboarding_acknowledged: 'yes' }
		window.history.replaceState(null, '', '/?intro=replay')
		try {
			const vm = await mountApp('/dashboard')
			expect(vm.showOnboarding).toBe(true)
			expect(vm.onboardingReplay).toBe(true)
		} finally {
			window.history.replaceState(null, '', '/')
		}
	})

	it('?intro=replay leaves a new user the full first-run introduction', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.personal = { onboarding_acknowledged: 'no' }
		window.history.replaceState(null, '', '/?intro=replay')
		try {
			const vm = await mountApp('/dashboard')
			expect(vm.showOnboarding).toBe(true)
			expect(vm.onboardingReplay).toBe(false)
		} finally {
			window.history.replaceState(null, '', '/')
		}
	})

	it('a chat refused by the admin switch hides what needs the assistant, and switching it back on restores the dock', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.personal = { virtuprof_enabled: 'yes', onboarding_acknowledged: 'yes' }
		const vm = await mountApp('/dashboard')
		vm.applyAdminSwitches({ virtuProfAvailable: false, onboardingEnabled: true })
		const { useVirtuProfStore } = await import('../../src/stores/virtuProfStore.js')
		expect(useVirtuProfStore().assistantAvailable).toBe(false)
		expect(vm.virtuProfEnabled).toBe(true)
		vm.applyAdminSwitches({ virtuProfAvailable: true, onboardingEnabled: true })
		expect(vm.showVirtuProfDock).toBe(true)
	})

	it('applies switches saved on the in-app admin page without a reload', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.personal = { virtuprof_enabled: 'yes', onboarding_acknowledged: 'yes' }
		const vm = await mountApp('/dashboard')
		expect(vm.showVirtuProfDock).toBe(true)
		vm.applyAdminSwitches({ virtuProfAvailable: false, onboardingEnabled: false })
		expect(vm.showVirtuProfDock).toBe(false)
		expect(vm.onboardingEnabled).toBe(false)
	})

	it('tells the views whether the assistant is there (explain button, direct duel challenge)', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		api.personal = { virtuprof_enabled: 'yes', virtuprof_available: false, onboarding_acknowledged: 'yes' }
		await mountApp('/dashboard')
		const { useVirtuProfStore } = await import('../../src/stores/virtuProfStore.js')
		const store = useVirtuProfStore()
		expect(store.dockVisible).toBe(false)
		expect(store.assistantAvailable).toBe(false)
	})

	it('gives a Nextcloud admin the admin tour and everyone else the server role', async () => {
		const { default: App } = await import('../../src/App.vue')
		const role = (isNextcloudAdmin, userRole) => App.computed.onboardingTourRole.call({ isNextcloudAdmin, userRole })
		expect(role(true, 'instructor')).toBe('admin')
		expect(role(false, 'instructor')).toBe('instructor')
		expect(role(false, 'student')).toBe('student')
	})
})

