// @vitest-environment jsdom
/**
 * Course type "notice": documents and their versions in the instructors' view. A new version with
 * the same bytes comes back as 409 'identical'; the form then offers "everyone confirm again",
 * which publishes a version without a file (reason reconfirm). Other refusals are shown in words.
 * The warning about who must confirm again appears only when somebody is affected.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url, p = {}) => url.replace(/\{(\w+)\}/g, (_, k) => String(p[k]))) }))
vi.mock('@nextcloud/l10n', () => ({
	translate: (app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), text),
	translatePlural: (app, s) => s,
	getLanguage: () => 'de',
	getCanonicalLocale: () => 'de-DE',
}))
vi.mock('@nextcloud/vue/components/NcButton', () => ({
	default: { name: 'NcButton', props: ['disabled', 'variant', 'type'], emits: ['click'], template: '<button :type="type || \'button\'" :disabled="disabled" @click="$emit(\'click\')"><slot /></button>' },
}))

import axios from '@nextcloud/axios'
import NoticeDocumentUpload from '../../src/components/NoticeDocumentUpload.vue'

let app = null
let host = null

const doc = {
	document_id: 7,
	content_id: 70,
	title: 'Hausordnung',
	file_name: 'a.pdf',
	file_type: 'pdf',
	downloadable: true,
	version: { version_no: 2, published_at: 1765000000, content_sha256: 'ab'.repeat(32), published_by_name: 'Olga' },
}

async function mount(notice) {
	host = document.createElement('div')
	document.body.appendChild(host)
	const changed = []
	app = createApp(NoticeDocumentUpload, { courseId: 42, notice, onChanged: () => changed.push(true) })
	app.mount(host)
	await nextTick()
	return { host, changed }
}

function pick(input, file) {
	Object.defineProperty(input, 'files', { value: [file], configurable: true })
	input.dispatchEvent(new Event('change'))
}

describe('NoticeDocumentUpload', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		// a failed test must not leave queued once-answers for the next one
		for (const fn of [axios.get, axios.post, axios.put]) fn.mockReset()
	})
	afterEach(() => {
		app?.unmount()
		host?.remove()
	})

	it('offers "everyone confirm again" when the new file is identical, and sends it without a file', async () => {
		axios.post
			.mockRejectedValueOnce({ response: { status: 409, data: { error: 'identical', version_no: 2 } } })
			.mockResolvedValueOnce({ data: { document_id: 7 } })
		const { host, changed } = await mount({ published_at: 1, active_assignees: 3, deadline_days: 10, documents: [doc] })
		host.querySelector('[data-test="notice-new-version-7"]').click()
		await nextTick()
		pick(host.querySelector('[data-test="notice-version-file-7"]'), new File(['%PDF-1.7'], 'a.pdf'))
		await nextTick()
		expect(host.querySelector('[data-test="notice-version-warning-7"]').textContent).toContain('Betroffene Personen: 3')
		host.querySelector('[data-test="notice-version-form-7"]').dispatchEvent(new Event('submit'))
		await vi.waitFor(() => expect(host.querySelector('[data-test="notice-version-identical-7"]')).not.toBeNull())
		expect(changed).toHaveLength(0)

		host.querySelector('[data-test="notice-reconfirm-7"]').click()
		await vi.waitFor(() => expect(changed).toHaveLength(1))
		const form = axios.post.mock.calls[1][1]
		expect(axios.post.mock.calls[1][0]).toBe('/apps/learning/api/notices/42/documents/7/versions')
		expect([...form.keys()]).toEqual(['reason'])
		expect(form.get('reason')).toBe('reconfirm')
	})

	it('shows a refused upload in words and reports nothing as changed', async () => {
		axios.post.mockRejectedValue({ response: { status: 409, data: { error: 'exists_use_new_version' } } })
		const { host, changed } = await mount({ published_at: null, active_assignees: 0, deadline_days: 10, documents: [] })
		expect(host.querySelector('[data-test="notice-docs-empty"]')).not.toBeNull()
		pick(host.querySelector('[data-test="notice-upload-file"]'), new File(['%PDF-1.7'], 'a.pdf'))
		await nextTick()
		host.querySelector('[data-test="notice-upload"]').dispatchEvent(new Event('submit'))
		await vi.waitFor(() => expect(host.querySelector('[data-test="notice-docs-error"]')).not.toBeNull())
		expect(host.querySelector('[data-test="notice-docs-error"]').textContent).toContain('neue Version')
		expect(changed).toHaveLength(0)
	})

	it('warns about nobody in a draft, and keeps the history collapsed until asked', async () => {
		axios.get.mockResolvedValue({ data: [{ version_no: 2, reason: 'detected', published_at: 1765000000, published_by_name: null, content_sha256: 'cd'.repeat(32) }] })
		const { host } = await mount({ published_at: null, active_assignees: 0, deadline_days: 10, documents: [doc] })
		host.querySelector('[data-test="notice-new-version-7"]').click()
		await nextTick()
		expect(host.querySelector('[data-test="notice-version-warning-7"]')).toBeNull()
		expect(host.querySelector('[data-test="notice-history-7"]')).toBeNull()
		host.querySelector('[data-test="notice-history-toggle-7"]').click()
		await vi.waitFor(() => expect(host.querySelector('[data-test="notice-history-7"] li')).not.toBeNull())
		expect(host.querySelector('[data-test="notice-history-7"]').textContent).toContain('in Dateien geändert')
	})
	it('drops the "unchanged" offer when another file is picked after a 409', async () => {
		axios.post.mockRejectedValueOnce({ response: { status: 409, data: { error: 'identical', version_no: 2 } } })
		const { host } = await mount({ published_at: 1, active_assignees: 3, deadline_days: 10, documents: [doc] })
		host.querySelector('[data-test="notice-new-version-7"]').click()
		await nextTick()
		const input = host.querySelector('[data-test="notice-version-file-7"]')
		pick(input, new File(['%PDF-1.7'], 'a.pdf'))
		await nextTick()
		host.querySelector('[data-test="notice-version-form-7"]').dispatchEvent(new Event('submit'))
		await vi.waitFor(() => expect(host.querySelector('[data-test="notice-version-identical-7"]')).not.toBeNull())

		pick(input, new File(['%PDF-1.7 the right one'], 'b.pdf'))
		await nextTick()
		expect(host.querySelector('[data-test="notice-version-identical-7"]')).toBeNull()
		expect(host.querySelector('[data-test="notice-reconfirm-7"]')).toBeNull()
	})

	it('names a file above the upload limit before sending it', async () => {
		const { host, changed } = await mount({ published_at: null, active_assignees: 0, deadline_days: 10, max_upload_mb: 1, documents: [doc] })
		const big = new File([new Uint8Array(1024 * 1024 + 1)], 'gross.pdf')
		pick(host.querySelector('[data-test="notice-upload-file"]'), big)
		await nextTick()
		expect(host.querySelector('[data-test="notice-docs-error"]').textContent).toContain('höchstens 1 MB')
		host.querySelector('[data-test="notice-upload"]').dispatchEvent(new Event('submit'))
		await nextTick()

		host.querySelector('[data-test="notice-new-version-7"]').click()
		await nextTick()
		pick(host.querySelector('[data-test="notice-version-file-7"]'), big)
		await nextTick()
		host.querySelector('[data-test="notice-version-form-7"]').dispatchEvent(new Event('submit'))
		await nextTick()
		expect(host.querySelector('[data-test="notice-docs-error"]').textContent).toContain('höchstens 1 MB')
		expect(axios.post).not.toHaveBeenCalled()
		expect(changed).toHaveLength(0)

		pick(host.querySelector('[data-test="notice-version-file-7"]'), new File(['%PDF-1.7'], 'klein.pdf'))
		await nextTick()
		expect(host.querySelector('[data-test="notice-docs-error"]')).toBeNull()
	})

	it('says that an edit in Files was kept as a version, keeps the form filled and sends it again', async () => {
		axios.post
			.mockRejectedValueOnce({ response: { status: 409, data: { error: 'files_edit_registered', version_no: 3 } } })
			.mockResolvedValueOnce({ data: { document_id: 7 } })
		const { host, changed } = await mount({ published_at: 1, active_assignees: 3, deadline_days: 10, documents: [doc] })
		host.querySelector('[data-test="notice-new-version-7"]').click()
		await nextTick()
		pick(host.querySelector('[data-test="notice-version-file-7"]'), new File(['%PDF-1.7'], 'a.pdf'))
		await nextTick()
		const form = () => host.querySelector('[data-test="notice-version-form-7"]')
		form().dispatchEvent(new Event('submit'))
		await vi.waitFor(() => expect(host.querySelector('[data-test="notice-docs-error"]')).not.toBeNull())
		expect(host.querySelector('[data-test="notice-docs-error"]').textContent).toContain('als Version 3 gespeichert')
		expect(changed, 'the new version shows').toHaveLength(1)

		form().dispatchEvent(new Event('submit'))
		await vi.waitFor(() => expect(changed).toHaveLength(2))
		expect(axios.post.mock.calls[1][1].get('file').name).toBe('a.pdf')
		expect(form()).toBeNull()
	})

	it('a refused reconfirm after an edit in Files says so in words', async () => {
		axios.post
			.mockRejectedValueOnce({ response: { status: 409, data: { error: 'identical', version_no: 2 } } })
			.mockRejectedValueOnce({ response: { status: 409, data: { error: 'file_changed', version_no: 2 } } })
		const { host } = await mount({ published_at: 1, active_assignees: 3, deadline_days: 10, documents: [doc] })
		host.querySelector('[data-test="notice-new-version-7"]').click()
		await nextTick()
		pick(host.querySelector('[data-test="notice-version-file-7"]'), new File(['%PDF-1.7'], 'a.pdf'))
		await nextTick()
		host.querySelector('[data-test="notice-version-form-7"]').dispatchEvent(new Event('submit'))
		await vi.waitFor(() => expect(host.querySelector('[data-test="notice-reconfirm-7"]')).not.toBeNull())
		host.querySelector('[data-test="notice-reconfirm-7"]').click()
		await vi.waitFor(() => expect(host.querySelector('[data-test="notice-docs-error"]')).not.toBeNull())
		expect(host.querySelector('[data-test="notice-docs-error"]').textContent).toContain('in Dateien geändert')
		expect(host.querySelector('[data-test="notice-version-identical-7"]')).toBeNull()
	})
})
