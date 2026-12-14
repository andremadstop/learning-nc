/**
 * Course type "notice", the learner's side: the Lernraum reads /api/notices/{id}/me and shows,
 * next to each document of the list, its state, version, what is new and the due date (merged by
 * content id). The confirmation runs through the same open-then-confirm flow and reads the
 * notice again afterwards. An instructor in the student view (404) sees the list without it.
 * Mounts the real CourseTabLernraum. (Adapted from the GitHub #86: "Confirm I have read this" was active before the learner had opened the document,
 * so a whole course could be confirmed in seconds. In a course with open_before_confirm the
 * button now waits for an open of this version (the server records it on document#download and
 * refuses a confirmation without one, RequiredDocumentServiceTest), says why, and reads the state
 * again after the learner clicked "Open document". Mounts the real CourseTabLernraum.
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'

vi.hoisted(() => {
	globalThis.t = (_app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), String(text))
	globalThis.n = (_app, s, p, c) => (c === 1 ? s : p)
})

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url, params = {}) => Object.entries(params).reduce((acc, [k, v]) => acc.replace(`{${k}}`, String(v)), url)) }))
vi.mock('@nextcloud/auth', () => ({ getCurrentUser: vi.fn(() => ({ uid: 'learner' })) }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), getFilePickerBuilder: vi.fn() }))
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', props: ['disabled'], emits: ['click'], template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>' } }))
vi.mock('@nextcloud/vue/components/NcCheckboxRadioSwitch', () => ({ default: { name: 'NcCheckboxRadioSwitch', template: '<div><slot /></div>' } }))
vi.mock('@nextcloud/vue/components/NcEmptyContent', () => ({ default: { name: 'NcEmptyContent', template: '<div><slot /></div>' } }))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => ({ default: { name: 'NcLoadingIcon', template: '<span />' } }))
vi.mock('@nextcloud/vue/components/NcModal', () => ({ default: { name: 'NcModal', template: '<div><slot /></div>' } }))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => ({ default: { name: 'NcNoteCard', template: '<div><slot /></div>' } }))

const { stub } = vi.hoisted(() => ({ stub: (name) => ({ default: { name, template: '<div />' } }) }))
for (const name of ['CourseKnowledgeImport', 'CourseMaterials', 'AuthFlowSimulator', 'DnsResolver', 'ExamMode',
	'FirewallBuilder', 'KnowledgeModeration', 'LeitnerMode', 'NatTable', 'PortScanner', 'RoutingTable',
	'SubnetCalculator', 'TrainingMode', 'WiresharkLite', 'Certificate', 'AiConsentHint', 'VideoPlayer', 'VideoConsentOverlay']) {
	vi.doMock(`../../src/components/${name}.vue`, () => stub(name))
}

vi.doMock('../../src/components/NoticeHeader.vue', () => ({ default: { name: 'NoticeHeader', props: ['notice', 'courseId', 'editable'], template: '<div data-test="notice-header-stub">{{ notice && notice.due_at }}</div>' } }))

// GitHub #110: the reader's own request records the open; the stub reports "loaded" like it
vi.doMock('../../src/components/MaterialReader.vue', () => ({
	__esModule: true,
	default: { name: 'MaterialReader', props: ['url', 'fileName'], emits: ['loaded', 'close'], mounted() { if (!globalThis.__readerNoLoad) this.$emit('loaded') }, template: '<div data-test="material-reader" :data-url="url"><button data-test="reader-close" @click="$emit(\'close\')" /></div>' },
}))

const axios = (await import('@nextcloud/axios')).default
const CourseTabLernraum = (await import('../../src/components/CourseTabLernraum.vue')).default
const { formatNoticeDate } = await import('../../src/utils/noticeView.js')

let app = null
let host = null
afterEach(() => {
	app?.unmount()
	app = null
	host?.remove()
	host = null
	vi.clearAllMocks()
})

async function flush() {
	for (let i = 0; i < 8; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

const row = (extra) => ({ id: 2, source_type: 'document', title: 'Hausordnung', sort_order: 0, covered_pct: 0, completed: false, document_id: 12, updated: false, confirm_again: false, open_required: true, opened: true, ...extra })
const ME = (extra = {}) => ({
	course_id: 7, body_md: 'Bitte lesen.', due_at: 1_772_900_000,
	documents: [{ document_id: 12, content_id: 2, title: 'Hausordnung', version_no: 3, version_published_at: 1_772_000_000, change_note: 'Abschnitt 4 neu', status: 'open', due_at: 1_772_900_000, confirmed_at: null, days_late: 0, opened: true, unavailable: false, ...extra }],
})

async function mountNotice({ me, rows = () => [row()] }) {
	axios.get.mockImplementation((url) => {
		if (url.includes('/api/notices/7/me')) return me()
		return Promise.resolve({ data: url.includes('/video-progress/course/') ? { videos: rows() } : {} })
	})
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp({
		render: () => h(CourseTabLernraum, {
			courseId: 7,
			course: { id: 7, course_type: 'notice', is_instructor: false, video_gate_enabled: false, open_before_confirm: true, mode_config: {}, material_folder: '/Aushang' },
			userRole: 'student',
			actsAsInstructor: false,
			activeTab: 'materials',
		}),
	})
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = globalThis.n
	app.config.warnHandler = () => {}
	app.mount(host)
	await flush()
	return (sel) => host.querySelector(`[data-test="${sel}"]`)
}

const meCalls = () => axios.get.mock.calls.filter(([url]) => url.includes('/api/notices/7/me')).length

describe('notice: the learner\'s view in the Lernraum', () => {
	it('shows the text, and per document state, version, what is new and the due date', async () => {
		const q = await mountNotice({ me: () => Promise.resolve({ data: ME() }) })
		expect(q('notice-header-stub')).not.toBeNull()
		expect(q('notice-document-status-2').textContent.trim()).toBe('Offen')
		expect(q('notice-document-2').textContent).toContain('Version 3 vom')
		expect(q('notice-document-due-2').textContent).toContain('Fällig am')
		expect(q('notice-document-note-2').textContent).toContain('Was ist neu: Abschnitt 4 neu')
		// a notice has no extra material section
		expect(host.textContent).not.toContain('Weiteres Lernmaterial')
	})

	it('confirms through the open-then-confirm flow and reads the notice again', async () => {
		let state = ME()
		const q = await mountNotice({ me: () => Promise.resolve({ data: state }) })
		axios.post.mockResolvedValueOnce({ data: { completed: true } })
		const before = meCalls()
		state = ME({ status: 'on_time', confirmed_at: 1_772_100_000 })
		q('document-confirm-2').click()
		await flush()
		expect(axios.post.mock.calls[0][0]).toContain('/document-read')
		expect(meCalls()).toBeGreaterThan(before)
		expect(q('notice-document-status-2').textContent.trim()).toBe('Rechtzeitig bestätigt')
		expect(q('notice-document-due-2')).toBeNull()
	})

	it('keeps the confirm button waiting until the document was opened', async () => {
		const q = await mountNotice({ me: () => Promise.resolve({ data: ME({ opened: false }) }), rows: () => [row({ opened: false })] })
		expect(q('document-confirm-2').disabled).toBe(true)
		expect(q('document-open-first-2')).not.toBeNull()
	})

	it('shows the due and version dates in the notice timezone, not the browser\'s', async () => {
		// 24.12.2026 23:59:59 in New York; the browser runs in Europe/Berlin, where it is the 25th
		const due = Date.UTC(2026, 11, 25, 4, 59, 59) / 1000
		const tz = 'America/New_York'
		const q = await mountNotice({ me: () => Promise.resolve({ data: { ...ME({ due_at: due, version_published_at: due }), due_at: due, timezone: tz } }) })
		const inNotice = formatNoticeDate(due, tz)
		const inBrowser = formatNoticeDate(due, '')
		expect(inNotice).not.toBe(inBrowser)
		expect(q('notice-document-due-2').textContent).toContain('Fällig am ' + inNotice)
		expect(q('notice-document-2').textContent).toContain('Version 3 vom ' + inNotice)
	})

	it('a 404 (not assigned, e.g. the student view) shows the list without notice lines', async () => {
		const q = await mountNotice({ me: () => Promise.reject({ response: { status: 404 } }) })
		expect(q('document-confirm-2')).not.toBeNull()
		expect(q('notice-header-stub')).toBeNull()
		expect(q('notice-document-2')).toBeNull()
	})
})
