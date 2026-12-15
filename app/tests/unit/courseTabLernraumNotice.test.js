/**
 * Course type "notice": in the real CourseTabLernraum an instructor of a notice gets the notice
 * editor (NoticeHeader) and the upload (NoticeDocumentUpload) above the document list, the list in
 * its notice form, and no "Required content" settings (every document of a notice is required).
 * The notice is read once. A normal course is unchanged.
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'

vi.hoisted(() => {
	globalThis.t = (app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.replace(`{${k}}`, String(v)), text)
	globalThis.n = (app, singular, plural, count) => (count === 1 ? singular : plural)
})

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(() => Promise.resolve({ data: [] })), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../../src/services/noticeApi.js', () => ({
	fetchNotice: vi.fn(() => Promise.resolve({ course_id: 7, body_md: '', deadline_days: 10, documents: [] })),
}))

const { slotStub, emptyStub } = vi.hoisted(() => ({
	slotStub: (name, tag = 'div') => ({ default: { name, template: `<${tag}><slot /></${tag}>` } }),
	emptyStub: (name) => ({ default: { name, template: '<div />' } }),
}))
vi.mock('@nextcloud/vue/components/NcButton', () => slotStub('NcButton', 'button'))
vi.mock('@nextcloud/vue/components/NcCheckboxRadioSwitch', () => slotStub('NcCheckboxRadioSwitch'))
vi.mock('@nextcloud/vue/components/NcEmptyContent', () => slotStub('NcEmptyContent'))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => emptyStub('NcLoadingIcon'))
vi.mock('@nextcloud/vue/components/NcModal', () => slotStub('NcModal'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => slotStub('NcNoteCard'))
vi.mock('../../src/components/CourseKnowledgeImport.vue', () => emptyStub('CourseKnowledgeImport'))
vi.mock('../../src/components/KnowledgeModeration.vue', () => emptyStub('KnowledgeModeration'))
vi.mock('../../src/components/TrainingPrivacyNotice.vue', () => emptyStub('TrainingPrivacyNotice'))
vi.mock('../../src/components/RequiredContentSettings.vue', () => ({ default: { name: 'RequiredContentSettings', template: '<div class="required-settings-stub" />' } }))
vi.mock('../../src/components/NoticeHeader.vue', () => ({ default: { name: 'NoticeHeader', props: { courseId: Number, notice: Object, editable: Boolean }, template: '<div class="notice-header-stub">{{ editable }}</div>' } }))
vi.mock('../../src/components/NoticeDocumentUpload.vue', () => ({ default: { name: 'NoticeDocumentUpload', props: ['courseId', 'notice'], template: '<div class="notice-upload-stub" />' } }))
vi.mock('../../src/components/CourseMaterials.vue', () => ({
	default: { name: 'CourseMaterials', props: ['courseId', 'isInstructor', 'notice'], template: '<div class="materials-stub">{{ JSON.stringify({ notice: !!notice }) }}</div>' },
}))

import { fetchNotice } from '../../src/services/noticeApi.js'
import CourseTabLernraum from '../../src/components/CourseTabLernraum.vue'

let app = null
let host = null

async function flush() {
	for (let i = 0; i < 6; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

async function mount(course, actsAsInstructor = true) {
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp({
		render: () => h(CourseTabLernraum, {
			courseId: 7, course, coursePools: [], allPools: [], activeTab: 'materials', userRole: actsAsInstructor ? 'instructor' : 'student', actsAsInstructor, contentLanguage: 'de',
		}),
	})
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = globalThis.n
	app.config.warnHandler = () => {}
	app.mount(host)
	await flush()
}

describe('CourseTabLernraum — notice materials', () => {
	afterEach(() => {
		app?.unmount()
		host?.remove()
		app = null
		vi.clearAllMocks()
	})

	it('shows the notice editor and upload, the list in notice form, and no required-content settings', async () => {
		await mount({ id: 7, title: 'Hausordnung', course_type: 'notice' })
		expect(fetchNotice).toHaveBeenCalledTimes(1)
		expect(fetchNotice).toHaveBeenCalledWith(7)
		expect(host.querySelector('.notice-header-stub')?.textContent).toBe('true')
		expect(host.querySelector('.notice-upload-stub')).not.toBeNull()
		expect(JSON.parse(host.querySelector('.materials-stub').textContent)).toEqual({ notice: true })
		expect(host.querySelector('.required-settings-stub')).toBeNull()
	})

	it('leaves a normal course as it was', async () => {
		await mount({ id: 7, title: 'Netzwerk', course_type: 'course' })
		expect(fetchNotice).not.toHaveBeenCalled()
		expect(host.querySelector('.notice-header-stub')).toBeNull()
		expect(host.querySelector('.notice-upload-stub')).toBeNull()
		expect(JSON.parse(host.querySelector('.materials-stub').textContent)).toEqual({ notice: false })
		expect(host.querySelector('.required-settings-stub')).not.toBeNull()
	})
})
