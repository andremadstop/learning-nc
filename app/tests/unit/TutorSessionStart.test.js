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
import TutorSessionStart from '../../src/components/tutor/TutorSessionStart.vue'

const goalText = (goal) => mount(TutorSessionStart, { props: { goal, compact: true } }).find('.tutor-start__goal').text()

describe('TutorSessionStart goal line', () => {
	it('uses the singular for 1 card and 1 minute', () => {
		const text = goalText({ target_cards: 1, minutes: 1 })
		expect(text).toContain('Goal: 1 card in about 1 minute.')
		expect(text).not.toContain('1 cards')
		expect(text).not.toContain('1 minutes')
	})

	it('uses the plural otherwise, and each count is independent', () => {
		expect(goalText({ target_cards: 5, minutes: 20 })).toContain('Goal: 5 cards in about 20 minutes.')
		expect(goalText({ target_cards: 1, minutes: 20 })).toContain('Goal: 1 card in about 20 minutes.')
	})
})
