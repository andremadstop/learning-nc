/**
 * Course type "notice": the learner's /me documents are merged into the materials list by
 * content id (the id of the required-content row the list is keyed by), and the report's bar.
 */
import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({ translate: (_app, text) => text }))

const { noticeBarParts, noticeDocumentsByContent, noticeStatusLabel } = await import('../../src/utils/noticeView.js')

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
