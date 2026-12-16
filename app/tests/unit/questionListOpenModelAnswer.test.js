/**
 * The question list shows an open question's model answer under the label "Musterantwort". A
 * learner without access to the solutions gets the question without answers; the list then showed
 * the label with nothing after it. The label appears only with a model answer, and an open
 * question never falls through to the list of choices.
 *
 * Harness from questionListFocus98.test.js.
 */
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { createApp, nextTick } from 'vue'

vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn(), showError: vi.fn() }))
vi.mock('../../src/components/QuestionForm.vue', () => ({ default: { name: 'QuestionForm', template: '<div />' } }))
vi.mock('../../src/components/TranslationDialog.vue', () => ({ default: { name: 'TranslationDialog', template: '<div />' } }))
vi.mock('../../src/components/ImportDialog.vue', () => ({ default: { name: 'ImportDialog', template: '<div />' } }))
vi.mock('../../src/components/AIGenerator.vue', () => ({ default: { name: 'AIGenerator', template: '<div />' } }))
vi.mock('../../src/components/AccessibleDialog.vue', () => ({ default: { name: 'AccessibleDialog', template: '<div />' } }))
vi.mock('../../src/components/QuestionScenario.vue', () => ({ default: { name: 'QuestionScenario', template: '<div />' } }))

import axios from '@nextcloud/axios'
import QuestionList from '../../src/components/QuestionList.vue'

globalThis.t = (_app, str, vars) => (vars ? str.replace(/\{(\w+)\}/g, (_, k) => vars[k]) : str)

const flush = async () => {
	for (let i = 0; i < 5; i++) {
		await Promise.resolve()
		await nextTick()
	}
}

let host, app, questions

async function mount() {
	host = document.createElement('div')
	document.body.appendChild(host)
	app = createApp(QuestionList, { poolId: 7, poolName: 'Netze', readonly: true })
	app.config.globalProperties.t = globalThis.t
	app.config.warnHandler = () => {}
	app.mount(host)
	await flush()
}

const item = (id) => host.querySelector(`.question-item[data-question-id="${id}"]`)

beforeEach(() => {
	vi.clearAllMocks()
	axios.get.mockImplementation((url) => {
		if (url.endsWith('/questions')) return Promise.resolve({ data: { questions, total: questions.length } })
		if (url.endsWith('/ai/available')) return Promise.resolve({ data: { available: false } })
		return Promise.reject(new Error('unexpected ' + url))
	})
})
afterEach(() => { app?.unmount(); host?.remove() })

describe('QuestionList: the model answer of an open question', () => {
	it('is shown with its label when the list has it', async () => {
		questions = [{ id: 1, pool_id: 7, text: 'Explain DNS.', question_type: 'open', answers: [{ id: 10, text: 'Name resolution' }] }]
		await mount()
		const shown = item(1).querySelector('.model-answer-display')
		expect(shown).not.toBeNull()
		expect(shown.textContent).toContain('Musterantwort')
		expect(shown.textContent).toContain('Name resolution')
	})

	it('without answers (a learner): no empty label and no list of choices', async () => {
		questions = [{ id: 2, pool_id: 7, text: 'Explain DNS.', question_type: 'open', answers: [] }]
		await mount()
		expect(item(2)).not.toBeNull()
		expect(item(2).querySelector('.model-answer-display')).toBeNull()
		expect(item(2).textContent).not.toContain('Musterantwort')
		expect(item(2).querySelector('.answers-list')).toBeNull()
	})

	it('a choice question still lists its answers', async () => {
		questions = [{ id: 3, pool_id: 7, text: 'Port of DNS?', question_type: 'single', answers: [{ id: 30, text: '53', is_correct: true }, { id: 31, text: '80', is_correct: false }] }]
		await mount()
		expect(item(3).querySelectorAll('.answers-list .answer-item')).toHaveLength(2)
	})
})
