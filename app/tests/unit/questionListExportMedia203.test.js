/**
 * QuestionList, "Export JSON": the file carries no images and no audio. The export used to be a
 * plain navigation, so nobody was told; now the page reads the counters in the file's _meta
 * (DataMobilityService::exportPoolDocument) and says how many are missing.
 */
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { createApp, h, nextTick, reactive } from 'vue'

vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn(), showError: vi.fn() }))
for (const name of ['QuestionForm', 'TranslationDialog', 'ImportDialog', 'AIGenerator', 'AccessibleDialog', 'QuestionScenario']) {
	vi.doMock(`../../src/components/${name}.vue`, () => ({ default: { name, template: '<div />' } }))
}

import axios from '@nextcloud/axios'
import { showError } from '@nextcloud/dialogs'

globalThis.t = (_app, str, vars) => (vars ? str.replace(/\{(\w+)\}/g, (_, k) => vars[k]) : str)

const flush = async () => {
	for (let i = 0; i < 6; i++) {
		await Promise.resolve()
		await nextTick()
	}
}

// Indented like the server's file: the download must be this text, not a re-encoded copy.
const file = (meta) => JSON.stringify({ _meta: { format: 'learning-pool/2', ...meta }, name: 'Netze', questions: [] }, null, 4)

let host, app, vm, props, answer, blobs, downloads

beforeEach(async () => {
	vi.clearAllMocks()
	blobs = []
	downloads = []
	vi.spyOn(URL, 'createObjectURL').mockImplementation((blob) => { blobs.push(blob); return 'blob:x' })
	vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
	vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function() { downloads.push(this.download) })
	axios.get.mockImplementation((url) => {
		if (url.endsWith('/export/json')) return answer()
		if (url.endsWith('/questions')) return Promise.resolve({ data: { questions: [{ id: 1, pool_id: 7, text: 'Frage', question_type: 'single', answers: [] }], total: 1 } })
		return Promise.resolve({ data: { available: false } })
	})
	const { default: QuestionList } = await import('../../src/components/QuestionList.vue')
	props = reactive({ poolId: 7, poolName: 'Netze & Co' })
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp({ render: () => h(QuestionList, { ref: 'c', ...props }) })
	app.config.globalProperties.t = globalThis.t
	app.config.warnHandler = () => {}
	vm = app.mount(host).$refs.c
	await flush()
})
afterEach(() => { app?.unmount(); host?.remove(); vi.restoreAllMocks() })

const notice = () => host.querySelector('.question-list__export-notice')?.textContent.trim() ?? null

describe('QuestionList: JSON export names the media it leaves out', () => {
	it('saves the file as the server wrote it and says how many images and tracks are missing', async () => {
		const text = file({ omitted_images: 2, omitted_audio: 3 })
		answer = () => Promise.resolve({ data: text })
		await vm.exportJson()
		await flush()

		expect(axios.get).toHaveBeenCalledWith('/apps/learning/api/pools/7/export/json', { responseType: 'text' })
		expect(downloads).toEqual(['pool-7.json'])
		expect(await blobs[0].text()).toBe(text)
		expect(notice()).toContain('Bilder: 2 · Tonspuren: 3')
		expect(notice()).toContain('Sichere die Bilder getrennt')
		expect(notice()).toContain('Medienpaket')

		props.poolId = 8 // another pool: the notice is not about it
		await flush()
		expect(notice()).toBeNull()
	})

	it('only images: no word about how to move audio', async () => {
		answer = () => Promise.resolve({ data: file({ omitted_images: 1 }) })
		await vm.exportJson()
		await flush()
		expect(notice()).toContain('Bilder: 1 · Tonspuren: 0')
		expect(notice()).not.toContain('Medienpaket')
	})

	it('nothing left out: downloaded without a notice', async () => {
		answer = () => Promise.resolve({ data: file({}) })
		await vm.exportJson()
		await flush()
		expect(downloads).toEqual(['pool-7.json'])
		expect(notice()).toBeNull()
	})

	it('a failed export says so and saves nothing', async () => {
		answer = () => Promise.reject(Object.assign(new Error('x'), { response: { status: 429 } }))
		await vm.exportJson()
		expect(showError).toHaveBeenLastCalledWith('Gerade wurde zu oft exportiert. Bitte versuche es in einer Minute noch einmal.')
		answer = () => Promise.reject(new Error('Network Error'))
		await vm.exportJson()
		expect(showError).toHaveBeenLastCalledWith('Export fehlgeschlagen für Netze & Co')
		expect(downloads).toEqual([])
	})

	it('a second click while the export runs asks the server once', async () => {
		let release
		answer = () => new Promise((resolve) => { release = () => resolve({ data: file({}) }) })
		const first = vm.exportJson()
		vm.exportJson()
		release()
		await first
		expect(downloads).toHaveLength(1)
	})
})
