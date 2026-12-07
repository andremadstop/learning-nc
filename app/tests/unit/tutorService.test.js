import { describe, expect, it, vi, beforeEach } from 'vitest'

vi.mock('@nextcloud/axios', () => ({
	default: { get: vi.fn(), post: vi.fn() },
}))
vi.mock('@nextcloud/router', () => ({
	generateUrl: vi.fn((url, params) => (params ? url.replace('{id}', String(params.id)) : url)),
}))

import axios from '@nextcloud/axios'
import {
	getState, startSession, getSession, callTool, sendTurn, selfAssess, endSession,
	newCallId, tutorErrorInfo, tutorTabVisible,
} from '../../src/services/TutorService.js'

/**
 * Request-payload contract of the tutor client: the keys sent are the arguments of
 * TutorController (start, tool, turn, selfAssess, end). A key the controller does not read
 * answers 200 and does nothing, so every body is asserted key by key.
 */
describe('TutorService', () => {
	beforeEach(() => {
		axios.get.mockReset()
		axios.post.mockReset()
		axios.get.mockResolvedValue({ data: { ok: 1 } })
		axios.post.mockResolvedValue({ data: { ok: 1 } })
	})

	it('getState reads /api/tutor/state', async () => {
		await expect(getState()).resolves.toEqual({ ok: 1 })
		expect(axios.get).toHaveBeenCalledWith('/apps/learning/api/tutor/state')
	})

	it('startSession sends courseId, poolId, mode and focusKey', async () => {
		await startSession({ courseId: 4, mode: 'focus', focusKey: 'obj-1' })
		const [url, body] = axios.post.mock.calls[0]
		expect(url).toBe('/apps/learning/api/tutor/sessions')
		expect(body).toEqual({ courseId: 4, poolId: undefined, mode: 'focus', focusKey: 'obj-1' })
		expect(Object.keys(body).sort()).toEqual(['courseId', 'focusKey', 'mode', 'poolId'])
	})

	it('getSession reads the session by id', async () => {
		await getSession(7)
		expect(axios.get).toHaveBeenCalledWith('/apps/learning/api/tutor/sessions/7')
	})

	it('callTool sends exactly callId, name and args', async () => {
		await callTool(7, 'c-1', 'check_answer', { answer: 'B', confidence: 'sure' })
		const [url, body] = axios.post.mock.calls[0]
		expect(url).toBe('/apps/learning/api/tutor/sessions/7/tool')
		expect(body).toEqual({ callId: 'c-1', name: 'check_answer', args: { answer: 'B', confidence: 'sure' } })
	})

	it('sendTurn sends exactly callId, message and history', async () => {
		await sendTurn(7, { callId: 'c-2', message: 'hint please', history: [{ role: 'learner', text: 'x' }] })
		const [url, body] = axios.post.mock.calls[0]
		expect(url).toBe('/apps/learning/api/tutor/sessions/7/turn')
		expect(body).toEqual({ callId: 'c-2', message: 'hint please', history: [{ role: 'learner', text: 'x' }] })
	})

	it('selfAssess sends only the verdict', async () => {
		await selfAssess(7, 'partly')
		const [url, body] = axios.post.mock.calls[0]
		expect(url).toBe('/apps/learning/api/tutor/sessions/7/self-assess')
		expect(body).toEqual({ verdict: 'partly' })
	})

	it('endSession posts an empty body', async () => {
		await endSession(7)
		const [url, body] = axios.post.mock.calls[0]
		expect(url).toBe('/apps/learning/api/tutor/sessions/7/end')
		expect(body).toEqual({})
	})

	it('newCallId fits the server pattern (1-59 of A-Za-z0-9_-) and is fresh each time', () => {
		const a = newCallId()
		expect(a).toMatch(/^[A-Za-z0-9_-]{1,59}$/)
		expect(newCallId()).not.toBe(a)
	})

	it('tutorErrorInfo reads status and error code, 0 when there was no answer', () => {
		expect(tutorErrorInfo({ response: { status: 423, data: { ok: false, error: 'exam_active' } } }))
			.toEqual({ status: 423, error: 'exam_active' })
		expect(tutorErrorInfo(new Error('network'))).toEqual({ status: 0, error: '' })
	})

	it('tutorTabVisible: available, or waiting for consent or an exam; hidden when off', () => {
		expect(tutorTabVisible({ available: true })).toBe(true)
		expect(tutorTabVisible({ available: false, reason: 'consent_required' })).toBe(true)
		expect(tutorTabVisible({ available: false, reason: 'exam_active' })).toBe(true)
		expect(tutorTabVisible({ available: false, reason: 'disabled' })).toBe(false)
		expect(tutorTabVisible({ available: false, reason: 'ai_unavailable' })).toBe(false)
		expect(tutorTabVisible(null)).toBe(false)
	})
})
