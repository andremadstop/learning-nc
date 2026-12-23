/**
 * GitHub #104: the admin page loads and saves the switches for the assistant and the
 * introduction. A missing key (an instance from before #104) shows as on.
 */
import { describe, it, expect, vi, beforeEach } from 'vitest'

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), put: vi.fn(), post: vi.fn() },
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: vi.fn((url) => url) }))
vi.mock('@nextcloud/l10n', () => ({ translate: (app, str) => str }))
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { name: 'NcButton', template: '<button><slot /></button>' } }))
vi.mock('@nextcloud/vue/components/NcCheckboxRadioSwitch', () => ({ default: { name: 'NcCheckboxRadioSwitch', template: '<span />' } }))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => ({ default: { name: 'NcLoadingIcon', template: '<span />' } }))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => ({ default: { name: 'NcNoteCard', template: '<div><slot /></div>' } }))
// GitHub #59: AdminSettings opens AccessibleDialog (NcDialog) to confirm deleting a ticket
vi.mock('../../src/components/AccessibleDialog.vue', () => ({ default: { name: 'AccessibleDialog', template: '<div><slot /></div>' } }))
vi.mock('@nextcloud/vue/components/NcSelect', () => ({ default: { name: 'NcSelect', template: '<div />' } }))

globalThis.t = (app, text) => text

import axios from '@nextcloud/axios'
import AdminSettings from '../../src/components/AdminSettings.vue'

function createInstance() {
	const instance = { ...AdminSettings.data(), settingsLoaded: true, $emit: vi.fn() }
	for (const [name, fn] of Object.entries(AdminSettings.methods)) {
		instance[name] = fn.bind(instance)
	}
	return instance
}

function mockAdminPayload(adminData) {
	axios.get.mockImplementation((url) => {
		if (url.includes('/settings/tools')) {
			return Promise.resolve({ data: { enabled_tools: [] } })
		}
		return Promise.resolve({ data: adminData })
	})
}

function adminPutBody() {
	const call = axios.put.mock.calls.find(([url]) => url === '/apps/learning/api/settings/admin')
	return call ? call[1] : null
}

describe('AdminSettings: assistant and introduction switches (GitHub #104)', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		axios.put.mockResolvedValue({ data: {} })
	})

	it('shows stored "no" as off', async () => {
		mockAdminPayload({ virtuprof_available: 'no', onboarding_enabled: 'no' })
		const instance = createInstance()
		await instance.load()
		expect(instance.form.virtuProfAvailable).toBe(false)
		expect(instance.form.onboardingEnabled).toBe(false)
	})

	it('shows missing keys as on', async () => {
		mockAdminPayload({})
		const instance = createInstance()
		await instance.load()
		expect(instance.form.virtuProfAvailable).toBe(true)
		expect(instance.form.onboardingEnabled).toBe(true)
	})

	it('sends both switches when saving', async () => {
		const instance = createInstance()
		instance.form.virtuProfAvailable = false
		instance.form.onboardingEnabled = true
		await instance.save()
		expect(adminPutBody()).toMatchObject({ virtuprof_available: 'no', onboarding_enabled: 'yes' })
	})
})
