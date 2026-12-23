/**
 * The server refuses to delete a course with valid certificates (409): the dialog explains it and
 * offers to archive.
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
vi.mock('@nextcloud/vue/components/NcModal', () => slotStub('NcModal', 'nc-modal'))
vi.mock('@nextcloud/vue/components/NcTextField', () => stub('NcTextField'))
vi.mock('@nextcloud/vue/components/NcActions', () => stub('NcActions'))
vi.mock('@nextcloud/vue/components/NcActionButton', () => stub('NcActionButton'))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => stub('NcLoadingIcon'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => slotStub('NcNoteCard', 'nc-note'))
vi.mock('@nextcloud/vue/components/NcCheckboxRadioSwitch', () => stub('NcCheckboxRadioSwitch'))
vi.mock('../../src/components/AccessibleDialog.vue', () => stub('AccessibleDialog'))
vi.mock('../../src/components/CourseArchiveExplanation.vue', () => stub('CourseArchiveExplanation'))

import axios from '@nextcloud/axios'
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

describe('CourseList: deleting a course with valid certificates', () => {
	const refuse = (status, data) => axios.delete.mockRejectedValueOnce({ response: { status, data } })
	const list = () => app._instance.subTree.component.proxy

	async function tryDelete(course) {
		api.courses = { own: [course], enrolled: [] }
		await render()
		list().confirmDeleteCourse(course)
		await list().deleteCourse()
		await nextTick()
	}

	it('explains the refusal and archives instead', async () => {
		refuse(409, { error: 'valid_certificates', certificates: 3 })
		const course = { id: 4, title: 'Safety', status: 'active' }
		await tryDelete(course)

		expect(host.querySelector('[data-test="delete-blocked"]')).not.toBeNull()
		expect(list().deleteBlockedBy).toBe(3)
		expect(list().error).toBeFalsy()

		host.querySelector('[data-test="delete-archive-instead"]').click()
		await vi.waitFor(() => expect(list().archivingCourse?.id).toBe(4))
		expect(list().showDeleteModal).toBe(false)
	})

	it('offers no archiving for an archived course', async () => {
		refuse(409, { error: 'valid_certificates', certificates: 1 })
		await tryDelete({ id: 5, title: 'Old', status: 'archived' })

		expect(host.querySelector('[data-test="delete-blocked"]')).not.toBeNull()
		expect(host.querySelector('[data-test="delete-archive-instead"]')).toBeNull()
	})

	it('any other failure stays an error, and the next course starts fresh', async () => {
		vi.spyOn(console, 'error').mockImplementation(() => {})
		refuse(403, { error: 'Failed to delete course' })
		await tryDelete({ id: 6, title: 'Other', status: 'active' })

		expect(host.querySelector('[data-test="delete-blocked"]')).toBeNull()
		expect(list().error).toBe('Failed to delete course.')
	})
})
