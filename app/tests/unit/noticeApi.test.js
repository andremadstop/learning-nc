import { beforeEach, describe, expect, it, vi } from 'vitest'
import { readFileSync } from 'fs'
import { join } from 'path'
import axios from '@nextcloud/axios'

// Course type "notice": the request bodies of the notice routes. The uploads are multipart
// (FormData), which apiContract.test.js cannot read statically, so this test pins the field names
// on both sides: what the frontend sends, and what NoticeController reads. A key only one side
// knows would answer 200/201 and do the wrong thing silently (request-payload contracts).

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url, p = {}) => '/index.php' + url.replace(/\{(\w+)\}/g, (_, k) => String(p[k]))) }))

const api = await import('../../src/services/noticeApi.js')

const CONTROLLER = readFileSync(join(__dirname, '../../lib/Controller/NoticeController.php'), 'utf8')

/** The fields of a FormData as [name, value] pairs, in order. */
function fields(form) {
	expect(form).toBeInstanceOf(FormData)
	return [...form.entries()].map(([k, v]) => [k, v instanceof Blob ? 'BLOB' : v])
}

describe('notice API: request bodies', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		axios.post.mockResolvedValue({ data: {} })
		axios.put.mockResolvedValue({ data: {} })
	})

	it('uploads a document as multipart file + title', async () => {
		await api.uploadNoticeDocument(42, new Blob(['%PDF-1.7']), 'Hausordnung')
		const [url, form] = axios.post.mock.calls[0]
		expect(url).toBe('/index.php/apps/learning/api/notices/42/documents')
		expect(fields(form)).toEqual([['file', 'BLOB'], ['title', 'Hausordnung']])
	})

	it('sends a new version as multipart reason + file + note', async () => {
		await api.publishNoticeVersion(42, 7, { file: new Blob(['x']), note: 'Abschnitt 3', reason: 'new_file' })
		const [url, form] = axios.post.mock.calls[0]
		expect(url).toBe('/index.php/apps/learning/api/notices/42/documents/7/versions')
		expect(fields(form)).toEqual([['reason', 'new_file'], ['file', 'BLOB'], ['note', 'Abschnitt 3']])
	})

	it('asks everyone again without a file', async () => {
		await api.publishNoticeVersion(42, 7, { file: new Blob(['x']), reason: 'reconfirm' })
		expect(fields(axios.post.mock.calls[0][1])).toEqual([['reason', 'reconfirm']])
	})

	it('sends only the settings that changed', async () => {
		await api.updateNotice(42, { deadline_days: 14 })
		expect(axios.put).toHaveBeenCalledWith('/index.php/apps/learning/api/notices/42', { deadline_days: 14 })
		await api.updateNotice(42, { body_md: null, reminder_offsets: '3,0', other: 1 })
		expect(axios.put.mock.calls[1][1]).toEqual({ body_md: null, reminder_offsets: '3,0' })
	})

	it('NoticeController reads exactly these fields', () => {
		expect(CONTROLLER).toMatch(/getUploadedFile\('file'\)/)
		// title, note and reason are controller method parameters (NC fills them from the form fields)
		expect(CONTROLLER).toMatch(/function uploadDocument\(int \$courseId, string \$title = ''\)/)
		expect(CONTROLLER).toMatch(/function publishVersion\(int \$courseId, int \$documentId, string \$note = '', string \$reason = /)
		for (const key of ['body_md', 'deadline_days', 'reminder_offsets']) {
			expect(CONTROLLER, key).toMatch(new RegExp(`array_key_exists\\('${key}', \\$params\\)`))
		}
	})

	it('assigns people and groups with the keys the controller reads (userIds, groupIds)', async () => {
		await api.addNoticeAssignees(42, ['lea', 'tom'])
		expect(axios.post).toHaveBeenCalledWith('/index.php/apps/learning/api/notices/42/assignees', { userIds: ['lea', 'tom'], groupIds: [] })
		await api.addNoticeAssignees(42, [], ['staff'])
		expect(axios.post).toHaveBeenLastCalledWith('/index.php/apps/learning/api/notices/42/assignees', { userIds: [], groupIds: ['staff'] })
		expect(CONTROLLER).toMatch(/\$params\['userIds'\]/)
		expect(CONTROLLER).toMatch(/\$params\['groupIds'\]/)
	})

	it('unlinks a group by its id in the path (generateUrl encodes it)', async () => {
		axios.delete.mockResolvedValue({ data: {} })
		await api.unlinkNoticeGroup(42, 'staff')
		expect(axios.delete).toHaveBeenCalledWith('/index.php/apps/learning/api/notices/42/groups/staff')
	})

	it('syncs now without a body', async () => {
		axios.post.mockResolvedValue({ data: {} })
		await api.syncNotice(42)
		expect(axios.post).toHaveBeenLastCalledWith('/index.php/apps/learning/api/notices/42/sync')
	})

	it('reminds everyone open without a body and returns the server numbers', async () => {
		axios.post.mockResolvedValue({ data: { sent: 2, failed: 0, skipped_confirmed: 1, skipped_disabled: 0, next_possible_at: 99 } })
		const result = await api.remindNotice(42)
		expect(axios.post).toHaveBeenLastCalledWith('/index.php/apps/learning/api/notices/42/remind')
		expect(result.sent).toBe(2)
	})

	it('removes a person by member_ref in the path', async () => {
		axios.delete.mockResolvedValue({ data: {} })
		await api.removeNoticeAssignee(42, 'abc123')
		expect(axios.delete).toHaveBeenCalledWith('/index.php/apps/learning/api/notices/42/assignees/abc123')
	})

	it('asks the report with the filters as query parameters the controller names', async () => {
		axios.get.mockResolvedValue({ data: {} })
		await api.fetchNoticeReport(42, { status: 'late', documentId: 7 })
		expect(axios.get).toHaveBeenCalledWith('/index.php/apps/learning/api/notices/42/report', { params: { status: 'late', document_id: 7 } })
		await api.fetchNoticeReport(42)
		expect(axios.get.mock.calls[1][1]).toEqual({ params: {} })
		expect(CONTROLLER).toMatch(/function report\(int \$courseId, string \$status = '', int \$document_id = 0\)/)
	})

	it('downloads the CSV and the PDF with the same filters and query keys as the report', () => {
		expect(api.noticeReportCsvUrl(42, { status: 'late', documentId: 7 })).toBe('/index.php/apps/learning/api/notices/42/report/export/csv?status=late&document_id=7')
		expect(api.noticeReportCsvUrl(42, { status: '', documentId: null })).toBe('/index.php/apps/learning/api/notices/42/report/export/csv')
		expect(api.noticeReportCsvUrl(42)).toBe('/index.php/apps/learning/api/notices/42/report/export/csv')
		expect(api.noticeReportPdfUrl(42, { status: 'late', documentId: 7 })).toBe('/index.php/apps/learning/api/notices/42/report/export/pdf?status=late&document_id=7')
		expect(api.noticeReportPdfUrl(42, { status: '', documentId: null })).toBe('/index.php/apps/learning/api/notices/42/report/export/pdf')
		expect(api.noticeReportPdfUrl(42)).toBe('/index.php/apps/learning/api/notices/42/report/export/pdf')
		expect(CONTROLLER).toMatch(/function exportReportPdf\(int \$courseId, string \$status = '', int \$document_id = 0\)/)
		expect(CONTROLLER).toMatch(/function exportReportCsv\(int \$courseId, string \$status = '', int \$document_id = 0\)/)
	})

	it('fetches the PDF as a blob with the filters and names it from Content-Disposition', async () => {
		const blob = new Blob(['%PDF-1.7'], { type: 'application/pdf' })
		axios.get.mockResolvedValue({ data: blob, headers: { 'content-disposition': 'attachment; filename="learning-notice-42-20261215.pdf"' } })
		const result = await api.downloadNoticeReportPdf(42, { status: 'late', documentId: 7 })
		expect(axios.get).toHaveBeenCalledWith('/index.php/apps/learning/api/notices/42/report/export/pdf?status=late&document_id=7', { responseType: 'blob' })
		expect(result).toEqual({ blob, name: 'learning-notice-42-20261215.pdf' })
	})

	it('turns the blob body of a PDF error into its JSON, so the error code can be shown in words', async () => {
		const body = new Blob([JSON.stringify({ error: 'too_many_rows', max_rows: 20000, rows: 21000 })], { type: 'application/json' })
		axios.get.mockRejectedValue({ response: { status: 413, data: body } })
		const error = await api.downloadNoticeReportPdf(42).catch((e) => e)
		expect(error.response.status).toBe(413)
		expect(error.response.data).toEqual({ error: 'too_many_rows', max_rows: 20000, rows: 21000 })

		// a body that is not JSON (a proxy page) gives no code, never a crash
		axios.get.mockRejectedValue({ response: { status: 502, data: new Blob(['<html>bad gateway</html>']) } })
		const other = await api.downloadNoticeReportPdf(42).catch((e) => e)
		expect(other.response.data).toEqual({})
		// the controller names the cap and the code the frontend reads
		expect(CONTROLLER).toMatch(/'pdf_max_rows' => NoticeReportPdf::MAX_ROWS/)
		expect(CONTROLLER).toMatch(/'pdf_unavailable'/)
	})
})
