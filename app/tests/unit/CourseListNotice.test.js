import { beforeEach, describe, expect, it, vi } from 'vitest'
import axios from '@nextcloud/axios'

// Course type "notice" in the create dialog: a third profile, a deadline (10 days preselected),
// no course group, and the request carries profile=notice with deadlineDays. Cards of notice
// courses show the badge "Aushang".

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url, p = {}) => url.replace(/\{(\w+)\}/g, (_, k) => String(p[k]))) }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn(), showError: vi.fn() }))

const { stub } = vi.hoisted(() => ({ stub: (name) => ({ default: { name, template: '<div><slot /></div>' } }) }))
vi.mock('@nextcloud/vue/components/NcButton', () => stub('NcButton'))
vi.mock('@nextcloud/vue/components/NcModal', () => stub('NcModal'))
vi.mock('@nextcloud/vue/components/NcTextField', () => stub('NcTextField'))
vi.mock('@nextcloud/vue/components/NcEmptyContent', () => stub('NcEmptyContent'))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => stub('NcLoadingIcon'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => stub('NcNoteCard'))

import CourseList from '../../src/components/CourseList.vue'

globalThis.t = (app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), text)

/** The component's data, methods and (as getters) its computed properties, without mounting. */
function instance(overrides = {}) {
	const data = CourseList.data.call({})
	const vm = {
		...data,
		userRole: 'instructor',
		closeModal: vi.fn(),
		fetchCourses: vi.fn(),
		$emit: vi.fn(),
		...overrides,
	}
	for (const [name, fn] of Object.entries(CourseList.methods)) {
		if (!vi.isMockFunction(vm[name])) {
			vm[name] = fn.bind(vm)
		}
	}
	for (const [name, fn] of Object.entries(CourseList.computed)) {
		Object.defineProperty(vm, name, { get: () => fn.call(vm), configurable: true })
	}
	return vm
}

describe('CourseList: notice profile', () => {
	beforeEach(() => vi.clearAllMocks())

	it('offers the notice with a short explanation, and starts with 10 days', () => {
		const vm = instance()
		const option = vm.profileOptions.find((o) => o.value === 'notice')
		expect(option.label).toBe('Aushang')
		expect(option.description).toContain('Dokumente lesen und bestätigen')
		expect(option.description).toContain('ohne Lektionen und Prüfung')
		expect(vm.formData.deadlineDays).toBe(10)
		expect(vm.deadlineChoices).toEqual([7, 10, 14, 30])
	})

	it('sends profile=notice with the deadline and no group', async () => {
		axios.post.mockResolvedValue({ data: { id: 9, course_type: 'notice' } })
		// a group typed before switching to the notice is not sent
		const vm = instance({ formData: { title: 'Hausordnung', description: '', ncGroupId: 'staff', profile: 'notice', deadlineDays: 14 } })

		expect(vm.groupFieldHidden).toBe(true)
		await vm.saveCourse()

		expect(axios.post).toHaveBeenCalledWith('/apps/learning/api/courses', { title: 'Hausordnung', profile: 'notice', deadlineDays: 14 })
	})

	it('refuses a deadline outside 1..365 before asking the server', async () => {
		const vm = instance({ formData: { title: 'Hausordnung', description: '', ncGroupId: '', profile: 'notice', deadlineDays: 0 } })

		await vm.saveCourse()

		expect(axios.post).not.toHaveBeenCalled()
		expect(vm.modalError).toBe('Die Frist muss zwischen 1 und 365 Tagen liegen.')
		expect(vm.deadlinePreview).toBe('')
	})

	it('shows the server refusal of the deadline in words', async () => {
		axios.post.mockRejectedValue({ response: { status: 400, data: { code: 'invalid_deadline', error: 'x' } } })
		const vm = instance({ formData: { title: 'Hausordnung', description: '', ncGroupId: '', profile: 'notice', deadlineDays: 30 } })

		await vm.saveCourse()

		expect(vm.modalError).toBe('Die Frist muss zwischen 1 und 365 Tagen liegen.')
	})

	it('previews the due date of someone assigned today', () => {
		const vm = instance({ formData: { title: '', description: '', ncGroupId: '', profile: 'notice', deadlineDays: 7 } })
		expect(vm.deadlinePreview).not.toBe('')
	})

	it('keeps the IT and mandatory requests unchanged (no deadline sent)', async () => {
		axios.post.mockResolvedValue({ data: { id: 9 } })
		const vm = instance({ formData: { title: 'Netzwerk', description: '', ncGroupId: 'it-team', profile: 'it', deadlineDays: 10 } })

		await vm.saveCourse()

		expect(axios.post).toHaveBeenCalledWith('/apps/learning/api/courses', { title: 'Netzwerk', ncGroupId: 'it-team' })
	})

	it('editing a notice course hides the group and never sends one', async () => {
		axios.put.mockResolvedValue({ data: { id: 9 } })
		const vm = instance({
			editingCourse: { id: 9, nc_group_id: null, course_type: 'notice' },
			formData: { title: 'Hausordnung neu', description: '', ncGroupId: '', profile: 'it', deadlineDays: 10 },
		})

		expect(vm.groupFieldHidden).toBe(true)
		await vm.saveCourse()

		const body = axios.put.mock.calls[0][1]
		expect(body).not.toHaveProperty('ncGroupId')
		expect(body).not.toHaveProperty('profile')
		expect(body).not.toHaveProperty('deadlineDays')
	})

	it('editing a normal course still sends the group', async () => {
		axios.put.mockResolvedValue({ data: { id: 9 } })
		const vm = instance({
			editingCourse: { id: 9, nc_group_id: null, course_type: 'course' },
			formData: { title: 'Netzwerk', description: '', ncGroupId: '', profile: 'it', deadlineDays: 10 },
		})

		await vm.saveCourse()

		expect(axios.put.mock.calls[0][1]).toHaveProperty('ncGroupId', '')
	})

	it('marks notice courses for the badge', () => {
		const vm = instance()
		expect(vm.isNoticeCourse({ course_type: 'notice' })).toBe(true)
		expect(vm.isNoticeCourse({ course_type: 'course' })).toBe(false)
	})
})

describe('CourseList: closing a notice', () => {
	it('the menu names archiving a notice "close"; other courses and archived ones keep their words', () => {
		const vm = instance()
		expect(vm.statusActionLabel({ status: 'active', course_type: 'notice' })).toBe('Abschließen (archivieren)')
		expect(vm.statusActionLabel({ status: 'active', course_type: 'course' })).toBe('Archive')
		expect(vm.statusActionLabel({ status: 'archived', course_type: 'notice' })).toBe('Activate')
	})
})
