/**
 * Outside test finding 219: "Learn now" and "10 min maintenance" on "Today" did nothing. The
 * queue renders on the pools route only, and App.vue set the view without going there.
 *
 * Real App.vue, StudentDashboard and SmartQueue; everything else stubbed. From the click to the
 * visible question, and back to where the queue was started.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'

vi.hoisted(() => {
	globalThis.t = (_app, text, vars = {}) => Object.entries(vars || {}).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), String(text))
	globalThis.n = (_app, s, p, c) => (c === 1 ? s : p)
})

const { api } = vi.hoisted(() => ({ api: { calls: [], courses: { own: [], enrolled: [] }, items: [] } }))
vi.mock('@nextcloud/axios', () => ({
	default: {
		get: vi.fn((url) => {
			api.calls.push(url)
			const answers = [
				['/api/role', { role: 'student', group: 'learning-instructors' }],
				['/api/settings/personal', { onboarding_acknowledged: 'yes', gamification_enabled: false }],
				['/api/courses', api.courses],
				['/api/leitner/queue/count', { count: 2 }],
				['/api/leitner/remediation/count', { count: 1 }],
				['/api/maintenance/stats', { due_cards: 2, courses: 1, estimated_minutes: 1 }],
				['/api/leitner/queue', api.items],
				['/api/leitner/remediation', api.items],
				['/api/maintenance/queue', api.items],
			]
			const hit = answers.find(([path]) => url.endsWith(path))
			return Promise.resolve({ data: hit ? hit[1] : {} })
		}),
		post: vi.fn(() => Promise.resolve({ data: {} })),
		put: vi.fn(() => Promise.resolve({ data: {} })),
		delete: vi.fn(() => Promise.resolve({ data: {} })),
	},
}))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn(), showError: vi.fn() }))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))

const { plain } = vi.hoisted(() => ({
	plain: (name) => ({ __esModule: true, default: { name, template: `<div class="stub-${name}"><slot /></div>` } }),
}))
for (const name of ['NcAppContent', 'NcNoteCard', 'NcLoadingIcon', 'NcProgressBar']) {
	vi.doMock(`@nextcloud/vue/components/${name}`, () => plain(name))
}
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', template: '<button type="button" class="nc-btn"><slot /></button>' } }))
vi.mock('../../src/components/PoolList.vue', () => ({ default: { name: 'PoolList', props: ['initialTab'], emits: ['openSmartQueue', 'selectPool', 'tabChange'],
	template: `<div class="stub-PoolList" :data-tab="initialTab">
		<button class="pl-queue" @click="$emit('openSmartQueue')" />
		<button class="pl-shared" @click="$emit('tabChange', 'shared')" />
		<button class="pl-open" @click="$emit('selectPool', { id: 5, name: 'P', is_shared: true, permission: 'read' })" /></div>` } }))
for (const name of ['PersonalSettings', 'TrainingMode', 'QuestionList', 'LeitnerMode', 'ExamMode', 'CourseDetail',
	'AnalyticsDashboard', 'CourseList', 'StudentDetail', 'InstructorDashboard', 'AdminSettings', 'GameshowMode',
	'DuelMode', 'ArenaSelector', 'AbenteuerMode', 'SubnetCalculator', 'DnsResolver', 'FirewallBuilder',
	'PortScanner', 'RoutingTable', 'NatTable', 'WiresharkLite', 'AuthFlowSimulator', 'OnboardingIntro',
	'OnboardingRedesign', 'SkillMap', 'TeamLeadDashboard', 'VirtuProf', 'DailyChallengeCard', 'GlobalFeed',
	'CourseTimeline', 'CheatSheetExport', 'QuestionMediaPlayer',
]) {
	vi.doMock(`../../src/components/${name}.vue`, () => plain(name))
}

const Shell = { render: () => h('div') }
let host, app, router, vm

async function settle() {
	for (let i = 0; i < 10; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

async function mountApp(path) {
	const { default: App } = await import('../../src/App.vue')
	router = createRouter({
		history: createMemoryHistory(),
		routes: ['dashboard', 'courses', 'pools', 'tools', 'skill-map', 'settings', 'virtuprof']
			.map((name) => ({ path: '/' + name, name, component: Shell }))
			.concat([{ path: '/', name: 'home', component: Shell }, { path: '/courses/:id/:tab?', name: 'course-tab', component: Shell }]),
	})
	router.push('/settings')
	await router.isReady()
	await router.push(path)
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp(App)
	app.use(router)
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = globalThis.n
	app.config.warnHandler = () => {}
	vm = app.mount(host)
	await settle()
}

const click = async (selector) => {
	const el = host.querySelector(selector)
	expect(el, selector).not.toBeNull()
	el.click()
	await settle()
}
const routeName = () => router.currentRoute.value.name

beforeEach(() => {
	api.calls = []
	api.courses = { own: [], enrolled: [] }
	api.items = [{ question_id: 1, id: 1, pool_id: 5, pool_name: 'P', box: 1, text: 'Which port does DNS use?', question_type: 'single', answers: [{ id: 1, text: '53' }, { id: 2, text: '80' }] }]
	vi.spyOn(console, 'error').mockImplementation(() => {})
})
afterEach(() => {
	app?.unmount()
	host?.remove()
	vi.restoreAllMocks()
})

// Importing App.vue is slow on a loaded machine.
describe('"Today" starts the review (finding 219)', { timeout: 30000 }, () => {
	it.each([
		['.sq-start-btn:not(.maintenance-start-btn)', '/api/leitner/queue'],
		['.maintenance-start-btn', '/api/maintenance/queue'],
		['.sq-remediation-btn', '/api/leitner/remediation'],
	])('%s shows the first question', async (button, endpoint) => {
		await mountApp('/dashboard')
		await click(button)
		expect(host.querySelector('.smart-queue')).not.toBeNull()
		expect(host.textContent).toContain('Which port does DNS use?')
		expect(api.calls.some((url) => url.endsWith(endpoint))).toBe(true)
		expect(routeName()).toBe('pools')
	})

	it('leads back to "Today", and the browser\'s back button then leaves "Today"', async () => {
		api.items = []
		await mountApp('/dashboard')
		await click('.sq-start-btn')
		await click('.smart-queue .nc-btn')
		expect(routeName()).toBe('dashboard')
		expect(host.querySelector('.student-dashboard')).not.toBeNull()
		router.back()
		await settle()
		expect(routeName()).toBe('settings')
	})

	it('the browser\'s back button returns to "Today"; the queue starts again and the pools open as a list', async () => {
		await mountApp('/dashboard')
		await click('.sq-start-btn')
		router.back()
		await settle()
		expect(routeName()).toBe('dashboard')
		expect(host.querySelector('.student-dashboard')).not.toBeNull()
		// over: a pool opened from a course next (no reset on that way) must not flash the queue
		expect(vm.currentView).toBe('pools')
		await click('.sq-start-btn')
		expect(host.querySelector('.smart-queue')).not.toBeNull()
		router.back()
		await settle()
		await router.push('/pools')
		await settle()
		expect(host.querySelector('.smart-queue')).toBeNull()
		expect(host.querySelector('.stub-PoolList')).not.toBeNull()
	})

	it('started in the pool list it leads back there', async () => {
		api.items = []
		await mountApp('/pools')
		await click('.pl-queue')
		await click('.smart-queue .nc-btn')
		expect(routeName()).toBe('pools')
		expect(host.querySelector('.stub-PoolList')).not.toBeNull()
	})
})

describe('the pool list keeps its tab while a pool is open (finding 207)', { timeout: 30000 }, () => {
	it('hands the last tab back to the remounted list', async () => {
		await mountApp('/pools')
		await click('.pl-shared')
		await click('.pl-open')
		expect(host.querySelector('.stub-PoolList')).toBeNull()
		await click('.pool-view-header .nc-btn')
		expect(host.querySelector('.stub-PoolList').getAttribute('data-tab')).toBe('shared')
	})
})

describe('"Today" → Tools (finding 201)', { timeout: 30000 }, () => {
	const course = (id, extra = {}) => ({ id, title: 'K' + id, member_role: 'student', mode_config: {}, enabled_tools: null, ...extra })

	it('opens the tools of the only course that offers some; notices do not count', async () => {
		api.courses = { own: [], enrolled: [course(7), course(8, { mode_config: { tools: false } }), course(9, { course_type: 'notice' })] }
		await mountApp('/dashboard')
		expect(host.querySelector('[data-test="tools-link"]').textContent.trim()).toBe('Werkzeuge')
		await click('[data-test="tools-link"]')
		expect(router.currentRoute.value.fullPath).toBe('/courses/7/tools')
	})

	it('with several courses the label says that a course comes first', async () => {
		api.courses = { own: [course(3)], enrolled: [course(7)] }
		await mountApp('/dashboard')
		expect(host.querySelector('[data-test="tools-link"]').textContent.trim()).toBe('Kurs für Werkzeuge wählen')
		await click('[data-test="tools-link"]')
		expect(routeName()).toBe('courses')
	})
})
