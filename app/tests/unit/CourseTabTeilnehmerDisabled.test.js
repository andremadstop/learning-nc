/** People with a disabled account are marked and counted apart in the member list. */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'

vi.hoisted(() => {
	globalThis.t = (_app, text, vars = {}) => Object.entries(vars || {}).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), String(text))
	globalThis.n = (_app, s, p, c) => (c === 1 ? s : p)
})
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(() => Promise.resolve({ data: {} })) } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => ({ uid: 'teacher' }) }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn(), showError: vi.fn() }))
const { slotStub } = vi.hoisted(() => ({ slotStub: (name) => ({ default: { name, template: '<div><slot /></div>' } }) }))
vi.mock('@nextcloud/vue/components/NcButton', () => slotStub('NcButton'))
vi.mock('@nextcloud/vue/components/NcEmptyContent', () => slotStub('NcEmptyContent'))
vi.mock('@nextcloud/vue/components/NcModal', () => slotStub('NcModal'))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => slotStub('NcLoadingIcon'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => slotStub('NcNoteCard'))
for (const name of ['StudentDetail', 'CourseSummary', 'BuddyMatching', 'Klassenbuch', 'CourseMemberPicker', 'NoticeAssignment', 'NoticeReport', 'Certificate']) {
	vi.doMock(`../../src/components/${name}.vue`, () => slotStub(name))
}
const { default: CourseTabTeilnehmer } = await import('../../src/components/CourseTabTeilnehmer.vue')

let app, host
async function render(courseMembers) {
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp({ render: () => h(CourseTabTeilnehmer, { courseId: 5, course: { mode_config: {} }, courseMembers, coursePools: [], activeTab: 'members', userRole: 'instructor', actsAsInstructor: true }) })
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = globalThis.n
	app.config.warnHandler = () => {}
	app.mount(host)
	await nextTick()
}
afterEach(() => { app?.unmount(); host?.remove() })

const member = (id, off) => ({ id, user_id: 'u' + id, display_name: 'U' + id, role: 'student', enrolled_at: 1, account_disabled: off })

describe('member list with disabled accounts', () => {
	it('counts them apart and marks their row', async () => {
		await render([member(1, false), member(2, false), member(3, true)])
		expect(host.querySelector('h4').textContent.replace(/\s+/g, ' ').trim()).toBe('Members (2) · 1 mit deaktiviertem Konto')
		expect(host.querySelectorAll('[data-test="member-disabled"]').length).toBe(1)
	})
	it('says nothing without any', async () => {
		await render([member(1, false)])
		expect(host.textContent).not.toContain('deaktiviert')
	})
})
