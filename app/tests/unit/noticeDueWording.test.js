/**
 * Course type "notice": the deadline is the end of the due day (NoticeDeadline, 23:59:59 in the
 * notice's timezone), so the due date itself is still on time. Translations that say "before the
 * date" (fr "avant le", ar "قبل", zh "前") make learners think the last day is one day earlier, and
 * the report's on-time rule disagrees by a day. Every due-date string of a notice says "by / at
 * the latest on" in every language.
 */
import { describe, expect, it } from 'vitest'
import { catalogue } from './support/l10nCatalog.js'

const KEYS = [
	'Fällig am {date}',
	'Bitte bis {date} bestätigen.',
	'Bitte bis heute, {date}, bestätigen.',
	'_Bitte bis {date} bestätigen (noch %n Tag)._::_Bitte bis {date} bestätigen (noch %n Tage)._',
	'%1$s: Bitte bis %2$s lesen und bestätigen',
	'%1$s: Neue Version, bitte bis %2$s lesen und bestätigen',
	'Erinnerung – %1$s: Bitte bis %2$s lesen und bestätigen',
	'Betroffene Personen: {n}. Sie müssen erneut bestätigen, neue Frist bis {date}.',
]

// "before" in each language; ru/uk "до" is ambiguous ("until" or "before") and replaced too
const BEFORE = {
	fr: /\bavant\b/,
	ar: /قبل/,
	zh_CN: /前/,
	ru: /(^|\s)до\s/,
	uk: /(^|\s)до\s/,
	en: /\bbefore\b/,
}

describe('notice due dates are "by", never "before"', () => {
	for (const [lang, before] of Object.entries(BEFORE)) {
		it(lang, () => {
			const tr = catalogue(lang)
			for (const key of KEYS) {
				expect(tr[key], `${lang} has ${key}`).toBeDefined()
				for (const value of [].concat(tr[key])) {
					expect(value, `${lang}: ${key}`).not.toMatch(before)
				}
			}
		})
	}
})
