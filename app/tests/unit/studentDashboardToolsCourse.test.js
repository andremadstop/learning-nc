/**
 * "Heute" offered the "Werkzeuge" link whenever the admin allowed any tool, also to a learner
 * whose courses all switch the tools off (mode_config.tools = false or no tool selected). The
 * link now follows the learner's courses through courseToolIds(), the rule of every other view.
 * It is decided once the courses are loaded, so it does not show and then vanish.
 *
 * The timeline read `r.data.courses || r.data` from GET /api/courses, which is {own, enrolled}:
 * no array, so it never appeared. It reads the learner's enrolled courses now.
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'

vi.hoisted(() => {
	globalThis.t = (_app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), String(text))
	globalThis.n = (_app, s, p, c) => (c === 1 ? s : p)
})

const { api } = vi.hoisted(() => ({ api: { courses: { own: [], enrolled: [] }, coursesPending: null } }))
vi.mock('@nextcloud/axios', () => ({
	default: {
		get: vi.fn((url) => {
			if (url.endsWith('/api/courses')) {
				return api.coursesPending ? api.coursesPending.then(() => ({ data: api.courses })) : Promise.resolve({ data: api.courses })
			}
			return Promise.resolve({ data: {} })
		}),
		post: vi.fn(() => Promise.resolve({ data: {} })),
	},
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))

const { stub } = vi.hoisted(() => ({ stub: (name) => ({ default: { name, template: '<div />' } }) }))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => stub('NcLoadingIcon'))
vi.mock('../../src/components/DailyChallengeCard.vue', () => stub('DailyChallengeCard'))
vi.mock('../../src/components/GlobalFeed.vue', () => stub('GlobalFeed'))
vi.mock('../../src/components/CourseTimeline.vue', () => stub('CourseTimeline'))
vi.mock('../../src/components/CheatSheetExport.vue', () => stub('CheatSheetExport'))

import StudentDashboard from '../../src/components/StudentDashboard.vue'

let host, app

async function flush() {
	for (let i = 0; i < 6; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

let linkAtFirstRender

async function render(props = {}) {
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp({ render: () => h(StudentDashboard, { toolsAvailable: true, enabledTools: ['subnet', 'dns'], ...props }) })
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = globalThis.n
	app.config.warnHandler = () => {}
	app.mount(host)
	// the DOM of the first render, before any data is loaded
	linkAtFirstRender = toolsLink()
	for (let i = 0; i < 6; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

function toolsLink() {
	return host.querySelector('[data-test="tools-link"]')
}

afterEach(() => {
	api.coursesPending = null
	app?.unmount()
	host?.remove()
})

describe('Heute: the tools link follows the learner\'s courses', () => {
	it('is not offered when every course switches the tools off', async () => {
		api.courses = {
			own: [],
			enrolled: [
				{ id: 1, member_role: 'student', mode_config: { tools: false }, enabled_tools: null },
				{ id: 2, member_role: 'student', mode_config: { tools: true }, enabled_tools: [] },
			],
		}
		await render()
		expect(toolsLink()).toBeNull()
	})

	it('is offered when one course offers a tool the admin allows', async () => {
		api.courses = {
			own: [],
			enrolled: [
				{ id: 1, member_role: 'student', mode_config: { tools: false }, enabled_tools: null },
				{ id: 2, member_role: 'student', mode_config: { tools: true }, enabled_tools: ['dns'] },
			],
		}
		await render()
		expect(toolsLink()).not.toBeNull()
	})

	it('a course tool the admin does not allow does not count', async () => {
		api.courses = { own: [], enrolled: [{ id: 2, member_role: 'student', mode_config: { tools: true }, enabled_tools: ['nat'] }] }
		await render()
		expect(toolsLink()).toBeNull()
	})

	it('without courses it stays as before: offered while the admin allows tools', async () => {
		api.courses = { own: [], enrolled: [] }
		await render()
		expect(toolsLink()).not.toBeNull()
		expect(toolsLink().textContent.trim()).toBe('Kurs für Werkzeuge wählen')
	})

	it('is not offered to a learner who only has notices', async () => {
		api.courses = { own: [], enrolled: [{ id: 3, member_role: 'student', course_type: 'notice', mode_config: {}, enabled_tools: null }] }
		await render()
		expect(toolsLink()).toBeNull()
	})

	it('is not offered when the admin allows no tool', async () => {
		api.courses = { own: [], enrolled: [] }
		await render({ toolsAvailable: false, enabledTools: [] })
		expect(toolsLink()).toBeNull()
	})
})

describe('Heute: the tools link waits for the courses', () => {
	it('is not in the first render, before anything is loaded', async () => {
		api.courses = { own: [], enrolled: [{ id: 1, member_role: 'student', mode_config: { tools: false }, enabled_tools: null }] }
		await render()
		expect(linkAtFirstRender).toBeNull()
		expect(toolsLink()).toBeNull()
	})

	it('is not shown while the courses load, so it does not flicker away', async () => {
		api.courses = { own: [], enrolled: [{ id: 1, member_role: 'student', mode_config: { tools: false }, enabled_tools: null }] }
		let release
		api.coursesPending = new Promise((resolve) => { release = resolve })
		await render()
		// "Heute" waits for all its data (the courses included) before it shows its widgets
		expect(host.querySelector('.loading-container')).not.toBeNull()
		expect(toolsLink()).toBeNull()
		release()
		await flush()
		expect(toolsLink()).toBeNull()
	})

	it('appears once the courses are loaded and one offers a tool', async () => {
		api.courses = { own: [], enrolled: [{ id: 2, member_role: 'student', mode_config: { tools: true }, enabled_tools: ['dns'] }] }
		let release
		api.coursesPending = new Promise((resolve) => { release = resolve })
		await render()
		// "Heute" waits for all its data (the courses included) before it shows its widgets
		expect(host.querySelector('.loading-container')).not.toBeNull()
		expect(toolsLink()).toBeNull()
		release()
		await flush()
		expect(toolsLink()).not.toBeNull()
	})
})

describe('Heute: the timeline shows the learner\'s enrolled courses', () => {
	const timeline = () => host.querySelector('.dashboard-timeline-section')

	it('appears for a course the learner is enrolled in', async () => {
		api.courses = { own: [], enrolled: [{ id: 4, title: 'Course A', member_role: 'student', course_type: 'course' }] }
		await render()
		expect(timeline()).not.toBeNull()
		expect(timeline().textContent).toContain('Course A')
	})

	it('offers a choice between two enrolled courses', async () => {
		api.courses = {
			own: [{ id: 9, title: 'Own' }],
			enrolled: [
				{ id: 4, title: 'Course A', member_role: 'student' },
				{ id: 5, title: 'Course B', member_role: 'student' },
			],
		}
		await render()
		const options = [...host.querySelectorAll('.timeline-course-select option')].map((o) => o.textContent.trim())
		expect(options).toEqual(['Course A', 'Course B'])
	})

	it('leaves out courses the user teaches and notices', async () => {
		api.courses = {
			own: [{ id: 9, title: 'Own' }],
			enrolled: [
				{ id: 4, title: 'Co-taught', member_role: 'instructor' },
				{ id: 6, title: 'Notice', member_role: 'student', course_type: 'notice' },
			],
		}
		await render()
		expect(timeline()).toBeNull()
	})
})

describe('the timeline gets the exam date from the course list', () => {
	// The timeline used to ask GET /api/readiness/{id} for the date, which answers 400 for a
	// course without one; the enrolled course already carries exam_date.
	it('passes the selected course\'s exam date, and nothing for a course without one', async () => {
		api.courses = { own: [], enrolled: [
			{ id: 1, title: 'A', member_role: 'student', exam_date: '2027-01-15', mode_config: {}, enabled_tools: null },
			{ id: 2, title: 'B', member_role: 'student', exam_date: null, mode_config: {}, enabled_tools: null },
		] }
		await render()
		const timeline = () => host.querySelector('[course-id]')
		expect(timeline().getAttribute('course-id')).toBe('1')
		expect(timeline().getAttribute('exam-date')).toBe('2027-01-15')

		host.querySelector('select').value = '2'
		host.querySelector('select').dispatchEvent(new Event('change'))
		await flush()
		expect(timeline().getAttribute('course-id')).toBe('2')
		expect(timeline().getAttribute('exam-date') ?? '').toBe('')
	})
})
