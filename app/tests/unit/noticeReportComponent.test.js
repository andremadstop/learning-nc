/**
 * Course type "notice": NoticeReport asks the server with the chosen filters, and a failed load
 * says so instead of showing an empty table that reads as "all fine".
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'

vi.mock('@nextcloud/l10n', () => ({
	getCanonicalLocale: () => 'de-DE',
	getLanguage: () => 'de',
	translate: (_app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), String(text)),
	// the German rule (n != 1), as @nextcloud/l10n picks the form
	translatePlural: (_app, one, many, count) => (count === 1 ? one : many).split('%n').join(String(count)),
}))
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', props: { disabled: Boolean }, emits: ['click'], template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>' } }))
vi.mock('@nextcloud/vue/components/NcActions', () => ({ default: { name: 'NcActions', props: { menuName: String }, template: '<div><span class="menu-name">{{ menuName }}</span><slot /></div>' } }))
vi.mock('@nextcloud/vue/components/NcActionSeparator', () => ({ default: { name: 'NcActionSeparator', template: '<hr>' } }))
vi.mock('@nextcloud/vue/components/NcActionCheckbox', () => ({ default: { name: 'NcActionCheckbox', props: { modelValue: Boolean }, emits: ['update:modelValue'], template: '<label><input type="checkbox" :checked="modelValue" @change="$emit(\'update:modelValue\', $event.target.checked)"><slot /></label>' } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url, p = {}) => '/index.php' + url.replace(/\{(\w+)\}/g, (_, k) => String(p[k])) }))
// the real URL builder of the CSV, the requests mocked
vi.mock('../../src/services/noticeApi.js', async (importOriginal) => ({ ...(await importOriginal()), fetchNoticeReport: vi.fn(), remindNotice: vi.fn(), downloadNoticeReportPdf: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn() }))

const { fetchNoticeReport, remindNotice, downloadNoticeReportPdf } = await import('../../src/services/noticeApi.js')
const { showSuccess } = await import('@nextcloud/dialogs')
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

async function tick(q, value) {
	q(value === 'all' ? 'notice-report-status-all' : 'notice-report-status-option-' + value).querySelector('input').click()
	await flush()
}

async function only(q, value) {
	if (!q('notice-report-status-all').querySelector('input').checked) await tick(q, 'all')
	await tick(q, 'all')
	await tick(q, value)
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

	it('names people with a disabled account apart and marks their row, also without a document', async () => {
		fetchNoticeReport.mockResolvedValue({
			...REPORT,
			documents: [{ ...REPORT.documents[0], counts: { assigned: 1, on_time: 1, late: 0, open: 0, overdue: 0, disabled: 1, left: 0 } }, REPORT.documents[1]],
			rows: [REPORT.rows[0], { ...REPORT.rows[1], account_disabled: true }, { member_ref: 'r3', display_name: 'Ida', left_at: null, account_disabled: true, documents: [] }],
		})
		const q = await mount()
		expect(q('notice-report-counts-7').textContent).toContain('0 ausgeschieden · 1 mit deaktiviertem Konto')
		expect(q('notice-report-counts-8').textContent).not.toContain('deaktiviert')
		expect(host.querySelector('.notice-report__bar').getAttribute('aria-label')).toContain('1 mit deaktiviertem Konto')
		expect(q('notice-report-disabled-r1')).toBeNull()
		expect(q('notice-report-disabled-r2').textContent).toBe('Konto deaktiviert')
		expect(q('notice-report-disabled-r3').textContent).toBe('Konto deaktiviert')
		// the badge says what the filter says, not the state of the document
		expect(q('notice-report-status-r2-7').textContent.trim()).toBe('Konto deaktiviert')
		expect(q('notice-report-status-r2-7').className).toContain('notice-report__chip--disabled')
		expect(q('notice-report-status-option-disabled').textContent).toContain('Konto deaktiviert')
	})

	it('shows who left as left, also when their account is disabled', async () => {
		fetchNoticeReport.mockResolvedValue({ ...REPORT, rows: [{ ...REPORT.rows[1], left_at: 1_772_500_000, account_disabled: true }] })
		const q = await mount()
		expect(q('notice-report-status-r2-7').textContent.trim()).toBe('Ausgeschieden')
	})

	it('leaves out two statuses with two clicks', async () => {
		fetchNoticeReport.mockResolvedValue(REPORT)
		const q = await mount()
		const name = () => q('notice-report-status').querySelector('.menu-name').textContent
		expect(name()).toBe('Alle')
		// the button only says "Alle"; the group around it says what it filters
		const group = q('notice-report-status').closest('[role="group"]')
		expect(host.querySelector('#' + group.getAttribute('aria-labelledby')).textContent).toBe('Status')
		await tick(q, 'on_time')
		await tick(q, 'disabled')
		expect(fetchNoticeReport).toHaveBeenLastCalledWith(42, { status: 'overdue,open,late,left', documentId: null })
		expect(name()).toBe('4 von 6 ausgewählt')
		// ticked again: no filter, and the order of the clicks does not matter
		await tick(q, 'disabled')
		await tick(q, 'on_time')
		expect(fetchNoticeReport).toHaveBeenLastCalledWith(42, { status: '', documentId: null })
	})

	it('lists nobody and exports nothing while no status is ticked', async () => {
		fetchNoticeReport.mockResolvedValue({ ...REPORT, pdf_available: true })
		const q = await mount()
		await tick(q, 'all')
		expect(fetchNoticeReport).toHaveBeenCalledTimes(1)
		expect(q('notice-report-no-status').textContent).toContain('Kein Status ausgewählt.')
		expect(q('notice-report-table')).toBeNull()
		expect(q('notice-report-csv').disabled).toBe(true)
		expect(q('notice-report-pdf').disabled).toBe(true)
		await tick(q, 'late')
		expect(fetchNoticeReport).toHaveBeenLastCalledWith(42, { status: 'late', documentId: null })
		expect(q('notice-report-table')).not.toBeNull()
		expect(q('notice-report-csv').disabled).toBe(false)
	})

	it('asks the server again with the chosen status and document', async () => {
		fetchNoticeReport.mockResolvedValue(REPORT)
		const q = await mount()
		await only(q, 'overdue')
		expect(fetchNoticeReport).toHaveBeenLastCalledWith(42, { status: 'overdue', documentId: null })
		const doc = q('notice-report-document')
		doc.value = doc.options[1].value
		doc.dispatchEvent(new Event('change'))
		await flush()
		expect(fetchNoticeReport).toHaveBeenLastCalledWith(42, { status: 'overdue', documentId: 7 })
		// the document filter keeps offering every document
		expect(q('notice-report-document').options).toHaveLength(3)
	})

	it('downloads the CSV with the filters the shown report was loaded with', async () => {
		const originalLocation = window.location
		delete window.location
		window.location = { href: '' }
		try {
			fetchNoticeReport.mockResolvedValue(REPORT)
			const q = await mount()
			q('notice-report-csv').click()
			expect(window.location.href).toBe('/index.php/apps/learning/api/notices/42/report/export/csv')

			await only(q, 'late')
			const doc = q('notice-report-document')
			doc.value = doc.options[1].value
			doc.dispatchEvent(new Event('change'))
			await flush()
			q('notice-report-csv').click()
			expect(window.location.href).toBe('/index.php/apps/learning/api/notices/42/report/export/csv?status=late&document_id=7')

			// a filter whose list did not load is not the list on screen: the CSV keeps the last one
			fetchNoticeReport.mockImplementation(() => new Promise(() => {}))
			await only(q, 'overdue')
			q('notice-report-csv').click()
			expect(window.location.href).toBe('/index.php/apps/learning/api/notices/42/report/export/csv?status=late&document_id=7')
		} finally {
			window.location = originalLocation
		}
	})

	it('offers the PDF only when the server has the library, and fetches it with the filters of the shown report', async () => {
		const originalLocation = window.location
		delete window.location
		window.location = { href: '' }
		const createObjectURL = vi.fn(() => 'blob:pdf')
		const revokeObjectURL = vi.fn()
		const originalUrl = { create: URL.createObjectURL, revoke: URL.revokeObjectURL }
		URL.createObjectURL = createObjectURL
		URL.revokeObjectURL = revokeObjectURL
		const clicked = []
		const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function () { clicked.push({ href: this.getAttribute('href'), download: this.download }) })
		try {
			fetchNoticeReport.mockResolvedValue(REPORT)
			let q = await mount()
			expect(q('notice-report-pdf')).toBeNull()
			app.unmount()
			host.remove()

			fetchNoticeReport.mockResolvedValue({ ...REPORT, pdf_available: false })
			q = await mount()
			expect(q('notice-report-pdf')).toBeNull()
			app.unmount()
			host.remove()

			const blob = new Blob(['%PDF-1.7'], { type: 'application/pdf' })
			downloadNoticeReportPdf.mockResolvedValue({ blob, name: 'learning-notice-42-20261215.pdf' })
			fetchNoticeReport.mockResolvedValue({ ...REPORT, pdf_available: true, pdf_max_rows: 20000 })
			q = await mount()
			q('notice-report-pdf').click()
			await flush()
			expect(downloadNoticeReportPdf).toHaveBeenLastCalledWith(42, { status: '', documentId: null })
			expect(createObjectURL).toHaveBeenCalledWith(blob)
			expect(clicked).toEqual([{ href: 'blob:pdf', download: 'learning-notice-42-20261215.pdf' }])
			// a download, never a navigation away from the report
			expect(window.location.href).toBe('')
			await only(q, 'late')
			q('notice-report-pdf').click()
			await flush()
			expect(downloadNoticeReportPdf).toHaveBeenLastCalledWith(42, { status: 'late', documentId: null })
			expect(q('notice-report-pdf-error')).toBeNull()
		} finally {
			window.location = originalLocation
			URL.createObjectURL = originalUrl.create
			URL.revokeObjectURL = originalUrl.revoke
			click.mockRestore()
		}
	})

	it('shows the too-many-lines answer of the server in words, with the hint to filter, and stays on the report', async () => {
		const originalLocation = window.location
		delete window.location
		window.location = { href: '' }
		try {
			downloadNoticeReportPdf.mockRejectedValue({ response: { status: 413, data: { error: 'too_many_rows', max_rows: 20000, rows: 21000 } } })
			fetchNoticeReport.mockResolvedValue({ ...REPORT, pdf_available: true, pdf_max_rows: 20000 })
			const q = await mount()
			q('notice-report-pdf').click()
			await flush()
			const error = q('notice-report-pdf-error')
			expect(error.textContent.trim()).toBe('Der Bericht hat mehr als 20000 Zeilen für ein PDF. Bitte filtere ihn zuerst nach Status oder Dokument, oder exportiere ihn als CSV.')
			expect(error.getAttribute('role')).toBe('alert')
			expect(window.location.href).toBe('')
			expect(q('notice-report-table')).not.toBeNull()
			// the button is free again after the answer
			expect(q('notice-report-pdf').disabled).toBe(false)
		} finally {
			window.location = originalLocation
		}
	})

	it('says when the server has no PDF library (503), not a general failure', async () => {
		downloadNoticeReportPdf.mockRejectedValue({ response: { status: 503, data: { error: 'pdf_unavailable' } } })
		fetchNoticeReport.mockResolvedValue({ ...REPORT, pdf_available: true, pdf_max_rows: 20000 })
		const q = await mount()
		q('notice-report-pdf').click()
		await flush()
		expect(q('notice-report-pdf-error').textContent.trim()).toBe('Diese Installation kann gerade kein PDF erstellen. Bitte exportiere den Bericht als CSV.')
	})

	it('disables the PDF with the hint above the server cap of lines, counted per person and document', async () => {
		// REPORT has 2 people with 2 documents each = 4 lines
		fetchNoticeReport.mockResolvedValue({ ...REPORT, pdf_available: true, pdf_max_rows: 3 })
		let q = await mount()
		expect(q('notice-report-pdf').disabled).toBe(true)
		expect(q('notice-report-pdf-too-many').textContent.trim()).toBe('Der Bericht hat mehr als 3 Zeilen für ein PDF. Bitte filtere ihn zuerst nach Status oder Dokument, oder exportiere ihn als CSV.')
		q('notice-report-pdf').click()
		await flush()
		expect(downloadNoticeReportPdf).not.toHaveBeenCalled()
		app.unmount()
		host.remove()

		// exactly at the cap it is offered
		fetchNoticeReport.mockResolvedValue({ ...REPORT, pdf_available: true, pdf_max_rows: 4 })
		q = await mount()
		expect(q('notice-report-pdf').disabled).toBe(false)
		expect(q('notice-report-pdf-too-many')).toBeNull()
	})

	it('keeps the button busy while the PDF is made, so a second click sends nothing', async () => {
		let resolve
		downloadNoticeReportPdf.mockImplementation(() => new Promise((r) => { resolve = r }))
		fetchNoticeReport.mockResolvedValue({ ...REPORT, pdf_available: true, pdf_max_rows: 20000 })
		const q = await mount()
		q('notice-report-pdf').click()
		await flush()
		expect(q('notice-report-pdf').disabled).toBe(true)
		expect(q('notice-report-pdf').textContent.trim()).toBe('PDF wird erstellt …')
		q('notice-report-pdf').click()
		await flush()
		expect(downloadNoticeReportPdf).toHaveBeenCalledTimes(1)
		const originalUrl = { create: URL.createObjectURL, revoke: URL.revokeObjectURL }
		URL.createObjectURL = vi.fn(() => 'blob:x')
		URL.revokeObjectURL = vi.fn()
		const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
		try {
			resolve({ blob: new Blob(['%PDF']), name: 'x.pdf' })
			await flush()
			expect(q('notice-report-pdf').disabled).toBe(false)
		} finally {
			URL.createObjectURL = originalUrl.create
			URL.revokeObjectURL = originalUrl.revoke
			click.mockRestore()
		}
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
		await only(q, 'late')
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

describe('NoticeReport: remind everyone open', () => {
	const NOW = Math.floor(Date.now() / 1000)
	const withRemind = (remind, extra = {}) => ({ ...REPORT, remind, ...extra })

	const original = window.confirm
	afterEach(() => {
		window.confirm = original
	})
	const stubConfirm = (answer) => {
		window.confirm = vi.fn().mockReturnValue(answer)
		return window.confirm
	}

	it('names the open people of the server (not of the filtered rows) and asks first', async () => {
		fetchNoticeReport.mockResolvedValue(withRemind({ open: 5, next_possible_at: null }))
		const confirm = stubConfirm(false)
		const q = await mount()
		const button = q('notice-report-remind-button')
		expect(button.textContent).toContain('Alle 5 Offenen erinnern')
		expect(button.disabled).toBe(false)
		button.click()
		await flush()
		expect(confirm).toHaveBeenCalledTimes(1)
		expect(confirm.mock.calls[0][0]).toContain('5 Personen')
		expect(remindNotice).not.toHaveBeenCalled()
	})

	it('shows exactly the numbers the server sent', async () => {
		fetchNoticeReport.mockResolvedValue(withRemind({ open: 3, next_possible_at: null }))
		stubConfirm(true)
		remindNotice.mockResolvedValue({ sent: 2, failed: 0, skipped_confirmed: 4, skipped_disabled: 1, next_possible_at: NOW + 3600 })
		const q = await mount()
		q('notice-report-remind-button').click()
		await flush()
		expect(remindNotice).toHaveBeenCalledWith(42)
		const text = 'Erinnert: 2. Nicht erinnert: 4 bereits bestätigt, 1 deaktiviert.'
		expect(q('notice-report-remind-result').textContent.trim()).toBe(text)
		expect(showSuccess).toHaveBeenCalledWith(text)
		// the report is read again (last reminder column)
		expect(fetchNoticeReport).toHaveBeenCalledTimes(2)
	})

	it('is disabled while nobody is open, while it runs and during the cooldown', async () => {
		fetchNoticeReport.mockResolvedValue(withRemind({ open: 0, next_possible_at: null }))
		let q = await mount()
		expect(q('notice-report-remind-button').disabled).toBe(true)
		expect(q('notice-report-remind-none')).not.toBeNull()
		app.unmount()
		host.remove()

		fetchNoticeReport.mockResolvedValue(withRemind({ open: 3, next_possible_at: NOW + 1800 }))
		q = await mount()
		expect(q('notice-report-remind-button').disabled).toBe(true)
		expect(q('notice-report-remind-next').textContent).toContain('Wieder möglich ab')
		app.unmount()
		host.remove()

		// a cooldown that has passed no longer blocks
		fetchNoticeReport.mockResolvedValue(withRemind({ open: 3, next_possible_at: NOW - 10 }))
		q = await mount()
		expect(q('notice-report-remind-button').disabled).toBe(false)
		expect(q('notice-report-remind-next')).toBeNull()
		app.unmount()
		host.remove()

		let resolve
		remindNotice.mockReturnValue(new Promise((r) => { resolve = r }))
		stubConfirm(true)
		q = await mount()
		q('notice-report-remind-button').click()
		await flush()
		expect(q('notice-report-remind-button').disabled).toBe(true)
		expect(q('notice-report-remind-button').textContent).toContain('Wird erinnert')
		resolve({ sent: 1, failed: 0, skipped_confirmed: 0, skipped_disabled: 0, next_possible_at: null })
		await flush()
	})

	it('on 429 says from when it is possible again and blocks the button', async () => {
		fetchNoticeReport.mockResolvedValue(withRemind({ open: 3, next_possible_at: null }))
		stubConfirm(true)
		const next = NOW + 1200
		remindNotice.mockRejectedValue({ response: { status: 429, data: { error: 'cooldown', next_possible_at: next } } })
		const q = await mount()
		q('notice-report-remind-button').click()
		await flush()
		expect(q('notice-report-remind-error').textContent).toContain('Erinnern ist wieder möglich ab')
		expect(q('notice-report-remind-button').disabled).toBe(true)
		expect(q('notice-report-remind-next')).not.toBeNull()
		expect(showSuccess).not.toHaveBeenCalled()
	})

	it('a 429 of the rate limit without a time still says something', async () => {
		fetchNoticeReport.mockResolvedValue(withRemind({ open: 3, next_possible_at: null }))
		stubConfirm(true)
		remindNotice.mockRejectedValue({ response: { status: 429, data: {} } })
		const q = await mount()
		q('notice-report-remind-button').click()
		await flush()
		expect(q('notice-report-remind-error').textContent).toContain('zu oft erinnert')
	})

	it('speaks of one person in the singular', async () => {
		fetchNoticeReport.mockResolvedValue(withRemind({ open: 1, next_possible_at: null }))
		const confirm = stubConfirm(false)
		const q = await mount()
		expect(q('notice-report-remind-button').textContent.trim()).toBe('1 offene Person erinnern')
		q('notice-report-remind-button').click()
		await flush()
		expect(confirm.mock.calls[0][0]).toBe('1 Person hat noch etwas offen und bekommt eine Erinnerung mit dem Text des Aushangs. Jetzt erinnern?')
	})

	it('offers no reminder for an archived notice and says why', async () => {
		fetchNoticeReport.mockResolvedValue(withRemind({ open: 3, next_possible_at: null, archived: true }))
		const confirm = stubConfirm(true)
		const q = await mount()
		expect(q('notice-report-remind-button').disabled).toBe(true)
		expect(q('notice-report-remind-archived').textContent).toContain('Archivierte Aushänge verschicken keine Erinnerungen')
		expect(q('notice-report-remind-none')).toBeNull()
		q('notice-report-remind-button').click()
		await flush()
		expect(confirm).not.toHaveBeenCalled()
		expect(remindNotice).not.toHaveBeenCalled()
	})

	it('archived meanwhile: the refusal speaks of reminders, not of the group sync', async () => {
		fetchNoticeReport.mockResolvedValue(withRemind({ open: 3, next_possible_at: null }))
		stubConfirm(true)
		remindNotice.mockRejectedValue({ response: { status: 409, data: { error: 'archived' } } })
		const q = await mount()
		q('notice-report-remind-button').click()
		await flush()
		expect(q('notice-report-remind-error').textContent.trim()).toBe('Archivierte Aushänge verschicken keine Erinnerungen.')
		expect(q('notice-report-remind-button').disabled).toBe(true)
	})

	it('shows the last reminder per person and no button for a draft', async () => {
		fetchNoticeReport.mockResolvedValue(withRemind({ open: 1, next_possible_at: null }, {
			rows: [{ ...REPORT.rows[1], last_reminded_at: 1_772_400_000 }, { ...REPORT.rows[0], last_reminded_at: null }],
		}))
		let q = await mount()
		expect(q('notice-report-reminded-r2').textContent.trim()).not.toBe('')
		expect(q('notice-report-reminded-r1').textContent.trim()).toBe('')
		app.unmount()
		host.remove()
		fetchNoticeReport.mockResolvedValue(withRemind({ open: 1, next_possible_at: null }, { published: false }))
		q = await mount()
		expect(q('notice-report-remind')).toBeNull()
	})
})
