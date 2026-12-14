/**
 * Course type "notice": the instructors' document list of a notice. The server made the folder and
 * keeps every document, so there is no folder picker, no scan, no extraction and no ×; every
 * document is required, so the "Required" column is ticked and cannot be changed, and the per-file
 * "ask everyone again" is replaced by a new version (NoticeDocumentUpload). Normal courses keep
 * all of it.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'

vi.mock('@nextcloud/axios', () => ({
	default: {
		get: vi.fn((url) => {
			if (url === '/apps/learning/api/courses/9/material-folder') return Promise.resolve({ data: { folder: '/Learning notices/9' } })
			if (url === '/apps/learning/api/courses/9/documents') {
				return Promise.resolve({
					data: {
						documents: [
							{ id: 31, file_name: 'Hausordnung.pdf', file_type: 'pdf', file_size: 10, created_at: 1700000000, downloadable: true, status: 'uploaded' },
							{ id: 32, file_name: 'Weg.pdf', file_type: 'pdf', file_size: 10, created_at: 1700000000, downloadable: false, unavailable_reason: 'missing', status: 'uploaded' },
						],
						can_manage_files: true,
					},
				})
			}
			if (url === '/apps/learning/api/courses/9/videos') return Promise.resolve({ data: [{ id: 7, source_type: 'document', video_ref: '31', document_id: 31 }, { id: 8, source_type: 'document', video_ref: '32', document_id: 32 }] })
			return Promise.resolve({ data: {} })
		}),
		put: vi.fn(),
		post: vi.fn(),
	},
}))
vi.mock('@nextcloud/router', () => ({
	generateUrl: vi.fn((url, params = {}) => Object.entries(params).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), url)),
}))
vi.mock('@nextcloud/l10n', () => ({ translate: (_app, text) => text, translatePlural: (_a, s, p, c) => (c === 1 ? s : p), getCanonicalLocale: () => 'de-DE', getLanguage: () => 'de' }))
vi.mock('@nextcloud/dialogs', () => ({ getFilePickerBuilder: vi.fn() }))

import CourseMaterials from '../../src/components/CourseMaterials.vue'

async function flush() {
	for (let i = 0; i < 5; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

describe('CourseMaterials — notice branch', () => {
	let host, app

	async function mount(props) {
		host = document.createElement('div')
		document.body.appendChild(host)
		app = createApp({ render: () => h(CourseMaterials, { courseId: 9, isInstructor: true, aiEnabled: true, examGateOff: true, ...props }) })
		app.config.globalProperties.t = (_a, s) => s
		app.mount(host)
		await flush()
	}

	beforeEach(() => vi.clearAllMocks())
	afterEach(() => {
		app?.unmount()
		host?.remove()
	})

	it('shows the documents without folder, scan, extraction, × or a changeable "Required"', async () => {
		await mount({ notice: true })
		expect(host.querySelector('.material-folder-section')).toBeNull()
		expect(host.querySelector('.scan-btn')).toBeNull()
		expect(host.querySelector('.extract-btn, .extract-all-btn')).toBeNull()
		expect(host.querySelector('[data-test="remove-doc-32"]')).toBeNull()
		expect(host.querySelector('[data-test="reconfirm-doc-31"]')).toBeNull()
		expect(host.querySelector('[data-test="required-gate-off"]')).toBeNull()
		for (const id of ['required-all', 'required-doc-31', 'required-doc-32']) {
			const box = host.querySelector(`[data-test="${id}"]`)
			expect(box.checked, id).toBe(true)
			expect(box.disabled, id).toBe(true)
		}
		expect(host.querySelector('[data-test="material-link-31"]')).not.toBeNull()
	})

	it('says nothing about an empty list: NoticeDocumentUpload above already does, and no folder or scan text', async () => {
		const axios = (await import('@nextcloud/axios')).default
		const original = axios.get.getMockImplementation()
		axios.get.mockImplementation((url) => url === '/apps/learning/api/courses/9/documents'
			? Promise.resolve({ data: { documents: [], can_manage_files: true } })
			: original(url))
		try {
			await mount({ notice: true })
			expect(host.querySelector('.empty-state')).toBeNull()
			expect(host.textContent).not.toContain('Noch kein Dokument hochgeladen.')
			expect(host.textContent).not.toContain('Ordner scannen')
		} finally {
			axios.get.mockImplementation(original)
		}
	})

	it('keeps everything in a normal course', async () => {
		await mount({ notice: false })
		expect(host.querySelector('.material-folder-section')).not.toBeNull()
		expect(host.querySelector('.scan-btn')).not.toBeNull()
		expect(host.querySelector('[data-test="remove-doc-32"]')).not.toBeNull()
		expect(host.querySelector('[data-test="reconfirm-doc-31"]')).not.toBeNull()
		expect(host.querySelector('[data-test="required-doc-31"]').disabled).toBe(false)
	})
})
