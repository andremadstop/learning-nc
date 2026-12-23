/**
 * A failed load left the form filled with start values, and "Save" wrote them over the stored settings.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), put: vi.fn(), post: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
vi.mock('@nextcloud/l10n', () => ({ translate: (app, str) => str }))
for (const name of ['NcButton', 'NcCheckboxRadioSwitch', 'NcLoadingIcon', 'NcNoteCard', 'NcSelect']) {
	vi.doMock(`@nextcloud/vue/components/${name}`, () => ({ default: { name, template: '<div><slot /></div>' } }))
}
vi.mock('../../src/components/AccessibleDialog.vue', () => ({ default: { name: 'AccessibleDialog', template: '<div><slot /></div>' } }))

globalThis.t = (app, text) => text
globalThis.n = (app, s, p, c) => (c === 1 ? s : p)

import { createApp, h, nextTick } from 'vue'
import axios from '@nextcloud/axios'

const { default: AdminSettings } = await import('../../src/components/AdminSettings.vue')

async function mount() {
	const host = document.createElement('div')
	let vm
	const app = createApp({ render: () => h(AdminSettings, { ref: (r) => { vm = r } }) })
	app.config.globalProperties.t = globalThis.t
	app.config.globalProperties.n = globalThis.n
	app.config.warnHandler = () => {}
	app.mount(host)
	await vi.waitFor(() => expect(vm.loading).toBe(false))
	await nextTick()
	return { host, vm, app }
}

describe('AdminSettings after a failed load', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		vi.spyOn(console, 'error').mockImplementation(() => {})
		axios.put.mockResolvedValue({ data: {} })
	})

	for (const broken of ['/settings/admin', '/settings/tools']) {
		it(`shows no form and saves nothing when ${broken} fails, and recovers`, async () => {
			let fail = true
			axios.get.mockImplementation((url) => (fail && url.endsWith(broken)
				? Promise.reject(new Error('500'))
				: Promise.resolve({ data: { gamification_enabled: 'no' } })))
			const { host, vm, app } = await mount()

			expect(host.querySelector('[data-test="settings-load-error"]')).not.toBeNull()
			expect(host.querySelector('.settings-form')).toBeNull()
			await vm.save()
			expect(axios.put).not.toHaveBeenCalled()

			fail = false
			await vm.load()
			await nextTick()
			expect(host.querySelector('.settings-form')).not.toBeNull()
			await vm.save()
			expect(axios.put.mock.calls.find(([url]) => url.endsWith('/settings/admin'))[1].gamification_enabled).toBe('no')
			app.unmount()
		})
	}
})
