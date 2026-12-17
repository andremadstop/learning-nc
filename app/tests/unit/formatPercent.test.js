/**
 * Percentages in the reader's locale: "69,2 %" in German, "69.2%" in English, instead of a fixed
 * "69.2%" from toFixed() in every language.
 */
import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({ translate: (app, s) => s, getCanonicalLocale: () => 'de-DE', getLanguage: () => 'de' }))

import { formatPercent } from '../../src/format.js'

describe('formatPercent', () => {
	it('uses the locale decimal separator and spacing', () => {
		expect(formatPercent(69.2, 'de')).toBe('69,2 %')
		expect(formatPercent(69.2, 'en')).toBe('69.2%')
	})

	it('defaults to the Nextcloud locale', () => {
		expect(formatPercent(69.2)).toBe('69,2 %')
	})

	it('shows whole numbers without decimals and at most one decimal', () => {
		expect(formatPercent(50, 'en')).toBe('50%')
		expect(formatPercent(33.333, 'en')).toBe('33.3%')
	})

	it('treats a missing value as 0', () => {
		expect(formatPercent(null, 'en')).toBe('0%')
		expect(formatPercent(undefined, 'en')).toBe('0%')
	})
})

/** The reader the finding named: the chapter heatmap of the participants tab. */
describe('the heatmap shows its success rate through formatPercent', () => {
	it('CourseTabTeilnehmer .heatmap-stats', async () => {
		const fs = await import('fs')
		const path = await import('path')
		const { parse } = await import('@vue/compiler-sfc')
		const source = fs.readFileSync(path.resolve(__dirname, '../../src/components/CourseTabTeilnehmer.vue'), 'utf8')
		const found = []
		const walk = (node) => {
			if (node.type === 1 && node.props.some((p) => p.type === 6 && p.name === 'class' && /\bheatmap-stats\b/.test(p.value?.content || ''))) {
				found.push(node)
			}
			for (const child of node.children || []) {
				walk(child)
			}
		}
		walk(parse(source).descriptor.template.ast)
		expect(found).toHaveLength(1)
		const parts = found[0].children
		expect(parts.some((c) => c.type === 5 && String(c.content?.content).trim() === 'formatPercent(ch.success_rate)')).toBe(true)
		expect(parts.some((c) => c.type === 2 && c.content.trimStart().startsWith('%'))).toBe(false)
	})
})
