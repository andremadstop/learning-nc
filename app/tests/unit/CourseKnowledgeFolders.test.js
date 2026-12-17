/**
 * Knowledge folders for the voice tutor: lead-only section in the knowledge tab.
 * The request body carries the file id only, the picker cannot pick the home folder,
 * polling is bounded and stops on unmount.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick } from 'vue'

const { api, picker } = vi.hoisted(() => ({
	api: { folders: [], posts: [], deletes: [], gets: 0, postError: null },
	picker: { factory: null, built: null, selection: null },
}))

vi.mock('@nextcloud/axios', () => ({
	default: {
		get: vi.fn(() => { api.gets++; return Promise.resolve({ data: { folders: api.folders } }) }),
		post: vi.fn((url, body) => {
			api.posts.push({ url, body })
			if (api.postError) return Promise.reject({ response: api.postError })
			return Promise.resolve({ data: {} })
		}),
		delete: vi.fn((url) => { api.deletes.push(url); return Promise.resolve({ data: { deleted_chunks: 1 } }) }),
	},
}))
vi.mock('@nextcloud/router', () => ({
	generateUrl: vi.fn((url, params = {}) => Object.entries(params).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), url)),
}))
vi.mock('@nextcloud/l10n', () => ({
	// escapes placeholder values like the real library unless { escape: false } is passed
	translate: (_app, text, vars = {}, _count, options = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.replace(`{${k}}`,
		options.escape === false ? v : String(v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')), text),
	getCanonicalLocale: () => 'en-US',
	getLanguage: () => 'en',
}))
vi.mock('@nextcloud/dialogs', () => {
	const builder = {
		setMultiSelect: vi.fn(() => builder),
		allowDirectories: vi.fn(() => builder),
		setMimeTypeFilter: vi.fn(() => builder),
		setButtonFactory: vi.fn((f) => { picker.factory = f; return builder }),
		build: vi.fn(() => ({
			pickNodes: async () => {
				const buttons = picker.factory(picker.selection.selected, '/current')
				if (picker.selection.click) buttons[0].callback(picker.selection.selected)
			},
		})),
	}
	return { getFilePickerBuilder: vi.fn(() => { picker.built = builder; return builder }) }
})

import axios from '@nextcloud/axios'
import CourseKnowledgeFolders, { POLL_MAX_MS, POLL_MS } from '../../src/components/CourseKnowledgeFolders.vue'

async function flush() {
	for (let i = 0; i < 5; i++) {
		await vi.dynamicImportSettled()
		await Promise.resolve()
		await nextTick()
	}
}

const folder = (extra = {}) => ({
	id: 7, folder_name: 'Skripte', owner_display_name: 'Anna Lead', owned_by_me: true, status: 'ok', error_code: null,
	chunk_count: 12, file_count: 3, skipped_count: 1, last_indexed_at: Math.floor(Date.now() / 1000) - 7200, created_at: 1700000000, ...extra,
})

describe('CourseKnowledgeFolders', () => {
	let host, app

	async function mount(props = { isInstructor: true }) {
		host = document.createElement('div')
		document.body.appendChild(host)
		app = createApp({ render: () => h(CourseKnowledgeFolders, { courseId: 9, ...props }) })
		app.mount(host)
		await flush()
	}

	beforeEach(() => {
		api.folders = []
		api.posts = []
		api.deletes = []
		api.gets = 0
		api.postError = null
		picker.selection = { selected: [], click: false }
		vi.stubGlobal('confirm', vi.fn(() => true))
		window.confirm = vi.fn(() => true)
	})
	afterEach(() => {
		try { app?.unmount() } catch (e) { /* unmounted by the test */ }
		host?.remove()
		app = null
		vi.useRealTimers()
	})

	it('renders nothing and requests nothing for non-instructors', async () => {
		await mount({ isInstructor: false })
		expect(host.querySelector('.course-knowledge-folders')).toBeNull()
		expect(api.gets).toBe(0)
	})

	it('says the folders are for the tutor only', async () => {
		await mount()
		expect(host.textContent).toContain('used only by the AI tutor')
		expect(host.textContent).toContain('excerpts and file names, never the folder, its path or a download link')
		expect(host.textContent).toContain('shown to learners in pieces')
		expect(host.textContent).toContain('sent to the AI provider set up for the tutor')
	})

	it('posts exactly {fileId} - never a path', async () => {
		await mount()
		picker.selection = { selected: [{ fileid: 42, path: '/Kurs/Skripte' }], click: true }
		host.querySelector('[data-test="kf-add"]').click()
		await flush()
		expect(api.posts).toHaveLength(1)
		expect(api.posts[0].url).toBe('/apps/learning/api/courses/9/knowledge-folders')
		expect(api.posts[0].body).toEqual({ fileId: 42 })
	})

	it('posts nothing when the picker was closed or returned no file id', async () => {
		await mount()
		picker.selection = { selected: [{ path: '/Kurs/Skripte' }], click: true }
		host.querySelector('[data-test="kf-add"]').click()
		await flush()
		expect(api.posts).toHaveLength(0)
	})

	it('keeps the picker button disabled without selection, with several nodes and for "/"', async () => {
		await mount()
		host.querySelector('[data-test="kf-add"]').click()
		await flush()
		const button = (selected) => picker.factory(selected, '/current')[0]
		expect(button([]).disabled).toBe(true)
		expect(button([{ fileid: 1, path: '/' }]).disabled).toBe(true)
		expect(button([{ fileid: 1, path: '/a' }, { fileid: 2, path: '/b' }]).disabled).toBe(true)
		expect(button([{ fileid: 1, path: '/a' }]).disabled).toBe(false)
		expect(picker.built.allowDirectories).toHaveBeenCalledWith(true)
		expect(picker.built.setMimeTypeFilter).toHaveBeenCalledWith(['httpd/unix-directory'])
		expect(picker.built.setMultiSelect).toHaveBeenCalledWith(false)
	})

	it('maps server errors to texts', async () => {
		await mount()
		api.postError = { status: 409, data: { error: 'already_assigned' } }
		picker.selection = { selected: [{ fileid: 5, path: '/a' }], click: true }
		host.querySelector('[data-test="kf-add"]').click()
		await flush()
		expect(host.querySelector('[data-test="kf-error"]').textContent).toContain('already assigned')
		api.postError = { status: 429, data: {} }
		host.querySelector('[data-test="kf-add"]').click()
		await flush()
		expect(host.querySelector('[data-test="kf-error"]').textContent).toContain('Too many requests')
	})

	it('explains writable_by_others without promising that a read-only share is enough', async () => {
		api.folders = [folder({ status: 'error', error_code: 'writable_by_others' })]
		await mount()
		const text = host.querySelector('[data-test="kf-code"]').textContent
		expect(text).toContain('not limited to course leads')
		expect(text).not.toContain('Share it read-only')
	})

	it('lists status, counts, last indexed and the error text, without chunk text or paths', async () => {
		api.folders = [folder({ status: 'error', error_code: 'access_lost' }), folder({ id: 8, error_code: 'surprise' })]
		await mount()
		const items = host.querySelectorAll('[data-test="kf-item"]')
		expect(items).toHaveLength(2)
		expect(items[0].textContent).toContain('Skripte')
		expect(items[0].textContent).toContain('Anna Lead')
		expect(items[0].querySelector('[data-test="kf-status"]').textContent).toBe('Error')
		expect(items[0].querySelector('[data-test="kf-counts"]').textContent).toContain('12 chunks from 3 files')
		expect(items[0].querySelector('[data-test="kf-counts"]').textContent).toContain('1 skipped')
		expect(items[0].querySelector('[data-test="kf-last"]').textContent).toContain('2 hours ago')
		expect(items[0].querySelector('[data-test="kf-code"]').textContent).toContain('no longer has access')
		expect(items[1].querySelector('[data-test="kf-code"]').textContent).toContain('Unexpected state')
	})

	it('removes the right id after confirming, and re-index posts', async () => {
		api.folders = [folder({ id: 7 }), folder({ id: 8, folder_name: 'Andere' })]
		await mount()
		const items = host.querySelectorAll('[data-test="kf-item"]')
		items[1].querySelector('[data-test="kf-reindex"]').click()
		await flush()
		expect(api.posts.at(-1).url).toBe('/apps/learning/api/courses/9/knowledge-folders/8/reindex')
		items[0].querySelector('[data-test="kf-remove"]').click()
		await flush()
		expect(api.deletes).toEqual(['/apps/learning/api/courses/9/knowledge-folders/7'])
		expect(host.querySelectorAll('[data-test="kf-item"]')).toHaveLength(1)
	})

	it('does not remove when the dialog is declined; re-index is disabled while indexing', async () => {
		api.folders = [folder({ status: 'indexing' })]
		await mount()
		window.confirm = vi.fn(() => false)
		host.querySelector('[data-test="kf-remove"]').click()
		await flush()
		expect(api.deletes).toHaveLength(0)
		expect(host.querySelector('[data-test="kf-reindex"]').disabled).toBe(true)
	})

	it('polls every 15 s while pending, stops after 10 minutes', async () => {
		vi.useFakeTimers()
		api.folders = [folder({ status: 'queued' })]
		await mount()
		const start = api.gets
		await vi.advanceTimersByTimeAsync(POLL_MS)
		expect(api.gets).toBe(start + 1)
		await vi.advanceTimersByTimeAsync(POLL_MAX_MS)
		const atCap = api.gets
		await vi.advanceTimersByTimeAsync(POLL_MS * 4)
		expect(api.gets).toBe(atCap)
		expect(atCap).toBeLessThanOrEqual(start + POLL_MAX_MS / POLL_MS + 1)
	})

	it('does not poll when nothing is pending, and stops on unmount', async () => {
		vi.useFakeTimers()
		api.folders = [folder({ status: 'ok' })]
		await mount()
		await vi.advanceTimersByTimeAsync(POLL_MS * 3)
		expect(api.gets).toBe(1)
		api.folders = [folder({ status: 'indexing' })]
		host.querySelector('[data-test="kf-refresh"]').click()
		await vi.advanceTimersByTimeAsync(0)
		const before = api.gets
		app.unmount()
		await vi.advanceTimersByTimeAsync(POLL_MS * 3)
		expect(api.gets).toBe(before)
	})

	it('shows the folder name unescaped in the remove dialog (window.confirm is plain text)', async () => {
		api.folders = [folder({ folder_name: 'Q&A <2026>' })]
		await mount()
		host.querySelector('[data-test="kf-remove"]').click()
		await flush()
		expect(window.confirm).toHaveBeenCalledWith(expect.stringContaining('Remove "Q&A <2026>"?'))
	})

	it('does not start polling when a GET resolves after unmount', async () => {
		vi.useFakeTimers()
		let resolveLate
		axios.get.mockImplementationOnce(() => { api.gets++; return new Promise((resolve) => { resolveLate = resolve }) })
		await mount()
		expect(api.gets).toBe(1)
		app.unmount()
		resolveLate({ data: { folders: [folder({ status: 'queued' })] } })
		await vi.advanceTimersByTimeAsync(POLL_MS * 3)
		expect(api.gets).toBe(1)
	})
})
