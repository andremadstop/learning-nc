import { describe, expect, it, vi } from 'vitest'

vi.hoisted(() => {
	globalThis.t = (app, text, vars) => (vars ? text.replace(/\{(\w+)\}/g, (_, k) => String(vars[k])) : text)
})
vi.mock('@nextcloud/l10n', () => ({
	t: (app, text, vars) => (vars ? text.replace(/\{(\w+)\}/g, (_, k) => String(vars[k])) : text),
	translate: (app, text) => text,
	translatePlural: (app, s, p, c) => (c === 1 ? s : p),
	n: (app, s, p, c) => (c === 1 ? s : p).replace('%n', String(c)),
	getLanguage: () => 'en',
	getCanonicalLocale: () => 'en-US',
	isRTL: () => false,
}))

import { mount } from './helpers/mountLite.js'
import TutorCard from '../../src/components/tutor/TutorCard.vue'

const choiceCard = (extra = {}) => ({
	questionId: 5, type: 'single', question: 'Which option?', scenario: 'A scenario.',
	options: [{ key: 'A', text: 'one' }, { key: 'B', text: 'two' }, { key: 'C', text: 'three' }], ...extra,
})
const mountCard = (props) => mount(TutorCard, { props: { hintsLeft: 3, ...props } })
const buttonByText = (w, text) => w.findAll('button').find((b) => b.text().includes(text))

