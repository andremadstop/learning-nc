/**
 * The course card of an enrolled course named the instructor by user id ("by t.mueller7"). It now
 * shows the display name the course list carries (instructor_display_name) and falls back to the
 * id for a list from an older server.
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

async function render() {
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp({ render: () => h(CourseList, { userRole: 'student' }) })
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
})

describe('CourseList: the instructor by name', () => {
	it('shows the display name, and the id when the list has none', async () => {
		api.courses = {
			own: [],
			enrolled: [
				{ id: 1, title: 'First', instructor_id: 't.mueller7', instructor_display_name: 'Tina Müller', member_role: 'student' },
				{ id: 2, title: 'Second', instructor_id: 'olduser', member_role: 'student' },
			],
		}
		await render()

		const text = host.textContent
		expect(text).toContain('by Tina Müller')
		expect(text).not.toContain('t.mueller7')
		expect(text).toContain('by olduser')
	})
})
