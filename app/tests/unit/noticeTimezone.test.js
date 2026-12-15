/**
 * Course type "notice": a due date is 23:59:59 in the notice's timezone (NoticeDeadline), so
 * every notice date is shown in that timezone, not the browser's. The tests run with the
 * browser in Europe/Berlin (vitest.config.js) and a notice in America/New_York: the due date
 * 24.12. 23:59:59 in New York is already the 25th in Berlin, and must still read as the 24th
 * — on the course list chip, in the learner's notice and in the report (the materials list:
 * noticeLernraum.test.js).
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'

vi.hoisted(() => {
	globalThis.t = (_app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), String(text))
})

vi.mock('@nextcloud/l10n', async (importOriginal) => ({
	...(await importOriginal()),
	translate: (_app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), String(text)),
	translatePlural: (_app, s, p, count, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), count === 1 ? s : p).split('%n').join(String(count)),
	getLanguage: () => 'de',
	getCanonicalLocale: () => 'de-DE',
}))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn(), showError: vi.fn() }))
const { stub } = vi.hoisted(() => ({ stub: (name, tag = 'div') => ({ default: { name, template: `<${tag}><slot /></${tag}>` } }) }))
vi.mock('@nextcloud/vue/components/NcButton', () => stub('NcButton', 'button'))
vi.mock('@nextcloud/vue/components/NcModal', () => stub('NcModal'))
vi.mock('@nextcloud/vue/components/NcTextField', () => stub('NcTextField'))
vi.mock('@nextcloud/vue/components/NcEmptyContent', () => stub('NcEmptyContent'))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => stub('NcLoadingIcon'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => stub('NcNoteCard'))
vi.mock('@nextcloud/vue/components/NcActions', () => stub('NcActions'))
vi.mock('@nextcloud/vue/components/NcActionButton', () => stub('NcActionButton', 'button'))
vi.mock('../../src/services/noticeApi.js', () => ({ fetchNoticeReport: vi.fn(), publishNotice: vi.fn(), updateNotice: vi.fn() }))

const axios = (await import('@nextcloud/axios')).default
const { fetchNoticeReport } = await import('../../src/services/noticeApi.js')
const { formatNoticeDate } = await import('../../src/utils/noticeView.js')
const CourseList = (await import('../../src/components/CourseList.vue')).default
const NoticeHeader = (await import('../../src/components/NoticeHeader.vue')).default
const NoticeReport = (await import('../../src/components/NoticeReport.vue')).default

const TZ = 'America/New_York'
/** 24.12.2026 23:59:59 in New York = 25.12.2026 05:59:59 in Berlin */
const DUE = Date.UTC(2026, 11, 25, 4, 59, 59) / 1000

let app = null
let host = null
afterEach(() => {
	app?.unmount()
	host?.remove()
	app = null
	host = null
	vi.clearAllMocks()
})

async function flush() {
	for (let i = 0; i < 8; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

async function mount(component, props) {
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp({ render: () => h(component, props) })
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = (_a, s, p, c) => (c === 1 ? s : p)
	app.config.warnHandler = () => {}
	app.mount(host)
	await flush()
	return (sel) => host.querySelector(`[data-test="${sel}"]`)
}

describe('notice dates in the notice timezone', () => {
	it('the browser alone would show the next day (the premise of these tests)', () => {
		expect(new Date(DUE * 1000).toLocaleDateString('de-DE')).toBe('25.12.2026')
	})

	it('formatNoticeDate uses the notice timezone, and the reader\'s for an unknown one', () => {
		expect(formatNoticeDate(DUE, TZ, 'de-DE')).toBe('24.12.2026')
		expect(formatNoticeDate(DUE, 'Not/AZone', 'de-DE')).toBe('25.12.2026')
		expect(formatNoticeDate(DUE, '', 'de-DE')).toBe('25.12.2026')
		expect(formatNoticeDate(null, TZ, 'de-DE')).toBe('')
	})

	it('the course list chip', async () => {
		axios.get.mockResolvedValue({ data: { own: [], enrolled: [
			{ id: 5, title: 'Hausordnung', course_type: 'notice', member_role: 'student', notice_state: 'open', next_due_at: DUE, notice_timezone: TZ },
		] } })
		const q = await mount(CourseList, { userRole: 'student' })
		expect(q('notice-next-due').textContent).toContain('Fällig am 24.12.2026')
	})

	it('the learner\'s notice header', async () => {
		const q = await mount(NoticeHeader, { courseId: 5, notice: { body_md: 'Bitte lesen.', due_at: DUE, timezone: TZ }, now: DUE - 86400 })
		expect(q('notice-due').textContent).toContain('Bitte bis 24.12.2026 bestätigen (noch 1 Tag).')
	})

	it('the report, whose footer names that timezone', async () => {
		fetchNoticeReport.mockResolvedValue({
			published: true,
			timezone: TZ,
			documents: [{ document_id: 7, title: 'Hausordnung', version_no: 1, version_published_at: DUE, counts: { assigned: 1, on_time: 0, late: 0, open: 1, overdue: 0, left: 0 } }],
			rows: [{ member_ref: 'r1', display_name: 'Lea', assigned_at: DUE, left_at: null, documents: [
				{ document_id: 7, status: 'open', due_at: DUE, confirmed_at: null, confirmed_version_no: null, last_confirmed_version_no: null, days_late: null },
			] }],
		})
		const q = await mount(NoticeReport, { courseId: 5 })
		const cells = [...q('notice-report-row-r1').querySelectorAll('td')].map((td) => td.textContent.trim())
		expect(cells[1]).toBe('24.12.2026')
		expect(cells[3]).toBe('24.12.2026')
		expect(host.textContent).toContain('Version 1 vom 24.12.2026')
		expect(host.textContent).toContain(`Zeiten in der Zeitzone des Aushangs: ${TZ}`)
	})

})
