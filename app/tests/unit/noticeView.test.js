/**
 * Course type "notice": the learner's /me documents are merged into the materials list by
 * content id (the id of the required-content row the list is keyed by), and the report's bar.
 */
import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({ translate: (_app, text) => text }))

const { noticeBarParts, noticeDaysLeft, noticeDocumentsByContent, noticeStatusLabel } = await import('../../src/utils/noticeView.js')

describe('noticeDaysLeft (Goal-gradient: how close the due day is)', () => {
	// the deadline is 23:59:59 on the due day in the notice's timezone
	const endOfDay = (iso, offsetHours) => Math.floor(Date.parse(iso + 'T23:59:59Z') / 1000) - offsetHours * 3600
	const at = (isoDateTime) => Math.floor(Date.parse(isoDateTime) / 1000)
	const DUE = endOfDay('2026-12-25', 1) // Berlin, winter time

	it('counts calendar days in the notice timezone, 0 on the due day', () => {
		expect(noticeDaysLeft(DUE, at('2026-12-15T08:00:00Z'), 'Europe/Berlin')).toBe(10)
		expect(noticeDaysLeft(DUE, at('2026-12-24T22:59:59Z'), 'Europe/Berlin')).toBe(1)
		// 00:00 Berlin on the 25th is still the 24th in UTC: the notice timezone decides
		expect(noticeDaysLeft(DUE, at('2026-12-24T23:00:00Z'), 'Europe/Berlin')).toBe(0)
		expect(noticeDaysLeft(DUE, DUE, 'Europe/Berlin')).toBe(0)
		expect(noticeDaysLeft(DUE, DUE + 1, 'Europe/Berlin')).toBe(-1)
	})

	it('a change to summer time in between does not lose a day', () => {
		const due = endOfDay('2027-04-02', 2) // Berlin, summer time since 28 March
		expect(noticeDaysLeft(due, at('2027-03-26T12:00:00Z'), 'Europe/Berlin')).toBe(7)
	})

	it('no deadline is no count; an unknown timezone falls back to the reader\'s own', () => {
		expect(noticeDaysLeft(null, at('2026-12-15T08:00:00Z'), 'Europe/Berlin')).toBeNull()
		expect(typeof noticeDaysLeft(DUE, at('2026-12-15T08:00:00Z'), 'Mars/Olympus')).toBe('number')
	})
})

describe('noticeView', () => {
	it('merges the learner documents by content id, never by document id', () => {
		const me = { documents: [
			{ document_id: 7, content_id: 70, status: 'open' },
			{ document_id: 8, content_id: 80, status: 'on_time' },
			{ document_id: 9, content_id: null, status: 'open' },
		] }
		const byContent = noticeDocumentsByContent(me)
		expect(Object.keys(byContent)).toEqual(['70', '80'])
		expect(byContent[70].document_id).toBe(7)
		expect(byContent[7]).toBeUndefined()
		expect(noticeDocumentsByContent(null)).toEqual({})
	})

	it('names every state the server sends, and an unpublished one', () => {
		expect(['on_time', 'late', 'open', 'overdue', 'left', 'confirmed', null].map(noticeStatusLabel)).toEqual([
			'Rechtzeitig bestätigt', 'Verspätet bestätigt', 'Offen', 'Überfällig', 'Ausgeschieden', 'Bestätigt', 'Noch nicht veröffentlicht',
		])
	})

	it('splits the bar by the people assigned now, without empty parts', () => {
		expect(noticeBarParts({ assigned: 4, on_time: 2, late: 1, open: 0, overdue: 1, left: 3 })).toEqual([
			{ status: 'on_time', count: 2, percent: 50 },
			{ status: 'late', count: 1, percent: 25 },
			{ status: 'overdue', count: 1, percent: 25 },
		])
		expect(noticeBarParts({ assigned: 0, left: 2 })).toEqual([])
	})
})
