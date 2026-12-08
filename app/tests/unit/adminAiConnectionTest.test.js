import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, nextTick } from 'vue'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }))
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

const translate = (_app, text, vars = {}) => Object.entries(vars)
	.reduce((result, [key, value]) => result.replace(`{${key}}`, String(value)), text)

let app, host, vm

async function settle() {
	await new Promise((resolve) => setTimeout(resolve, 0))
	await nextTick()
}

async function mountSettings() {
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp(AdminSettings)
	app.config.globalProperties.t = translate
	vm = app.mount(host)
	await settle()
}

function testButton() {
	return [...host.querySelectorAll('button')].find((button) => button.textContent.trim() === 'Test connection')
}

function status() {
	return host.querySelector('.ai-test-result')
}

beforeEach(() => {
	vi.resetAllMocks()
	vi.stubGlobal('t', translate)
	axios.get.mockResolvedValue({ data: {} })
	axios.post.mockResolvedValue({ data: { ok: true, model: 'test-model', latencyMs: 42, category: null, detail: null } })
})

afterEach(() => {
	app?.unmount()
	host?.remove()
	vi.unstubAllGlobals()
	vi.restoreAllMocks()
})

describe('admin AI connection test', () => {
	it('a click sends one POST with the controller fields and shows model and latency', async () => {
		await mountSettings()
		testButton().click()
		await settle()

		expect(axios.post).toHaveBeenCalledExactlyOnceWith('/apps/learning/api/admin/ai/test', {
			provider: 'gemini',
			ollama_url: 'http://localhost:11434',
			ollama_model: 'llama3',
			key: null,
			allow_internal_network: 'no',
			gemini_model: '',
		})
		expect(status().getAttribute('role')).toBe('status')
		expect(status().getAttribute('aria-live')).toBe('polite')
		expect(status().textContent).toContain('Connection works · test-model · 42 ms')
		expect(status().querySelector('code')).toBeNull()
		expect(vm.aiTestRunning).toBe(false)
	})

	it('disables the button and rejects duplicate calls while a request is running', async () => {
		await mountSettings()
		let finish
		axios.post.mockImplementation(() => new Promise((resolve) => { finish = resolve }))
		testButton().click()
		await nextTick()
		expect(testButton().disabled).toBe(true)
		expect(status().getAttribute('aria-busy')).toBe('true')
		testButton().click()
		await vm.testAiConnection()
		expect(axios.post).toHaveBeenCalledTimes(1)
		finish({ data: { ok: true, model: 'test-model', latencyMs: 0 } })
		await settle()
		expect(testButton().disabled).toBe(false)
		expect(status().textContent).toContain('0 ms')
	})

	it('shows the bad_request explanation and bounded provider detail as text', async () => {
		const detail = '<img src=x onerror=alert(1)> Model unavailable. ' + 'x'.repeat(210)
		axios.post.mockResolvedValue({ data: { ok: false, category: 'bad_request', detail } })
		await mountSettings()
		testButton().click()
		await settle()
		expect(status().textContent).toContain('The provider rejected the request. Often the model is retired or the key has no access to it.')
		expect(status().querySelector('code').textContent).toBe(detail.slice(0, 200))
		expect(status().querySelector('img')).toBeNull()
	})

	it.each([
		['auth', 'The key was rejected.'],
		['rate_limit', 'Limit reached, try again later.'],
		['network', 'The provider could not be reached.'],
		['config', 'No API key is saved, or the endpoint is not allowed.'],
		['timeout', 'The provider did not answer in time or is overloaded. Try again later.'],
		['overloaded', 'The provider did not answer in time or is overloaded. Try again later.'],
	])('translates provider category %s', async (category, message) => {
		axios.post.mockResolvedValue({ data: { ok: false, category, detail: null } })
		await mountSettings()
		testButton().click()
		await settle()
		expect(status().textContent.trim()).toBe(message)
		expect(status().querySelector('code')).toBeNull()
	})

	it('shows the local HTTP 429 limit and lets the admin retry', async () => {
		axios.post.mockRejectedValueOnce({ response: { status: 429 } })
		await mountSettings()
		testButton().click()
		await settle()
		expect(status().textContent.trim()).toBe('Too many tests, wait a minute.')
		expect(testButton().disabled).toBe(false)
		testButton().click()
		await settle()
		expect(status().textContent).toContain('Connection works')
		expect(status().textContent).not.toContain('Too many tests')
	})

	it.each([false, true])('never renders or logs the form key (HTTP failure: %s)', async (httpFailure) => {
		const key = 'fixture-only-secret-key'
		const logs = ['log', 'info', 'warn', 'error', 'debug'].map((method) => vi.spyOn(console, method))
		await mountSettings()
		vm.form.geminiApiKey = key
		await nextTick()
		expect(host.innerHTML).not.toContain(key)
		if (httpFailure) {
			axios.post.mockRejectedValue({ message: key, config: { data: { key } }, response: { status: 500, data: { detail: key } } })
		} else {
			axios.post.mockResolvedValue({ data: { ok: false, category: 'auth', detail: 'Rejected [redacted]' } })
		}
		testButton().click()
		await settle()
		expect(axios.post.mock.calls[0][1].key).toBe(key)
		expect(host.innerHTML).not.toContain(key)
		expect(status().textContent).toContain(httpFailure ? 'The provider could not be reached.' : 'The key was rejected.')
		for (const log of logs) expect(log).not.toHaveBeenCalled()
	})

	it('sends the OpenAI-compatible endpoint, model, key and internal-network permission', async () => {
		await mountSettings()
		Object.assign(vm.form, {
			aiProvider: 'openai_compatible', aiOllamaUrl: ' http://gateway.lan/v1 ',
			aiOllamaModel: ' local-model ', geminiApiKey: ' fixture-key ', aiAllowInternalNetwork: true,
		})
		await nextTick()
		testButton().click()
		await settle()
		expect(axios.post).toHaveBeenCalledExactlyOnceWith('/apps/learning/api/admin/ai/test', {
			provider: 'openai_compatible', ollama_url: 'http://gateway.lan/v1',
			ollama_model: 'local-model', key: 'fixture-key', allow_internal_network: 'yes', gemini_model: '',
		})
	})

	it('does not send a key or the OpenAI-compatible permission for Ollama', async () => {
		await mountSettings()
		Object.assign(vm.form, { aiProvider: 'ollama', geminiApiKey: 'fixture-key', aiAllowInternalNetwork: true })
		await vm.testAiConnection()
		expect(axios.post.mock.calls[0][1]).toMatchObject({ provider: 'ollama', key: null, allow_internal_network: 'no' })
	})

	it('does not test the disabled provider', async () => {
		await mountSettings()
		vm.form.aiProvider = 'disabled'
		await nextTick()
		expect(testButton().disabled).toBe(true)
		testButton().click()
		await vm.testAiConnection()
		expect(axios.post).not.toHaveBeenCalled()
	})

	it('names an invalid model id or URL when the controller answers 400', async () => {
		axios.post.mockRejectedValueOnce({ response: { status: 400, data: { error: 'Invalid AI connection: Gemini model id must look like gemini-3.8-flash' } } })
		await mountSettings()
		testButton().click()
		await settle()
		expect(status().textContent.trim()).toBe('The model ID or the endpoint URL is not valid.')
	})

	it('does not label other 400 answers as an invalid model or URL', async () => {
		axios.post.mockRejectedValueOnce({ response: { status: 400, data: { error: 'AI provider is not available in this release' } } })
		await mountSettings()
		testButton().click()
		await settle()
		expect(status().textContent.trim()).toBe('The provider could not be reached.')
	})

	it('drops the answer of a test that was started before the inputs changed', async () => {
		let resolveTest
		axios.post.mockReturnValueOnce(new Promise((resolve) => { resolveTest = resolve }))
		await mountSettings()
		testButton().click()
		await settle()
		vm.form.geminiModel = 'gemini-3.8-flahs'
		await settle()
		resolveTest({ data: { ok: true, model: 'old-model', latencyMs: 1, category: null, detail: null } })
		await settle()
		expect(vm.aiTestRunning).toBe(false)
		expect(vm.aiTestResult).toBeNull()
		expect(status().textContent.trim()).toBe('')
	})

	it('clears a finished result when the tested inputs change', async () => {
		await mountSettings()
		testButton().click()
		await settle()
		expect(status().textContent).toContain('Connection works')
		vm.form.geminiModel = 'gemini-3.8-flahs'
		await settle()
		expect(vm.aiTestResult).toBeNull()
		expect(status().textContent.trim()).toBe('')
	})

	it('shows a Gemini-specific message when saving an invalid model id', async () => {
		axios.put.mockRejectedValue({ response: { status: 400, data: { error: 'Invalid AI connection: Gemini model id must look like gemini-3.8-flash' } } })
		await mountSettings()
		vm.form.aiProvider = 'gemini'
		vm.form.geminiModel = 'Gemini-4-Neon'
		await vm.save()
		expect(vm.error).toContain('Gemini model ID is not valid')
		expect(vm.error).not.toContain('https')
	})
})
