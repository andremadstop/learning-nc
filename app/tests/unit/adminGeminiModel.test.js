import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/vue/components/NcButton', () => ({ default: { template: '<button><slot /></button>' } }))
vi.mock('@nextcloud/vue/components/NcCheckboxRadioSwitch', () => ({ default: { template: '<span />' } }))
vi.mock('@nextcloud/vue/components/NcLoadingIcon', () => ({ default: { template: '<span />' } }))
vi.mock('@nextcloud/vue/components/NcNoteCard', () => ({ default: { template: '<div><slot /></div>' } }))
vi.mock('../../src/components/AccessibleDialog.vue', () => ({ default: { template: '<div />' } }))
vi.mock('../../src/components/OperatorSettings.vue', () => ({ default: { template: '<div />' } }))
vi.mock('../../src/components/CertBackgroundLibrary.vue', () => ({ default: { template: '<div />' } }))
vi.mock('../../src/components/CertLogoLibrary.vue', () => ({ default: { template: '<div />' } }))
vi.mock('../../src/components/InstructorPicker.vue', () => ({ default: { template: '<div />' } }))

import axios from '@nextcloud/axios'
import AdminSettings from '../../src/components/AdminSettings.vue'

const translate = (_app, text) => text

let app, host, vm

async function settle() {
	await new Promise((resolve) => setTimeout(resolve, 0))
	await nextTick()
}

async function mountSettings(settings = {}) {
	axios.get.mockResolvedValue({ data: settings })
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp(AdminSettings)
	app.config.globalProperties.t = translate
	vm = app.mount(host)
	await settle()
}

beforeEach(() => {
	vi.resetAllMocks()
	vi.stubGlobal('t', translate)
	axios.post.mockResolvedValue({ data: { ok: true, model: 'm', latencyMs: 1, category: null, detail: null } })
})

afterEach(() => {
	app?.unmount()
	host?.remove()
	vi.unstubAllGlobals()
	vi.restoreAllMocks()
})

describe('admin Gemini model field and the under-18 notice', () => {
	it('shows the free model field with suggestions and the saved model for Gemini', async () => {
		await mountSettings({ ai_provider: 'gemini', gemini_model: 'gemini-4-carbon' })
		const input = host.querySelector('#ai-gemini-model')
		expect(input.value).toBe('gemini-4-carbon')
		expect(input.getAttribute('list')).toBe('ai-gemini-model-list')
		const ids = [...host.querySelectorAll('#ai-gemini-model-list option')].map((o) => o.value)
		expect(ids).toContain('gemini-3.8-flash')
		expect(ids.every((id) => /^gemini-[a-z0-9.-]{1,48}$/.test(id))).toBe(true)
	})

	it('sends the chosen model with the connection test', async () => {
		await mountSettings({ ai_provider: 'gemini', gemini_model: 'gemini-3.8-flash' })
		vm.form.geminiModel = 'gemini-4-neon'
		await settle()
		vm.testAiConnection()
		await settle()
		expect(axios.post.mock.calls[0][1].gemini_model).toBe('gemini-4-neon')
	})

	it('hides the model field and sends no model for other providers', async () => {
		await mountSettings({ ai_provider: 'ollama', gemini_model: 'gemini-4-carbon' })
		expect(host.querySelector('#ai-gemini-model')).toBeNull()
		vm.testAiConnection()
		await settle()
		expect(axios.post.mock.calls[0][1].gemini_model).toBe('')
	})

	it('renders the under-18 notice with the terms link only while Gemini is selected', async () => {
		await mountSettings({ ai_provider: 'gemini' })
		const notice = host.querySelector('.gemini-minors-hint')
		expect(notice).not.toBeNull()
		expect(notice.textContent).toContain('under 18')
		expect(notice.querySelector('a').getAttribute('href')).toBe('https://ai.google.dev/gemini-api/terms')
		expect(host.textContent).not.toContain('AI is globally disabled')

		vm.form.aiProvider = 'ollama'
		await settle()
		expect(host.querySelector('.gemini-minors-hint')).toBeNull()
		expect(host.textContent).not.toContain('AI is globally disabled')
	})
})
