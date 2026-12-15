/**
 * "Open, then confirm" (GitHub #75, #86), taken out of CourseTabLernraum so courses and notices
 * share it. The Lernraum keeps its behaviour: openBeforeConfirm86.test.js and
 * requiredContentFreshEyesC5.test.js mount the real component; this pins the rules themselves.
 */
import { describe, expect, it } from 'vitest'
import { confirmDescribedBy, confirmedByResponse, confirmFailure, maySendConfirm, needsOpen } from '../../src/utils/documentConfirmFlow.js'

const doc = (extra = {}) => ({ id: 2, sourceType: 'document', openRequired: true, opened: false, ...extra })

describe('documentConfirmFlow', () => {
	it('waits for an open only where the course asks for it and nothing is confirmed yet', () => {
		expect(needsOpen(doc(), false)).toBe(true)
		expect(needsOpen(doc({ opened: true }), false)).toBe(false)
		expect(needsOpen(doc({ openRequired: false }), false)).toBe(false)
		expect(needsOpen(doc(), true)).toBe(false)
		expect(needsOpen(doc({ sourceType: 'nc-files' }), false)).toBe(false)
	})

	it('names the hint that explains a disabled button', () => {
		const state = { completed: false, hasUrl: true, previewsAsStudent: false }
		expect(confirmDescribedBy(doc(), state)).toBe('document-open-first-2')
		expect(confirmDescribedBy(doc(), { ...state, hasUrl: false })).toBe('document-unavailable-2')
		expect(confirmDescribedBy(doc(), { ...state, previewsAsStudent: true })).toBeUndefined()
		expect(confirmDescribedBy(doc(), { ...state, completed: true })).toBeUndefined()
		expect(confirmDescribedBy(doc({ opened: true }), state)).toBeUndefined()
	})

	it('sends a confirmation only for an openable, unconfirmed document outside the student view', () => {
		const state = { completed: false, hasUrl: true, previewsAsStudent: false }
		expect(maySendConfirm(doc(), state)).toBe(true)
		expect(maySendConfirm(doc(), { ...state, completed: true })).toBe(false)
		expect(maySendConfirm(doc(), { ...state, hasUrl: false })).toBe(false)
		expect(maySendConfirm(doc(), { ...state, previewsAsStudent: true })).toBe(false)
		expect(maySendConfirm(doc({ sourceType: 'vimeo' }), state)).toBe(false)
	})

	it('reads the server answer: a 200 counts unless it says completed:false', () => {
		expect(confirmedByResponse({ completed: true })).toBe(true)
		expect(confirmedByResponse({})).toBe(true)
		expect(confirmedByResponse(undefined)).toBe(true)
		expect(confirmedByResponse({ completed: false })).toBe(false)
	})

	it('tells the refusals apart', () => {
		const conflict = (code) => ({ response: { status: 409, data: { code } } })
		expect(confirmFailure(conflict('document_not_opened'))).toBe('not_opened')
		expect(confirmFailure(conflict('document_unavailable'))).toBe('unavailable')
		expect(confirmFailure({ response: { status: 403, data: { code: 'document_not_opened' } } })).toBe('failed')
		expect(confirmFailure(new Error('network'))).toBe('failed')
	})
})
