/**
 * Course type "notice": NoticeReport asks the server with the chosen filters, and a failed load
 * says so instead of showing an empty table that reads as "all fine".
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'

vi.mock('@nextcloud/l10n', () => ({ getCanonicalLocale: () => 'de-DE', getLanguage: () => 'de', translate: (_app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), String(text)) }))
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', emits: ['click'], template: '<button @click="$emit(\'click\')"><slot /></button>' } }))
vi.mock('../../src/services/noticeApi.js', () => ({ fetchNoticeReport: vi.fn() }))

const { fetchNoticeReport } = await import('../../src/services/noticeApi.js')
const NoticeReport = (await import('../../src/components/NoticeReport.vue')).default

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
	for (let i = 0; i < 6; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

const REPORT = {
	published: true,
	timezone: 'Europe/Berlin',
	documents: [
		{ document_id: 7, title: 'Hausordnung', version_no: 2, version_published_at: 1_772_000_000, counts: { assigned: 2, on_time: 1, late: 0, open: 0, overdue: 1, left: 1 } },
		{ document_id: 8, title: 'Brandschutz', version_no: 1, version_published_at: 1_772_000_000, counts: { assigned: 2, on_time: 2, late: 0, open: 0, overdue: 0, left: 1 } },
	],
	rows: [
		{ member_ref: 'r1', display_name: 'Lea', assigned_at: 1_772_000_000, left_at: null, documents: [
			{ document_id: 7, status: 'on_time', due_at: 1_772_900_000, confirmed_at: 1_772_100_000, confirmed_version_no: 2, last_confirmed_version_no: 2, days_late: 0 },
			{ document_id: 8, status: 'on_time', due_at: 1_772_900_000, confirmed_at: 1_772_100_000, confirmed_version_no: 1, last_confirmed_version_no: 1, days_late: 0 },
		] },
		{ member_ref: 'r2', display_name: 'Tom', assigned_at: 1_772_000_000, left_at: null, documents: [
			{ document_id: 7, status: 'overdue', due_at: 1_772_900_000, confirmed_at: null, confirmed_version_no: null, last_confirmed_version_no: 1, days_late: 0 },
			{ document_id: 8, status: 'on_time', due_at: 1_772_900_000, confirmed_at: 1_772_100_000, confirmed_version_no: 1, last_confirmed_version_no: 1, days_late: 0 },
		] },
	],
}

async function mount() {
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp({ render: () => h(NoticeReport, { courseId: 42 }) })
	app.config.warnHandler = () => {}
	app.mount(host)
	await flush()
	return (sel) => host.querySelector(`[data-test="${sel}"]`)
}

describe('NoticeReport', () => {
	it('shows counts per document and one line per person and document', async () => {
		fetchNoticeReport.mockResolvedValue(REPORT)
		const q = await mount()
		expect(fetchNoticeReport).toHaveBeenCalledWith(42, { status: '', documentId: null })
		expect(q('notice-report-counts-7').textContent).toContain('2 zugewiesen: 1 rechtzeitig, 0 verspätet, 0 offen, 1 überfällig; 1 ausgeschieden')
		expect(q('notice-report-status-r2-7').textContent.trim()).toBe('Überfällig')
		expect(host.querySelectorAll('[data-test="notice-report-row-r1"]')).toHaveLength(2)
	})

	it('asks the server again with the chosen status and document', async () => {
		fetchNoticeReport.mockResolvedValue(REPORT)
		const q = await mount()
		const status = q('notice-report-status')
		status.value = 'overdue'
		status.dispatchEvent(new Event('change'))
		await flush()
		expect(fetchNoticeReport).toHaveBeenLastCalledWith(42, { status: 'overdue', documentId: null })
		const doc = q('notice-report-document')
		doc.value = doc.options[1].value
		doc.dispatchEvent(new Event('change'))
		await flush()
		expect(fetchNoticeReport).toHaveBeenLastCalledWith(42, { status: 'overdue', documentId: 7 })
		// the document filter keeps offering every document
		expect(q('notice-report-document').options).toHaveLength(3)
	})

	it('says when the report could not be loaded, never an empty table', async () => {
		fetchNoticeReport.mockRejectedValue(new Error('500'))
		const q = await mount()
		expect(q('notice-report-error')).not.toBeNull()
		expect(q('notice-report-table')).toBeNull()
		expect(q('notice-report-empty')).toBeNull()
	})

	it('a failed reload drops the old table instead of showing stale states', async () => {
		fetchNoticeReport.mockResolvedValueOnce(REPORT).mockRejectedValueOnce(new Error('500'))
		const q = await mount()
		expect(q('notice-report-table')).not.toBeNull()
		const status = q('notice-report-status')
		status.value = 'late'
		status.dispatchEvent(new Event('change'))
		await flush()
		expect(q('notice-report-error')).not.toBeNull()
		expect(q('notice-report-table')).toBeNull()
	})
})

describe('NoticeReport with linked groups', () => {
	it('names the groups a person is assigned through, by their display name', async () => {
		fetchNoticeReport.mockResolvedValue({
			...REPORT,
			groups: [{ group_id: 'staff', display_name: 'Team Nord' }],
			rows: [
				{ ...REPORT.rows[0], via: { direct: false, groups: ['staff'] } },
				{ ...REPORT.rows[1], via: { direct: true, groups: ['staff'] } },
				{ ...REPORT.rows[1], member_ref: 'r3', display_name: 'Ida', via: { direct: true, groups: [] } },
			],
		})
		const q = await mount()
		expect(q('notice-report-via-r1').textContent.trim()).toBe('über Gruppe Team Nord')
		expect(q('notice-report-via-r2').textContent.trim()).toBe('direkt und über Gruppe Team Nord')
		expect(q('notice-report-via-r3')).toBeNull()
	})
})

describe('NoticeReport without a document', () => {
	it('still lists the people assigned before the first upload', async () => {
		fetchNoticeReport.mockResolvedValue({
			published: false,
			timezone: 'Europe/Berlin',
			documents: [],
			rows: [
				{ member_ref: 'r1', display_name: 'Lea', assigned_at: 1_772_000_000, left_at: null, documents: [] },
				{ member_ref: 'r2', display_name: 'Tom', assigned_at: 1_772_000_000, left_at: null, documents: [] },
			],
		})
		const q = await mount()
		expect(q('notice-report-empty')).toBeNull()
		for (const ref of ['r1', 'r2']) {
			const row = host.querySelectorAll(`[data-test="notice-report-row-${ref}"]`)
			expect(row).toHaveLength(1)
			expect(row[0].textContent).toContain('Noch kein Dokument hochgeladen.')
		}
		expect(q('notice-report-row-r1').textContent).toContain('Lea')
	})
})

describe('NoticeReport as evidence of the group sync', () => {
	it('names why a person left, next to the date, in both kinds of rows', async () => {
		fetchNoticeReport.mockResolvedValue({
			...REPORT,
			rows: [
				{ ...REPORT.rows[0], left_at: 1_772_500_000, left_reason: 'group_deleted' },
				{ member_ref: 'r4', display_name: 'Ida', assigned_at: 1_772_000_000, left_at: 1_772_500_000, left_reason: 'group_unlinked', documents: [] },
				{ ...REPORT.rows[1], member_ref: 'r5', left_at: 1_772_500_000, left_reason: null },
			],
		})
		const q = await mount()
		expect(q('notice-report-left-r1').textContent).toContain('ausgeschieden am')
		expect(q('notice-report-left-r1').textContent).toContain('(Gruppe gelöscht)')
		expect(q('notice-report-left-r4').textContent).toContain('(Gruppe nicht mehr zugewiesen)')
		expect(q('notice-report-left-r5').textContent).not.toContain('(')
	})

	it('says that the sync is stopped by a too large group, so the report may miss changes', async () => {
		fetchNoticeReport.mockResolvedValue({ ...REPORT, sync_error: 'group_too_large', groups: [{ group_id: 'huge', display_name: 'Alle' }] })
		const q = await mount()
		expect(q('notice-report-sync-error').textContent).toContain('Gruppenabgleich ist angehalten')
	})

	it('shows no sync note while the sync runs', async () => {
		fetchNoticeReport.mockResolvedValue({ ...REPORT, sync_error: null })
		const q = await mount()
		expect(q('notice-report-sync-error')).toBeNull()
	})

	it('says that times found by the sync are detection times, also without a linked group', async () => {
		fetchNoticeReport.mockResolvedValue({ ...REPORT, groups: [] })
		let q = await mount()
		expect(q('notice-report-detection-note').textContent).toContain('bis zu 15 Minuten')
		app.unmount()
		host.remove()
		fetchNoticeReport.mockResolvedValue({ ...REPORT, rows: [] })
		q = await mount()
		expect(q('notice-report-detection-note')).toBeNull()
	})
})
