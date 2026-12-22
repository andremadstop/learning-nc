/**
 * Outside test findings on the pool list:
 *  207: opening a shared pool and going back landed on "My pools (0)"; the list reports its tab and
 *       opens on the one it is given (App.vue keeps it: todayStartsQueue219.test.js);
 *  204: two imports of the same pool had identical cards; the creation shows the time as well.
 *
 * Harness from poolListSearch98.test.js.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, ref } from 'vue'

vi.hoisted(() => {
	globalThis.t = (_app, text, vars = {}) => Object.entries(vars).reduce((acc, [k, v]) => acc.split(`{${k}}`).join(String(v)), String(text))
	globalThis.n = (_app, s, p, c) => (c === 1 ? s : p)
})

const { api } = vi.hoisted(() => ({ api: { routes: {}, calls: [] } }))
vi.mock('@nextcloud/axios', () => ({
	default: {
		get: vi.fn((url) => {
			api.calls.push(url)
			if (api.rejects?.[url]) return Promise.reject(api.rejects[url])
			return Promise.resolve({ data: api.routes[url] ?? {} })
		}),
		post: vi.fn(() => Promise.resolve({ data: {} })),
		put: vi.fn(() => Promise.resolve({ data: {} })),
		delete: vi.fn(() => Promise.resolve({ data: {} })),
	},
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn(), showError: vi.fn() }))

const { stub, slotStub } = vi.hoisted(() => ({
	stub: (name) => ({ default: { name, template: '<div />' } }),
	slotStub: (name, cls) => ({ default: { name, template: `<div class="${cls}"><slot /></div>` } }),
}))
vi.mock('@nextcloud/vue/components/NcButton', () => slotStub('NcButton', 'nc-button'))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => stub('NcLoadingIcon'))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => slotStub('NcNoteCard', 'nc-note'))
vi.mock('@nextcloud/vue/components/NcEmptyContent', () => ({ default: { name: 'NcEmptyContent', props: ['name'], template: '<div class="nc-empty">{{ name }}</div>' } }))
vi.mock('@nextcloud/vue/components/NcActions', () => stub('NcActions'))
vi.mock('@nextcloud/vue/components/NcActionButton', () => stub('NcActionButton'))
vi.mock('../../src/components/ShareDialog.vue', () => stub('ShareDialog'))
vi.mock('../../src/components/DailyChallengeCard.vue', () => stub('DailyChallengeCard'))
vi.mock('../../src/components/AccessibleDialog.vue', () => stub('AccessibleDialog'))
vi.mock('../../src/components/PoolGenerator.vue', () => stub('PoolGenerator'))
vi.mock('../../src/components/PoolBulkImportDialog.vue', () => stub('PoolBulkImportDialog'))

import PoolList from '../../src/components/PoolList.vue'

async function flush() {
	for (let i = 0; i < 6; i++) {
		await new Promise((r) => setTimeout(r, 0))
		await nextTick()
	}
}

let host, app, tabs

async function render(props) {
	host = document.createElement('div')
	document.body.appendChild(host)
	tabs = []
	const instanceRef = ref(null)
	app = createApp({ render: () => h(PoolList, { ref: instanceRef, onTabChange: (tab) => tabs.push(tab), ...props }) })
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = globalThis.n
	app.config.warnHandler = () => {}
	app.mount(host)
	await flush()
	return instanceRef.value
}

beforeEach(() => {
	api.routes = {
		'/apps/learning/api/pools': { own: [], shared: [] },
		'/apps/learning/api/my-course-pools': { pools: [] },
	}
	api.calls = []
	api.rejects = {}
})

afterEach(() => {
	app?.unmount()
	host?.remove()
})

const selectedTab = () => host.querySelector('.pool-tabs [aria-selected="true"]').textContent.trim()
const tab = (text) => [...host.querySelectorAll('.pool-tabs button')].find((b) => b.textContent.includes(text))

describe('PoolList: the tab', () => {
	it('opens on the tab it is given and shows its pools', async () => {
		api.routes['/apps/learning/api/pools'].shared = [{ id: 5, name: 'Brandschutz', permission: 'edit', shared_by: 'x' }]
		await render({ initialTab: 'shared' })
		expect(selectedTab()).toBe('Shared with me (1)')
		expect(host.querySelector('.pool-card').textContent).toContain('Brandschutz')
	})

	it('reports a change of the tab', async () => {
		await render({})
		expect(selectedTab()).toBe('My Pools (0)')
		tab('Shared with me').click()
		await flush()
		expect(tabs).toEqual(['shared'])
	})

	it('a remembered course tab falls back in the student view, which has none', async () => {
		await render({ initialTab: 'course', studentViewActive: true })
		expect(selectedTab()).toBe('My Pools (0)')
	})
})

describe('PoolList: the creation time', () => {
	it('tells two pools of the same day apart', async () => {
		const at = (h2, m) => new Date(2026, 11, 22, h2, m).getTime() / 1000
		api.routes['/apps/learning/api/pools'].own = [{ id: 1, name: 'A', created_at: at(9, 5) }, { id: 2, name: 'A', created_at: at(9, 17) }]
		await render({})
		const [first, second] = [...host.querySelectorAll('.pool-meta')].map((m) => m.textContent)
		expect(first).toContain('05')
		expect(second).toContain('17')
		expect(first).not.toBe(second)
	})
})
