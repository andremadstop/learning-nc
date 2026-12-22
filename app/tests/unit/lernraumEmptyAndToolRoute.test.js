/**
 * Outside test findings in the course's Lernraum (real CourseTabLernraum, real router):
 *  206: with every learning mode, the material and the tools off a learner saw a blank page;
 *  215: a reload always opened the first tool; the chosen one is now in the address (?tool=).
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'

vi.hoisted(() => {
	globalThis.t = (_app, text) => String(text)
	globalThis.n = (_app, s, p, c) => (c === 1 ? s : p)
})
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
vi.mock('@nextcloud/auth', () => ({ getCurrentUser: vi.fn(() => ({ uid: 'learner' })) }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), getFilePickerBuilder: vi.fn() }))

const { plain } = vi.hoisted(() => ({
	plain: (name) => ({ __esModule: true, default: { name, template: `<div class="stub-${name}"><slot /></div>` } }),
}))
for (const name of ['NcCheckboxRadioSwitch', 'NcLoadingIcon', 'NcModal', 'NcNoteCard']) {
	vi.doMock(`@nextcloud/vue/components/${name}`, () => plain(name))
}
vi.doMock('@nextcloud/vue/components/NcEmptyContent', () => ({ default: { name: 'NcEmptyContent', props: ['name'], template: '<div>{{ name }}<slot name="description" /></div>' } }))
vi.doMock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', template: '<button type="button"><slot /></button>' } }))
for (const name of ['CourseKnowledgeImport', 'CourseMaterials', 'AuthFlowSimulator', 'DnsResolver', 'ExamMode',
	'FirewallBuilder', 'KnowledgeModeration', 'LeitnerMode', 'NatTable', 'PortScanner', 'RoutingTable', 'NoticeHeader',
	'SubnetCalculator', 'TrainingMode', 'WiresharkLite', 'VideoPlayer', 'VideoConsentOverlay', 'MaterialReader']) {
	vi.doMock(`../../src/components/${name}.vue`, () => plain(name))
}

const axios = (await import('@nextcloud/axios')).default
const CourseTabLernraum = (await import('../../src/components/CourseTabLernraum.vue')).default

const ALL_OFF = { training: false, leitner: false, exam: false, tools: false }
const Shell = { render: () => h('div') }
let app, host, router

async function flush() {
	for (let i = 0; i < 8; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

async function mount({ videos = () => Promise.resolve({ data: { videos: [] } }), path = '/courses/7/lernraum', course = {}, props = {} } = {}) {
	axios.get.mockImplementation((url) => (url.includes('/video-progress/course/') ? videos() : Promise.resolve({ data: {} })))
	router = createRouter({ history: createMemoryHistory(), routes: [
		{ path: '/courses', name: 'courses', component: Shell },
		{ path: '/courses/:id/:tab?', name: 'course-tab', component: Shell },
	] })
	await router.push('/courses')
	await router.push(path)
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp({
		// CourseDetail's part: the leaf follows the address, a changed leaf is pushed
		computed: { tab() { return String(this.$route.params.tab || '') } },
		render() {
			return h(CourseTabLernraum, {
				courseId: 7,
				course: { id: 7, mode_config: ALL_OFF, ...course },
				userRole: 'student',
				activeTab: this.tab,
				onTabChange: (tab) => router.push({ name: 'course-tab', params: { id: '7', tab } }),
				...props,
			})
		},
	})
	app.use(router)
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = globalThis.n
	app.config.warnHandler = () => {}
	app.mount(host)
	await flush()
}
const q = (sel) => host.querySelector(`[data-test="${sel}"]`)

afterEach(() => {
	app?.unmount()
	host?.remove()
	vi.clearAllMocks()
})

describe('an empty Lernraum explains itself (finding 206)', () => {
	it('says that nothing is offered yet, but not before the content is loaded', async () => {
		let release
		await mount({ videos: () => new Promise((resolve) => { release = () => resolve({ data: { videos: [] } }) }) })
		expect(q('lernraum-nothing-offered')).toBeNull()
		expect(host.querySelector('.stub-NcLoadingIcon')).not.toBeNull()
		release()
		await flush()
		expect(q('lernraum-nothing-offered').textContent).toContain('Noch keine Lernangebote')
		expect(host.querySelector('[role="tablist"]')).toBeNull()
	})

	it('a failed load is no "nothing offered"; trying again loads the content', async () => {
		let answer = () => Promise.reject({ response: { status: 500 } })
		await mount({ videos: () => answer() })
		expect(q('lernraum-nothing-offered')).toBeNull()
		expect(q('lernraum-load-failed')).not.toBeNull()
		answer = () => Promise.resolve({ data: { videos: [{ id: 1, source_type: 'document', title: 'Doc' }] } })
		q('lernraum-load-failed').querySelector('button').click()
		await flush()
		expect(q('lernraum-load-failed')).toBeNull()
		expect(host.textContent).toContain('Doc')
	})

	it('is not shown when the course offers something, nor to its instructor', async () => {
		await mount({ course: { mode_config: { ...ALL_OFF, training: true } } })
		expect(q('lernraum-nothing-offered')).toBeNull()
		app.unmount()
		host.remove()
		await mount({ props: { actsAsInstructor: true } })
		expect(q('lernraum-nothing-offered')).toBeNull()
	})
})

describe('the chosen tool is in the address (finding 215)', () => {
	const course = { mode_config: { ...ALL_OFF, training: true, tools: true }, enabled_tools: ['subnet', 'dns', 'nat'] }
	const pill = (text) => [...host.querySelectorAll('.sim-nav__item, .lernraum-pill, .course-tool-chip')].find((b) => b.textContent.includes(text))

	it('opens the tool the address names', async () => {
		await mount({ course, path: '/courses/7/tools?tool=dns' })
		expect(host.querySelector('.stub-DnsResolver')).not.toBeNull()
	})

	it('a tool the course does not offer opens the first one and is corrected in the address', async () => {
		await mount({ course, path: '/courses/7/tools?tool=wireshark' })
		expect(host.querySelector('.stub-WiresharkLite')).toBeNull()
		expect(host.querySelector('.stub-SubnetCalculator')).not.toBeNull()
		expect(router.currentRoute.value.query.tool).toBe('subnet')
	})

	it('choosing tools replaces the address; one step back leaves the tools', async () => {
		await mount({ course, path: '/courses/7/tools' })
		pill('NAT').click()
		await flush()
		pill('DNS').click()
		await flush()
		expect(host.querySelector('.stub-DnsResolver')).not.toBeNull()
		expect(router.currentRoute.value.fullPath).toBe('/courses/7/tools?tool=dns')
		router.back()
		await flush()
		expect(router.currentRoute.value.name).toBe('courses')
	})

	it('a tool opened from the training tab is in the address, and leaving the tools drops it', async () => {
		await mount({ course, path: '/courses/7/training' })
		pill('NAT').click()
		await flush()
		expect(host.querySelector('.stub-NatTable')).not.toBeNull()
		expect(router.currentRoute.value.fullPath).toBe('/courses/7/tools?tool=nat')
		router.back()
		await flush()
		expect(router.currentRoute.value.fullPath).toBe('/courses/7/training')
		expect(pill('Training').classList.contains('active')).toBe(true)
	})
})
