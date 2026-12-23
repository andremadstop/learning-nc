/**
 * The course card says how many learners hold a valid certificate and leads to who does not.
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
		get: vi.fn(() => Promise.resolve({ data: api.courses })),
		post: vi.fn(() => Promise.resolve({ data: {} })),
		put: vi.fn(() => Promise.resolve({ data: {} })),
		delete: vi.fn(() => Promise.resolve({ data: {} })),
	},
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn(), showError: vi.fn() }))

const { stub, slotStub } = vi.hoisted(() => ({
	stub: (name) => ({ default: { name, template: '<div />' } }),
	slotStub: (name, cls) => ({ default: { name, template: `<div class="${cls}"><slot /></div>` } }),
}))
vi.mock('@nextcloud/vue/components/NcButton', () => slotStub('NcButton', 'nc-button'))
vi.mock('@nextcloud/vue/components/NcEmptyContent', () => stub('NcEmptyContent'))
vi.mock('@nextcloud/vue/components/NcModal', () => stub('NcModal'))
vi.mock('@nextcloud/vue/components/NcTextField', () => stub('NcTextField'))
vi.mock('@nextcloud/vue/components/NcActions', () => stub('NcActions'))
vi.mock('@nextcloud/vue/components/NcActionButton', () => stub('NcActionButton'))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => stub('NcLoadingIcon'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => slotStub('NcNoteCard', 'nc-note'))
vi.mock('@nextcloud/vue/components/NcCheckboxRadioSwitch', () => stub('NcCheckboxRadioSwitch'))
vi.mock('../../src/components/AccessibleDialog.vue', () => stub('AccessibleDialog'))
vi.mock('../../src/components/CourseArchiveExplanation.vue', () => stub('CourseArchiveExplanation'))

import CourseList from '../../src/components/CourseList.vue'

let host, app

const selected = vi.fn()

async function render(props = {}) {
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp({ render: () => h(CourseList, { userRole: 'instructor', onSelectCourse: selected, ...props }) })
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = globalThis.n
	app.config.warnHandler = () => {}
	app.mount(host)
	for (let i = 0; i < 6; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

afterEach(() => {
	app?.unmount()
	host?.remove()
	selected.mockClear()
})

const button = () => host.querySelector('[data-test="course-certificates"]')
const course = { id: 4, title: 'Safety', status: 'active', cert_enabled: true, member_count: 5, learner_count: 4, certified_count: 3 }

describe('CourseList: valid certificates on the card', () => {
	it('shows the figures and opens the completion page, once', async () => {
		api.courses = { own: [course], enrolled: [] }
		await render()
		expect(button().textContent.trim()).toBe('Zertifikat gültig: 3 von 4')
		button().click()
		expect(selected.mock.calls).toEqual([[course, 'summary']])
	})

	it('also for a colleague who teaches the course', async () => {
		api.courses = { own: [], enrolled: [{ ...course, member_role: 'instructor' }] }
		await render()
		expect(button()).toBeTruthy()
	})

	it('is absent without figures, without learners and in the student view', async () => {
		const { learner_count: _l, certified_count: _c, ...plain } = course
		api.courses = { own: [plain, { ...course, id: 5, learner_count: 0, certified_count: 0 }], enrolled: [] }
		await render()
		expect(button()).toBeNull()
		app.unmount()
		host.remove()
		api.courses = { own: [course], enrolled: [] }
		await render({ userRole: 'student', studentViewActive: true })
		expect(button()).toBeNull()
	})

	it('names members with a disabled account apart, only when there are any', async () => {
		api.courses = { own: [{ ...course, disabled_count: 2 }, { ...course, id: 5, disabled_count: 0 }], enrolled: [] }
		await render()
		const metas = [...host.querySelectorAll('.course-meta')].map((el) => el.textContent.replace(/\s+/g, ' '))
		expect(metas[0]).toContain('5 members · 2 mit deaktiviertem Konto')
		expect(metas[1]).not.toContain('deaktiviert')
	})
})
