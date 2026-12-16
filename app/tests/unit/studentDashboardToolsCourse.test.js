/**
 * "Heute" offered the "Werkzeuge" link whenever the admin allowed any tool, also to a learner
 * whose courses all switch the tools off (mode_config.tools = false or no tool selected). The
 * link now follows the learner's courses through courseToolIds(), the rule of every other view.
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'

vi.hoisted(() => {
	globalThis.t = (_app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), String(text))
	globalThis.n = (_app, s, p, c) => (c === 1 ? s : p)
})

const { api } = vi.hoisted(() => ({ api: { courses: { own: [], enrolled: [] } } }))
vi.mock('@nextcloud/axios', () => ({
	default: {
		get: vi.fn((url) => Promise.resolve({ data: url.endsWith('/api/courses') ? api.courses : {} })),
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

async function render(props = {}) {
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp({ render: () => h(StudentDashboard, { toolsAvailable: true, enabledTools: ['subnet', 'dns'], ...props }) })
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = globalThis.n
	app.config.warnHandler = () => {}
	app.mount(host)
	for (let i = 0; i < 6; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

function toolsLink() {
	return [...host.querySelectorAll('.link-btn')].find((b) => b.textContent.trim() === 'Werkzeuge') || null
}

afterEach(() => {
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
	})

	it('is not offered when the admin allows no tool', async () => {
		api.courses = { own: [], enrolled: [] }
		await render({ toolsAvailable: false, enabledTools: [] })
		expect(toolsLink()).toBeNull()
	})
})