describe('TutorCard', () => {
	it('recall shows the question without any option and asks for an own answer', () => {
		const w = mountCard({ card: { questionId: 5, type: 'single', question: 'Why?' }, phase: 'recall' })
		expect(w.find('.tutor-card__options').exists()).toBe(false)
		expect(w.text()).toContain('Answer in your own words')
		expect(w.find('textarea').exists()).toBe(true)
	})

	it('submits a recall answer as submit-free', async () => {
		const w = mountCard({ card: { questionId: 5, type: 'single', question: 'Why?' }, phase: 'recall' })
		await w.find('textarea').setValue('because of x')
		await w.find('form').trigger('submit')
		expect(w.emitted('submit-free')[0]).toEqual(['because of x'])
	})

	it('a choice cannot be submitted before sure/unsure is chosen', async () => {
		const w = mountCard({ card: choiceCard(), phase: 'awaiting_answer' })
		const submit = buttonByText(w, 'Check answer')
		expect(submit.attributes('disabled')).toBeDefined()
		await w.findAll('.tutor-card__option')[1].trigger('click')
		expect(buttonByText(w, 'Check answer').attributes('disabled')).toBeDefined()
		await buttonByText(w, 'Unsure').trigger('click')
		expect(buttonByText(w, 'Check answer').attributes('disabled')).toBeUndefined()
		await buttonByText(w, 'Check answer').trigger('click')
		expect(w.emitted('submit-choice')[0]).toEqual([{ answer: 'B', confidence: 'unsure' }])
	})

	it('the confidence default is empty (no radio is checked)', () => {
		const w = mountCard({ card: choiceCard(), phase: 'awaiting_answer' })
		const radios = w.findAll('[role="radio"]')
		expect(radios).toHaveLength(2)
		expect(radios.every((r) => r.attributes('aria-checked') === 'false')).toBe(true)
	})

	it('multi choice submits the letters in order', async () => {
		const w = mountCard({ card: choiceCard({ type: 'multi' }), phase: 'awaiting_answer' })
		await w.findAll('.tutor-card__option')[2].trigger('click')
		await w.findAll('.tutor-card__option')[0].trigger('click')
		await buttonByText(w, 'Sure').trigger('click')
		await buttonByText(w, 'Check answer').trigger('click')
		expect(w.emitted('submit-choice')[0]).toEqual([{ answer: 'A, C', confidence: 'sure' }])
	})

	it('shows the hints left and disables the hint button at zero', () => {
		const w = mountCard({ card: choiceCard(), phase: 'awaiting_answer', hintsLeft: 2 })
		expect(buttonByText(w, 'Hint (2 left)')).toBeTruthy()
		const none = mountCard({ card: choiceCard(), phase: 'awaiting_answer', hintsLeft: 0 })
		expect(buttonByText(none, 'Hint (0 left)').attributes('disabled')).toBeDefined()
	})

	it('a ruled-out option cannot be chosen', () => {
		const w = mountCard({ card: choiceCard(), phase: 'awaiting_answer', eliminated: ['B'] })
		expect(w.findAll('.tutor-card__option')[1].attributes('disabled')).toBeDefined()
	})

	it('self-assessment buttons exist only in needs_review', async () => {
		const review = mountCard({ card: { questionId: 5, type: 'open', question: 'Q', model_answer: 'The model.' }, phase: 'needs_review' })
		expect(review.text()).toContain('The model.')
		await buttonByText(review, 'Partly').trigger('click')
		expect(review.emitted('self-assess')[0]).toEqual(['partly'])
		for (const phase of ['recall', 'awaiting_answer', 'open_input', 'checked']) {
			const other = mountCard({ card: choiceCard(), phase })
			expect(buttonByText(other, 'I had it')).toBeUndefined()
		}
	})

	it('"Next card" exists only in checked', async () => {
		for (const phase of ['recall', 'awaiting_answer', 'open_input', 'needs_review']) {
			expect(buttonByText(mountCard({ card: choiceCard(), phase }), 'Next card')).toBeUndefined()
		}
		const w = mountCard({ card: choiceCard(), phase: 'checked' })
		await buttonByText(w, 'Next card').trigger('click')
		expect(w.emitted('next')).toHaveLength(1)
	})

	it('checked marks the right option and shows XP only with gamification on', () => {
		const card = choiceCard({
			options: [{ id: 1, key: 'A', text: 'one', is_correct: false }, { id: 2, key: 'B', text: 'two', is_correct: true }],
			option_feedback: [{ answer_id: 2, is_correct: true, why: 'Because.' }], key_takeaway: 'Remember.',
		})
		const result = { correct: true, chosen: ['B'], next_review_days: 3, xp: 12 }
		const on = mountCard({ card, phase: 'checked', result, gamification: true })
		expect(on.findAll('.tutor-card__option--correct')).toHaveLength(1)
		expect(on.text()).toContain('+12 XP')
		expect(on.text()).toContain('Remember.')
		const off = mountCard({ card, phase: 'checked', result, gamification: false })
		expect(off.text()).not.toContain('XP')
	})

	it('next review uses the plural form: 1 day, not "1 days"', () => {
		const card = choiceCard()
		const one = mountCard({ card, phase: 'checked', result: { correct: true, chosen: ['A'], next_review_days: 1 } })
		expect(one.text()).toContain('Next review in 1 day.')
		expect(one.text()).not.toContain('1 days')
		const three = mountCard({ card, phase: 'checked', result: { correct: true, chosen: ['A'], next_review_days: 3 } })
		expect(three.text()).toContain('Next review in 3 days.')
	})

	it('shows no XP line for 0 or a missing xp, even with gamification on', () => {
		const card = choiceCard()
		for (const xp of [0, undefined]) {
			const w = mountCard({ card, phase: 'checked', result: { correct: true, chosen: ['A'], xp }, gamification: true })
			expect(w.text()).not.toContain('XP')
		}
	})

	it('its buttons are NcButtons (same look as the rest of the app)', () => {
		const w = mountCard({ card: choiceCard(), phase: 'awaiting_answer' })
		const check = buttonByText(w, 'Check answer')
		const sure = buttonByText(w, 'Sure')
		expect(check.element.classList.contains('button-vue')).toBe(true)
		expect(sure.element.classList.contains('button-vue')).toBe(true)
		expect(sure.attributes('role')).toBe('radio')
	})

	it('after the check: no duplicate badge or explanation next to rich feedback, wrong choice marked, count shown', () => {
		const card = choiceCard({
			options: [{ id: 1, key: 'A', text: 'one', is_correct: false }, { id: 2, key: 'B', text: 'two', is_correct: true }],
			option_feedback: [{ id: 1, text: 'no' }, { id: 2, text: 'yes' }], key_takeaway: 'Remember', explanation: 'Answer: X',
		})
		const w = mountCard({ card, phase: 'checked', result: { correct: false, chosen: ['A'] }, progress: { cards: 2, target_cards: 7 } })
		expect(w.find('.tutor-card__option--wrong').exists()).toBe(true)
		// non-colour cues stay: the check mark of the right option and the wrong choice's label
		expect(w.findAll('.tutor-card__badge').map((b) => b.text())).toEqual(['Your choice', '\u2713Correct answer'])
		expect(w.find('.tutor-card__explanation').exists()).toBe(false)
		expect(w.find('.tutor-card__verdict--wrong').exists()).toBe(true)
		expect(w.find('.tutor-card__count').text()).toBe('2 of 7')
		const plain = mountCard({ card: choiceCard({ options: card.options, explanation: 'Plain' }), phase: 'checked', result: { correct: false, chosen: ['A'] } })
		expect(plain.find('.tutor-card__explanation').text()).toBe('Plain')
		expect(plain.findAll('.tutor-card__badge')).toHaveLength(2)
	})

	it('the chosen confidence is not a second primary button; Check answer and Hint share one row', async () => {
		const w = mountCard({ card: choiceCard(), phase: 'awaiting_answer' })
		await buttonByText(w, 'Unsure').trigger('click')
		expect(w.find('.tutor-card__level--selected').text()).toBe('Unsure')
		expect(w.find('.tutor-card__actions').text()).toContain('Check answer')
		expect(w.find('.tutor-card__actions').text()).toContain('Hint')
	})
})
